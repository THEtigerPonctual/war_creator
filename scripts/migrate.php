#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/SqliteImporter.php';

use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Repository;
use WarCreator\SqliteImporter;

$config = new Config();
$db = new Database($config);
$repo = new Repository(null, $db);

try {
    $health = $db->healthCheck();
    $db->ensureSchema(true);
    $sync = $repo->syncCatalogToDatabase(true);
    $importer = new SqliteImporter($db);
    $import = $importer->run();
    if ($import['status'] === 'imported') {
        $lines = array_map(fn($t, $n) => "{$t} : {$n}", array_keys($import['tables']), $import['tables']);
        echo '[OK] Données SQLite transférées vers MySQL (' . implode(', ', $lines) . ").\n";
    } elseif ($import['status'] === 'target_not_empty') {
        echo "::warning::La base MySQL contient déjà des comptes : les données SQLite n'ont pas été transférées.\n";
    }
    $old = $importer->retire();
    if ($old['status'] === 'deleted') {
        echo "[OK] Ancien fichier SQLite effacé : tout son contenu est dans MySQL.\n";
    } elseif ($old['status'] === 'kept') {
        $lines = array_map(fn($t, $n) => "{$t} : {$n}", array_keys($old['missing']), $old['missing']);
        echo '::warning::Ancien fichier SQLite conservé, lignes absentes de MySQL (' . implode(', ', $lines) . ").\n";
    }
    $stats = $db->tableStats();
    echo sprintf(
        "[OK] Connexion base de données (%s) réussie et schéma War Creator à jour.\n",
        $health['driver']
    );
    echo sprintf(
        "[OK] Catalogue SQL synchronisé : %d éditions, %d armées, %d unités, %d objets/reliques, %d comptes, %d listes.\n",
        $stats['game_editions'],
        $stats['armies'],
        $stats['army_units'],
        $stats['army_magic_items'],
        $stats['users'],
        $stats['rosters']
    );
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "[ERREUR] Migration échouée : " . $e->getMessage() . "\n");
    exit(1);
}
