#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';

use WarCreator\Config;
use WarCreator\Database;

$config = new Config();
$db = new Database($config);

try {
    $health = $db->healthCheck();
    $db->ensureSchema();
    echo sprintf(
        "[OK] Connexion base de données (%s) réussie et schéma War Creator à jour.\n",
        $health['driver']
    );
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "[ERREUR] Migration échouée : " . $e->getMessage() . "\n");
    exit(1);
}
