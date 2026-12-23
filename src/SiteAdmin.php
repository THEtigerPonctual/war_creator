<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/** Gestion du site par son éditeur : chiffres, erreurs signalées, alertes. Page public/gestion.php. */
class SiteAdmin
{
    public const ROLE = 'admin';
    public const TOPICS = ['battle' => 'Warhammer Battle', 'w40k' => 'Warhammer 40,000', 'necromunda' => 'Necromunda', 'compte' => 'Mon compte', 'autre' => 'Autre'];
    public const MAX_MESSAGE = 2000;

    private const MAX_REPORTS = 500;
    /** Durée annoncée sur la page Confidentialité. */
    private const REPORTS_KEPT = '-6 months';

    public function __construct(private Database $db)
    {
    }

    /** Le rôle se donne seulement depuis le serveur (scripts/manage.php), jamais depuis le site. */
    public function setAdmin(string $username, bool $admin): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?)');
        $stmt->execute([trim($username)]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new RuntimeException('Aucun compte ne porte ce pseudo.', 404);
        }
        $this->db->pdo()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$admin ? self::ROLE : 'user', $id]);
    }

    /** @return array<string, int> des totaux seulement, aucun nom */
    public function stats(?int $now = null): array
    {
        $month = gmdate('Y-m-d H:i:s', ($now ?? time()) - 30 * 86400);
        $count = function (string $sql, array $params = []): int {
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$sql}");
            $stmt->execute($params);
            return (int)$stmt->fetchColumn();
        };
        return [
            'Comptes' => $count('users'),
            'Nouveaux comptes, 30 jours' => $count('users WHERE created_at >= ?', [$month]),
            'Comptes connectés, 30 jours' => $count('users WHERE last_login_at >= ?', [$month]),
            'Listes Battle' => $count("rosters WHERE game_system = 'wfb'"),
            'Listes 40K' => $count("rosters WHERE game_system = 'w40k'"),
            'Listes modifiées, 30 jours' => $count('rosters WHERE updated_at >= ?', [$month]),
            'Gangs Necromunda' => $count('necro_gangs') + $count('necro17_gangs'),
            'Campagnes' => $count('necro_campaigns') + $count('necro17_campaigns'),
            'Parties au journal' => $count('game_logs'),
        ];
    }

    /** @param array<string, mixed> $in topic, subject, message, page, browser */
    public function addReport(?int $userId, array $in): void
    {
        $text = static fn(string $key, int $max): string => mb_substr(trim(mb_scrub((string)(is_scalar($in[$key] ?? null) ? $in[$key] : ''), 'UTF-8')), 0, $max, 'UTF-8');
        $message = $text('message', self::MAX_MESSAGE);
        if (mb_strlen($message, 'UTF-8') < 10) {
            throw new RuntimeException('Décrivez le problème en quelques mots (10 caractères au moins).', 400);
        }
        $pdo = $this->db->pdo();
        if ((int)$pdo->query('SELECT COUNT(*) FROM error_reports')->fetchColumn() >= self::MAX_REPORTS) {
            throw new RuntimeException('Trop de signalements sont en attente. Écrivez plutôt à ' . LegalInfo::CONTACT_EMAIL . '.', 503);
        }
        $topic = $text('topic', 16);
        $pdo->prepare('
            INSERT INTO error_reports (user_id, topic, subject, message, page, browser, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $userId, isset(self::TOPICS[$topic]) ? $topic : 'autre', $text('subject', 120), $message,
            $text('page', 190), $text('browser', 190), 'open', gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** Les signalements à traiter d'abord, puis les traités. */
    public function reports(): array
    {
        return $this->db->pdo()->query("
            SELECT r.id, r.topic, r.subject, r.message, r.page, r.browser, r.status, r.created_at, u.username, u.email
            FROM error_reports r LEFT JOIN users u ON u.id = r.user_id
            ORDER BY CASE r.status WHEN 'open' THEN 0 ELSE 1 END, r.created_at DESC, r.id DESC
        ")->fetchAll();
    }

    public function setReportStatus(int $id, bool $done): void
    {
        $this->db->pdo()->prepare('UPDATE error_reports SET status = ? WHERE id = ?')->execute([$done ? 'done' : 'open', $id]);
    }

    public function deleteReport(int $id): void
    {
        $this->db->pdo()->prepare('DELETE FROM error_reports WHERE id = ?')->execute([$id]);
    }

    public function deleteOldReports(int $now): void
    {
        $limit = gmdate('Y-m-d H:i:s', (int)strtotime(self::REPORTS_KEPT, $now));
        $this->db->pdo()->prepare('DELETE FROM error_reports WHERE created_at < ?')->execute([$limit]);
    }

    /**
     * Prévient l'éditeur par e-mail, une fois par jour au plus et par sujet.
     *
     * @param callable(string, string, string): bool $sendMail destinataire, objet, texte
     */
    public function alert(string $key, string $subject, string $text, callable $sendMail): void
    {
        $today = gmdate('Y-m-d');
        if ($this->db->getMeta("alert_{$key}") === $today) {
            return;
        }
        $stmt = $this->db->pdo()->prepare('SELECT email FROM users WHERE role = ?');
        $stmt->execute([self::ROLE]);
        $emails = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if ($emails === []) {
            return;
        }
        $this->db->setMeta("alert_{$key}", $today);
        foreach ($emails as $email) {
            $sendMail((string)$email, "War Creator : {$subject}", $text . "\n\n" . $this->db->config()->publicUrl() . "/gestion.php\n");
        }
    }
}
