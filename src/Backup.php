<?php
declare(strict_types=1);

namespace WarCreator;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Sauvegardes de tout ce que les joueurs ont enregistré, dans storage/backups/ (jamais servi par le site, jamais dans Git).
 * Le catalogue n'y est pas : il se reconstruit depuis data/. Une table ajoutée au schéma est sauvegardée d'office.
 *
 * Un fichier contient une ligne JSON d'en-tête, une par enregistrement, puis une ligne de fin avec les totaux :
 * un fichier coupé en cours d'écriture se reconnaît à l'absence de cette dernière ligne.
 */
class Backup
{
    /** Durée annoncée sur la page Confidentialité. */
    public const KEEP_DAYS = 30;
    public const KINDS = ['jour' => 'Quotidienne', 'manuelle' => 'Manuelle', 'mise-a-jour' => 'Avant une mise à jour', 'restauration' => 'Avant une restauration'];

    private const DAILY_FOR_DAYS = 7;
    private const KEEP_PER_KIND = 5;
    private const FORMAT = 1;
    private const META_KEY = 'daily_backup';
    private const NAME = '/^(\d{4}-\d{2}-\d{2})-(\d{6})-(jour|manuelle|mise-a-jour|restauration)\.jsonl\.gz$/D';
    private const DELETIONS_FILE = 'comptes-supprimes.log';

    private string $dir;

    public function __construct(private Database $db)
    {
        $config = $db->config();
        $this->dir = rtrim((string)$config->get('BACKUP_DIR', $config->rootDir() . '/storage/backups'), '/');
    }

    /** Une fois par jour au plus, à la première visite. Renvoie null si celle du jour est déjà faite. */
    public function daily(?int $now = null): ?string
    {
        $now ??= time();
        $today = gmdate('Y-m-d', $now);
        if ($this->db->getMeta(self::META_KEY) === $today) {
            return null;
        }
        // Noté avant de commencer : deux visites simultanées ne font pas le travail deux fois
        $this->db->setMeta(self::META_KEY, $today);
        return $this->create('jour', $now);
    }

    /**
     * @param string $keep sauvegarde à ne pas effacer par le tri des anciennes
     * @return string nom du fichier créé, relu et vérifié
     */
    public function create(string $kind, ?int $now = null, string $keep = ''): string
    {
        $now ??= time();
        if (!isset(self::KINDS[$kind])) {
            throw new RuntimeException('Type de sauvegarde inconnu.', 400);
        }
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Impossible de créer le dossier des sauvegardes.', 500);
        }
        // Deux sauvegardes dans la même seconde ne s'écrasent pas
        for ($stamp = $now; is_file($this->dir . '/' . ($name = gmdate('Y-m-d-His', $stamp) . "-{$kind}.jsonl.gz")); $stamp++);
        $partial = "{$this->dir}/{$name}." . bin2hex(random_bytes(4)) . '.tmp';
        try {
            $this->write($partial, $now);
            $this->read($partial);
            if (!chmod($partial, 0600) || !rename($partial, "{$this->dir}/{$name}")) {
                throw new RuntimeException('Impossible de ranger la sauvegarde.', 500);
            }
        } finally {
            if (is_file($partial)) {
                unlink($partial);
            }
        }
        $this->prune($now, $keep);
        return $name;
    }

    /** @return list<array{name: string, kind: string, time: int, size: int}> de la plus récente à la plus ancienne */
    public function list(): array
    {
        $found = [];
        foreach (is_dir($this->dir) ? (scandir($this->dir) ?: []) : [] as $name) {
            if (preg_match(self::NAME, $name, $m) === 1) {
                $found[] = [
                    'name' => $name,
                    'kind' => $m[3],
                    'time' => (int)strtotime($m[1] . ' ' . implode(':', str_split($m[2], 2)) . ' UTC'),
                    'size' => (int)filesize("{$this->dir}/{$name}"),
                ];
            }
        }
        usort($found, static fn(array $a, array $b): int => [$b['time'], $b['name']] <=> [$a['time'], $a['name']]);
        return $found;
    }

    /** Chemin d'une sauvegarde existante ; refuse tout autre nom de fichier. */
    public function path(string $name): string
    {
        if (preg_match(self::NAME, $name) !== 1 || !is_file("{$this->dir}/{$name}")) {
            throw new RuntimeException('Sauvegarde introuvable.', 404);
        }
        return "{$this->dir}/{$name}";
    }

    /**
     * Remet les données des joueurs dans l'état de la sauvegarde. L'état actuel est sauvegardé juste avant,
     * et les comptes supprimés depuis par leurs propriétaires ne reviennent pas.
     *
     * @return array{safety: string, rows: array<string, int>, deleted_again: int}
     */
    public function restore(string $name): array
    {
        $path = $this->path($name);
        $info = $this->read($path);
        $pdo = $this->db->pdo();
        $tables = $this->tables();
        $unknown = array_diff(array_keys($info['rows']), $tables);
        if ($unknown !== []) {
            throw new RuntimeException('Tables absentes de la base : ' . implode(', ', $unknown) . '. Rien n\'a été modifié.', 409);
        }
        $safety = $this->create('restauration', null, $name);

        $this->foreignKeys(false);
        $pdo->beginTransaction();
        try {
            // Sans clés étrangères, rien ne s'efface en cascade : les liens de mot de passe non plus
            foreach ([...$tables, 'password_resets'] as $table) {
                $pdo->exec("DELETE FROM {$table}");
            }
            $inserts = [];
            $this->read($path, static function (string $table, array $row) use ($pdo, &$inserts): void {
                $columns = array_keys($row);
                $key = $table . '|' . implode('|', $columns);
                $inserts[$key] ??= $pdo->prepare(sprintf(
                    'INSERT INTO %s (%s) VALUES (%s)',
                    $table,
                    implode(', ', $columns),
                    implode(', ', array_fill(0, count($columns), '?'))
                ));
                $inserts[$key]->execute(array_values($row));
            });
            foreach ($info['rows'] as $table => $expected) {
                $count = (int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
                if ($count !== $expected) {
                    throw new RuntimeException("table {$table} : {$count} lignes sur {$expected}");
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw new RuntimeException('Restauration annulée, rien n\'a été modifié : ' . $e->getMessage(), 500, $e);
        } finally {
            $this->foreignKeys(true);
        }

        $again = 0;
        $find = $pdo->prepare('SELECT 1 FROM users WHERE id = ?');
        foreach ($this->deletions() as [$time, $userId]) {
            $find->execute([$userId]);
            $exists = $find->fetchColumn() !== false;
            $find->closeCursor();
            if ($time >= $info['time'] && $exists) {
                (new AccountData($this->db))->delete($userId);
                $again++;
            }
        }
        return ['safety' => $safety, 'rows' => $info['rows'], 'deleted_again' => $again];
    }

    /** Retient le numéro d'un compte supprimé (rien d'autre), pour qu'une restauration ne le fasse pas revenir. */
    public function recordDeletion(int $userId): void
    {
        if (!is_dir($this->dir)) {
            return; // aucune sauvegarde : rien ne peut revenir
        }
        if (file_put_contents("{$this->dir}/" . self::DELETIONS_FILE, time() . " {$userId}\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('Backup : suppression de compte non notée.');
        }
    }

    /** @return list<array{int, int}> date et numéro de compte */
    private function deletions(): array
    {
        $file = "{$this->dir}/" . self::DELETIONS_FILE;
        $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        return array_map(static fn(string $line): array => array_map('intval', explode(' ', $line, 2)) + [0, 0], $lines);
    }

    /** Garde 7 jours complets, puis une sauvegarde par semaine, et rien au-delà de 30 jours. */
    private function prune(int $now, string $keep): void
    {
        $seen = [];
        foreach ($this->list() as $file) {
            $age = $now - $file['time'];
            $isDaily = $file['kind'] === 'jour';
            $group = $isDaily ? ($age < self::DAILY_FOR_DAYS * 86400 ? $file['name'] : gmdate('o-W', $file['time'])) : $file['kind'];
            $seen[$group] = ($seen[$group] ?? 0) + 1;
            if ($file['name'] === $keep) {
                continue;
            }
            if ($age >= self::KEEP_DAYS * 86400 || $seen[$group] > ($isDaily ? 1 : self::KEEP_PER_KIND)) {
                unlink("{$this->dir}/{$file['name']}");
            }
        }
        // Restes d'une écriture interrompue
        foreach (glob("{$this->dir}/*.tmp") ?: [] as $partial) {
            if ((int)filemtime($partial) < time() - 3600) {
                unlink($partial);
            }
        }
        $deletions = $this->deletions();
        $recent = array_filter($deletions, static fn(array $d): bool => $d[0] > $now - (self::KEEP_DAYS + 1) * 86400);
        if (count($recent) !== count($deletions)) {
            $lines = array_map(static fn(array $d): string => "{$d[0]} {$d[1]}\n", $recent);
            file_put_contents("{$this->dir}/" . self::DELETIONS_FILE, implode('', $lines), LOCK_EX);
        }
    }

    private function write(string $path, int $now): void
    {
        $pdo = $this->db->pdo();
        $file = gzopen($path, 'wb6');
        if ($file === false) {
            throw new RuntimeException('Impossible d\'écrire la sauvegarde.', 500);
        }
        $put = static function (array $line) use ($file): void {
            $json = json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (gzwrite($file, $json) !== strlen($json)) {
                throw new RuntimeException('Écriture de la sauvegarde interrompue (espace disque ?).', 500);
            }
        };
        // Une transaction : toutes les tables sont lues au même instant
        $pdo->beginTransaction();
        try {
            $put(['format' => self::FORMAT, 'time' => $now]);
            $rows = [];
            foreach ($this->tables() as $table) {
                $rows[$table] = 0;
                foreach ($pdo->query("SELECT * FROM {$table}", PDO::FETCH_ASSOC) as $row) {
                    $put(['t' => $table, 'r' => $row]);
                    $rows[$table]++;
                }
            }
            $put(['end' => true, 'rows' => $rows]);
        } finally {
            $pdo->rollBack();
            $closed = gzclose($file);
        }
        if (!$closed) {
            throw new RuntimeException('Écriture de la sauvegarde interrompue (espace disque ?).', 500);
        }
    }

    /**
     * Lit une sauvegarde en entier et vérifie qu'elle est complète.
     *
     * @param (callable(string, array<string, mixed>): void)|null $each reçoit la table et l'enregistrement
     * @return array{time: int, rows: array<string, int>}
     */
    private function read(string $path, ?callable $each = null): array
    {
        $broken = new RuntimeException('Sauvegarde illisible ou incomplète.', 500);
        $file = gzopen($path, 'rb');
        if ($file === false) {
            throw $broken;
        }
        try {
            $header = json_decode((string)gzgets($file), true);
            if (!is_array($header) || ($header['format'] ?? null) !== self::FORMAT) {
                throw $broken;
            }
            $rows = [];
            while (($line = gzgets($file)) !== false) {
                $data = json_decode($line, true);
                if (isset($data['end'])) {
                    if (array_filter($data['rows']) != $rows) {
                        throw $broken;
                    }
                    return ['time' => (int)$header['time'], 'rows' => $data['rows']];
                }
                if (!isset($data['t'], $data['r']) || preg_match('/^\w+$/', implode('', [$data['t'], ...array_keys($data['r'])])) !== 1) {
                    throw $broken;
                }
                $rows[$data['t']] = ($rows[$data['t']] ?? 0) + 1;
                if ($each !== null) {
                    $each($data['t'], $data['r']);
                }
            }
            throw $broken;
        } finally {
            gzclose($file);
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        $sql = $this->db->driver() === 'mysql'
            ? "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
            : "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
        return array_values(array_diff($this->db->pdo()->query($sql)->fetchAll(PDO::FETCH_COLUMN), SqliteImporter::SKIPPED_TABLES));
    }

    private function foreignKeys(bool $on): void
    {
        $this->db->pdo()->exec(($this->db->driver() === 'mysql' ? 'SET FOREIGN_KEY_CHECKS = ' : 'PRAGMA foreign_keys = ') . ($on ? '1' : '0'));
    }
}
