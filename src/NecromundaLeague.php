<?php
declare(strict_types=1);

namespace WarCreator;

use PDOException;
use RuntimeException;

/**
 * Campagnes Necromunda partagées entre joueurs : invitation par code, classement et rencontres.
 * L'arbitre (créateur de la campagne) gère les inscriptions, les rencontres et les territoires libres.
 * Il n'écrit dans un gang que pour y porter le résultat d'une rencontre, et seulement si le joueur l'a accepté.
 */
class NecromundaLeague
{
    private const MAX_OWNED = 20;
    private const MAX_GANGS = 40;
    private const MAX_MATCHES = 600;
    private const FEED_SIZE = 25;
    private const MAX_TERRITORIES = 60;
    /** Sans 0/O ni 1/I/L, pour un code facile à dicter. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 10;

    public function __construct(private Database $db, private NecromundaRepository $repo, private NecromundaStore $store, private NecromundaCampaign $campaigns)
    {
    }

    // ------------------------------------------------------------------ Lecture

    /** Campagnes que l'utilisateur arbitre ou dans lesquelles il a engagé un gang. */
    public function listForUser(int $userId): array
    {
        $rows = $this->all('
            SELECT c.id, c.name, c.status, c.owner_id, c.updated_at, u.username AS arbiter,
                   (SELECT COUNT(*) FROM necro_campaign_gangs m WHERE m.campaign_id = c.id) AS gangs
            FROM necro_campaigns c JOIN users u ON u.id = c.owner_id
            WHERE c.owner_id = ? OR EXISTS (
                SELECT 1 FROM necro_campaign_gangs m JOIN necro_gangs g ON g.id = m.gang_id
                WHERE m.campaign_id = c.id AND g.user_id = ?
            )
            ORDER BY c.status DESC, c.updated_at DESC
        ', [$userId, $userId]);
        return array_map(static fn(array $r): array => [
            'id' => (string)$r['id'],
            'name' => (string)$r['name'],
            'status' => (string)$r['status'],
            'arbiter' => (string)$r['arbiter'],
            'is_arbiter' => (int)$r['owner_id'] === $userId,
            'gangs' => (int)$r['gangs'],
        ], $rows);
    }

    /** Ce que voit un joueur invité avant de s'engager. */
    public function preview(int $userId, string $code): array
    {
        $campaign = $this->byCode($code);
        return [
            'name' => (string)$campaign['name'],
            'arbiter' => (string)$campaign['arbiter'],
            'status' => (string)$campaign['status'],
            'code' => (string)$campaign['join_code'],
            'gangs' => array_column($this->members((string)$campaign['id']), 'name'),
            'available' => $this->available($userId),
        ];
    }

    /** Gangs du joueur qui ne suivent encore aucune campagne partagée. */
    private function available(int $userId): array
    {
        return $this->all('
            SELECT g.id, g.name FROM necro_gangs g LEFT JOIN necro_campaign_gangs m ON m.gang_id = g.id
            WHERE g.user_id = ? AND m.gang_id IS NULL ORDER BY g.updated_at DESC
        ', [$userId]);
    }

    public function get(int $userId, string $id): array
    {
        $campaign = $this->campaign($id);
        $members = $this->members($id);
        $isArbiter = (int)$campaign['owner_id'] === $userId;
        if (!$isArbiter && !in_array($userId, array_column($members, 'user_id'), true)) {
            throw new RuntimeException('Cette campagne est réservée à ses participants.', 403);
        }
        [$standings, $feed] = $this->standings($id, $userId);
        $writable = array_column($members, 'arbiter_writes', 'id');
        $mine = array_column(array_filter($standings, static fn(array $s): bool => $s['is_mine']), 'id');
        return [
            'id' => $id,
            'name' => (string)$campaign['name'],
            'notes' => (string)$campaign['notes'],
            'status' => (string)$campaign['status'],
            'arbiter' => (string)$campaign['arbiter'],
            'is_arbiter' => $isArbiter,
            'join_code' => $isArbiter ? (string)$campaign['join_code'] : null,
            'standings' => $standings,
            'territories' => $this->freeTerritories($campaign),
            'matches' => array_map(static function (array $m) use ($isArbiter, $mine, $writable): array {
                $waiting = array_filter(['name_a' => $m['gang_a'], 'name_b' => $m['gang_b']], static fn(?string $g): bool => empty($writable[$g ?? '']));
                $applied = !empty($m['applied']['active']);
                unset($m['applied']);
                return $m + [
                    'applied' => $applied,
                    'waiting' => array_values(array_intersect_key($m, $waiting)),
                    'can_report' => !$applied && ($isArbiter || in_array($m['gang_a'], $mine, true) || in_array($m['gang_b'], $mine, true)),
                ];
            }, $this->matches($id)),
            'feed' => $feed,
            'available' => $campaign['status'] === 'open' ? $this->available($userId) : [],
        ];
    }

    /** Campagne d'un gang et adversaires possibles, pour préremplir le rapport de bataille. */
    public function forGang(string $gangId): ?array
    {
        $row = $this->one('
            SELECT c.id, c.name, c.status FROM necro_campaign_gangs m JOIN necro_campaigns c ON c.id = m.campaign_id
            WHERE m.gang_id = ?
        ', [$gangId]);
        if ($row === null) {
            return null;
        }
        $planned = [];
        foreach ($this->matches((string)$row['id']) as $match) {
            if ($match['result'] === 'planned' && in_array($gangId, [$match['gang_a'], $match['gang_b']], true)) {
                $isA = $match['gang_a'] === $gangId;
                $planned[] = [
                    'id' => $match['id'], 'cycle' => $match['cycle'], 'scenario' => $match['scenario'],
                    'side' => $isA ? 'a' : 'b', 'opponent' => $isA ? $match['name_b'] : $match['name_a'],
                ];
            }
        }
        $others = array_filter($this->members((string)$row['id']), static fn(array $m): bool => $m['id'] !== $gangId);
        return [
            'id' => (string)$row['id'], 'name' => (string)$row['name'], 'status' => (string)$row['status'],
            'opponents' => array_column($others, 'name'), 'planned' => $planned,
        ];
    }

    // ------------------------------------------------------------------ Campagne

    public function create(int $userId, string $name): string
    {
        $name = $this->requireName($name);
        if ((int)$this->one('SELECT COUNT(*) AS n FROM necro_campaigns WHERE owner_id = ?', [$userId])['n'] >= self::MAX_OWNED) {
            throw new RuntimeException('Vous arbitrez déjà ' . self::MAX_OWNED . ' campagnes. Supprimez-en une avant d\'en créer une autre.', 400);
        }
        $id = 'camp_' . gmdate('Ymd') . '_' . bin2hex(random_bytes(6));
        $now = gmdate('Y-m-d H:i:s');
        $this->run('
            INSERT INTO necro_campaigns (id, owner_id, name, notes, join_code, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ', [$id, $userId, $name, '', $this->newCode(), 'open', $now, $now]);
        return $id;
    }

    public function update(int $userId, string $id, array $p): void
    {
        $campaign = $this->requireArbiter($userId, $id);
        $status = $p['status'] ?? $campaign['status'];
        $this->run('UPDATE necro_campaigns SET name = ?, notes = ?, status = ?, join_code = ?, updated_at = ? WHERE id = ?', [
            array_key_exists('name', $p) ? $this->requireName((string)$p['name']) : $campaign['name'],
            array_key_exists('notes', $p) ? NecromundaGang::text($p['notes'], 5000) : $campaign['notes'],
            $status === 'ended' ? 'ended' : 'open',
            !empty($p['new_code']) ? $this->newCode() : $campaign['join_code'],
            gmdate('Y-m-d H:i:s'),
            $id,
        ]);
    }

    public function delete(int $userId, string $id): void
    {
        $this->requireArbiter($userId, $id);
        $this->run('DELETE FROM necro_campaigns WHERE id = ?', [$id]);
    }

    /** @return string identifiant de la campagne rejointe */
    public function join(int $userId, string $code, string $gangId, bool $arbiterWrites = false): string
    {
        return $this->engage($userId, $this->byCode($code), $gangId, $arbiterWrites);
    }

    /** L'arbitre ou un participant engage un gang de plus sans retaper le code. */
    public function joinAsMember(int $userId, string $id, string $gangId, bool $arbiterWrites = false): string
    {
        $campaign = $this->campaign($id);
        if ((int)$campaign['owner_id'] !== $userId && !in_array($userId, array_column($this->members($id), 'user_id'), true)) {
            throw new RuntimeException('Cette campagne est réservée à ses participants.', 403);
        }
        return $this->engage($userId, $campaign, $gangId, $arbiterWrites);
    }

    private function engage(int $userId, array $campaign, string $gangId, bool $arbiterWrites): string
    {
        $id = (string)$campaign['id'];
        $this->requireOpen($campaign);
        $gang = $this->one('SELECT user_id FROM necro_gangs WHERE id = ?', [$gangId]);
        if ($gang === null || (int)$gang['user_id'] !== $userId) {
            throw new RuntimeException('Choisissez un de vos gangs enregistrés.', 404);
        }
        if (count($this->members($id)) >= self::MAX_GANGS) {
            throw new RuntimeException('Cette campagne est complète (' . self::MAX_GANGS . ' gangs).', 400);
        }
        try {
            $this->run('INSERT INTO necro_campaign_gangs (gang_id, campaign_id, joined_at, arbiter_writes) VALUES (?, ?, ?, ?)', [$gangId, $id, gmdate('Y-m-d H:i:s'), $arbiterWrites ? 1 : 0]);
        } catch (PDOException $e) {
            // La clé primaire est le gang : il ne peut suivre qu'une campagne à la fois.
            throw new RuntimeException('Ce gang participe déjà à une campagne.', 409, $e);
        }
        $this->touch($id);
        return $id;
    }

    /** Le joueur autorise ou non l'arbitre à porter ses batailles dans son gang. */
    public function setConsent(int $userId, string $id, string $gangId, bool $allowed): void
    {
        $member = $this->members($id)[$gangId] ?? null;
        if ($member === null || $member['user_id'] !== $userId) {
            throw new RuntimeException('Seul le joueur peut donner cet accord pour son gang.', 403);
        }
        $this->run('UPDATE necro_campaign_gangs SET arbiter_writes = ? WHERE gang_id = ? AND campaign_id = ?', [$allowed ? 1 : 0, $gangId, $id]);
    }

    /** Le joueur retire son gang, ou l'arbitre l'exclut. Les résultats déjà joués restent affichés. */
    public function removeGang(int $userId, string $id, string $gangId): void
    {
        $campaign = $this->campaign($id);
        $member = $this->members($id)[$gangId]
            ?? throw new RuntimeException('Ce gang ne participe pas à la campagne.', 404);
        if ((int)$campaign['owner_id'] !== $userId && $member['user_id'] !== $userId) {
            throw new RuntimeException('Seul l\'arbitre ou le joueur peut retirer ce gang.', 403);
        }
        $this->transaction(function () use ($id, $gangId): void {
            $this->run("DELETE FROM necro_campaign_matches WHERE campaign_id = ? AND result = 'planned' AND (gang_a = ? OR gang_b = ?)", [$id, $gangId, $gangId]);
            $this->run('DELETE FROM necro_campaign_gangs WHERE campaign_id = ? AND gang_id = ?', [$id, $gangId]);
        });
        $this->touch($id);
    }

    // ------------------------------------------------------------------ Rencontres

    public function addMatch(int $userId, string $id, array $p): void
    {
        $this->requireOpen($this->requireArbiter($userId, $id));
        $names = array_column($this->members($id), 'name', 'id');
        [$a, $b] = [(string)($p['gang_a'] ?? ''), (string)($p['gang_b'] ?? '')];
        if ($a === $b || !isset($names[$a], $names[$b])) {
            throw new RuntimeException('Choisissez deux gangs différents de la campagne.', 400);
        }
        $this->insertMatches($id, NecromundaGang::int($p['cycle'] ?? 1, 1, 99), [[$a, $b]], $names, NecromundaGang::text($p['scenario'] ?? '', 90));
    }

    /**
     * Tire les rencontres d'un cycle : chacun affronte en priorité un gang qu'il a peu rencontré.
     *
     * @return string|null nom du gang laissé au repos si le nombre est impair
     */
    public function drawMatches(int $userId, string $id, int $cycle): ?string
    {
        $this->requireOpen($this->requireArbiter($userId, $id));
        $names = array_column($this->members($id), 'name', 'id');
        $met = $played = [];
        foreach ($this->matches($id) as $m) {
            if ($m['gang_a'] === null || $m['gang_b'] === null) {
                continue;
            }
            foreach ([[$m['gang_a'], $m['gang_b']], [$m['gang_b'], $m['gang_a']]] as [$one, $other]) {
                $met[$one][$other] = ($met[$one][$other] ?? 0) + 1;
                $played[$one] = ($played[$one] ?? 0) + 1;
            }
            if ($m['cycle'] === $cycle) {
                unset($names[$m['gang_a']], $names[$m['gang_b']]);
            }
        }
        if (count($names) < 2) {
            throw new RuntimeException("Tous les gangs disponibles ont déjà une rencontre au cycle {$cycle}.", 400);
        }
        $pool = array_map('strval', array_keys($names));
        shuffle($pool);
        // Le gang au repos est celui qui a le plus joué, donc le dernier servi.
        usort($pool, static fn(string $x, string $y): int => ($played[$x] ?? 0) <=> ($played[$y] ?? 0));
        $rest = count($pool) % 2 === 1 ? array_pop($pool) : null;
        $pairs = [];
        while ($pool !== []) {
            $one = array_shift($pool);
            $best = 0;
            foreach ($pool as $i => $other) {
                if (($met[$one][$other] ?? 0) < ($met[$one][$pool[$best]] ?? 0)) {
                    $best = $i;
                }
            }
            $pairs[] = [$one, array_splice($pool, $best, 1)[0]];
        }
        $this->insertMatches($id, $cycle, $pairs, $names, '');
        return $rest === null ? null : $names[$rest];
    }

    /**
     * Résultat saisi par l'arbitre ou par l'un des deux joueurs : a, b, draw, ou planned pour l'effacer.
     * Avec $firstOnly, un résultat déjà saisi n'est pas remplacé.
     */
    public function setResult(int $userId, string $id, int $matchId, string $result, bool $firstOnly = false): void
    {
        if (!in_array($result, ['planned', 'a', 'b', 'draw'], true)) {
            throw new RuntimeException('Résultat inconnu.', 400);
        }
        $campaign = $this->campaign($id);
        $this->requireOpen($campaign);
        $match = $this->match($id, $matchId);
        $players = [];
        foreach ($this->members($id) as $m) {
            if (in_array($m['id'], [$match['gang_a'], $match['gang_b']], true)) {
                $players[] = $m['user_id'];
            }
        }
        if ((int)$campaign['owner_id'] !== $userId && !in_array($userId, $players, true)) {
            throw new RuntimeException('Seuls l\'arbitre et les deux joueurs peuvent saisir ce résultat.', 403);
        }
        $this->requireNotApplied($match);
        if ($firstOnly && $match['result'] !== 'planned') {
            if ($match['result'] !== $result) {
                throw new RuntimeException('Un autre résultat est déjà saisi pour cette rencontre. Vérifiez-le sur la page de la campagne.', 409);
            }
            return;
        }
        $this->run('UPDATE necro_campaign_matches SET result = ? WHERE id = ? AND campaign_id = ?', [$result, $matchId, $id]);
        $this->touch($id);
    }

    public function deleteMatch(int $userId, string $id, int $matchId): void
    {
        $this->requireOpen($this->requireArbiter($userId, $id));
        $this->requireNotApplied($this->match($id, $matchId));
        $this->run('DELETE FROM necro_campaign_matches WHERE id = ? AND campaign_id = ?', [$matchId, $id]);
    }

    // ------------------------------------------------------------------ Batailles saisies par l'arbitre

    /**
     * Porte le résultat d'une rencontre dans les deux gangs en une fois.
     *
     * @param array $p result (a, b, draw), stake (« free:id », « a:id », « b:id » ou vide), et pour chaque camp
     *                 credits_x (vide : le serveur lance les dés), ooa_x et side_job_x
     */
    public function enterBattle(int $userId, string $id, int $matchId, array $p): void
    {
        $result = (string)($p['result'] ?? '');
        if (!in_array($result, ['a', 'b', 'draw'], true)) {
            throw new RuntimeException('Indiquez le vainqueur ou l\'égalité.', 400);
        }
        $this->transaction(function () use ($userId, $id, $matchId, $p, $result): void {
            $campaign = $this->requireArbiter($userId, $id);
            $this->requireOpen($campaign);
            $match = $this->match($id, $matchId);
            $sides = $this->writableSides($id, $match);

            [$from, $stake] = explode(':', (string)($p['stake'] ?? '') . ':');
            $free = $this->freeTerritories($campaign);
            if ($stake !== '') {
                $loser = ['a' => 'b', 'b' => 'a', 'draw' => ''][$result];
                if ($loser === '' || ($from !== 'free' && $from !== $loser)) {
                    throw new RuntimeException('Un territoire ne change de main que s\'il est libre ou tenu par le perdant.', 400);
                }
                if ($from === 'free') {
                    $index = array_search($stake, $free, true);
                    if ($index === false) {
                        throw new RuntimeException('Ce territoire n\'est plus libre.', 409);
                    }
                    array_splice($free, $index, 1);
                    $this->saveTerritories($id, $free);
                }
            }

            $already = $match['applied']['reported'] ?? [];
            $applied = ['active' => true, 'free' => $from === 'free' ? $stake : '', 'reported' => $already, 'sides' => []];
            foreach ($sides as $side => $member) {
                $loaded = $this->store->load($member['id'], $member['user_id']);
                $won = $result === $side;
                try {
                    $done = $this->campaigns->applyArbiterBattle($loaded['gang'], $matchId, [
                        'result' => $result === 'draw' ? 'draw' : ($won ? 'win' : 'loss'),
                        'opponent' => $match[$side === 'a' ? 'name_b' : 'name_a'],
                        'scenario' => $match['scenario'],
                        'credits' => $p["credits_{$side}"] ?? '',
                        'ooa' => $p["ooa_{$side}"] ?? 0,
                        'side_job' => !empty($p["side_job_{$side}"]),
                        'stake' => $stake,
                        'territory' => $stake === '' ? 'none' : ($won ? 'gain' : ($from === 'free' ? 'none' : 'lose')),
                    ], in_array($side, $already, true));
                } catch (RuntimeException $e) {
                    throw new RuntimeException("{$member['name']} : {$e->getMessage()}", $e->getCode(), $e);
                }
                $this->store->save($member['user_id'], $done['gang'], $loaded['revision']);
                $applied['sides'][$side] = $done['delta'];
            }
            // Un second envoi simultané ne trouve plus la rencontre « à jouer » et tout est défait.
            $this->claim($matchId, 'planned', $result, $applied);
        });
        $this->touch($id);
    }

    /** @return string[] points que les joueurs doivent encore corriger eux-mêmes */
    public function cancelBattle(int $userId, string $id, int $matchId): array
    {
        $notes = [];
        $this->transaction(function () use ($userId, $id, $matchId, &$notes): void {
            $campaign = $this->requireArbiter($userId, $id);
            $this->requireOpen($campaign);
            $match = $this->match($id, $matchId);
            if (empty($match['applied']['active'])) {
                throw new RuntimeException('Cette bataille n\'a pas été saisie par l\'arbitre.', 400);
            }
            $reported = $match['applied']['reported'];
            foreach ($this->writableSides($id, $match, false) as $side => $member) {
                $loaded = $this->store->load($member['id'], $member['user_id']);
                $done = $this->campaigns->cancelArbiterBattle($loaded['gang'], $matchId, $match['applied']['sides'][$side]);
                $this->store->save($member['user_id'], $done['gang'], $loaded['revision']);
                if ($done['reported']) {
                    $reported[] = $side;
                    $notes[] = "{$member['name']} garde l'XP et les blessures déjà notées par le joueur.";
                }
                if ($done['short'] > 0) {
                    $notes[] = "{$member['name']} avait déjà dépensé {$done['short']} crédits de cette bataille.";
                }
            }
            if ($match['applied']['free'] !== '') {
                $this->saveTerritories($id, [...$this->freeTerritories($campaign), $match['applied']['free']]);
            }
            $this->claim($matchId, $match['result'], 'planned', ['active' => false, 'reported' => array_values(array_unique($reported))]);
        });
        $this->touch($id);
        return $notes;
    }

    /** L'arbitre ajoute un territoire libre, à gagner lors d'une rencontre. */
    public function addTerritory(int $userId, string $id, string $territoryId): void
    {
        $campaign = $this->requireArbiter($userId, $id);
        $this->requireOpen($campaign);
        $territory = $this->repo->territory($territoryId);
        if ($territory === null || !empty($territory['fixed'])) {
            throw new RuntimeException('Territoire inconnu.', 400);
        }
        $free = $this->freeTerritories($campaign);
        if (count($free) >= self::MAX_TERRITORIES) {
            throw new RuntimeException('La campagne a déjà ' . self::MAX_TERRITORIES . ' territoires libres.', 400);
        }
        $this->saveTerritories($id, [...$free, $territoryId]);
    }

    public function removeTerritory(int $userId, string $id, string $territoryId): void
    {
        $campaign = $this->requireArbiter($userId, $id);
        $this->requireOpen($campaign);
        $free = $this->freeTerritories($campaign);
        $index = array_search($territoryId, $free, true);
        if ($index === false) {
            throw new RuntimeException('Ce territoire n\'est plus libre.', 404);
        }
        array_splice($free, $index, 1);
        $this->saveTerritories($id, $free);
    }

    /** Les deux gangs de la rencontre, s'ils participent encore et ont donné leur accord. */
    private function writableSides(string $id, array $match, bool $planned = true): array
    {
        if ($planned && $match['result'] !== 'planned') {
            throw new RuntimeException('Un résultat est déjà saisi pour cette rencontre. Si les joueurs ont noté la bataille dans leur gang, ne la saisissez pas une seconde fois.', 409);
        }
        $members = $this->members($id);
        $sides = [];
        foreach (['a', 'b'] as $side) {
            $member = $members[$match["gang_{$side}"] ?? ''] ?? null;
            if ($member === null) {
                throw new RuntimeException("{$match["name_{$side}"]} ne participe plus à la campagne.", 409);
            }
            if (!$member['arbiter_writes']) {
                throw new RuntimeException("Le joueur de {$member['name']} n'a pas autorisé l'arbitre à saisir ses batailles.", 403);
            }
            $sides[$side] = $member;
        }
        return $sides;
    }

    private function claim(int $matchId, string $from, string $to, array $applied): void
    {
        $stmt = $this->db->pdo()->prepare('UPDATE necro_campaign_matches SET result = ?, applied_json = ? WHERE id = ? AND result = ?');
        $stmt->execute([$to, json_encode($applied, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $matchId, $from]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Cette rencontre vient d\'être modifiée. Rechargez la page.', 409);
        }
    }

    private function requireNotApplied(array $match): void
    {
        if (!empty($match['applied']['active'])) {
            throw new RuntimeException('Cette bataille a été portée dans les deux gangs. Annulez-la d\'abord.', 409);
        }
    }

    private function freeTerritories(array $campaign): array
    {
        return json_decode((string)($campaign['territories_json'] ?? ''), true) ?: [];
    }

    private function saveTerritories(string $id, array $free): void
    {
        $this->run('UPDATE necro_campaigns SET territories_json = ? WHERE id = ?', [json_encode(array_values($free)), $id]);
    }

    private function transaction(callable $task): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $task();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------------ Classement

    /**
     * Classement au nombre de Triomphes en tête, puis aux victoires, à la réputation et à la richesse.
     *
     * @return array{0: array, 1: array} classement et dernières batailles
     */
    private function standings(string $id, int $viewerId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT g.id, g.user_id, g.name, g.gang_id, g.phase, g.cycle, g.rating, g.wealth, g.reputation, g.data_json, u.username, m.arbiter_writes
            FROM necro_campaign_gangs m JOIN necro_gangs g ON g.id = m.gang_id JOIN users u ON u.id = g.user_id
            WHERE m.campaign_id = ?
        ');
        $stmt->execute([$id]);
        $standings = $feed = [];
        while ($row = $stmt->fetch()) {
            $data = json_decode((string)$row['data_json'], true) ?: [];
            $totals = $data['totals'] ?? [];
            $standings[] = [
                'id' => (string)$row['id'], 'name' => (string)$row['name'], 'gang_id' => (string)$row['gang_id'],
                'player' => (string)$row['username'], 'is_mine' => (int)$row['user_id'] === $viewerId,
                'phase' => (string)$row['phase'], 'cycle' => (int)$row['cycle'], 'rating' => (int)$row['rating'],
                'wins' => (int)($totals['wins'] ?? 0), 'losses' => (int)($totals['losses'] ?? 0), 'draws' => (int)($totals['draws'] ?? 0),
                'scores' => [
                    'dominator' => count($data['territories'] ?? []),
                    'slaughterer' => (int)($totals['ooa'] ?? 0),
                    'creditor' => (int)$row['wealth'],
                    'warmonger' => (int)($totals['battles'] ?? 0),
                    'powerbroker' => (int)$row['reputation'],
                ],
                'leads' => [],
                'territories' => array_column($data['territories'] ?? [], 'id'),
                'arbiter_writes' => (bool)$row['arbiter_writes'],
            ];
            foreach (array_slice($data['log'] ?? [], -self::FEED_SIZE) as $entry) {
                if (($entry['type'] ?? '') === 'battle') {
                    $feed[] = [
                        'gang' => (string)$row['name'], 'title' => (string)$entry['title'], 'at' => (string)$entry['at'],
                        'cycle' => (int)$entry['cycle'], 'result' => (string)$entry['result'],
                    ];
                }
            }
        }

        // Un Triomphe n'a de sens que pour les gangs entrés en campagne.
        $racing = array_filter($standings, static fn(array $s): bool => $s['phase'] !== 'creation');
        foreach (array_column($this->repo->rules()['triumphs'], 'id') as $triumph) {
            $best = max([0, ...array_map(static fn(array $s): int => $s['scores'][$triumph], $racing)]);
            foreach (array_keys($racing) as $i) {
                if ($best > 0 && $standings[$i]['scores'][$triumph] === $best) {
                    $standings[$i]['leads'][] = $triumph;
                }
            }
        }
        $key = static fn(array $s): array => [$s['phase'] === 'creation' ? 0 : 1, count($s['leads']), $s['wins'], $s['scores']['powerbroker'], $s['scores']['creditor']];
        usort($standings, static fn(array $a, array $b): int => $key($b) <=> $key($a));
        usort($feed, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);
        return [$standings, array_slice($feed, 0, self::FEED_SIZE)];
    }

    // ------------------------------------------------------------------ Accès aux données

    /** @return array<string, array{id: string, name: string, user_id: int, arbiter_writes: bool}> par identifiant de gang */
    private function members(string $id): array
    {
        $rows = $this->all('
            SELECT g.id, g.name, g.user_id, m.arbiter_writes, c.owner_id
            FROM necro_campaign_gangs m JOIN necro_gangs g ON g.id = m.gang_id JOIN necro_campaigns c ON c.id = m.campaign_id
            WHERE m.campaign_id = ? ORDER BY m.joined_at, g.id
        ', [$id]);
        return array_column(array_map(static fn(array $r): array => [
            'id' => (string)$r['id'], 'name' => (string)$r['name'], 'user_id' => (int)$r['user_id'],
            // L'arbitre est toujours libre d'écrire dans ses propres gangs.
            'arbiter_writes' => (bool)$r['arbiter_writes'] || $r['user_id'] === $r['owner_id'],
        ], $rows), null, 'id');
    }

    private function match(string $id, int $matchId): array
    {
        return array_values(array_filter($this->matches($id), static fn(array $m): bool => $m['id'] === $matchId))[0]
            ?? throw new RuntimeException('Rencontre introuvable.', 404);
    }

    private function matches(string $id): array
    {
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'cycle' => (int)$r['cycle'], 'scenario' => (string)$r['scenario'], 'result' => (string)$r['result'],
            'gang_a' => $r['gang_a'], 'gang_b' => $r['gang_b'], 'name_a' => (string)$r['name_a'], 'name_b' => (string)$r['name_b'],
            'applied' => json_decode((string)$r['applied_json'], true) ?: [],
        ], $this->all('
            SELECT m.id, m.cycle, m.scenario, m.result, m.applied_json, m.gang_a, m.gang_b,
                   COALESCE(a.name, m.name_a) AS name_a, COALESCE(b.name, m.name_b) AS name_b
            FROM necro_campaign_matches m
            LEFT JOIN necro_gangs a ON a.id = m.gang_a LEFT JOIN necro_gangs b ON b.id = m.gang_b
            WHERE m.campaign_id = ? ORDER BY m.cycle DESC, m.id
        ', [$id]));
    }

    private function insertMatches(string $id, int $cycle, array $pairs, array $names, string $scenario): void
    {
        if ((int)$this->one('SELECT COUNT(*) AS n FROM necro_campaign_matches WHERE campaign_id = ?', [$id])['n'] + count($pairs) > self::MAX_MATCHES) {
            throw new RuntimeException('Cette campagne a atteint le nombre maximal de rencontres.', 400);
        }
        foreach ($pairs as [$a, $b]) {
            $this->run('
                INSERT INTO necro_campaign_matches (campaign_id, cycle, gang_a, gang_b, name_a, name_b, scenario, result, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ', [$id, $cycle, $a, $b, $names[$a], $names[$b], $scenario, 'planned', gmdate('Y-m-d H:i:s')]);
        }
        $this->touch($id);
    }

    private function campaign(string $id): array
    {
        return $this->one('SELECT c.*, u.username AS arbiter FROM necro_campaigns c JOIN users u ON u.id = c.owner_id WHERE c.id = ?', [$id])
            ?? throw new RuntimeException('Campagne introuvable.', 404);
    }

    private function byCode(string $code): array
    {
        $clean = preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
        return $this->one('SELECT c.*, u.username AS arbiter FROM necro_campaigns c JOIN users u ON u.id = c.owner_id WHERE c.join_code = ?', [$clean])
            ?? throw new RuntimeException('Aucune campagne ne correspond à ce code. Demandez le code actuel à l\'arbitre.', 404);
    }

    private function requireArbiter(int $userId, string $id): array
    {
        $campaign = $this->campaign($id);
        if ((int)$campaign['owner_id'] !== $userId) {
            throw new RuntimeException('Seul l\'arbitre peut faire cette action.', 403);
        }
        return $campaign;
    }

    private function requireOpen(array $campaign): void
    {
        if ($campaign['status'] !== 'open') {
            throw new RuntimeException('Cette campagne est terminée.', 400);
        }
    }

    private function requireName(string $name): string
    {
        return NecromundaGang::text($name, 120) ?: throw new RuntimeException('Donnez un nom à la campagne.', 400);
    }

    private function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        return $code;
    }

    private function touch(string $id): void
    {
        $this->run('UPDATE necro_campaigns SET updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $id]);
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
