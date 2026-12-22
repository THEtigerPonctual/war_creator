<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

class RosterStore
{
    private const MAX_ROSTERS_PER_USER = 500;

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? new Database();
    }

    public function listRostersForUser(int $userId): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('
            SELECT id, user_id, name, game_system, edition_id, army_id, army_name, mode, points_limit,
                   total_points, character_count, unit_count, valid, is_public,
                   created_at, updated_at
            FROM rosters
            WHERE user_id = ?
            ORDER BY updated_at DESC
        ');
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll();

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (string)$row['id'],
                'name' => (string)$row['name'],
                'game_system' => (string)($row['game_system'] ?? 'wfb'),
                'edition_id' => (string)($row['edition_id'] ?? 'wfb_v6'),
                'army_id' => (string)$row['army_id'],
                'army_name' => (string)$row['army_name'],
                'points_limit' => (int)$row['points_limit'],
                'total_points' => (int)$row['total_points'],
                'mode' => (string)$row['mode'],
                'character_count' => (int)$row['character_count'],
                'unit_count' => (int)$row['unit_count'],
                'valid' => (bool)$row['valid'],
                'is_public' => (bool)$row['is_public'],
                'created_at' => $this->toIsoDate((string)$row['created_at']),
                'updated_at' => $this->toIsoDate((string)$row['updated_at']),
            ];
        }
        return $items;
    }

    public function loadRoster(string $id, ?int $viewerUserId = null): array
    {
        $safe = $this->sanitizeId($id);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('
            SELECT r.*, u.username AS author_username
            FROM rosters r
            JOIN users u ON u.id = r.user_id
            WHERE r.id = ?
            LIMIT 1
        ');
        $stmt->execute([$safe]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException("Liste sauvegardée introuvable : {$safe}", 404);
        }

        $ownerId = (int)$row['user_id'];
        $isOwner = $viewerUserId !== null && $ownerId === $viewerUserId;
        $isPublic = (bool)$row['is_public'];
        if (!$isOwner && !$isPublic) {
            throw new RuntimeException("Cette liste est privée. Connectez-vous avec le compte propriétaire pour y accéder.", 403);
        }

        $entries = RosterInput::entries(json_decode((string)$row['entries_json'], true));
        $customRules = RosterInput::customRules(json_decode((string)($row['custom_rules_json'] ?? ''), true));

        return [
            'id' => (string)$row['id'],
            'user_id' => $ownerId,
            'author_username' => (string)$row['author_username'],
            'is_owner' => $isOwner,
            'is_public' => $isPublic,
            'name' => (string)$row['name'],
            'game_system' => (string)($row['game_system'] ?? 'wfb'),
            'edition_id' => (string)($row['edition_id'] ?? 'wfb_v6'),
            'army_id' => (string)$row['army_id'],
            'army_name' => (string)$row['army_name'],
            'mode' => (string)$row['mode'],
            'points_limit' => (int)$row['points_limit'],
            'allow_special_characters' => (bool)$row['allow_special_characters'],
            'chaos_general_faction' => $row['chaos_general_faction'] !== null ? (string)$row['chaos_general_faction'] : null,
            'custom_rules' => $customRules,
            'total_points' => (int)$row['total_points'],
            'character_count' => (int)$row['character_count'],
            'unit_count' => (int)$row['unit_count'],
            'valid' => (bool)$row['valid'],
            'notes' => (string)$row['notes'],
            'entries' => $entries,
            'created_at' => $this->toIsoDate((string)$row['created_at']),
            'updated_at' => $this->toIsoDate((string)$row['updated_at']),
        ];
    }

    public function saveRoster(int $userId, array $payload, array $army, array $evaluation): array
    {
        $payload = RosterInput::roster($payload);
        $pdo = $this->db->pdo();
        $nowDb = gmdate('Y-m-d H:i:s');

        $name = mb_substr(trim((string)($payload['name'] ?? '')), 0, 140, 'UTF-8');
        if ($name === '') {
            $name = 'Armée ' . $army['name'];
        }
        $gameSystem = (string)($army['game_system'] ?? ($payload['game_system'] ?? 'wfb'));
        $editionId = (string)($payload['edition_id'] ?? ($evaluation['edition_id'] ?? ($gameSystem === 'w40k' ? 'w40k_v10' : 'wfb_v6')));
        $allowedModes = array_column((new Repository())->getEdition($editionId)['modes'] ?? [], 'id');
        $rawMode = (string)($payload['mode'] ?? 'standard');
        $mode = in_array($rawMode, $allowedModes, true) ? $rawMode : 'standard';

        $pointsLimit = max(100, min(50000, (int)($payload['points_limit'] ?? 2000)));
        $allowSpecial = !empty($payload['allow_special_characters']) ? 1 : 0;
        $chaosFaction = isset($evaluation['chaos_general_faction']) && $evaluation['chaos_general_faction'] !== ''
            ? (string)$evaluation['chaos_general_faction']
            : null;
        $customRules = is_array($payload['custom_rules'] ?? null) ? $payload['custom_rules'] : [];
        $customRulesJson = !empty($customRules)
            ? json_encode($customRules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;

        $totalPoints = (int)($evaluation['total_points'] ?? 0);
        $charCount = (int)($evaluation['character_count'] ?? 0);
        $unitCount = (int)($evaluation['unit_count'] ?? 0);
        $valid = !empty($evaluation['valid']) ? 1 : 0;
        $notes = mb_substr((string)($payload['notes'] ?? ''), 0, 20000, 'UTF-8');
        $entries = is_array($payload['entries'] ?? null) ? $payload['entries'] : [];
        $entriesJson = json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($entriesJson === false) {
            throw new RuntimeException("Impossible d'encoder les unités de la liste.");
        }

        $requestedId = !empty($payload['id']) ? $this->sanitizeId((string)$payload['id']) : null;
        $existing = null;
        if ($requestedId !== null) {
            $stmt = $pdo->prepare('SELECT id, user_id, is_public, created_at FROM rosters WHERE id = ? LIMIT 1');
            $stmt->execute([$requestedId]);
            $existing = $stmt->fetch() ?: null;
        }

        if ($existing !== null && (int)$existing['user_id'] === $userId) {
            $id = (string)$existing['id'];
            $isPublic = array_key_exists('is_public', $payload)
                ? (!empty($payload['is_public']) ? 1 : 0)
                : (int)$existing['is_public'];

            $upd = $pdo->prepare('
                UPDATE rosters
                SET name = ?, game_system = ?, edition_id = ?, army_id = ?, army_name = ?, mode = ?, points_limit = ?,
                    allow_special_characters = ?, chaos_general_faction = ?, custom_rules_json = ?,
                    total_points = ?, character_count = ?, unit_count = ?, valid = ?,
                    is_public = ?, notes = ?, entries_json = ?, updated_at = ?
                WHERE id = ? AND user_id = ?
            ');
            $upd->execute([
                $name, $gameSystem, $editionId, (string)$army['id'], (string)$army['name'], $mode, $pointsLimit,
                $allowSpecial, $chaosFaction, $customRulesJson,
                $totalPoints, $charCount, $unitCount, $valid,
                $isPublic, $notes, $entriesJson, $nowDb,
                $id, $userId,
            ]);
            $createdAt = (string)$existing['created_at'];
        } else {
            if ($this->countRostersForUser($userId) >= self::MAX_ROSTERS_PER_USER) {
                throw new RuntimeException('Vous avez atteint ' . self::MAX_ROSTERS_PER_USER . ' listes. Supprimez-en une avant d\'enregistrer.', 409);
            }
            $id = $this->generateId($name !== '' ? $name : (string)$army['id']);
            $isPublic = !empty($payload['is_public']) ? 1 : 0;

            $ins = $pdo->prepare('
                INSERT INTO rosters (
                    id, user_id, name, game_system, edition_id, army_id, army_name, mode, points_limit,
                    allow_special_characters, chaos_general_faction, custom_rules_json,
                    total_points, character_count, unit_count, valid, is_public,
                    notes, entries_json, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $ins->execute([
                $id, $userId, $name, $gameSystem, $editionId, (string)$army['id'], (string)$army['name'], $mode, $pointsLimit,
                $allowSpecial, $chaosFaction, $customRulesJson,
                $totalPoints, $charCount, $unitCount, $valid, $isPublic,
                $notes, $entriesJson, $nowDb, $nowDb,
            ]);
            $createdAt = $nowDb;
        }

        return [
            'id' => $id,
            'user_id' => $userId,
            'is_owner' => true,
            'is_public' => (bool)$isPublic,
            'name' => $name,
            'game_system' => $gameSystem,
            'edition_id' => $editionId,
            'army_id' => (string)$army['id'],
            'army_name' => (string)$army['name'],
            'mode' => $mode,
            'points_limit' => $pointsLimit,
            'allow_special_characters' => (bool)$allowSpecial,
            'chaos_general_faction' => $chaosFaction,
            'custom_rules' => $customRules,
            'total_points' => $totalPoints,
            'character_count' => $charCount,
            'unit_count' => $unitCount,
            'valid' => (bool)$valid,
            'notes' => $notes,
            'entries' => $entries,
            'created_at' => $this->toIsoDate($createdAt),
            'updated_at' => $this->toIsoDate($nowDb),
        ];
    }

    public function setVisibility(int $userId, string $id, bool $isPublic): bool
    {
        $safe = $this->sanitizeId($id);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('UPDATE rosters SET is_public = ?, updated_at = ? WHERE id = ? AND user_id = ?');
        $stmt->execute([$isPublic ? 1 : 0, gmdate('Y-m-d H:i:s'), $safe, $userId]);
        return $stmt->rowCount() > 0;
    }

    public function deleteRoster(int $userId, string $id): bool
    {
        $safe = $this->sanitizeId($id);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('DELETE FROM rosters WHERE id = ? AND user_id = ?');
        $stmt->execute([$safe, $userId]);
        return $stmt->rowCount() > 0;
    }

    public function countRostersForUser(int $userId): int
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM rosters WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }

    private function sanitizeId(string $id): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $id) ?? '';
        if ($clean === '') {
            throw new RuntimeException("Identifiant de liste invalide.", 400);
        }
        return substr($clean, 0, 80);
    }

    private function generateId(string $seed): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $seed) ?? 'roster');
        $slug = trim($slug, '_');
        if ($slug === '') {
            $slug = 'roster';
        }
        return substr($slug, 0, 32) . '_' . gmdate('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
    }

    private function toIsoDate(string $dt): string
    {
        if ($dt === '') {
            return gmdate('c');
        }
        if (str_contains($dt, 'T')) {
            return $dt;
        }
        return str_replace(' ', 'T', $dt) . 'Z';
    }
}
