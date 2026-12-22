<?php
declare(strict_types=1);

namespace WarCreator;

use PDO;
use PDOException;
use RuntimeException;

class Database
{
    private Config $config;
    private ?PDO $pdo = null;
    private string $driver = '';
    private bool $migrated = false;

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
    }

    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $cfg = $this->config->dbConfig();
        $this->driver = $cfg['driver'];

        try {
            if ($this->driver === 'mysql') {
                if ($cfg['database'] === '') {
                    throw new RuntimeException("Configuration MySQL incomplète : DB_NAME est manquant dans .env ou les variables d'environnement.");
                }
                $charset = preg_replace('/[^a-zA-Z0-9_]/', '', $cfg['charset']) ?: 'utf8mb4';
                $dsn = sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                    $cfg['host'],
                    $cfg['port'],
                    $cfg['database'],
                    $charset
                );
                $this->pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                if ($charset === 'utf8mb4') {
                    $this->pdo->exec("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");
                } else {
                    $this->pdo->exec("SET NAMES '{$charset}'");
                }
            } elseif ($this->driver === 'sqlite') {
                $sqlitePath = $cfg['sqlite_path'];
                if ($sqlitePath !== ':memory:') {
                    $dir = dirname($sqlitePath);
                    if (!is_dir($dir)) {
                        mkdir($dir, 0775, true);
                    }
                }
                $this->pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                $this->pdo->exec('PRAGMA foreign_keys = ON');
                if ($sqlitePath !== ':memory:') {
                    $this->pdo->exec('PRAGMA journal_mode = WAL');
                }
            } else {
                throw new RuntimeException("Pilote de base de données non supporté : {$this->driver} (utilisez mysql ou sqlite).");
            }
        } catch (PDOException $e) {
            if ($this->config->isProduction()) {
                throw new RuntimeException("Impossible de se connecter à la base de données. Vérifiez la configuration alwaysdata (.env).", 0, $e);
            }
            throw new RuntimeException("Erreur de connexion base de données ({$this->driver}) : " . $e->getMessage(), 0, $e);
        }

        $this->ensureSchema();
        return $this->pdo;
    }

    public function driver(): string
    {
        if ($this->driver === '') {
            $this->driver = $this->config->dbConfig()['driver'];
        }
        return $this->driver;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function ensureSchema(bool $force = false): void
    {
        if ($this->migrated && !$force) {
            return;
        }
        $pdo = $this->pdo ?? $this->pdo();
        $this->migrated = true;

        // L'empreinte de ce fichier sert de version : toute modification du schéma relance la migration
        $version = (string)md5_file(__FILE__);
        if (!$force && $this->getMeta('schema_version') === $version) {
            return;
        }

        if ($this->driver === 'mysql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    username VARCHAR(40) NOT NULL,
                    email VARCHAR(190) NOT NULL,
                    password_hash VARCHAR(255) NOT NULL,
                    role VARCHAR(20) NOT NULL DEFAULT 'user',
                    preferred_game VARCHAR(16) NOT NULL DEFAULT 'wfb',
                    preferred_edition VARCHAR(32) NOT NULL DEFAULT 'wfb_v6',
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    last_login_at DATETIME NULL DEFAULT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_users_username (username),
                    UNIQUE KEY uq_users_email (email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS game_editions (
                    id VARCHAR(32) NOT NULL,
                    game_system VARCHAR(16) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    short_label VARCHAR(64) NOT NULL,
                    years VARCHAR(32) NOT NULL DEFAULT '',
                    schema_type VARCHAR(32) NOT NULL DEFAULT 'slots',
                    profile_format VARCHAR(32) NOT NULL DEFAULT 'wfb',
                    default_points INT NOT NULL DEFAULT 2000,
                    summary TEXT NOT NULL,
                    rules_json LONGTEXT NOT NULL,
                    sort_order INT NOT NULL DEFAULT 0,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_editions_system (game_system, sort_order)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS armies (
                    id VARCHAR(64) NOT NULL,
                    game_system VARCHAR(16) NOT NULL DEFAULT 'wfb',
                    name VARCHAR(140) NOT NULL,
                    name_en VARCHAR(140) NOT NULL DEFAULT '',
                    book VARCHAR(190) NOT NULL DEFAULT '',
                    year INT NOT NULL DEFAULT 2000,
                    era_2003 TINYINT(1) NOT NULL DEFAULT 0,
                    is_special_army TINYINT(1) NOT NULL DEFAULT 0,
                    accent VARCHAR(16) NOT NULL DEFAULT '#d4a84f',
                    emblem VARCHAR(16) NOT NULL DEFAULT '',
                    description TEXT NOT NULL,
                    unit_count INT NOT NULL DEFAULT 0,
                    magic_item_count INT NOT NULL DEFAULT 0,
                    counts_json TEXT NOT NULL,
                    data_json LONGTEXT NOT NULL,
                    sort_order INT NOT NULL DEFAULT 0,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_armies_system (game_system, is_special_army, sort_order)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS army_units (
                    id VARCHAR(120) NOT NULL,
                    army_id VARCHAR(64) NOT NULL,
                    game_system VARCHAR(16) NOT NULL DEFAULT 'wfb',
                    name VARCHAR(160) NOT NULL,
                    name_en VARCHAR(160) NOT NULL DEFAULT '',
                    slot VARCHAR(32) NOT NULL,
                    is_special_character TINYINT(1) NOT NULL DEFAULT 0,
                    base_cost INT NOT NULL DEFAULT 0,
                    model_cost INT NOT NULL DEFAULT 0,
                    min_size INT NOT NULL DEFAULT 1,
                    max_size INT NOT NULL DEFAULT 1,
                    variable_size TINYINT(1) NOT NULL DEFAULT 0,
                    profiles_json TEXT NOT NULL,
                    rules_json TEXT NOT NULL,
                    data_json LONGTEXT NOT NULL,
                    PRIMARY KEY (army_id, id),
                    KEY idx_army_units_slot (army_id, slot),
                    KEY idx_army_units_system (game_system, slot),
                    CONSTRAINT fk_army_units_army FOREIGN KEY (army_id) REFERENCES armies (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS army_magic_items (
                    id VARCHAR(120) NOT NULL,
                    army_id VARCHAR(64) NOT NULL,
                    name VARCHAR(160) NOT NULL,
                    name_en VARCHAR(160) NOT NULL DEFAULT '',
                    category VARCHAR(48) NOT NULL,
                    category_fr VARCHAR(80) NOT NULL DEFAULT '',
                    cost INT NOT NULL DEFAULT 0,
                    multiple_allowed TINYINT(1) NOT NULL DEFAULT 0,
                    description TEXT NOT NULL,
                    data_json TEXT NOT NULL,
                    PRIMARY KEY (army_id, id),
                    KEY idx_magic_items_cat (army_id, category),
                    CONSTRAINT fk_magic_items_army FOREIGN KEY (army_id) REFERENCES armies (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS rosters (
                    id VARCHAR(80) NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    name VARCHAR(140) NOT NULL,
                    game_system VARCHAR(16) NOT NULL DEFAULT 'wfb',
                    edition_id VARCHAR(32) NOT NULL DEFAULT 'wfb_v6',
                    army_id VARCHAR(64) NOT NULL,
                    army_name VARCHAR(120) NOT NULL,
                    mode VARCHAR(32) NOT NULL DEFAULT 'standard',
                    points_limit INT NOT NULL DEFAULT 2000,
                    allow_special_characters TINYINT(1) NOT NULL DEFAULT 0,
                    chaos_general_faction VARCHAR(32) NULL DEFAULT NULL,
                    custom_rules_json TEXT NULL DEFAULT NULL,
                    total_points INT NOT NULL DEFAULT 0,
                    character_count INT NOT NULL DEFAULT 0,
                    unit_count INT NOT NULL DEFAULT 0,
                    valid TINYINT(1) NOT NULL DEFAULT 0,
                    is_public TINYINT(1) NOT NULL DEFAULT 0,
                    notes TEXT NOT NULL,
                    entries_json LONGTEXT NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_rosters_user_updated (user_id, updated_at),
                    KEY idx_rosters_public_updated (is_public, updated_at),
                    KEY idx_rosters_edition (game_system, edition_id),
                    CONSTRAINT fk_rosters_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS auth_attempts (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    ip_hash VARCHAR(64) NOT NULL,
                    action VARCHAR(32) NOT NULL,
                    attempted_at INT UNSIGNED NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_auth_attempts_lookup (ip_hash, action, attempted_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // Necromunda : campagnes, gangs et batailles
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaigns (
                    id VARCHAR(80) NOT NULL,
                    owner_id INT UNSIGNED NOT NULL,
                    name VARCHAR(140) NOT NULL,
                    join_code VARCHAR(16) NOT NULL,
                    cycle INT NOT NULL DEFAULT 1,
                    status VARCHAR(16) NOT NULL DEFAULT 'active',
                    territories_json LONGTEXT NOT NULL,
                    notes TEXT NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_necro_campaigns_code (join_code),
                    KEY idx_necro_campaigns_owner (owner_id),
                    CONSTRAINT fk_necro_campaigns_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_gangs (
                    id VARCHAR(80) NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    campaign_id VARCHAR(80) NULL DEFAULT NULL,
                    name VARCHAR(140) NOT NULL,
                    house_id VARCHAR(40) NOT NULL,
                    founded TINYINT(1) NOT NULL DEFAULT 0,
                    credits INT NOT NULL DEFAULT 0,
                    reputation INT NOT NULL DEFAULT 0,
                    rating INT NOT NULL DEFAULT 0,
                    fighter_count INT NOT NULL DEFAULT 0,
                    version INT NOT NULL DEFAULT 1,
                    data_json LONGTEXT NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_necro_gangs_user (user_id, updated_at),
                    KEY idx_necro_gangs_campaign (campaign_id),
                    CONSTRAINT fk_necro_gangs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT fk_necro_gangs_campaign FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_battles (
                    id VARCHAR(80) NOT NULL,
                    campaign_id VARCHAR(80) NOT NULL,
                    cycle INT NOT NULL DEFAULT 1,
                    data_json LONGTEXT NOT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_necro_battles_campaign (campaign_id, created_at),
                    CONSTRAINT fk_necro_battles_campaign FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // Migrations non-destructives pour bases existantes
            $this->ensureColumnMysql($pdo, 'users', 'preferred_game', "VARCHAR(16) NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnMysql($pdo, 'users', 'preferred_edition', "VARCHAR(32) NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnMysql($pdo, 'rosters', 'game_system', "VARCHAR(16) NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnMysql($pdo, 'rosters', 'edition_id', "VARCHAR(32) NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnMysql($pdo, 'rosters', 'custom_rules_json', "TEXT NULL DEFAULT NULL");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE,
                    email TEXT NOT NULL UNIQUE,
                    password_hash TEXT NOT NULL,
                    role TEXT NOT NULL DEFAULT 'user',
                    preferred_game TEXT NOT NULL DEFAULT 'wfb',
                    preferred_edition TEXT NOT NULL DEFAULT 'wfb_v6',
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    last_login_at TEXT NULL
                )
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS game_editions (
                    id TEXT PRIMARY KEY,
                    game_system TEXT NOT NULL,
                    name TEXT NOT NULL,
                    short_label TEXT NOT NULL,
                    years TEXT NOT NULL DEFAULT '',
                    schema_type TEXT NOT NULL DEFAULT 'slots',
                    profile_format TEXT NOT NULL DEFAULT 'wfb',
                    default_points INTEGER NOT NULL DEFAULT 2000,
                    summary TEXT NOT NULL DEFAULT '',
                    rules_json TEXT NOT NULL,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    updated_at TEXT NOT NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_editions_system ON game_editions (game_system, sort_order)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS armies (
                    id TEXT PRIMARY KEY,
                    game_system TEXT NOT NULL DEFAULT 'wfb',
                    name TEXT NOT NULL,
                    name_en TEXT NOT NULL DEFAULT '',
                    book TEXT NOT NULL DEFAULT '',
                    year INTEGER NOT NULL DEFAULT 2000,
                    era_2003 INTEGER NOT NULL DEFAULT 0,
                    is_special_army INTEGER NOT NULL DEFAULT 0,
                    accent TEXT NOT NULL DEFAULT '#d4a84f',
                    emblem TEXT NOT NULL DEFAULT '',
                    description TEXT NOT NULL DEFAULT '',
                    unit_count INTEGER NOT NULL DEFAULT 0,
                    magic_item_count INTEGER NOT NULL DEFAULT 0,
                    counts_json TEXT NOT NULL DEFAULT '{}',
                    data_json TEXT NOT NULL,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    updated_at TEXT NOT NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_armies_system ON armies (game_system, is_special_army, sort_order)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS army_units (
                    id TEXT NOT NULL,
                    army_id TEXT NOT NULL,
                    game_system TEXT NOT NULL DEFAULT 'wfb',
                    name TEXT NOT NULL,
                    name_en TEXT NOT NULL DEFAULT '',
                    slot TEXT NOT NULL,
                    is_special_character INTEGER NOT NULL DEFAULT 0,
                    base_cost INTEGER NOT NULL DEFAULT 0,
                    model_cost INTEGER NOT NULL DEFAULT 0,
                    min_size INTEGER NOT NULL DEFAULT 1,
                    max_size INTEGER NOT NULL DEFAULT 1,
                    variable_size INTEGER NOT NULL DEFAULT 0,
                    profiles_json TEXT NOT NULL DEFAULT '[]',
                    rules_json TEXT NOT NULL DEFAULT '[]',
                    data_json TEXT NOT NULL,
                    PRIMARY KEY (army_id, id),
                    FOREIGN KEY (army_id) REFERENCES armies (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_army_units_slot ON army_units (army_id, slot)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_army_units_system ON army_units (game_system, slot)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS army_magic_items (
                    id TEXT NOT NULL,
                    army_id TEXT NOT NULL,
                    name TEXT NOT NULL,
                    name_en TEXT NOT NULL DEFAULT '',
                    category TEXT NOT NULL,
                    category_fr TEXT NOT NULL DEFAULT '',
                    cost INTEGER NOT NULL DEFAULT 0,
                    multiple_allowed INTEGER NOT NULL DEFAULT 0,
                    description TEXT NOT NULL DEFAULT '',
                    data_json TEXT NOT NULL,
                    PRIMARY KEY (army_id, id),
                    FOREIGN KEY (army_id) REFERENCES armies (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_magic_items_cat ON army_magic_items (army_id, category)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS rosters (
                    id TEXT PRIMARY KEY,
                    user_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    game_system TEXT NOT NULL DEFAULT 'wfb',
                    edition_id TEXT NOT NULL DEFAULT 'wfb_v6',
                    army_id TEXT NOT NULL,
                    army_name TEXT NOT NULL,
                    mode TEXT NOT NULL DEFAULT 'standard',
                    points_limit INTEGER NOT NULL DEFAULT 2000,
                    allow_special_characters INTEGER NOT NULL DEFAULT 0,
                    chaos_general_faction TEXT NULL,
                    custom_rules_json TEXT NULL,
                    total_points INTEGER NOT NULL DEFAULT 0,
                    character_count INTEGER NOT NULL DEFAULT 0,
                    unit_count INTEGER NOT NULL DEFAULT 0,
                    valid INTEGER NOT NULL DEFAULT 0,
                    is_public INTEGER NOT NULL DEFAULT 0,
                    notes TEXT NOT NULL DEFAULT '',
                    entries_json TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rosters_user_updated ON rosters (user_id, updated_at)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rosters_public_updated ON rosters (is_public, updated_at)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rosters_edition ON rosters (game_system, edition_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS auth_attempts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ip_hash TEXT NOT NULL,
                    action TEXT NOT NULL,
                    attempted_at INTEGER NOT NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_auth_attempts_lookup ON auth_attempts (ip_hash, action, attempted_at)");

            // Necromunda : campagnes, gangs et batailles
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaigns (
                    id TEXT PRIMARY KEY,
                    owner_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    join_code TEXT NOT NULL UNIQUE,
                    cycle INTEGER NOT NULL DEFAULT 1,
                    status TEXT NOT NULL DEFAULT 'active',
                    territories_json TEXT NOT NULL,
                    notes TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_campaigns_owner ON necro_campaigns (owner_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_gangs (
                    id TEXT PRIMARY KEY,
                    user_id INTEGER NOT NULL,
                    campaign_id TEXT NULL,
                    name TEXT NOT NULL,
                    house_id TEXT NOT NULL,
                    founded INTEGER NOT NULL DEFAULT 0,
                    credits INTEGER NOT NULL DEFAULT 0,
                    reputation INTEGER NOT NULL DEFAULT 0,
                    rating INTEGER NOT NULL DEFAULT 0,
                    fighter_count INTEGER NOT NULL DEFAULT 0,
                    version INTEGER NOT NULL DEFAULT 1,
                    data_json TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                    FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE SET NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_gangs_user ON necro_gangs (user_id, updated_at)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_gangs_campaign ON necro_gangs (campaign_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_battles (
                    id TEXT PRIMARY KEY,
                    campaign_id TEXT NOT NULL,
                    cycle INTEGER NOT NULL DEFAULT 1,
                    data_json TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_battles_campaign ON necro_battles (campaign_id, created_at)");

            // Migrations non-destructives pour SQLite existant
            $this->ensureColumnSqlite($pdo, 'users', 'preferred_game', "TEXT NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnSqlite($pdo, 'users', 'preferred_edition', "TEXT NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnSqlite($pdo, 'rosters', 'game_system', "TEXT NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnSqlite($pdo, 'rosters', 'edition_id', "TEXT NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnSqlite($pdo, 'rosters', 'custom_rules_json', "TEXT NULL");
        }

        $pdo->exec('CREATE TABLE IF NOT EXISTS app_meta (meta_key VARCHAR(64) NOT NULL PRIMARY KEY, meta_value VARCHAR(190) NOT NULL)');
        $this->setMeta('schema_version', $version);
    }

    public function getMeta(string $key): ?string
    {
        try {
            $stmt = $this->pdo()->prepare('SELECT meta_value FROM app_meta WHERE meta_key = ?');
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
            return $value === false ? null : (string)$value;
        } catch (PDOException) {
            return null; // table absente : base neuve ou antérieure à app_meta
        }
    }

    public function setMeta(string $key, string $value): void
    {
        // REPLACE INTO est accepté par MySQL et par SQLite
        $this->pdo()->prepare('REPLACE INTO app_meta (meta_key, meta_value) VALUES (?, ?)')->execute([$key, $value]);
    }

    private function ensureColumnMysql(PDO $pdo, string $table, string $column, string $definition): void
    {
        $stmt = $pdo->prepare('
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
            LIMIT 1
        ');
        $stmt->execute([$table, $column]);
        if ($stmt->fetch() === false) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    }

    private function ensureColumnSqlite(PDO $pdo, string $table, string $column, string $definition): void
    {
        $stmt = $pdo->query("PRAGMA table_info({$table})");
        $cols = $stmt ? $stmt->fetchAll() : [];
        foreach ($cols as $c) {
            if (($c['name'] ?? '') === $column) {
                return;
            }
        }
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    public function healthCheck(): array
    {
        $pdo = $this->pdo();
        $stmt = $pdo->query('SELECT 1');
        $ok = $stmt !== false && (int)$stmt->fetchColumn() === 1;
        return [
            'connected' => $ok,
            'driver' => $this->driver(),
        ];
    }

    public function tableStats(): array
    {
        $pdo = $this->pdo();
        $tables = ['users', 'rosters', 'game_editions', 'armies', 'army_units', 'army_magic_items', 'necro_gangs', 'necro_campaigns', 'necro_battles'];
        $stats = [];
        foreach ($tables as $t) {
            try {
                $stats[$t] = (int)$pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
            } catch (\Throwable) {
                $stats[$t] = 0;
            }
        }
        return $stats;
    }
}
