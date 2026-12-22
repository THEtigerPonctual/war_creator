-- War Creator — Schéma SQL complet (MySQL / MariaDB alwaysdata & compatible SQLite)
-- Encodage UTF8MB4 requis pour les accents français et les icônes Unicode.
-- Appliqué automatiquement via scripts/migrate.php et au démarrage de l'application.

SET NAMES utf8mb4;

-- 1. Table SQL des comptes utilisateurs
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Table SQL des éditions / versions de règles (Warhammer Battle V6/V7/V8/TOW & Warhammer 40k V4/V5/V10)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Table SQL des armées (Warhammer Battle + Warhammer 40,000)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Table SQL des unités par armée (indexée pour recherche / bestiaire / requêtes SQL)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Table SQL des objets magiques / reliques / améliorations par armée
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Table SQL des listes d'armée sauvegardées (liées au compte utilisateur)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Table SQL de protection anti-brute-force
CREATE TABLE IF NOT EXISTS auth_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash VARCHAR(64) NOT NULL,
    action VARCHAR(32) NOT NULL,
    attempted_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_auth_attempts_lookup (ip_hash, action, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Empreintes du schéma et du catalogue (évitent de tout revérifier à chaque requête)
CREATE TABLE IF NOT EXISTS app_meta (
    meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
    meta_value VARCHAR(190) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Necromunda : campagnes, gangs et batailles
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS necro_battles (
    id VARCHAR(80) NOT NULL,
    campaign_id VARCHAR(80) NOT NULL,
    cycle INT NOT NULL DEFAULT 1,
    data_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_necro_battles_campaign (campaign_id, created_at),
    CONSTRAINT fk_necro_battles_campaign FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
