<?php
declare(strict_types=1);

namespace WarCreator;

require_once __DIR__ . '/SqliteImporter.php';
require_once __DIR__ . '/Backup.php';
require_once __DIR__ . '/SiteAdmin.php';

use Throwable;

/** Droits des personnes sur leur compte : copie des données, suppression, fin des comptes inactifs. */
class AccountData
{
    /** Un compte est supprimé après 2 ans sans connexion, et au moins 30 jours après l'e-mail d'avertissement. */
    private const INACTIVE_AFTER = '-2 years';
    private const NOTICE_DAYS = 30;
    private const BATCH = 20;
    private const META_KEY = 'account_cleanup';

    public function __construct(private Database $db)
    {
    }

    /** Tout ce que le site sait d'un compte, sauf l'empreinte du mot de passe. */
    public function export(int $userId): array
    {
        return [
            'compte' => $this->rows('SELECT username, email, created_at, updated_at, last_login_at FROM users WHERE id = ?', $userId)[0] ?? [],
            'listes' => $this->rows('SELECT * FROM rosters WHERE user_id = ?', $userId),
            'journal' => $this->rows('SELECT * FROM game_logs WHERE user_id = ?', $userId),
            'collection' => $this->rows('SELECT * FROM collection_items WHERE user_id = ?', $userId),
            'gangs_necromunda' => $this->rows('SELECT * FROM necro_gangs WHERE user_id = ?', $userId),
            'campagnes_arbitrees' => $this->rows('SELECT * FROM necro_campaigns WHERE owner_id = ?', $userId),
            'gangs_necromunda_2017' => $this->rows('SELECT * FROM necro17_gangs WHERE user_id = ?', $userId),
            'campagnes_battle_40k_arbitrees' => $this->rows('SELECT * FROM war_campaigns WHERE owner_id = ?', $userId),
            'armees_en_campagne' => $this->rows('SELECT * FROM war_campaign_armies WHERE user_id = ?', $userId),
            'signalements' => $this->rows('SELECT * FROM error_reports WHERE user_id = ?', $userId),
            'campagnes_arbitrees_2017' => $this->rows('SELECT * FROM necro17_campaigns WHERE owner_id = ?', $userId),
        ];
    }

    /**
     * Supprime le compte et son contenu. Une campagne arbitrée passe au plus ancien autre participant,
     * pour ne pas effacer le classement des joueurs ; sans autre participant, elle est supprimée.
     */
    public function delete(int $userId): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            foreach ($this->rows('SELECT id FROM necro_campaigns WHERE owner_id = ?', $userId) as $campaign) {
                $heir = $this->value('
                    SELECT g.user_id FROM necro_campaign_gangs m JOIN necro_gangs g ON g.id = m.gang_id
                    WHERE m.campaign_id = ? AND g.user_id <> ? ORDER BY m.joined_at, g.id LIMIT 1
                ', [$campaign['id'], $userId]);
                if ($heir !== null) {
                    $pdo->prepare('UPDATE necro_campaigns SET owner_id = ? WHERE id = ?')->execute([$heir, $campaign['id']]);
                    // L'accord d'écriture avait été donné à l'ancien arbitre, pas au nouveau.
                    $pdo->prepare('UPDATE necro_campaign_gangs SET arbiter_writes = 0 WHERE campaign_id = ?')->execute([$campaign['id']]);
                }
            }
            foreach ($this->rows('SELECT id FROM necro17_campaigns WHERE owner_id = ?', $userId) as $campaign) {
                $heir = $this->value('
                    SELECT user_id FROM necro17_gangs WHERE campaign_id = ? AND user_id <> ? ORDER BY created_at, id LIMIT 1
                ', [$campaign['id'], $userId]);
                if ($heir !== null) {
                    $pdo->prepare('UPDATE necro17_campaigns SET owner_id = ? WHERE id = ?')->execute([$heir, $campaign['id']]);
                }
            }
            foreach ($this->rows('SELECT id FROM war_campaigns WHERE owner_id = ?', $userId) as $campaign) {
                $heir = $this->value('
                    SELECT user_id FROM war_campaign_armies WHERE campaign_id = ? AND user_id <> ? ORDER BY joined_at, id LIMIT 1
                ', [$campaign['id'], $userId]);
                if ($heir !== null) {
                    $pdo->prepare('UPDATE war_campaigns SET owner_id = ? WHERE id = ?')->execute([$heir, $campaign['id']]);
                }
            }
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        (new Backup($this->db))->recordDeletion($userId);
    }

    /** Une fois par jour au plus, déclenché par une visite : aucun planificateur à configurer. */
    public function dailyCleanup(callable $sendMail, ?int $now = null): void
    {
        $now ??= time();
        $today = gmdate('Y-m-d', $now);
        if ($this->db->getMeta(self::META_KEY) === $today) {
            return;
        }
        $this->db->setMeta(self::META_KEY, $today);
        $this->db->pdo()->prepare('DELETE FROM auth_attempts WHERE attempted_at < ?')->execute([$now - 3600]);
        $this->db->pdo()->prepare('DELETE FROM password_resets WHERE expires_at < ?')->execute([$now]);
        (new SiteAdmin($this->db))->deleteOldReports($now);
        $this->removeInactive($sendMail, $now);
    }

    /**
     * @param callable(string, string, string): bool $sendMail destinataire, objet, texte
     * @return array{warned: int, deleted: int}
     */
    public function removeInactive(callable $sendMail, int $now): array
    {
        $deadline = strtotime(self::INACTIVE_AFTER, $now);
        $date = static fn(int $time): string => gmdate('Y-m-d H:i:s', $time);
        $done = ['warned' => 0, 'deleted' => 0];

        // Une connexion depuis l'avertissement l'annule. Sans e-mail parti, rien n'est supprimé.
        $expired = $this->rowsFor('
            SELECT id FROM users
            WHERE COALESCE(last_login_at, created_at) < ? AND inactivity_notice_at < ?
              AND inactivity_notice_at > COALESCE(last_login_at, created_at)
            ORDER BY id LIMIT ' . self::BATCH, [$date($deadline), $date($now - self::NOTICE_DAYS * 86400)]);
        foreach ($expired as $user) {
            $this->delete((int)$user['id']);
            $done['deleted']++;
        }

        $sleeping = $this->rowsFor('
            SELECT id, username, email FROM users
            WHERE COALESCE(last_login_at, created_at) < ?
              AND (inactivity_notice_at IS NULL OR inactivity_notice_at < COALESCE(last_login_at, created_at))
            ORDER BY id LIMIT ' . self::BATCH, [$date($deadline + self::NOTICE_DAYS * 86400)]);
        foreach ($sleeping as $user) {
            $url = $this->db->config()->publicUrl();
            $sent = $sendMail((string)$user['email'], 'Votre compte War Creator va être supprimé', "Bonjour {$user['username']},\n\n"
                . "Vous ne vous êtes pas connecté à War Creator depuis presque deux ans.\n"
                . 'Sans connexion de votre part dans les ' . self::NOTICE_DAYS . " jours, votre compte et son contenu seront supprimés.\n\n"
                . "Pour tout garder, il suffit de vous connecter :\n{$url}/\n\n"
                . "Si vous n'utilisez plus le site, vous n'avez rien à faire.\n");
            if ($sent) {
                $this->db->pdo()->prepare('UPDATE users SET inactivity_notice_at = ? WHERE id = ?')->execute([$date($now), $user['id']]);
                $done['warned']++;
            }
        }
        return $done;
    }

    private function rows(string $sql, int $userId): array
    {
        return array_map(static function (array $row): array {
            unset($row['user_id'], $row['owner_id']);
            foreach ($row as $key => $value) {
                if (str_ends_with($key, '_json')) {
                    $row[$key] = json_decode((string)$value, true);
                }
            }
            return $row;
        }, $this->rowsFor($sql, [$userId]));
    }

    private function rowsFor(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function value(string $sql, array $params): ?int
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (int)$value;
    }
}
