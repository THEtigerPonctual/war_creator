<?php
declare(strict_types=1);

namespace WarCreator;

use PDO;
use RuntimeException;

/**
 * Transfère une seule fois les comptes et les listes de la base SQLite locale vers MySQL,
 * quand le site passe de l'une à l'autre. Le fichier SQLite n'est jamais modifié.
 */
class SqliteImporter
{
    private const META_KEY = 'sqlite_import';

    /** Recréées depuis data/ ou sans valeur durable. */
    private const SKIPPED_TABLES = ['game_editions', 'armies', 'army_units', 'army_magic_items', 'app_meta', 'auth_attempts', 'password_resets'];

    public function __construct(private Database $db)
    {
    }

    /**
     * @return array{status: string, tables: array<string, int>}
     *         status : not_needed | already_done | target_not_empty | imported
     */
    public function run(): array
    {
        $path = $this->db->config()->dbConfig()['sqlite_path'];
        if ($this->db->driver() !== 'mysql' || !is_file($path)) {
            return ['status' => 'not_needed', 'tables' => []];
        }
        if ($this->db->getMeta(self::META_KEY) !== null) {
            return ['status' => 'already_done', 'tables' => []];
        }

        $source = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $source->exec('PRAGMA query_only = ON');
        $tables = array_diff(
            $source->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN),
            self::SKIPPED_TABLES
        );
        if (!in_array('users', $tables, true) || (int)$source->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
            return ['status' => 'not_needed', 'tables' => []];
        }

        $target = $this->db->pdo();
        if ((int)$target->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
            return ['status' => 'target_not_empty', 'tables' => []];
        }

        $copied = [];
        $target->exec('SET FOREIGN_KEY_CHECKS = 0');
        $target->beginTransaction();
        try {
            foreach ($tables as $table) {
                $copied[$table] = $this->copyTable($source, $target, $table);
            }
            $this->db->setMeta(self::META_KEY, gmdate('Y-m-d H:i:s'));
            $target->commit();
        } catch (\Throwable $e) {
            $target->rollBack();
            throw new RuntimeException('Transfert SQLite vers MySQL annulé, aucune donnée copiée : ' . $e->getMessage(), 0, $e);
        } finally {
            $target->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        return ['status' => 'imported', 'tables' => $copied];
    }

    /**
     * Efface l'ancien fichier SQLite et ses fichiers annexes, si chaque compte et chaque contenu qu'il garde est bien dans MySQL.
     *
     * @return array{status: string, missing: array<string, int>} status : nothing | kept | deleted
     */
    public function retire(): array
    {
        $path = $this->db->config()->dbConfig()['sqlite_path'];
        if ($this->db->driver() !== 'mysql' || !is_file($path) || $this->db->getMeta(self::META_KEY) === null) {
            return ['status' => 'nothing', 'missing' => []];
        }
        $source = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $missing = self::missingRows($source, $this->db->pdo());
        $source = null;
        if ($missing !== []) {
            return ['status' => 'kept', 'missing' => $missing];
        }
        foreach (['-wal', '-shm', '-journal', ''] as $suffix) {
            if (is_file($path . $suffix) && !unlink($path . $suffix)) {
                throw new RuntimeException('Impossible d\'effacer l\'ancien fichier SQLite.');
            }
        }
        return ['status' => 'deleted', 'missing' => []];
    }

    /** @return array<string, int> nombre de lignes de $source absentes de $target, par table */
    public static function missingRows(PDO $source, PDO $target): array
    {
        $tables = array_diff(
            $source->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN),
            self::SKIPPED_TABLES
        );
        $missing = [];
        foreach ($tables as $table) {
            $key = $table === 'necro_campaign_gangs' ? 'gang_id' : 'id';
            $find = null;
            foreach ($source->query("SELECT \"{$key}\" FROM \"{$table}\"")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $find ??= $target->prepare("SELECT COUNT(*) FROM {$table} WHERE {$key} = ?");
                $find->execute([$id]);
                if ((int)$find->fetchColumn() === 0) {
                    $missing[$table] = ($missing[$table] ?? 0) + 1;
                }
            }
        }
        return $missing;
    }

    private function copyTable(PDO $source, PDO $target, string $table): int
    {
        $rows = $source->query("SELECT * FROM \"{$table}\"")->fetchAll();
        if ($rows === []) {
            return 0;
        }
        $stmt = $target->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $targetColumns = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_diff(array_keys($rows[0]), $targetColumns);
        if ($missing !== []) {
            throw new RuntimeException("table {$table}, colonnes absentes de MySQL : " . implode(', ', $missing));
        }

        $columns = array_keys($rows[0]);
        $insert = $target->prepare(sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $columns),
            implode(', ', array_fill(0, count($columns), '?'))
        ));
        foreach ($rows as $row) {
            $insert->execute(array_values($row));
        }
        $count = (int)$target->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        if ($count !== count($rows)) {
            throw new RuntimeException("table {$table} : {$count} lignes copiées sur " . count($rows));
        }
        return $count;
    }
}
