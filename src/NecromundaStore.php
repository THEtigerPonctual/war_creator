<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/** Gangs Necromunda enregistrés sur le compte (table necro_gangs), pour une édition à la fois. */
class NecromundaStore
{
    private const MAX_GANGS_PER_USER = 200;

    public function __construct(private Database $db, private NecromundaGang $gangs, private string $edition = '2026')
    {
    }

    public function listForUser(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT id, name, gang_id, phase, cycle, rating, wealth, reputation, battles, is_public, updated_at
            FROM necro_gangs WHERE user_id = ? AND edition = ? ORDER BY updated_at DESC
        ');
        $stmt->execute([$userId, $this->edition]);
        return array_map(static fn(array $row): array => [
            'id' => (string)$row['id'],
            'name' => (string)$row['name'],
            'gang_id' => (string)$row['gang_id'],
            'phase' => (string)$row['phase'],
            'cycle' => (int)$row['cycle'],
            'rating' => (int)$row['rating'],
            'wealth' => (int)$row['wealth'],
            'reputation' => (int)$row['reputation'],
            'battles' => (int)$row['battles'],
            'is_public' => (bool)$row['is_public'],
            'updated_at' => str_replace(' ', 'T', (string)$row['updated_at']) . 'Z',
        ], $stmt->fetchAll());
    }

    /** @return array{gang: array, is_owner: bool, author: string, revision: int} */
    public function load(string $id, ?int $viewerId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT g.*, u.username FROM necro_gangs g JOIN users u ON u.id = g.user_id WHERE g.id = ? AND g.edition = ? LIMIT 1
        ');
        $stmt->execute([$id, $this->edition]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Gang introuvable.', 404);
        }
        $isOwner = $viewerId !== null && (int)$row['user_id'] === $viewerId;
        $isPublic = (bool)$row['is_public'];
        if (!$isOwner && !$isPublic && !$this->sharesCampaign($id, $viewerId)) {
            throw new RuntimeException('Ce gang est privé.', 403);
        }
        $data = json_decode((string)$row['data_json'], true);
        $gang = $this->gangs->normalize(['id' => $row['id'], 'is_public' => (bool)$row['is_public']] + (is_array($data) ? $data : []));
        if (!$isOwner && !$isPublic) {
            // Vu par un participant de la même campagne : les notes du joueur restent à lui.
            $gang['notes'] = '';
            $gang['checkpoint'] = null;
        }
        return ['gang' => $gang, 'is_owner' => $isOwner, 'author' => (string)$row['username'], 'revision' => (int)$row['revision']];
    }

    /**
     * Enregistre le gang. $revision est celle de la dernière lecture : si le gang a été
     * modifié ailleurs entre-temps (autre onglet, téléphone), l'écriture est refusée.
     *
     * @return array{gang: array, revision: int}
     */
    public function save(int $userId, array $rawGang, int $revision): array
    {
        $gang = $this->gangs->normalize($rawGang);
        $pdo = $this->db->pdo();
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare('SELECT user_id, revision FROM necro_gangs WHERE id = ? AND edition = ? LIMIT 1');
        $stmt->execute([$gang['id'], $this->edition]);
        $existing = $gang['id'] !== '' ? $stmt->fetch() : false;

        if ($existing && (int)$existing['user_id'] === $userId) {
            $update = $pdo->prepare('
                UPDATE necro_gangs SET name = ?, gang_id = ?, phase = ?, cycle = ?, rating = ?, wealth = ?, reputation = ?,
                       battles = ?, is_public = ?, data_json = ?, revision = revision + 1, updated_at = ?
                WHERE id = ? AND user_id = ? AND revision = ?
            ');
            $update->execute([...$this->columns($gang), $now, $gang['id'], $userId, $revision]);
            if ($update->rowCount() === 0) {
                throw new RuntimeException('Ce gang a été modifié ailleurs. Rechargez-le avant de le sauvegarder.', 409);
            }
            return ['gang' => $gang, 'revision' => $revision + 1];
        }

        // Nouveau gang, ou copie d'un gang public appartenant à un autre joueur.
        $count = $pdo->prepare('SELECT COUNT(*) FROM necro_gangs WHERE user_id = ?');
        $count->execute([$userId]);
        if ((int)$count->fetchColumn() >= self::MAX_GANGS_PER_USER) {
            throw new RuntimeException('Vous avez atteint ' . self::MAX_GANGS_PER_USER . ' gangs. Supprimez-en un avant de sauvegarder celui-ci.', 409);
        }
        $gang['id'] = 'necro_' . gmdate('Ymd') . '_' . bin2hex(random_bytes(6));
        $insert = $pdo->prepare('
            INSERT INTO necro_gangs (name, gang_id, phase, cycle, rating, wealth, reputation, battles, is_public, data_json,
                                     updated_at, id, user_id, edition, revision, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
        ');
        $insert->execute([...$this->columns($gang), $now, $gang['id'], $userId, $this->edition, $now]);
        return ['gang' => $gang, 'revision' => 1];
    }

    public function delete(int $userId, string $id): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM necro_gangs WHERE id = ? AND user_id = ? AND edition = ?');
        $stmt->execute([$id, $userId, $this->edition]);
        if ($this->edition === '2017') {
            // Copie d'avant la fusion des deux éditions (voir Necromunda2017Import).
            $this->db->pdo()->prepare('DELETE FROM necro17_gangs WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
        }
        return $stmt->rowCount() > 0;
    }

    /** Le lecteur arbitre la campagne de ce gang, ou y a lui aussi engagé un gang. */
    private function sharesCampaign(string $gangId, ?int $viewerId): bool
    {
        if ($viewerId === null) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('
            SELECT 1 FROM necro_campaign_gangs m JOIN necro_campaigns c ON c.id = m.campaign_id
            WHERE m.gang_id = ? AND (c.owner_id = ? OR EXISTS (
                SELECT 1 FROM necro_campaign_gangs o JOIN necro_gangs g ON g.id = o.gang_id
                WHERE o.campaign_id = m.campaign_id AND g.user_id = ?
            ))
        ');
        $stmt->execute([$gangId, $viewerId, $viewerId]);
        return (bool)$stmt->fetchColumn();
    }

    /** Valeurs des colonnes de necro_gangs, de name à data_json. */
    public function columns(array $gang): array
    {
        $summary = $this->gangs->evaluate($gang);
        return [
            $gang['name'], $gang['gang_id'], $gang['phase'], $gang['cycle'], $summary['rating'], $summary['wealth'],
            $summary['reputation'], $gang['totals']['battles'], $gang['is_public'] ? 1 : 0,
            json_encode($gang, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
    }
}
