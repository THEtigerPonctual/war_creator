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
    inactivity_notice_at DATETIME NULL DEFAULT NULL,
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

-- 7. Table SQL des gangs Necromunda et de leur campagne
CREATE TABLE IF NOT EXISTS necro_gangs (
    id VARCHAR(80) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    edition VARCHAR(8) NOT NULL DEFAULT '2026',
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS necro_campaigns (
    id VARCHAR(80) NOT NULL,
    owner_id INT UNSIGNED NOT NULL,
    edition VARCHAR(8) NOT NULL DEFAULT '2026',
    name VARCHAR(120) NOT NULL,
    notes TEXT NOT NULL,
    join_code VARCHAR(12) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'open',
    territories_json TEXT NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_necro_campaigns_code (join_code),
    KEY idx_necro_campaigns_owner (owner_id),
    CONSTRAINT fk_necro_campaigns_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS necro_campaign_gangs (
    gang_id VARCHAR(80) NOT NULL,
    campaign_id VARCHAR(80) NOT NULL,
    joined_at DATETIME NOT NULL,
    arbiter_writes TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (gang_id),
    KEY idx_necro_campaign_gangs_campaign (campaign_id, joined_at),
    CONSTRAINT fk_necro_campaign_gangs_gang FOREIGN KEY (gang_id) REFERENCES necro_gangs (id) ON DELETE CASCADE,
    CONSTRAINT fk_necro_campaign_gangs_campaign FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    applied_json TEXT NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_necro_campaign_matches_campaign (campaign_id, cycle),
    CONSTRAINT fk_necro_campaign_matches_campaign FOREIGN KEY (campaign_id) REFERENCES necro_campaigns (id) ON DELETE CASCADE,
    CONSTRAINT fk_necro_campaign_matches_a FOREIGN KEY (gang_a) REFERENCES necro_gangs (id) ON DELETE SET NULL,
    CONSTRAINT fk_necro_campaign_matches_b FOREIGN KEY (gang_b) REFERENCES necro_gangs (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Necromunda 2017 : anciennes tables, recopiées dans necro_* par src/Necromunda2017Import.php (« moved » : déjà recopié)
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
    moved VARCHAR(40) NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_necro17_campaigns_code (join_code),
    KEY idx_necro17_campaigns_owner (owner_id),
    CONSTRAINT fk_necro17_campaigns_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    moved VARCHAR(40) NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_necro17_gangs_user (user_id, updated_at),
    KEY idx_necro17_gangs_campaign (campaign_id),
    CONSTRAINT fk_necro17_gangs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_necro17_gangs_campaign FOREIGN KEY (campaign_id) REFERENCES necro17_campaigns (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS necro17_battles (
    id VARCHAR(80) NOT NULL,
    campaign_id VARCHAR(80) NOT NULL,
    cycle INT NOT NULL DEFAULT 1,
    data_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_necro17_battles_campaign (campaign_id, created_at),
    CONSTRAINT fk_necro17_battles_campaign FOREIGN KEY (campaign_id) REFERENCES necro17_campaigns (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Table SQL de protection anti-brute-force
CREATE TABLE IF NOT EXISTS auth_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash VARCHAR(64) NOT NULL,
    action VARCHAR(32) NOT NULL,
    attempted_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_auth_attempts_lookup (ip_hash, action, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Table SQL des liens « mot de passe oublié » (jeton haché, une heure de validité)
CREATE TABLE IF NOT EXISTS password_resets (
    token_hash CHAR(64) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    expires_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (token_hash),
    KEY idx_password_resets_user (user_id),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Table SQL des erreurs signalées par les joueurs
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Empreintes du schéma et du catalogue (évitent de tout revérifier à chaque requête)
CREATE TABLE IF NOT EXISTS app_meta (
    meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
    meta_value VARCHAR(190) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
