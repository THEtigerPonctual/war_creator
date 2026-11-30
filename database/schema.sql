-- War Creator — Schéma MySQL / MariaDB (alwaysdata)
-- Encodage UTF8MB4 requis pour les accents français et les icônes Unicode.
-- Note : ce schéma est également appliqué automatiquement via scripts/migrate.php
-- et au premier démarrage de l'application.

SET NAMES utf8mb4;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash VARCHAR(64) NOT NULL,
    action VARCHAR(32) NOT NULL,
    attempted_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_auth_attempts_lookup (ip_hash, action, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
