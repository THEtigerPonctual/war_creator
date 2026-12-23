<?php
declare(strict_types=1);

namespace WarCreator;

use DateTimeImmutable;
use RuntimeException;

/** Journal des parties jouées à Battle et à 40K (table game_logs), propre à chaque compte. */
class GameJournal
{
    private const MAX_GAMES = 2000;
    private const MAX_UNITS = 200;
    private const UNIT_STATUSES = ['intact', 'hurt', 'half', 'destroyed', 'fled'];

    public function __construct(private Database $db, private Auth $auth)
    {
    }

    /**
     * Actions « journal_* » de public/api.php.
     *
     * @param callable(): array $body corps JSON de la requête
     * @param callable(): void $requirePost vérifie la méthode POST et le jeton CSRF
     */
    public function handle(string $action, callable $body, callable $requirePost): array
    {
        switch ($action) {
            case 'journal_list':
                $user = $this->auth->requireUser();
                break;

            case 'journal_save':
                $requirePost();
                $user = $this->auth->requireUser();
                $saved = $this->save($user['id'], $body());
                return ['games' => $this->listForUser($user['id']), 'saved' => $saved];

            case 'journal_delete':
                $requirePost();
                $user = $this->auth->requireUser();
                $this->delete($user['id'], (int)($body()['id'] ?? 0));
                break;

            default:
                throw new RuntimeException("Action API inconnue : {$action}", 400);
        }
        return ['games' => $this->listForUser($user['id'])];
    }

    public function listForUser(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT id, roster_id, roster_name, game_system, edition_id, army_name, points, opponent, opponent_army,
                   played_on, result, score_for, score_against, scenario, notes, losses_json
            FROM game_logs WHERE user_id = ? ORDER BY played_on DESC, id DESC
        ');
        $stmt->execute([$userId]);
        return array_map(static function (array $row): array {
            foreach (['id', 'points'] as $key) {
                $row[$key] = (int)$row[$key];
            }
            foreach (['score_for', 'score_against'] as $key) {
                $row[$key] = $row[$key] === null ? null : (int)$row[$key];
            }
            $row['losses'] = $row['losses_json'] === null ? null : json_decode($row['losses_json'], true);
            unset($row['losses_json']);
            return $row;
        }, $stmt->fetchAll());
    }

    /** @return int identifiant de la partie enregistrée */
    public function save(int $userId, array $in): int
    {
        $text = static fn(string $key, int $max): string => mb_substr(trim((string)(is_scalar($in[$key] ?? null) ? $in[$key] : '')), 0, $max, 'UTF-8');
        $score = static fn(string $key): ?int => is_numeric($in[$key] ?? null) ? max(-99999, min(99999, (int)$in[$key])) : null;

        $result = $text('result', 10);
        if (!in_array($result, ['win', 'loss', 'draw'], true)) {
            throw new RuntimeException('Indiquez le résultat de la partie.', 400);
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text('played_on', 10));
        if ($date === false || $date->format('Y-m-d') !== $text('played_on', 10)) {
            throw new RuntimeException('Indiquez une date valide.', 400);
        }
        $army = $text('army_name', 120);
        if ($army === '') {
            throw new RuntimeException('Indiquez l\'armée jouée.', 400);
        }
        $pdo = $this->db->pdo();
        $rosterId = $text('roster_id', 80);
        if ($rosterId !== '') {
            // Une partie ne se rattache qu'à une liste du même compte.
            $stmt = $pdo->prepare('SELECT 1 FROM rosters WHERE id = ? AND user_id = ?');
            $stmt->execute([$rosterId, $userId]);
            $rosterId = $stmt->fetchColumn() ? $rosterId : '';
        }
        $values = [
            $rosterId !== '' ? $rosterId : null, $text('roster_name', 140),
            $text('game_system', 16) === 'w40k' ? 'w40k' : 'wfb', $text('edition_id', 32), $army,
            max(0, min(50000, (int)($in['points'] ?? 0))), $text('opponent', 80), $text('opponent_army', 120),
            $date->format('Y-m-d'), $result, $score('score_for'), $score('score_against'), $text('scenario', 120), $text('notes', 4000),
        ];

        $id = (int)($in['id'] ?? 0);
        if ($id > 0) {
            $this->requireOwned($userId, $id);
            $pdo->prepare('
                UPDATE game_logs SET roster_id = ?, roster_name = ?, game_system = ?, edition_id = ?, army_name = ?, points = ?,
                       opponent = ?, opponent_army = ?, played_on = ?, result = ?, score_for = ?, score_against = ?, scenario = ?, notes = ?
                WHERE id = ? AND user_id = ?
            ')->execute([...$values, $id, $userId]);
            return $id;
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM game_logs WHERE user_id = ?');
        $count->execute([$userId]);
        if ((int)$count->fetchColumn() >= self::MAX_GAMES) {
            throw new RuntimeException('Votre journal est plein (' . self::MAX_GAMES . ' parties).', 400);
        }
        $pdo->prepare('
            INSERT INTO game_logs (roster_id, roster_name, game_system, edition_id, army_name, points, opponent, opponent_army,
                                   played_on, result, score_for, score_against, scenario, notes, losses_json, user_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([...$values, self::losses($in['losses'] ?? null), $userId, gmdate('Y-m-d H:i:s')]);
        return (int)$pdo->lastInsertId();
    }

    public function delete(int $userId, int $id): void
    {
        $this->requireOwned($userId, $id);
        $this->db->pdo()->prepare('DELETE FROM game_logs WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
    }

    /** État final des unités noté en mode partie, remis à plat ; null si la partie n'en a pas. */
    private static function losses(mixed $in): ?string
    {
        if (!is_array($in) || !is_array($in['units'] ?? null)) {
            return null;
        }
        $int = static fn(mixed $value, int $max): int => is_numeric($value) ? max(0, min($max, (int)$value)) : 0;
        $text = static fn(mixed $value, int $max): string => is_scalar($value) ? mb_substr((string)$value, 0, $max, 'UTF-8') : '';
        $units = [];
        foreach (array_slice(array_values($in['units']), 0, self::MAX_UNITS) as $unit) {
            if (!is_array($unit) || !in_array($unit['status'] ?? null, self::UNIT_STATUSES, true)) {
                continue;
            }
            $size = max(1, $int($unit['size'] ?? 1, 9999));
            $units[] = [
                'uid' => $text($unit['uid'] ?? '', 64), 'unit_id' => $text($unit['unit_id'] ?? '', 160), 'name' => $text($unit['name'] ?? '', 160),
                'points' => $int($unit['points'] ?? 0, 99999), 'size' => $size, 'alive' => $int($unit['alive'] ?? 0, $size),
                'wounds_lost' => $int($unit['wounds_lost'] ?? 0, 999), 'status' => $unit['status'], 'kills' => $int($unit['kills'] ?? 0, 99),
            ];
        }
        return $units === [] ? null : json_encode(['turns' => $int($in['turns'] ?? 0, 20), 'units' => $units], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function requireOwned(int $userId, int $id): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM game_logs WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Partie introuvable.', 404);
        }
    }
}
