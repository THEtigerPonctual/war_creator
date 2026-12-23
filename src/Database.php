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
                CREATE TABLE IF NOT EXISTS necro_gangs (
                    id VARCHAR(80) NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    name VARCHAR(140) NOT NULL,
                    gang_id VARCHAR(64) NOT NULL,
                    phase VARCHAR(16) NOT NULL DEFAULT 'creation',
                    cycle INT NOT NULL DEFAULT 1,
                    rating INT NOT NULL DEFAULT 0,
                    wealth INT NOT NULL DEFAULT 0,
                    reputation INT NOT NULL DEFAULT 1,
                    battles INT NOT NULL DEFAULT 0,
                    is_public TINYINT(1) NOT NULL DEFAULT 0,
                    revision INT NOT NULL DEFAULT 1,
                    data_json LONGTEXT NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_necro_gangs_user (user_id, updated_at),
                    CONSTRAINT fk_necro_gangs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaigns (
                    id VARCHAR(80) NOT NULL,
                    owner_id INT UNSIGNED NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    notes TEXT NOT NULL,
                    join_code VARCHAR(12) NOT NULL,
                    status VARCHAR(10) NOT NULL DEFAULT 'open',
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_necro_campaigns_code (join_code),
                    KEY idx_necro_campaigns_owner (owner_id),
                    CONSTRAINT fk_necro_campaigns_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaign_gangs (
                    gang_id VARCHAR(80) NOT NULL,
                    campaign_id VARCHAR(80) NOT NULL,
                    joined_at DATETIME NOT NULL,
                    PRIMARY KEY (gang_id),
                    KEY idx_necro_campaign_gangs_campaign (campaign_id, joined_at),
                    CONSTRAINT fk_necro_campaign_gangs_gang FOREIGN KEY (gang_id) REFERENCES necro_gangs (id) ON DELETE CASCADE,
                    CONSTRAINT fk_necro_campaign_gangs_campaign FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaign_matches (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    campaign_id VARCHAR(80) NOT NULL,
                    cycle INT NOT NULL DEFAULT 1,
                    gang_a VARCHAR(80) NULL DEFAULT NULL,
                    gang_b VARCHAR(80) NULL DEFAULT NULL,
                    name_a VARCHAR(140) NOT NULL,
                    name_b VARCHAR(140) NOT NULL,
                    scenario VARCHAR(90) NOT NULL DEFAULT '',
                    result VARCHAR(10) NOT NULL DEFAULT 'planned',
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_necro_campaign_matches_campaign (campaign_id, cycle),
                    CONSTRAINT fk_necro_campaign_matches_campaign FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE,
                    CONSTRAINT fk_necro_campaign_matches_a FOREIGN KEY (gang_a) REFERENCES necro_gangs (id) ON DELETE SET NULL,
                    CONSTRAINT fk_necro_campaign_matches_b FOREIGN KEY (gang_b) REFERENCES necro_gangs (id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro17_campaigns (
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
                    UNIQUE KEY uq_necro17_campaigns_code (join_code),
                    KEY idx_necro17_campaigns_owner (owner_id),
                    CONSTRAINT fk_necro17_campaigns_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro17_gangs (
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
                    KEY idx_necro17_gangs_user (user_id, updated_at),
                    KEY idx_necro17_gangs_campaign (campaign_id),
                    CONSTRAINT fk_necro17_gangs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT fk_necro17_gangs_campaign FOREIGN KEY (campaign_id) REFERENCES necro17_campaigns (id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro17_battles (
                    id VARCHAR(80) NOT NULL,
                    campaign_id VARCHAR(80) NOT NULL,
                    cycle INT NOT NULL DEFAULT 1,
                    data_json LONGTEXT NOT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_necro17_battles_campaign (campaign_id, created_at),
                    CONSTRAINT fk_necro17_battles_campaign FOREIGN KEY (campaign_id) REFERENCES necro17_campaigns (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS collection_items (
                    user_id INT UNSIGNED NOT NULL,
                    unit_id VARCHAR(160) NOT NULL,
                    army_id VARCHAR(64) NOT NULL,
                    to_build SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    to_paint SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    painted SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (user_id, unit_id),
                    CONSTRAINT fk_collection_items_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS war_campaigns (
                    id VARCHAR(64) NOT NULL,
                    owner_id INT UNSIGNED NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    notes TEXT NOT NULL,
                    join_code VARCHAR(16) NOT NULL,
                    status VARCHAR(10) NOT NULL DEFAULT 'open',
                    game_system VARCHAR(16) NOT NULL,
                    edition_id VARCHAR(32) NOT NULL,
                    phase SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                    counted_games SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_war_campaigns_code (join_code),
                    KEY idx_war_campaigns_owner (owner_id),
                    CONSTRAINT fk_war_campaigns_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS war_campaign_armies (
                    id VARCHAR(64) NOT NULL,
                    campaign_id VARCHAR(64) NULL DEFAULT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    roster_id VARCHAR(80) NULL DEFAULT NULL,
                    name VARCHAR(140) NOT NULL,
                    army_id VARCHAR(64) NOT NULL,
                    army_name VARCHAR(120) NOT NULL,
                    edition_id VARCHAR(32) NOT NULL,
                    data_json LONGTEXT NOT NULL,
                    revision INT UNSIGNED NOT NULL DEFAULT 1,
                    joined_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_war_campaign_armies_roster (campaign_id, roster_id),
                    KEY idx_war_campaign_armies_user (user_id),
                    CONSTRAINT fk_war_campaign_armies_campaign FOREIGN KEY (campaign_id) REFERENCES war_campaigns (id) ON DELETE SET NULL,
                    CONSTRAINT fk_war_campaign_armies_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT fk_war_campaign_armies_roster FOREIGN KEY (roster_id) REFERENCES rosters (id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS war_campaign_matches (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    campaign_id VARCHAR(64) NOT NULL,
                    phase SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                    army_a VARCHAR(64) NULL DEFAULT NULL,
                    army_b VARCHAR(64) NULL DEFAULT NULL,
                    name_a VARCHAR(140) NOT NULL,
                    name_b VARCHAR(140) NOT NULL,
                    scenario VARCHAR(120) NOT NULL DEFAULT '',
                    result VARCHAR(10) NOT NULL DEFAULT 'planned',
                    reported_a TINYINT(1) NOT NULL DEFAULT 0,
                    reported_b TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_war_campaign_matches_campaign (campaign_id, phase),
                    CONSTRAINT fk_war_campaign_matches_campaign FOREIGN KEY (campaign_id) REFERENCES war_campaigns (id) ON DELETE CASCADE,
                    CONSTRAINT fk_war_campaign_matches_a FOREIGN KEY (army_a) REFERENCES war_campaign_armies (id) ON DELETE SET NULL,
                    CONSTRAINT fk_war_campaign_matches_b FOREIGN KEY (army_b) REFERENCES war_campaign_armies (id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS game_logs (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT UNSIGNED NOT NULL,
                    roster_id VARCHAR(80) NULL DEFAULT NULL,
                    roster_name VARCHAR(140) NOT NULL DEFAULT '',
                    game_system VARCHAR(16) NOT NULL DEFAULT 'wfb',
                    edition_id VARCHAR(32) NOT NULL DEFAULT '',
                    army_name VARCHAR(120) NOT NULL,
                    points INT NOT NULL DEFAULT 0,
                    opponent VARCHAR(80) NOT NULL DEFAULT '',
                    opponent_army VARCHAR(120) NOT NULL DEFAULT '',
                    played_on DATE NOT NULL,
                    result VARCHAR(10) NOT NULL,
                    score_for INT NULL DEFAULT NULL,
                    score_against INT NULL DEFAULT NULL,
                    scenario VARCHAR(120) NOT NULL DEFAULT '',
                    notes TEXT NOT NULL,
                    losses_json LONGTEXT NULL DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_game_logs_user (user_id, played_on),
                    CONSTRAINT fk_game_logs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT fk_game_logs_roster FOREIGN KEY (roster_id) REFERENCES rosters (id) ON DELETE SET NULL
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

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS password_resets (
                    token_hash CHAR(64) NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    expires_at INT UNSIGNED NOT NULL,
                    PRIMARY KEY (token_hash),
                    KEY idx_password_resets_user (user_id),
                    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS error_reports (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT UNSIGNED NULL DEFAULT NULL,
                    topic VARCHAR(16) NOT NULL DEFAULT 'autre',
                    subject VARCHAR(120) NOT NULL DEFAULT '',
                    message TEXT NOT NULL,
                    page VARCHAR(190) NOT NULL DEFAULT '',
                    browser VARCHAR(190) NOT NULL DEFAULT '',
                    status VARCHAR(10) NOT NULL DEFAULT 'open',
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_error_reports_user (user_id),
                    CONSTRAINT fk_error_reports_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // Migrations non-destructives pour bases existantes
            $this->ensureColumnMysql($pdo, 'users', 'preferred_game', "VARCHAR(16) NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnMysql($pdo, 'users', 'preferred_edition', "VARCHAR(32) NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnMysql($pdo, 'users', 'inactivity_notice_at', "DATETIME NULL DEFAULT NULL");
            $this->ensureColumnMysql($pdo, 'rosters', 'game_system', "VARCHAR(16) NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnMysql($pdo, 'rosters', 'edition_id', "VARCHAR(32) NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnMysql($pdo, 'rosters', 'custom_rules_json', "TEXT NULL DEFAULT NULL");
            foreach (['necro_gangs', 'necro_campaigns'] as $table) {
                $this->ensureColumnMysql($pdo, $table, 'edition', "VARCHAR(8) NOT NULL DEFAULT '2026'");
            }
            foreach (['necro17_gangs', 'necro17_campaigns'] as $table) {
                $this->ensureColumnMysql($pdo, $table, 'moved', "VARCHAR(40) NULL DEFAULT NULL");
            }
            $this->ensureColumnMysql($pdo, 'necro_campaigns', 'territories_json', "TEXT NULL DEFAULT NULL");
            $this->ensureColumnMysql($pdo, 'necro_campaign_gangs', 'arbiter_writes', "TINYINT(1) NOT NULL DEFAULT 0");
            $this->ensureColumnMysql($pdo, 'necro_campaign_matches', 'applied_json', "TEXT NULL DEFAULT NULL");
            $this->ensureColumnMysql($pdo, 'game_logs', 'losses_json', "LONGTEXT NULL DEFAULT NULL");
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
                CREATE TABLE IF NOT EXISTS necro_gangs (
                    id TEXT PRIMARY KEY,
                    user_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    gang_id TEXT NOT NULL,
                    phase TEXT NOT NULL DEFAULT 'creation',
                    cycle INTEGER NOT NULL DEFAULT 1,
                    rating INTEGER NOT NULL DEFAULT 0,
                    wealth INTEGER NOT NULL DEFAULT 0,
                    reputation INTEGER NOT NULL DEFAULT 1,
                    battles INTEGER NOT NULL DEFAULT 0,
                    is_public INTEGER NOT NULL DEFAULT 0,
                    revision INTEGER NOT NULL DEFAULT 1,
                    data_json TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_gangs_user ON necro_gangs (user_id, updated_at)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaigns (
                    id TEXT PRIMARY KEY,
                    owner_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    notes TEXT NOT NULL,
                    join_code TEXT NOT NULL UNIQUE,
                    status TEXT NOT NULL DEFAULT 'open',
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_campaigns_owner ON necro_campaigns (owner_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaign_gangs (
                    gang_id TEXT PRIMARY KEY,
                    campaign_id TEXT NOT NULL,
                    joined_at TEXT NOT NULL,
                    FOREIGN KEY (gang_id) REFERENCES necro_gangs (id) ON DELETE CASCADE,
                    FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_campaign_gangs_campaign ON necro_campaign_gangs (campaign_id, joined_at)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro_campaign_matches (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    campaign_id TEXT NOT NULL,
                    cycle INTEGER NOT NULL DEFAULT 1,
                    gang_a TEXT NULL DEFAULT NULL,
                    gang_b TEXT NULL DEFAULT NULL,
                    name_a TEXT NOT NULL,
                    name_b TEXT NOT NULL,
                    scenario TEXT NOT NULL DEFAULT '',
                    result TEXT NOT NULL DEFAULT 'planned',
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE,
                    FOREIGN KEY (gang_a) REFERENCES necro_gangs (id) ON DELETE SET NULL,
                    FOREIGN KEY (gang_b) REFERENCES necro_gangs (id) ON DELETE SET NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro_campaign_matches_campaign ON necro_campaign_matches (campaign_id, cycle)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro17_campaigns (
                    id TEXT PRIMARY KEY,
                    owner_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    join_code TEXT NOT NULL UNIQUE,
                    cycle INTEGER NOT NULL DEFAULT 1,
                    status TEXT NOT NULL DEFAULT 'active',
                    territories_json TEXT NOT NULL,
                    notes TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro17_gangs (
                    id TEXT PRIMARY KEY,
                    user_id INTEGER NOT NULL,
                    campaign_id TEXT NULL DEFAULT NULL,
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
                    FOREIGN KEY (campaign_id) REFERENCES necro17_campaigns (id) ON DELETE SET NULL
                )
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS necro17_battles (
                    id TEXT PRIMARY KEY,
                    campaign_id TEXT NOT NULL,
                    cycle INTEGER NOT NULL DEFAULT 1,
                    data_json TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (campaign_id) REFERENCES necro17_campaigns (id) ON DELETE CASCADE
                )
            ");

            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro17_campaigns_owner ON necro17_campaigns (owner_id)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro17_gangs_user ON necro17_gangs (user_id, updated_at)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro17_gangs_campaign ON necro17_gangs (campaign_id)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_necro17_battles_campaign ON necro17_battles (campaign_id, created_at)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS collection_items (
                    user_id INTEGER NOT NULL,
                    unit_id TEXT NOT NULL,
                    army_id TEXT NOT NULL,
                    to_build INTEGER NOT NULL DEFAULT 0,
                    to_paint INTEGER NOT NULL DEFAULT 0,
                    painted INTEGER NOT NULL DEFAULT 0,
                    updated_at TEXT NOT NULL,
                    PRIMARY KEY (user_id, unit_id),
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS war_campaigns (
                    id TEXT PRIMARY KEY,
                    owner_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    notes TEXT NOT NULL,
                    join_code TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'open',
                    game_system TEXT NOT NULL,
                    edition_id TEXT NOT NULL,
                    phase INTEGER NOT NULL DEFAULT 1,
                    counted_games INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    UNIQUE (join_code),
                    FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_war_campaigns_owner ON war_campaigns (owner_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS war_campaign_armies (
                    id TEXT PRIMARY KEY,
                    campaign_id TEXT NULL DEFAULT NULL,
                    user_id INTEGER NOT NULL,
                    roster_id TEXT NULL DEFAULT NULL,
                    name TEXT NOT NULL,
                    army_id TEXT NOT NULL,
                    army_name TEXT NOT NULL,
                    edition_id TEXT NOT NULL,
                    data_json TEXT NOT NULL,
                    revision INTEGER NOT NULL DEFAULT 1,
                    joined_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    UNIQUE (campaign_id, roster_id),
                    FOREIGN KEY (campaign_id) REFERENCES war_campaigns (id) ON DELETE SET NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                    FOREIGN KEY (roster_id) REFERENCES rosters (id) ON DELETE SET NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_war_campaign_armies_user ON war_campaign_armies (user_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS war_campaign_matches (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    campaign_id TEXT NOT NULL,
                    phase INTEGER NOT NULL DEFAULT 1,
                    army_a TEXT NULL DEFAULT NULL,
                    army_b TEXT NULL DEFAULT NULL,
                    name_a TEXT NOT NULL,
                    name_b TEXT NOT NULL,
                    scenario TEXT NOT NULL DEFAULT '',
                    result TEXT NOT NULL DEFAULT 'planned',
                    reported_a INTEGER NOT NULL DEFAULT 0,
                    reported_b INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (campaign_id) REFERENCES war_campaigns (id) ON DELETE CASCADE,
                    FOREIGN KEY (army_a) REFERENCES war_campaign_armies (id) ON DELETE SET NULL,
                    FOREIGN KEY (army_b) REFERENCES war_campaign_armies (id) ON DELETE SET NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_war_campaign_matches_campaign ON war_campaign_matches (campaign_id, phase)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS game_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    roster_id TEXT NULL DEFAULT NULL,
                    roster_name TEXT NOT NULL DEFAULT '',
                    game_system TEXT NOT NULL DEFAULT 'wfb',
                    edition_id TEXT NOT NULL DEFAULT '',
                    army_name TEXT NOT NULL,
                    points INTEGER NOT NULL DEFAULT 0,
                    opponent TEXT NOT NULL DEFAULT '',
                    opponent_army TEXT NOT NULL DEFAULT '',
                    played_on TEXT NOT NULL,
                    result TEXT NOT NULL,
                    score_for INTEGER NULL DEFAULT NULL,
                    score_against INTEGER NULL DEFAULT NULL,
                    scenario TEXT NOT NULL DEFAULT '',
                    notes TEXT NOT NULL,
                    losses_json TEXT NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                    FOREIGN KEY (roster_id) REFERENCES rosters (id) ON DELETE SET NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_game_logs_user ON game_logs (user_id, played_on)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS auth_attempts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ip_hash TEXT NOT NULL,
                    action TEXT NOT NULL,
                    attempted_at INTEGER NOT NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_auth_attempts_lookup ON auth_attempts (ip_hash, action, attempted_at)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS password_resets (
                    token_hash TEXT NOT NULL PRIMARY KEY,
                    user_id INTEGER NOT NULL,
                    expires_at INTEGER NOT NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS error_reports (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NULL,
                    topic TEXT NOT NULL DEFAULT 'autre',
                    subject TEXT NOT NULL DEFAULT '',
                    message TEXT NOT NULL,
                    page TEXT NOT NULL DEFAULT '',
                    browser TEXT NOT NULL DEFAULT '',
                    status TEXT NOT NULL DEFAULT 'open',
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )
            ");

            // Migrations non-destructives pour SQLite existant
            $this->ensureColumnSqlite($pdo, 'users', 'preferred_game', "TEXT NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnSqlite($pdo, 'users', 'preferred_edition', "TEXT NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnSqlite($pdo, 'users', 'inactivity_notice_at', "TEXT NULL");
            $this->ensureColumnSqlite($pdo, 'rosters', 'game_system', "TEXT NOT NULL DEFAULT 'wfb'");
            $this->ensureColumnSqlite($pdo, 'rosters', 'edition_id', "TEXT NOT NULL DEFAULT 'wfb_v6'");
            $this->ensureColumnSqlite($pdo, 'rosters', 'custom_rules_json', "TEXT NULL");
            foreach (['necro_gangs', 'necro_campaigns'] as $table) {
                $this->ensureColumnSqlite($pdo, $table, 'edition', "TEXT NOT NULL DEFAULT '2026'");
            }
            foreach (['necro17_gangs', 'necro17_campaigns'] as $table) {
                $this->ensureColumnSqlite($pdo, $table, 'moved', "TEXT NULL");
            }
            $this->ensureColumnSqlite($pdo, 'necro_campaigns', 'territories_json', "TEXT NULL");
            $this->ensureColumnSqlite($pdo, 'necro_campaign_gangs', 'arbiter_writes', "INTEGER NOT NULL DEFAULT 0");
            $this->ensureColumnSqlite($pdo, 'necro_campaign_matches', 'applied_json', "TEXT NULL");
            $this->ensureColumnSqlite($pdo, 'game_logs', 'losses_json', "TEXT NULL");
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
        $tables = ['users', 'rosters', 'game_editions', 'armies', 'army_units', 'army_magic_items'];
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
