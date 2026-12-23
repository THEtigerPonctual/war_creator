<?php
declare(strict_types=1);

namespace WarCreator;

use PDO;
use RuntimeException;

/**
 * Sauvegarde des gangs Necromunda 2017 et de leurs campagnes partagées entre plusieurs comptes.
 * Chacun modifie ses gangs ; l'arbitre (créateur de la campagne) gère territoires et batailles.
 */
class Necromunda2017Store
{
    private const MAX_GANGS_PER_USER = 200;
    private const MAX_CAMPAIGNS_PER_USER = 20;
    private const MAX_GANGS_PER_CAMPAIGN = 40;
    private const MAX_BATTLES_PER_CAMPAIGN = 600;

    private Database $db;
    private Necromunda2017Rules $rules;

    public function __construct(Database $db, Necromunda2017Rules $rules)
    {
        $this->db = $db;
        $this->rules = $rules;
    }

    // --- Gangs -----------------------------------------------------------------

    public function listGangs(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT g.*, u.username, c.name AS campaign_name
            FROM necro17_gangs g
            JOIN users u ON u.id = g.user_id
            LEFT JOIN necro17_campaigns c ON c.id = g.campaign_id
            WHERE g.user_id = ?
            ORDER BY g.updated_at DESC
        ');
        $stmt->execute([$userId]);
        return array_map(fn(array $row) => $this->gangSummary($row, $userId), $stmt->fetchAll());
    }

    /** Lisible par son propriétaire et par les membres de la même campagne. */
    public function loadGang(string $id, int $viewerId): array
    {
        $row = $this->gangRow($id);
        $isOwner = (int)$row['user_id'] === $viewerId;
        if (!$isOwner && !($row['campaign_id'] !== null && $this->isMember((string)$row['campaign_id'], $viewerId))) {
            throw new RuntimeException('Gang introuvable.', 404);
        }
        $gang = $this->rules->normalize($this->gangPayload($row));
        if (!$isOwner) {
            $gang['notes'] = ''; // notes privées du joueur
        }
        return array_merge($gang, $this->gangSummary($row, $viewerId));
    }

    public function saveGang(int $userId, array $payload): array
    {
        $id = is_string($payload['id'] ?? null) ? $payload['id'] : '';
        $existing = null;
        if ($id !== '') {
            $existing = $this->gangRow($id);
            if ((int)$existing['user_id'] !== $userId) {
                throw new RuntimeException('Gang introuvable.', 404);
            }
        }

        $wasFounded = $existing !== null && (bool)$existing['founded'];
        $wantsFounded = $wasFounded || !empty($payload['founded']);
        if ($wantsFounded && !$wasFounded) {
            // Fondation : on revalide avec les prix du catalogue, puis le reste du budget devient le magot.
            $draft = $this->rules->normalize(array_merge($payload, ['founded' => false]));
            $check = $this->rules->evaluate($draft);
            if (!$check['valid']) {
                throw new RuntimeException('Le gang ne peut pas être fondé : ' . $check['errors'][0], 400);
            }
            $draft['founded'] = true;
            $draft['log'][] = $this->logLine("Gang fondé, {$draft['credits']} crédits en réserve.");
            $gang = $draft;
        } else {
            $gang = $this->rules->normalize(array_merge($payload, ['founded' => $wantsFounded]));
        }
        if ($existing !== null && $gang['house_id'] !== $existing['house_id'] && $wasFounded) {
            throw new RuntimeException('Un gang fondé ne peut plus changer de maison.', 400);
        }

        $eval = $this->rules->evaluate($gang);
        $now = gmdate('Y-m-d H:i:s');
        $values = [
            $gang['name'], $gang['house_id'], $gang['founded'] ? 1 : 0, $gang['credits'], $gang['reputation'],
            $eval['rating'], $eval['fighter_count'], $this->encodeGang($gang), $now,
        ];
        $pdo = $this->db->pdo();
        if ($existing === null) {
            $this->requireRoom('necro17_gangs', 'user_id', $userId, self::MAX_GANGS_PER_USER,
                'Vous avez atteint %d gangs. Supprimez-en un avant d\'enregistrer.');
            $id = $this->newId('gang');
            $pdo->prepare('
                INSERT INTO necro17_gangs
                    (name, house_id, founded, credits, reputation, rating, fighter_count, data_json, updated_at, created_at, id, user_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([...$values, $now, $id, $userId]);
        } else {
            // Le numéro de version évite d'écraser les gains ajoutés entre-temps par l'arbitre.
            $upd = $pdo->prepare('
                UPDATE necro17_gangs
                SET name = ?, house_id = ?, founded = ?, credits = ?, reputation = ?, rating = ?, fighter_count = ?,
                    data_json = ?, updated_at = ?, version = version + 1
                WHERE id = ? AND user_id = ? AND version = ?
            ');
            $upd->execute([...$values, $id, $userId, (int)($payload['version'] ?? 0)]);
            if ($upd->rowCount() === 0) {
                throw new RuntimeException('Ce gang a été modifié ailleurs (bataille enregistrée ou autre onglet). Rechargez-le avant de sauvegarder.', 409);
            }
        }
        return $this->loadGang($id, $userId);
    }

    public function deleteGang(int $userId, string $id): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM necro17_gangs WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Gang introuvable.', 404);
        }
    }

    // --- Campagnes -------------------------------------------------------------

    public function listCampaigns(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT c.*, u.username,
                   (SELECT COUNT(*) FROM necro17_gangs g WHERE g.campaign_id = c.id) AS gang_count,
                   (SELECT COUNT(*) FROM necro17_battles b WHERE b.campaign_id = c.id) AS battle_count
            FROM necro17_campaigns c
            JOIN users u ON u.id = c.owner_id
            WHERE c.owner_id = ? OR EXISTS (SELECT 1 FROM necro17_gangs m WHERE m.campaign_id = c.id AND m.user_id = ?)
            ORDER BY c.updated_at DESC
        ');
        $stmt->execute([$userId, $userId]);
        return array_map(static fn(array $row) => [
            'id' => (string)$row['id'],
            'name' => (string)$row['name'],
            'arbitrator' => (string)$row['username'],
            'is_arbitrator' => (int)$row['owner_id'] === $userId,
            'cycle' => (int)$row['cycle'],
            'status' => (string)$row['status'],
            'gang_count' => (int)$row['gang_count'],
            'battle_count' => (int)$row['battle_count'],
        ], $stmt->fetchAll());
    }

    public function createCampaign(int $userId, string $name): array
    {
        $clean = $this->text($name, 120);
        if ($clean === '') {
            throw new RuntimeException('Donnez un nom à la campagne.', 400);
        }
        $this->requireRoom('necro17_campaigns', 'owner_id', $userId, self::MAX_CAMPAIGNS_PER_USER,
            'Vous arbitrez déjà %d campagnes. Supprimez-en une avant d\'en créer une autre.');
        $id = $this->newId('camp');
        $now = gmdate('Y-m-d H:i:s');
        $this->db->pdo()->prepare('
            INSERT INTO necro17_campaigns (id, owner_id, name, join_code, territories_json, notes, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([$id, $userId, $clean, strtoupper(bin2hex(random_bytes(5))), '[]', '', $now, $now]);
        return $this->loadCampaign($id, $userId);
    }

    public function joinCampaign(int $userId, string $code, string $gangId): array
    {
        $gang = $this->gangRow($gangId);
        if ((int)$gang['user_id'] !== $userId) {
            throw new RuntimeException('Gang introuvable.', 404);
        }
        if (!(bool)$gang['founded']) {
            throw new RuntimeException('Fondez ce gang avant de rejoindre une campagne.', 400);
        }
        if ($gang['campaign_id'] !== null) {
            throw new RuntimeException('Ce gang participe déjà à une campagne.', 409);
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, status FROM necro17_campaigns WHERE join_code = ?');
        $stmt->execute([strtoupper($this->text($code, 16))]);
        $campaign = $stmt->fetch();
        if (!$campaign) {
            throw new RuntimeException("Code d'invitation inconnu.", 404);
        }
        if ($campaign['status'] !== 'active') {
            throw new RuntimeException('Cette campagne est terminée.', 409);
        }
        $this->requireRoom('necro17_gangs', 'campaign_id', $campaign['id'], self::MAX_GANGS_PER_CAMPAIGN,
            'Cette campagne est complète (%d gangs).');
        // La condition écarte un second envoi simultané vers une autre campagne.
        $upd = $this->db->pdo()->prepare('UPDATE necro17_gangs SET campaign_id = ? WHERE id = ? AND campaign_id IS NULL');
        $upd->execute([$campaign['id'], $gangId]);
        if ($upd->rowCount() === 0) {
            throw new RuntimeException('Ce gang participe déjà à une campagne.', 409);
        }
        return $this->loadCampaign((string)$campaign['id'], $userId);
    }

    /** Le joueur retire son gang, ou l'arbitre l'exclut. */
    public function leaveCampaign(int $userId, string $gangId): void
    {
        $gang = $this->gangRow($gangId);
        if ($gang['campaign_id'] === null) {
            throw new RuntimeException("Ce gang n'est dans aucune campagne.", 400);
        }
        $campaign = $this->campaignRow((string)$gang['campaign_id']);
        if ((int)$gang['user_id'] !== $userId && (int)$campaign['owner_id'] !== $userId) {
            throw new RuntimeException('Action réservée au joueur ou à l\'arbitre.', 403);
        }
        $this->transaction(function (PDO $pdo) use ($gangId, $campaign): void {
            $campaign = $this->lockCampaign($pdo, (string)$campaign['id']);
            $pdo->prepare('UPDATE necro17_gangs SET campaign_id = NULL WHERE id = ?')->execute([$gangId]);
            $territories = $this->decode((string)$campaign['territories_json']);
            foreach ($territories as &$territory) {
                if ($territory['holder'] === $gangId) {
                    $territory['holder'] = '';
                }
            }
            unset($territory);
            $this->saveTerritories($pdo, (string)$campaign['id'], $territories);
        });
    }

    public function loadCampaign(string $id, int $viewerId): array
    {
        $row = $this->campaignRow($id);
        if (!$this->isMember($id, $viewerId)) {
            throw new RuntimeException('Campagne introuvable.', 404);
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('
            SELECT g.*, u.username, NULL AS campaign_name
            FROM necro17_gangs g JOIN users u ON u.id = g.user_id
            WHERE g.campaign_id = ?
        ');
        $stmt->execute([$id]);
        $gangs = [];
        foreach ($stmt->fetchAll() as $gang) {
            $gangs[(string)$gang['id']] = $this->gangSummary($gang, $viewerId) + ['wins' => 0, 'draws' => 0, 'losses' => 0];
        }

        $stmt = $pdo->prepare('SELECT * FROM necro17_battles WHERE campaign_id = ? ORDER BY created_at DESC, id DESC');
        $stmt->execute([$id]);
        $battles = [];
        foreach ($stmt->fetchAll() as $battle) {
            $data = $this->decode((string)$battle['data_json']);
            foreach (['a', 'b'] as $side) {
                $gangId = $data[$side]['gang_id'];
                if (isset($gangs[$gangId])) {
                    $key = $data['result'] === 'draw' ? 'draws' : ($data['result'] === $side ? 'wins' : 'losses');
                    $gangs[$gangId][$key]++;
                }
            }
            $battles[] = $data + [
                'id' => (string)$battle['id'],
                'cycle' => (int)$battle['cycle'],
                'created_at' => str_replace(' ', 'T', (string)$battle['created_at']) . 'Z',
            ];
        }
        $gangs = array_values($gangs);
        usort($gangs, static fn(array $x, array $y) =>
            [$y['reputation'], $y['wins'], $y['rating'], $x['name']] <=> [$x['reputation'], $x['wins'], $x['rating'], $y['name']]);

        $isArbitrator = (int)$row['owner_id'] === $viewerId;
        return [
            'id' => (string)$row['id'],
            'name' => (string)$row['name'],
            'arbitrator' => (string)$row['username'],
            'is_arbitrator' => $isArbitrator,
            'join_code' => $isArbitrator ? (string)$row['join_code'] : null,
            'cycle' => (int)$row['cycle'],
            'status' => (string)$row['status'],
            'notes' => (string)$row['notes'],
            'territories' => $this->decode((string)$row['territories_json']),
            'gangs' => $gangs,
            'battles' => $battles,
        ];
    }

    public function updateCampaign(int $userId, array $payload): array
    {
        $id = $this->text($payload['id'] ?? '', 80);
        $row = $this->requireArbitrator($id, $userId);
        $gangIds = array_column($this->loadCampaign($id, $userId)['gangs'], 'id');

        $territories = [];
        $rows = is_array($payload['territories'] ?? null) ? $payload['territories'] : $this->decode((string)$row['territories_json']);
        foreach (array_slice(array_values(array_filter($rows, 'is_array')), 0, 100) as $i => $territory) {
            $holder = $this->text($territory['holder'] ?? '', 80);
            $territories[] = [
                'id' => preg_replace('/[^a-zA-Z0-9_-]/', '', $this->text($territory['id'] ?? '', 40)) ?: 't' . $i . bin2hex(random_bytes(3)),
                'name' => $this->text($territory['name'] ?? '', 80) ?: 'Territoire',
                'income' => $this->text($territory['income'] ?? '', 40),
                'holder' => in_array($holder, $gangIds, true) ? $holder : '',
            ];
        }
        $this->db->pdo()->prepare('
            UPDATE necro17_campaigns
            SET name = ?, cycle = ?, status = ?, notes = ?, territories_json = ?, updated_at = ?
            WHERE id = ?
        ')->execute([
            $this->text($payload['name'] ?? $row['name'], 120) ?: (string)$row['name'],
            max(1, min(999, (int)($payload['cycle'] ?? $row['cycle']))),
            ($payload['status'] ?? $row['status']) === 'finished' ? 'finished' : 'active',
            $this->text($payload['notes'] ?? $row['notes'], 10000),
            json_encode($territories, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            gmdate('Y-m-d H:i:s'),
            $id,
        ]);
        return $this->loadCampaign($id, $userId);
    }

    public function deleteCampaign(int $userId, string $id): void
    {
        $this->requireArbitrator($id, $userId);
        $this->db->pdo()->prepare('DELETE FROM necro17_campaigns WHERE id = ?')->execute([$id]);
    }

    /** Enregistre une bataille et crédite les deux gangs dans la même transaction. */
    public function recordBattle(int $userId, array $payload): array
    {
        $campaignId = $this->text($payload['campaign_id'] ?? '', 80);
        if ($this->requireArbitrator($campaignId, $userId)['status'] !== 'active') {
            throw new RuntimeException('Cette campagne est terminée. Remettez-la en cours pour enregistrer une bataille.', 409);
        }
        $this->requireRoom('necro17_battles', 'campaign_id', $campaignId, self::MAX_BATTLES_PER_CAMPAIGN,
            'Cette campagne a atteint %d batailles. Créez-en une nouvelle pour continuer.');
        $result = in_array($payload['result'] ?? '', ['a', 'b', 'draw'], true) ? $payload['result'] : null;
        if ($result === null) {
            throw new RuntimeException('Indiquez le résultat de la bataille.', 400);
        }
        $sides = [];
        foreach (['a', 'b'] as $side) {
            $in = is_array($payload[$side] ?? null) ? $payload[$side] : [];
            $gang = $this->gangRow($this->text($in['gang_id'] ?? '', 80));
            if ($gang['campaign_id'] !== $campaignId) {
                throw new RuntimeException('Les deux gangs doivent participer à la campagne.', 400);
            }
            $sides[$side] = [
                'gang_id' => (string)$gang['id'],
                'name' => (string)$gang['name'],
                'credits' => max(0, min(10000, (int)($in['credits'] ?? 0))),
                'reputation' => max(-100, min(100, (int)($in['reputation'] ?? 0))),
            ];
        }
        if ($sides['a']['gang_id'] === $sides['b']['gang_id']) {
            throw new RuntimeException('Choisissez deux gangs différents.', 400);
        }

        $scenario = $this->text($payload['scenario'] ?? '', 120) ?: 'Bataille';
        $territoryId = $this->text($payload['territory_id'] ?? '', 40);
        $battle = [
            'scenario' => $scenario,
            'result' => $result,
            'a' => $sides['a'],
            'b' => $sides['b'],
            'notes' => $this->text($payload['notes'] ?? '', 2000),
            'territory' => null,
        ];

        $this->transaction(function (PDO $pdo) use (&$battle, $campaignId, $result, $territoryId, $scenario): void {
            $campaign = $this->lockCampaign($pdo, $campaignId);
            foreach (['a', 'b'] as $side) {
                $outcome = $result === 'draw' ? 'égalité' : ($result === $side ? 'victoire' : 'défaite');
                $opponent = $battle[$side === 'a' ? 'b' : 'a']['name'];
                // On garde le gain réellement appliqué pour pouvoir annuler la bataille exactement.
                $battle[$side] = array_merge($battle[$side], $this->applyGains(
                    $pdo,
                    $battle[$side]['gang_id'],
                    $battle[$side]['credits'],
                    $battle[$side]['reputation'],
                    "{$scenario} contre {$opponent} : {$outcome}"
                ));
            }
            if ($territoryId !== '' && $result !== 'draw') {
                $territories = $this->decode((string)$campaign['territories_json']);
                foreach ($territories as &$territory) {
                    if ($territory['id'] === $territoryId) {
                        $battle['territory'] = ['id' => $territoryId, 'name' => $territory['name'], 'previous' => $territory['holder']];
                        $territory['holder'] = $battle[$result]['gang_id'];
                    }
                }
                unset($territory);
                $this->saveTerritories($pdo, $campaignId, $territories);
            }
            $pdo->prepare('INSERT INTO necro17_battles (id, campaign_id, cycle, data_json, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([
                    $this->newId('bat'), $campaignId, (int)$campaign['cycle'],
                    json_encode($battle, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'),
                ]);
        });
        return $this->loadCampaign($campaignId, $userId);
    }

    public function deleteBattle(int $userId, string $battleId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM necro17_battles WHERE id = ?');
        $stmt->execute([$battleId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Bataille introuvable.', 404);
        }
        $campaignId = (string)$row['campaign_id'];
        $this->requireArbitrator($campaignId, $userId);
        $battle = $this->decode((string)$row['data_json']);

        $this->transaction(function (PDO $pdo) use ($battle, $battleId, $campaignId): void {
            $campaign = $this->lockCampaign($pdo, $campaignId);
            $del = $pdo->prepare('DELETE FROM necro17_battles WHERE id = ?');
            $del->execute([$battleId]);
            if ($del->rowCount() === 0) {
                throw new RuntimeException('Bataille introuvable.', 404);
            }
            $members = $pdo->prepare('SELECT id FROM necro17_gangs WHERE campaign_id = ?');
            $members->execute([$campaignId]);
            $present = array_map('strval', $members->fetchAll(PDO::FETCH_COLUMN));
            foreach (['a', 'b'] as $side) {
                if (in_array($battle[$side]['gang_id'], $present, true)) {
                    $this->applyGains($pdo, $battle[$side]['gang_id'], -$battle[$side]['credits'], -$battle[$side]['reputation'], "Annulation : {$battle['scenario']}");
                }
            }
            if ($battle['territory'] !== null && $battle['result'] !== 'draw') {
                $territories = $this->decode((string)$campaign['territories_json']);
                foreach ($territories as &$territory) {
                    // Ne rien défaire si le territoire a changé de mains depuis.
                    if ($territory['id'] === $battle['territory']['id'] && $territory['holder'] === $battle[$battle['result']]['gang_id']) {
                        $previous = $battle['territory']['previous'];
                        $territory['holder'] = in_array($previous, $present, true) ? $previous : '';
                    }
                }
                unset($territory);
                $this->saveTerritories($pdo, $campaignId, $territories);
            }
        });
        return $this->loadCampaign($campaignId, $userId);
    }

    // --- Outils internes ---------------------------------------------------------

    private function applyGains(PDO $pdo, string $gangId, int $credits, int $reputation, string $reason): array
    {
        $row = $this->gangRow($gangId);
        $newCredits = max(0, (int)$row['credits'] + $credits);
        $newReputation = max(0, (int)$row['reputation'] + $reputation);
        $applied = ['credits' => $newCredits - (int)$row['credits'], 'reputation' => $newReputation - (int)$row['reputation']];
        $data = $this->decode((string)$row['data_json']);
        $data['log'][] = $this->logLine(sprintf('%s (%+d crédits, %+d réputation)', $reason, $applied['credits'], $applied['reputation']));
        $data['log'] = array_slice($data['log'], -200);
        $upd = $pdo->prepare('
            UPDATE necro17_gangs SET credits = ?, reputation = ?, data_json = ?, updated_at = ?, version = version + 1
            WHERE id = ? AND version = ?
        ');
        $upd->execute([
            $newCredits, $newReputation, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            gmdate('Y-m-d H:i:s'), $gangId, (int)$row['version'],
        ]);
        if ($upd->rowCount() === 0) {
            throw new RuntimeException('Un des gangs vient d\'être modifié. Réessayez.', 409);
        }
        return $applied;
    }

    private function transaction(callable $work): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $work($pdo);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Relit la campagne après l'avoir réservée : deux écritures simultanées passent l'une après l'autre,
     * et la seconde part des territoires laissés par la première. À appeler en tête de transaction.
     */
    private function lockCampaign(PDO $pdo, string $campaignId): array
    {
        $pdo->prepare('UPDATE necro17_campaigns SET updated_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $campaignId]);
        return $this->campaignRow($campaignId);
    }

    /** Refuse un ajout au-delà du plafond. $table et $column sont écrits dans le code, jamais reçus du navigateur. */
    private function requireRoom(string $table, string $column, int|string $value, int $max, string $message): void
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
        $stmt->execute([$value]);
        if ((int)$stmt->fetchColumn() >= $max) {
            throw new RuntimeException(sprintf($message, $max), 409);
        }
    }

    private function saveTerritories(PDO $pdo, string $campaignId, array $territories): void
    {
        $pdo->prepare('UPDATE necro17_campaigns SET territories_json = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($territories, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'), $campaignId]);
    }

    private function gangRow(string $id): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT g.*, u.username, c.name AS campaign_name
            FROM necro17_gangs g
            JOIN users u ON u.id = g.user_id
            LEFT JOIN necro17_campaigns c ON c.id = g.campaign_id
            WHERE g.id = ?
        ');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Gang introuvable.', 404);
        }
        return $row;
    }

    private function campaignRow(string $id): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT c.*, u.username FROM necro17_campaigns c JOIN users u ON u.id = c.owner_id WHERE c.id = ?
        ');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Campagne introuvable.', 404);
        }
        return $row;
    }

    private function requireArbitrator(string $campaignId, int $userId): array
    {
        $row = $this->campaignRow($campaignId);
        if ((int)$row['owner_id'] !== $userId) {
            throw new RuntimeException("Action réservée à l'arbitre de la campagne.", 403);
        }
        return $row;
    }

    private function isMember(string $campaignId, int $userId): bool
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT 1 FROM necro17_campaigns c
            WHERE c.id = ? AND (c.owner_id = ? OR EXISTS (SELECT 1 FROM necro17_gangs g WHERE g.campaign_id = c.id AND g.user_id = ?))
        ');
        $stmt->execute([$campaignId, $userId, $userId]);
        return $stmt->fetchColumn() !== false;
    }

    private function gangSummary(array $row, int $viewerId): array
    {
        return [
            'id' => (string)$row['id'],
            'name' => (string)$row['name'],
            'house_id' => (string)$row['house_id'],
            'owner' => (string)$row['username'],
            'is_owner' => (int)$row['user_id'] === $viewerId,
            'founded' => (bool)$row['founded'],
            'credits' => (int)$row['credits'],
            'reputation' => (int)$row['reputation'],
            'rating' => (int)$row['rating'],
            'fighter_count' => (int)$row['fighter_count'],
            'version' => (int)$row['version'],
            'campaign_id' => $row['campaign_id'] !== null ? (string)$row['campaign_id'] : null,
            'campaign_name' => $row['campaign_name'] !== null ? (string)$row['campaign_name'] : null,
        ];
    }

    private function gangPayload(array $row): array
    {
        return array_merge($this->decode((string)$row['data_json']), [
            'name' => (string)$row['name'],
            'house_id' => (string)$row['house_id'],
            'founded' => (bool)$row['founded'],
            'credits' => (int)$row['credits'],
            'reputation' => (int)$row['reputation'],
        ]);
    }

    private function encodeGang(array $gang): string
    {
        return json_encode([
            'budget' => $gang['budget'],
            'notes' => $gang['notes'],
            'fighters' => $gang['fighters'],
            'stash' => $gang['stash'],
            'log' => $gang['log'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function logLine(string $text): array
    {
        return ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'text' => $text];
    }

    private function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string)$value), 0, $max, 'UTF-8') : '';
    }

    private function newId(string $prefix): string
    {
        return $prefix . '_' . bin2hex(random_bytes(12));
    }
}
