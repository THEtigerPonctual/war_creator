<?php
declare(strict_types=1);

namespace WarCreator;

require_once __DIR__ . '/CampaignTools.php';
require_once __DIR__ . '/WarProgress.php';

use PDOException;
use RuntimeException;
use Throwable;

/**
 * Campagnes Battle et 40K : invitation par code, phases, rencontres et classement (tables war_campaigns,
 * war_campaign_armies, war_campaign_matches). Une armée engagée suit une liste enregistrée ; la progression
 * de ses unités est calculée par WarProgress. L'arbitre n'écrit jamais dans l'armée d'un joueur.
 */
class WarCampaign
{
    private const MAX_OWNED = 20;
    private const MAX_ARMIES = 40;
    private const MAX_ARMIES_PER_USER = 60;
    private const MAX_MATCHES = 600;
    private const FEED_SIZE = 25;
    private const HEROES = 8;
    private const GAMES_OFFERED = 20;

    private WarProgress $progress;

    public function __construct(
        private Database $db,
        private Auth $auth,
        private Repository $repo,
        private RulesEngine $engine,
        private RosterStore $rosters,
        private GameJournal $journal,
        private Collection $collection,
        ?WarProgress $progress = null
    ) {
        $this->progress = $progress ?? new WarProgress();
    }

    /**
     * Actions « war_* » de public/api.php.
     *
     * @param callable(): array $body corps JSON de la requête
     * @param callable(): void $requirePost vérifie la méthode POST et le jeton CSRF
     */
    public function handle(string $action, callable $body, callable $requirePost): array
    {
        $query = static fn(string $key): string => is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
        if ($action === 'war_op') {
            $requirePost();
            return $this->operate($this->auth->requireUser()['id'], $body());
        }
        $userId = $this->auth->requireUser()['id'];
        return match ($action) {
            'war_home' => $this->home($userId),
            'war_campaign' => ['campaign' => $this->get($userId, $query('id'))],
            'war_preview' => ['preview' => $this->preview($userId, $query('code'))],
            'war_army' => ['army' => $this->army($userId, $query('id'))],
            'war_roster' => ['progress' => $this->forRoster($userId, $query('roster_id'))],
            default => throw new RuntimeException("Action API inconnue : {$action}", 400),
        };
    }

    /** Modifie une campagne ou une armée, puis renvoie ce que la page affiche (null si le joueur n'y a plus accès). */
    public function operate(int $userId, array $p): array
    {
        $text = static fn(string $key): string => is_scalar($p[$key] ?? null) ? (string)$p[$key] : '';
        [$id, $armyId] = [$text('id'), $text('army')];
        $rest = null;
        switch ($text('op')) {
            case 'create':
                $id = $this->create($userId, $text('name'), $text('edition_id'), WarProgress::int($p['counted_games'] ?? 0, 0, 10));
                break;
            case 'join':
                $armyId = $this->join($userId, $id, $text('code'), $text('roster_id'), $text('carry'));
                $id = (string)$this->armyRow($armyId)['campaign_id'];
                break;
            case 'update':
                $this->update($userId, $id, $p);
                break;
            case 'delete':
                $this->requireArbiter($userId, $id);
                $this->run('DELETE FROM war_campaigns WHERE id = ?', [$id]);
                $id = '';
                break;
            case 'add_match':
                $this->addMatch($userId, $id, $text('army_a'), $text('army_b'), WarProgress::text($p['scenario'] ?? '', 120));
                break;
            case 'draw_matches':
                $rest = $this->drawMatches($userId, $id);
                break;
            case 'set_result':
                $this->setResult($userId, $id, (int)($p['match'] ?? 0), $text('result'));
                break;
            case 'delete_match':
                $this->requireOpen($this->requireArbiter($userId, $id));
                $this->run('DELETE FROM war_campaign_matches WHERE id = ? AND campaign_id = ?', [(int)($p['match'] ?? 0), $id]);
                break;
            case 'leave':
                $this->leave($userId, $armyId);
                $armyId = '';
                break;
            case 'delete_army':
                $this->deleteArmy($userId, $armyId);
                $armyId = '';
                break;
            case 'link_roster':
                $this->linkRoster($userId, $armyId, $text('roster_id'));
                break;
            case 'report':
                $this->report($userId, $armyId, $p);
                break;
            case 'undo':
                $this->undo($userId, $armyId);
                break;
            default:
                $this->change($userId, $armyId, $this->unitChange($text('op'), $text('uid'), $p));
        }
        $home = $this->home($userId);
        $visible = $id !== '' && in_array($id, array_column($home['campaigns'], 'id'), true);
        return $home + [
            'campaign' => $visible ? $this->get($userId, $id) : null,
            'army' => $armyId !== '' ? $this->army($userId, $armyId) : null,
            'rest' => $rest,
        ];
    }

    /** @return callable(array): array */
    private function unitChange(string $op, string $uid, array $p): callable
    {
        $kind = is_scalar($p['kind'] ?? null) ? (string)$p['kind'] : '';
        return match ($op) {
            'roll' => fn(array $a): array => $this->progress->rollVeteran($a, $uid, $p['die'] ?? null),
            'resolve' => fn(array $a): array => $this->progress->resolve($a, $uid, $p),
            'honour' => fn(array $a): array => $this->progress->addHonour($a, $uid, $p),
            'requisition' => fn(array $a): array => $this->progress->requisition($a, $kind, $uid, $p),
            'edit_unit' => fn(array $a): array => $this->progress->edit($a, $uid, $p),
            'drop_unit' => fn(array $a): array => $this->progress->dropUnit($a, $uid),
            default => throw new RuntimeException('Action de campagne inconnue.', 400),
        };
    }

    // ------------------------------------------------------------------ Lecture

    /** Campagnes du joueur, et ses armées qui ne suivent plus de campagne. */
    public function home(int $userId): array
    {
        $campaigns = $this->all('
            SELECT c.id, c.name, c.status, c.owner_id, c.edition_id, u.username AS arbiter,
                   (SELECT COUNT(*) FROM war_campaign_armies a WHERE a.campaign_id = c.id) AS armies
            FROM war_campaigns c JOIN users u ON u.id = c.owner_id
            WHERE c.owner_id = ? OR EXISTS (SELECT 1 FROM war_campaign_armies a WHERE a.campaign_id = c.id AND a.user_id = ?)
            ORDER BY c.status DESC, c.updated_at DESC
        ', [$userId, $userId]);
        return [
            'campaigns' => array_map(static fn(array $r): array => [
                'id' => (string)$r['id'], 'name' => (string)$r['name'], 'status' => (string)$r['status'], 'edition_id' => (string)$r['edition_id'],
                'arbiter' => (string)$r['arbiter'], 'is_arbiter' => (int)$r['owner_id'] === $userId, 'armies' => (int)$r['armies'],
            ], $campaigns),
            'free_armies' => $this->all('
                SELECT id, name, army_name, edition_id FROM war_campaign_armies WHERE user_id = ? AND campaign_id IS NULL ORDER BY updated_at DESC
            ', [$userId]),
        ];
    }

    /** Ce que voit un joueur invité avant de s'engager. */
    public function preview(int $userId, string $code): array
    {
        $campaign = $this->byCode($code);
        return [
            'name' => (string)$campaign['name'], 'arbiter' => (string)$campaign['arbiter'], 'status' => (string)$campaign['status'],
            'code' => (string)$campaign['join_code'], 'edition_id' => (string)$campaign['edition_id'],
            'armies' => array_column($this->members((string)$campaign['id']), 'name'),
        ] + $this->choices($userId, (string)$campaign['edition_id']);
    }

    /** Listes à engager, et armées dont les vétérans peuvent reprendre du service. */
    private function choices(int $userId, string $editionId): array
    {
        return [
            'rosters' => $this->all("
                SELECT r.id, r.name, r.army_id, r.army_name, r.total_points FROM rosters r
                WHERE r.user_id = ? AND r.edition_id = ? AND r.unit_count > 0 AND NOT EXISTS (
                    SELECT 1 FROM war_campaign_armies a JOIN war_campaigns c ON c.id = a.campaign_id WHERE a.roster_id = r.id AND c.status = 'open'
                ) ORDER BY r.updated_at DESC
            ", [$userId, $editionId]),
            'veterans' => $this->all("
                SELECT a.id, a.name, a.army_id, COALESCE(c.name, '') AS campaign FROM war_campaign_armies a LEFT JOIN war_campaigns c ON c.id = a.campaign_id
                WHERE a.user_id = ? AND a.edition_id = ? AND (c.id IS NULL OR c.status = 'ended') ORDER BY a.updated_at DESC
            ", [$userId, $editionId]),
        ];
    }

    public function get(int $userId, string $id): array
    {
        $campaign = $this->campaign($id);
        $isArbiter = (int)$campaign['owner_id'] === $userId;
        $members = $this->members($id);
        if (!$isArbiter && !in_array($userId, array_column($members, 'user_id'), true)) {
            throw new RuntimeException('Cette campagne est réservée à ses participants.', 403);
        }
        [$standings, $heroes, $feed] = $this->standings($id, $userId, (string)$campaign['edition_id']);
        $mine = array_column(array_filter($standings, static fn(array $s): bool => $s['is_mine']), 'id');
        $open = $campaign['status'] === 'open';
        return [
            'id' => $id, 'name' => (string)$campaign['name'], 'notes' => (string)$campaign['notes'], 'status' => (string)$campaign['status'],
            'arbiter' => (string)$campaign['arbiter'], 'is_arbiter' => $isArbiter, 'join_code' => $isArbiter ? (string)$campaign['join_code'] : null,
            'edition_id' => (string)$campaign['edition_id'], 'phase' => (int)$campaign['phase'], 'counted_games' => (int)$campaign['counted_games'],
            'rules' => WarProgress::rules((string)$campaign['edition_id']),
            'standings' => $standings, 'heroes' => $heroes, 'feed' => $feed,
            'matches' => array_map(static fn(array $m): array => $m + [
                'can_report' => $open && !$m['reported_a'] && !$m['reported_b'] && ($isArbiter || in_array($m['army_a'], $mine, true) || in_array($m['army_b'], $mine, true)),
            ], $this->matches($id)),
        ] + ($open ? $this->choices($userId, (string)$campaign['edition_id']) : ['rosters' => [], 'veterans' => []]);
    }

    /** @return array{0: array, 1: array, 2: array} classement, unités les plus décorées, dernières parties */
    private function standings(string $id, int $viewerId, string $editionId): array
    {
        $rules = WarProgress::rules($editionId);
        $stmt = $this->db->pdo()->prepare('
            SELECT a.id, a.user_id, a.name, a.army_name, a.data_json, u.username FROM war_campaign_armies a JOIN users u ON u.id = a.user_id
            WHERE a.campaign_id = ?
        ');
        $stmt->execute([$id]);
        $standings = $heroes = $feed = [];
        while ($row = $stmt->fetch()) {
            $data = json_decode((string)$row['data_json'], true);
            $listed = array_filter($data['units'], static fn(array $u): bool => $u['in_list'] && !$u['retired']);
            $standings[] = [
                'id' => (string)$row['id'], 'name' => (string)$row['name'], 'army_name' => (string)$row['army_name'], 'player' => (string)$row['username'],
                'is_mine' => (int)$row['user_id'] === $viewerId, 'total_points' => array_sum(array_column($listed, 'points')),
                'honours' => array_sum(array_map(static fn(array $u): int => count($u['honours']), $listed)),
            ] + $data['totals'];
            foreach ($data['units'] as $unit) {
                if ($unit['honours'] !== [] || $unit['kills'] > 0) {
                    $heroes[] = [
                        'name' => $unit['name'], 'army' => (string)$row['name'], 'title' => WarProgress::title($rules, $unit),
                        'honours' => count($unit['honours']), 'kills' => $unit['kills'], 'xp' => $unit['xp'], 'retired' => $unit['retired'],
                    ];
                }
            }
            foreach (array_slice($data['log'], -self::FEED_SIZE) as $entry) {
                if ($entry['type'] === 'battle') {
                    $feed[] = ['army' => (string)$row['name']] + array_intersect_key($entry, array_flip(['at', 'result', 'phase', 'opponent', 'scenario', 'points']));
                }
            }
        }
        usort($standings, static fn(array $a, array $b): int => [$b['points'], $b['wins'], $b['kills']] <=> [$a['points'], $a['wins'], $a['kills']]);
        usort($heroes, static fn(array $a, array $b): int => [$b['honours'], $b['kills'], $b['xp']] <=> [$a['honours'], $a['kills'], $a['xp']]);
        usort($feed, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);
        return [$standings, array_slice($heroes, 0, self::HEROES), array_slice($feed, 0, self::FEED_SIZE)];
    }

    /** Fiche d'une armée : complète pour son joueur, sans notes ni choix à faire pour les autres participants. */
    public function army(int $userId, string $id): array
    {
        $row = $this->armyRow($id);
        $isMine = (int)$row['user_id'] === $userId;
        $campaign = $row['campaign_id'] === null ? null : $this->campaign((string)$row['campaign_id']);
        if (!$isMine && ($campaign === null || ((int)$campaign['owner_id'] !== $userId && !in_array($userId, array_column($this->members((string)$campaign['id']), 'user_id'), true)))) {
            throw new RuntimeException('Cette armée est réservée aux participants de sa campagne.', 403);
        }
        $open = $campaign !== null && $campaign['status'] === 'open';
        $data = $row['data'];
        $warning = '';
        if ($isMine && $open) {
            [$data, $warning, $roster] = $this->synced($userId, $row);
        }
        $rules = WarProgress::rules((string)$row['edition_id']);
        $out = [
            'id' => $id, 'name' => (string)$row['name'], 'army_name' => (string)$row['army_name'], 'player' => (string)$row['username'],
            'edition_id' => (string)$row['edition_id'], 'is_mine' => $isMine, 'editable' => $isMine && $open, 'warning' => $warning,
            'campaign' => $campaign === null ? null : ['id' => (string)$campaign['id'], 'name' => (string)$campaign['name'], 'phase' => (int)$campaign['phase'], 'counted_games' => (int)$campaign['counted_games'], 'status' => (string)$campaign['status']],
            'rules' => $rules, 'rp' => $data['rp'], 'supply' => $data['supply'], 'totals' => $data['totals'],
            'log' => array_reverse($data['log']), 'can_undo' => $isMine && $open && $data['undo'] !== null,
            'units' => array_map(static function (array $u) use ($rules, $isMine): array {
                if (!$isMine) {
                    unset($u['note']);
                }
                return $u + ['title' => WarProgress::title($rules, $u), 'crusade_points' => WarProgress::crusadePoints($u)];
            }, $data['units']),
        ];
        if (!$out['editable']) {
            return $out;
        }
        $used = array_column($data['log'], 'game_id');
        return $out + [
            'roster_id' => $row['roster_id'],
            'painted' => $roster !== null && $this->isPainted($userId, $roster),
            'rosters' => array_values(array_filter($this->choices($userId, (string)$row['edition_id'])['rosters'], static fn(array $r): bool => $r['army_id'] === $row['army_id'])),
            'games' => $row['roster_id'] === null ? [] : array_slice(array_values(array_filter(
                $this->journal->listForUser($userId),
                static fn(array $g): bool => $g['roster_id'] === $row['roster_id'] && !in_array($g['id'], $used, true)
            )), 0, self::GAMES_OFFERED),
            'planned' => $this->plannedFor($id, (string)$row['campaign_id']),
            'opponents' => array_values(array_map(
                static fn(array $m): array => ['name' => $m['name'], 'player' => $m['player'], 'army_name' => $m['army_name']],
                array_filter($this->members((string)$row['campaign_id']), static fn(array $m): bool => $m['id'] !== $id)
            )),
        ];
    }

    private function isPainted(int $userId, array $roster): bool
    {
        $check = $this->collection->check($userId, $roster);
        return $check['needed'] > 0 && $check['painted'] === $check['needed'];
    }

    private function plannedFor(string $armyId, string $campaignId): array
    {
        $planned = [];
        foreach ($this->matches($campaignId) as $m) {
            $side = $m['army_a'] === $armyId ? 'a' : ($m['army_b'] === $armyId ? 'b' : null);
            if ($side !== null && !$m["reported_{$side}"]) {
                $planned[] = [
                    'id' => $m['id'], 'phase' => $m['phase'], 'scenario' => $m['scenario'], 'opponent' => $m[$side === 'a' ? 'name_b' : 'name_a'],
                    'result' => $m['result'] === 'planned' ? null : ($m['result'] === 'draw' ? 'draw' : ($m['result'] === $side ? 'win' : 'loss')),
                ];
            }
        }
        return $planned;
    }

    /** Progression des unités d'une liste engagée, pour le mode partie et le journal ; null si elle ne suit aucune campagne en cours. */
    public function forRoster(int $userId, string $rosterId): ?array
    {
        $row = $this->one("
            SELECT a.id, c.name FROM war_campaign_armies a JOIN war_campaigns c ON c.id = a.campaign_id
            WHERE a.roster_id = ? AND a.user_id = ? AND c.status = 'open' ORDER BY a.joined_at DESC
        ", [$rosterId, $userId]);
        if ($row === null) {
            return null;
        }
        $army = $this->armyRow((string)$row['id']);
        $rules = WarProgress::rules((string)$army['edition_id']);
        $units = [];
        foreach ($this->synced($userId, $army)[0]['units'] as $unit) {
            if ($unit['in_list']) {
                $units[$unit['uid']] = [
                    // Le premier rang de croisade ne change rien en jeu
                    'title' => $rules['family'] === 'crusade' && $unit['rank'] === 0 ? '' : WarProgress::title($rules, $unit), 'xp' => $unit['xp'], 'retired' => $unit['retired'],
                    'effects' => array_map(static fn(array $h): array => ['name' => $h['name'], 'text' => $h['text']], [...$unit['honours'], ...$unit['scars']]),
                ];
            }
        }
        return ['army' => (string)$row['id'], 'campaign' => (string)$row['name'], 'units' => (object)$units];
    }

    // ------------------------------------------------------------------ Campagne

    private function create(int $userId, string $name, string $editionId, int $countedGames): string
    {
        $name = $this->requireName($name);
        WarProgress::rules($editionId);
        if ((int)$this->one('SELECT COUNT(*) AS n FROM war_campaigns WHERE owner_id = ?', [$userId])['n'] >= self::MAX_OWNED) {
            throw new RuntimeException('Vous arbitrez déjà ' . self::MAX_OWNED . ' campagnes. Supprimez-en une avant d\'en créer une autre.', 400);
        }
        $id = 'war_' . gmdate('Ymd') . '_' . bin2hex(random_bytes(6));
        $now = gmdate('Y-m-d H:i:s');
        $this->run('
            INSERT INTO war_campaigns (id, owner_id, name, notes, join_code, status, game_system, edition_id, phase, counted_games, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ', [$id, $userId, $name, '', CampaignTools::newCode(), 'open', str_starts_with($editionId, 'w40k') ? 'w40k' : 'wfb', $editionId, 1, $countedGames, $now, $now]);
        return $id;
    }

    private function update(int $userId, string $id, array $p): void
    {
        $c = $this->requireArbiter($userId, $id);
        $status = $p['status'] ?? $c['status'];
        $this->run('UPDATE war_campaigns SET name = ?, notes = ?, status = ?, join_code = ?, phase = ?, counted_games = ?, updated_at = ? WHERE id = ?', [
            array_key_exists('name', $p) ? $this->requireName((string)(is_scalar($p['name']) ? $p['name'] : '')) : $c['name'],
            array_key_exists('notes', $p) ? WarProgress::text($p['notes'], 5000) : $c['notes'],
            $status === 'ended' ? 'ended' : 'open',
            !empty($p['new_code']) ? CampaignTools::newCode() : $c['join_code'],
            WarProgress::int($p['phase'] ?? $c['phase'], 1, 99),
            WarProgress::int($p['counted_games'] ?? $c['counted_games'], 0, 10),
            gmdate('Y-m-d H:i:s'), $id,
        ]);
    }

    /** @return string identifiant de l'armée engagée */
    private function join(int $userId, string $id, string $code, string $rosterId, string $carryId): string
    {
        // Un participant engage une liste de plus sans retaper le code
        $campaign = $code !== '' ? $this->byCode($code) : $this->campaign($id);
        $id = (string)$campaign['id'];
        $members = $this->members($id);
        if ($code === '' && (int)$campaign['owner_id'] !== $userId && !in_array($userId, array_column($members, 'user_id'), true)) {
            throw new RuntimeException('Cette campagne est réservée à ses participants.', 403);
        }
        $this->requireOpen($campaign);
        if (count($members) >= self::MAX_ARMIES) {
            throw new RuntimeException('Cette campagne est complète (' . self::MAX_ARMIES . ' armées).', 400);
        }
        if ((int)$this->one('SELECT COUNT(*) AS n FROM war_campaign_armies WHERE user_id = ?', [$userId])['n'] >= self::MAX_ARMIES_PER_USER) {
            throw new RuntimeException('Vous suivez déjà ' . self::MAX_ARMIES_PER_USER . ' armées de campagne. Supprimez-en une avant d\'en engager une autre.', 400);
        }
        $choices = $this->choices($userId, (string)$campaign['edition_id']);
        $roster = array_column($choices['rosters'], null, 'id')[$rosterId]
            ?? throw new RuntimeException('Choisissez une de vos listes enregistrées pour cette édition, avec au moins une unité, qui ne suit pas déjà une campagne.', 400);
        $data = WarProgress::newArmy((string)$campaign['edition_id']);
        $source = null;
        if ($carryId !== '') {
            $source = array_column($choices['veterans'], null, 'id')[$carryId] ?? null;
            if ($source === null || $source['army_id'] !== $roster['army_id']) {
                throw new RuntimeException('Ces vétérans ne peuvent pas rejoindre cette liste.', 400);
            }
            $data = array_merge($data, array_intersect_key($this->armyRow($carryId)['data'], array_flip(['rp', 'supply', 'units'])));
        }
        $data = $this->progress->sync($data, $this->entries($userId, $rosterId)[0]);
        $armyId = 'wa_' . gmdate('Ymd') . '_' . bin2hex(random_bytes(6));
        $now = gmdate('Y-m-d H:i:s');
        $this->transaction(function () use ($armyId, $id, $userId, $roster, $campaign, $data, $source, $now): void {
            try {
                $this->run('
                    INSERT INTO war_campaign_armies (id, campaign_id, user_id, roster_id, name, army_id, army_name, edition_id, data_json, revision, joined_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
                ', [$armyId, $id, $userId, $roster['id'], $roster['name'], $roster['army_id'], $roster['army_name'], $campaign['edition_id'], self::encode($data), $now, $now]);
            } catch (PDOException $e) {
                throw new RuntimeException('Cette liste participe déjà à la campagne.', 409, $e);
            }
            // Une armée sans campagne est déplacée ; celle d'une campagne terminée reste au classement
            if ($source !== null) {
                $this->run('DELETE FROM war_campaign_armies WHERE id = ? AND campaign_id IS NULL', [$source['id']]);
            }
        });
        $this->touch($id);
        return $armyId;
    }

    /** Le joueur se retire, ou l'arbitre l'exclut. L'armée garde sa progression, que le joueur peut engager ailleurs. */
    private function leave(int $userId, string $armyId): void
    {
        $army = $this->armyRow($armyId);
        $campaign = $this->campaign((string)$army['campaign_id']);
        if ((int)$campaign['owner_id'] !== $userId && (int)$army['user_id'] !== $userId) {
            throw new RuntimeException('Seul l\'arbitre ou le joueur peut retirer cette armée.', 403);
        }
        $this->transaction(function () use ($campaign, $armyId): void {
            $this->run("DELETE FROM war_campaign_matches WHERE campaign_id = ? AND result = 'planned' AND (army_a = ? OR army_b = ?)", [$campaign['id'], $armyId, $armyId]);
            $this->run('UPDATE war_campaign_armies SET campaign_id = NULL, revision = revision + 1, updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $armyId]);
        });
        $this->touch((string)$campaign['id']);
    }

    private function deleteArmy(int $userId, string $armyId): void
    {
        $army = $this->ownArmy($userId, $armyId);
        if ($army['campaign_id'] !== null) {
            throw new RuntimeException('Quittez d\'abord la campagne.', 400);
        }
        $this->run('DELETE FROM war_campaign_armies WHERE id = ? AND user_id = ? AND campaign_id IS NULL', [$armyId, $userId]);
    }

    /** Fait suivre une autre liste à l'armée : même livre d'armée, même édition. */
    private function linkRoster(int $userId, string $armyId, string $rosterId): void
    {
        $army = $this->ownArmy($userId, $armyId);
        $this->requireOpen($this->campaign((string)$army['campaign_id']));
        $roster = array_column($this->choices($userId, (string)$army['edition_id'])['rosters'], null, 'id')[$rosterId] ?? null;
        if ($roster === null || $roster['army_id'] !== $army['army_id']) {
            throw new RuntimeException('Choisissez une autre de vos listes de la même armée et de la même édition.', 400);
        }
        $this->store($army, $this->progress->sync($army['data'], $this->entries($userId, $rosterId)[0]), $rosterId, (string)$roster['name']);
    }

    // ------------------------------------------------------------------ Rencontres

    private function addMatch(int $userId, string $id, string $a, string $b, string $scenario): void
    {
        $campaign = $this->requireArbiter($userId, $id);
        $this->requireOpen($campaign);
        $names = array_column($this->members($id), 'name', 'id');
        if ($a === $b || !isset($names[$a], $names[$b])) {
            throw new RuntimeException('Choisissez deux armées différentes de la campagne.', 400);
        }
        $this->insertMatches($campaign, [[$a, $b]], $names, $scenario);
    }

    /** @return string|null nom de l'armée laissée au repos si le nombre est impair */
    private function drawMatches(int $userId, string $id): ?string
    {
        $campaign = $this->requireArbiter($userId, $id);
        $this->requireOpen($campaign);
        $phase = (int)$campaign['phase'];
        $names = array_column($this->members($id), 'name', 'id');
        $free = $names;
        $met = $played = [];
        foreach ($this->matches($id) as $m) {
            if ($m['army_a'] === null || $m['army_b'] === null) {
                continue;
            }
            foreach ([[$m['army_a'], $m['army_b']], [$m['army_b'], $m['army_a']]] as [$one, $other]) {
                $met[$one][$other] = ($met[$one][$other] ?? 0) + 1;
                $played[$one] = ($played[$one] ?? 0) + 1;
            }
            if ($m['phase'] === $phase) {
                unset($free[$m['army_a']], $free[$m['army_b']]);
            }
        }
        if (count($free) < 2) {
            throw new RuntimeException("Toutes les armées disponibles ont déjà une rencontre à la phase {$phase}.", 400);
        }
        [$pairs, $rest] = CampaignTools::pair(array_map('strval', array_keys($free)), $met, $played);
        $this->insertMatches($campaign, $pairs, $names, '');
        return $rest === null ? null : (string)$names[$rest];
    }

    private function insertMatches(array $campaign, array $pairs, array $names, string $scenario): void
    {
        if ((int)$this->one('SELECT COUNT(*) AS n FROM war_campaign_matches WHERE campaign_id = ?', [$campaign['id']])['n'] + count($pairs) > self::MAX_MATCHES) {
            throw new RuntimeException('Cette campagne a atteint le nombre maximal de rencontres.', 400);
        }
        foreach ($pairs as [$a, $b]) {
            $this->run('
                INSERT INTO war_campaign_matches (campaign_id, phase, army_a, army_b, name_a, name_b, scenario, result, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ', [$campaign['id'], $campaign['phase'], $a, $b, $names[$a], $names[$b], $scenario, 'planned', gmdate('Y-m-d H:i:s')]);
        }
        $this->touch((string)$campaign['id']);
    }

    /** Résultat d'une rencontre sans rapport de bataille : saisi par l'arbitre ou l'un des deux joueurs. */
    private function setResult(int $userId, string $id, int $matchId, string $result): void
    {
        if (!in_array($result, ['planned', 'a', 'b', 'draw'], true)) {
            throw new RuntimeException('Résultat inconnu.', 400);
        }
        $campaign = $this->campaign($id);
        $this->requireOpen($campaign);
        $match = $this->match($id, $matchId);
        $players = array_column($this->members($id), 'user_id', 'id');
        if ((int)$campaign['owner_id'] !== $userId && !in_array($userId, [$players[$match['army_a'] ?? ''] ?? null, $players[$match['army_b'] ?? ''] ?? null], true)) {
            throw new RuntimeException('Seuls l\'arbitre et les deux joueurs peuvent saisir ce résultat.', 403);
        }
        if ($match['reported_a'] || $match['reported_b']) {
            throw new RuntimeException('Un joueur a déjà porté cette partie dans son armée. Il doit l\'annuler avant de changer le résultat.', 409);
        }
        $this->run('UPDATE war_campaign_matches SET result = ? WHERE id = ? AND reported_a = 0 AND reported_b = 0', [$result, $matchId]);
        $this->touch($id);
    }

    // ------------------------------------------------------------------ Après la partie

    /**
     * Porte une partie dans l'armée du joueur. Elle vient du journal (game_id), ou y est ajoutée.
     */
    private function report(int $userId, string $armyId, array $p): void
    {
        $this->transaction(function () use ($userId, $armyId, $p): void {
            [$army, $campaign] = $this->locked($userId, $armyId);
            $data = $this->synced($userId, $army)[0];
            $id = (string)$campaign['id'];
            $match = !empty($p['match']) ? $this->match($id, (int)$p['match']) : null;
            $side = $match === null ? '' : ($match['army_a'] === $armyId ? 'a' : ($match['army_b'] === $armyId ? 'b' : throw new RuntimeException('Cette rencontre ne concerne pas votre armée.', 400)));

            $gameId = (int)($p['game_id'] ?? 0);
            if ($gameId > 0) {
                $game = array_column($this->journal->listForUser($userId), null, 'id')[$gameId] ?? throw new RuntimeException('Partie introuvable dans votre journal.', 404);
                if (in_array($gameId, array_column($data['log'], 'game_id'), true)) {
                    throw new RuntimeException('Cette partie est déjà portée dans la campagne.', 409);
                }
            } else {
                $opponent = $match === null ? null : ($this->members($id)[$match[$side === 'a' ? 'army_b' : 'army_a'] ?? ''] ?? null);
                $game = [
                    'roster_id' => $army['roster_id'], 'roster_name' => $army['name'], 'game_system' => $campaign['game_system'], 'edition_id' => $campaign['edition_id'],
                    'army_name' => $army['army_name'], 'points' => array_sum(array_column(array_filter($data['units'], static fn(array $u): bool => $u['in_list']), 'points')),
                    'opponent' => $opponent['player'] ?? ($p['opponent'] ?? ''), 'opponent_army' => $opponent['army_name'] ?? ($p['opponent_army'] ?? ''),
                    'played_on' => $p['played_on'] ?? '', 'result' => $p['result'] ?? '',
                    'scenario' => ($match['scenario'] ?? '') ?: ($p['scenario'] ?? ''), 'notes' => "Campagne : {$campaign['name']}",
                ];
                $gameId = $this->journal->save($userId, $game);
            }
            $data = $this->progress->report($data, [
                'result' => (string)$game['result'], 'phase' => (int)$campaign['phase'], 'counted_games' => (int)$campaign['counted_games'],
                'crushing' => !empty($p['crushing']), 'painted' => !empty($p['painted']),
                'opponent' => $match === null ? ($game['opponent'] ?: $game['opponent_army']) : $match[$side === 'a' ? 'name_b' : 'name_a'],
                'scenario' => $game['scenario'], 'played_on' => $game['played_on'], 'game_id' => $gameId, 'match_id' => $match['id'] ?? null,
            ], is_array($p['units'] ?? null) ? $p['units'] : []);
            if ($match !== null) {
                $this->claimMatch($match, $side, ['win' => $side, 'loss' => $side === 'a' ? 'b' : 'a', 'draw' => 'draw'][$game['result']]);
            }
            $this->store($army, $data);
        });
    }

    /** Les deux joueurs portent chacun leur partie : le second doit annoncer le même résultat. */
    private function claimMatch(array $match, string $side, string $result): void
    {
        $stmt = $this->db->pdo()->prepare("
            UPDATE war_campaign_matches SET result = ?, reported_{$side} = 1 WHERE id = ? AND reported_{$side} = 0 AND result IN ('planned', ?)
        ");
        $stmt->execute([$result, $match['id'], $result]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Un autre résultat est déjà saisi pour cette rencontre. Voyez-le avec votre adversaire ou l\'arbitre.', 409);
        }
    }

    private function undo(int $userId, string $armyId): void
    {
        $this->transaction(function () use ($userId, $armyId): void {
            [$army] = $this->locked($userId, $armyId);
            $battles = array_filter($army['data']['log'], static fn(array $e): bool => $e['type'] === 'battle');
            $last = end($battles);
            $data = $this->progress->undo($army['data']);
            foreach (['a', 'b'] as $side) {
                $this->run("UPDATE war_campaign_matches SET reported_{$side} = 0 WHERE id = ? AND army_{$side} = ?", [$last['match_id'] ?? 0, $armyId]);
            }
            $this->run("UPDATE war_campaign_matches SET result = 'planned' WHERE id = ? AND reported_a = 0 AND reported_b = 0", [$last['match_id'] ?? 0]);
            $this->store($army, $data);
        });
    }

    /** @param callable(array): array $task reçoit et renvoie la progression de l'armée */
    private function change(int $userId, string $armyId, callable $task): void
    {
        $this->transaction(function () use ($userId, $armyId, $task): void {
            [$army] = $this->locked($userId, $armyId);
            $this->store($army, $task($this->synced($userId, $army)[0]));
        });
    }

    /**
     * Réserve l'armée du joueur puis la relit : deux envois simultanés passent l'un après l'autre.
     *
     * @return array{0: array, 1: array} armée et campagne
     */
    private function locked(int $userId, string $armyId): array
    {
        $this->run('UPDATE war_campaign_armies SET revision = revision + 1 WHERE id = ? AND user_id = ?', [$armyId, $userId]);
        $army = $this->ownArmy($userId, $armyId);
        if ($army['campaign_id'] === null) {
            throw new RuntimeException('Cette armée ne suit plus de campagne.', 400);
        }
        $campaign = $this->campaign((string)$army['campaign_id']);
        $this->requireOpen($campaign);
        return [$army, $campaign];
    }

    private function store(array $army, array $data, ?string $rosterId = null, ?string $name = null): void
    {
        $this->run('UPDATE war_campaign_armies SET data_json = ?, roster_id = ?, name = ?, updated_at = ? WHERE id = ?', [
            self::encode($data), $rosterId ?? $army['roster_id'], $name ?? $army['name'], gmdate('Y-m-d H:i:s'), $army['id'],
        ]);
        $this->touch((string)$army['campaign_id']);
    }

    // ------------------------------------------------------------------ Liste suivie

    /** @return array{0: array, 1: string, 2: array|null} progression alignée sur la liste, avertissement, liste */
    private function synced(int $userId, array $army): array
    {
        if ($army['roster_id'] === null) {
            return [$army['data'], 'La liste suivie a été supprimée. Choisissez-en une autre pour continuer à la faire évoluer.', null];
        }
        [$entries, $roster] = $this->entries($userId, (string)$army['roster_id']);
        if ($roster['edition_id'] !== $army['edition_id'] || $roster['army_id'] !== $army['army_id']) {
            return [$army['data'], 'La liste suivie a changé d\'armée ou d\'édition : ses unités ne sont plus mises à jour.', null];
        }
        return [$this->progress->sync($army['data'], $entries), '', $roster];
    }

    /** @return array{0: list<array>, 1: array} unités évaluées et liste */
    private function entries(int $userId, string $rosterId): array
    {
        $roster = $this->rosters->loadRoster($rosterId, $userId);
        return [$this->engine->validate($this->repo->getArmy($roster['army_id']), $roster)['entries'], $roster];
    }

    // ------------------------------------------------------------------ Accès aux données

    private function armyRow(string $id): array
    {
        $row = $this->one('SELECT a.*, u.username FROM war_campaign_armies a JOIN users u ON u.id = a.user_id WHERE a.id = ?', [$id])
            ?? throw new RuntimeException('Armée de campagne introuvable.', 404);
        return $row + ['data' => json_decode((string)$row['data_json'], true, 64, JSON_THROW_ON_ERROR)];
    }

    private function ownArmy(int $userId, string $id): array
    {
        $army = $this->armyRow($id);
        return (int)$army['user_id'] === $userId ? $army : throw new RuntimeException('Cette armée appartient à un autre joueur.', 403);
    }

    /** @return array<string, array{id: string, name: string, army_name: string, user_id: int, player: string}> par identifiant d'armée */
    private function members(string $id): array
    {
        return array_column(array_map(static fn(array $r): array => ['user_id' => (int)$r['user_id']] + $r, $this->all('
            SELECT a.id, a.name, a.army_name, a.user_id, u.username AS player FROM war_campaign_armies a JOIN users u ON u.id = a.user_id
            WHERE a.campaign_id = ? ORDER BY a.joined_at, a.id
        ', [$id])), null, 'id');
    }

    private function match(string $id, int $matchId): array
    {
        return array_column($this->matches($id), null, 'id')[$matchId] ?? throw new RuntimeException('Rencontre introuvable.', 404);
    }

    private function matches(string $id): array
    {
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'phase' => (int)$r['phase'], 'reported_a' => (bool)$r['reported_a'], 'reported_b' => (bool)$r['reported_b'],
        ] + $r, $this->all('
            SELECT m.id, m.phase, m.scenario, m.result, m.army_a, m.army_b, m.reported_a, m.reported_b,
                   COALESCE(a.name, m.name_a) AS name_a, COALESCE(b.name, m.name_b) AS name_b
            FROM war_campaign_matches m
            LEFT JOIN war_campaign_armies a ON a.id = m.army_a LEFT JOIN war_campaign_armies b ON b.id = m.army_b
            WHERE m.campaign_id = ? ORDER BY m.phase DESC, m.id
        ', [$id]));
    }

    private function campaign(string $id): array
    {
        return $this->one('SELECT c.*, u.username AS arbiter FROM war_campaigns c JOIN users u ON u.id = c.owner_id WHERE c.id = ?', [$id])
            ?? throw new RuntimeException('Campagne introuvable.', 404);
    }

    private function byCode(string $code): array
    {
        return $this->one('SELECT c.*, u.username AS arbiter FROM war_campaigns c JOIN users u ON u.id = c.owner_id WHERE c.join_code = ?', [CampaignTools::cleanCode($code)])
            ?? throw new RuntimeException('Aucune campagne Battle ou 40K ne correspond à ce code. Demandez le code actuel à l\'arbitre.', 404);
    }

    private function requireArbiter(int $userId, string $id): array
    {
        $campaign = $this->campaign($id);
        return (int)$campaign['owner_id'] === $userId ? $campaign : throw new RuntimeException('Seul l\'arbitre peut faire cette action.', 403);
    }

    private function requireOpen(array $campaign): void
    {
        if ($campaign['status'] !== 'open') {
            throw new RuntimeException('Cette campagne est terminée.', 400);
        }
    }

    private function requireName(string $name): string
    {
        return WarProgress::text($name, 120) ?: throw new RuntimeException('Donnez un nom à la campagne.', 400);
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private function touch(string $id): void
    {
        $this->run('UPDATE war_campaigns SET updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $id]);
    }

    private function transaction(callable $task): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $task();
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function run(string $sql, array $params): void
    {
        $this->db->pdo()->prepare($sql)->execute($params);
    }

    private function all(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function one(string $sql, array $params): ?array
    {
        return $this->all($sql, $params)[0] ?? null;
    }
}
