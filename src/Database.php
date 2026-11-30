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

    public function ensureSchema(): void
    {
        if ($this->migrated) {
            return;
        }
        $pdo = $this->pdo ?? $this->pdo();
        $this->migrated = true;

        if ($this->driver === 'mysql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    username VARCHAR(40) NOT NULL,
                    email VARCHAR(190) NOT NULL,
                    password_hash VARCHAR(255) NOT NULL,
                    role VARCHAR(20) NOT NULL DEFAULT 'user',
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    last_login_at DATETIME NULL DEFAULT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_users_username (username),
                    UNIQUE KEY uq_users_email (email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS rosters (
                    id VARCHAR(80) NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    name VARCHAR(140) NOT NULL,
                    army_id VARCHAR(64) NOT NULL,
                    army_name VARCHAR(120) NOT NULL,
                    mode VARCHAR(32) NOT NULL DEFAULT 'standard',
                    points_limit INT NOT NULL DEFAULT 2000,
                    allow_special_characters TINYINT(1) NOT NULL DEFAULT 0,
                    chaos_general_faction VARCHAR(32) NULL DEFAULT NULL,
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
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE,
                    email TEXT NOT NULL UNIQUE,
                    password_hash TEXT NOT NULL,
                    role TEXT NOT NULL DEFAULT 'user',
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    last_login_at TEXT NULL
                )
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS rosters (
                    id TEXT PRIMARY KEY,
                    user_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    army_id TEXT NOT NULL,
                    army_name TEXT NOT NULL,
                    mode TEXT NOT NULL DEFAULT 'standard',
                    points_limit INTEGER NOT NULL DEFAULT 2000,
                    allow_special_characters INTEGER NOT NULL DEFAULT 0,
                    chaos_general_faction TEXT NULL,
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

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS auth_attempts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ip_hash TEXT NOT NULL,
                    action TEXT NOT NULL,
                    attempted_at INTEGER NOT NULL
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_auth_attempts_lookup ON auth_attempts (ip_hash, action, attempted_at)");
        }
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
}
