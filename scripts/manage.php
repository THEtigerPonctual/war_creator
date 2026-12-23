#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Entretien du site, depuis le serveur (utilisé par .github/workflows/).
 *
 *   php scripts/manage.php sauvegarder [manuelle|mise-a-jour]
 *   php scripts/manage.php lister
 *   echo NOM_DU_FICHIER | php scripts/manage.php restaurer
 *   echo PSEUDO | php scripts/manage.php donner-gestion     (ou retirer-gestion)
 *
 * Le nom ou le pseudo se lit sur l'entrée standard, et n'est jamais affiché : les journaux de GitHub sont publics.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

foreach (['Config', 'Database', 'AccountData', 'SqliteImporter', 'Backup', 'SiteAdmin'] as $class) {
    require_once dirname(__DIR__) . "/src/{$class}.php";
}

use WarCreator\Backup;
use WarCreator\Database;
use WarCreator\SiteAdmin;

$db = new Database();
$backup = new Backup($db);
$input = static fn(): string => trim((string)fgets(STDIN));

try {
    switch ($argv[1] ?? '') {
        case 'sauvegarder':
            echo '[OK] Sauvegarde créée et vérifiée : ' . $backup->create($argv[2] ?? 'manuelle') . "\n";
            break;
        case 'lister':
            foreach ($backup->list() as $file) {
                echo sprintf("%s  (%s, %d Ko)\n", $file['name'], Backup::KINDS[$file['kind']], (int)ceil($file['size'] / 1024));
            }
            break;
        case 'restaurer':
            $result = $backup->restore($input());
            echo '[OK] Restauration terminée : ' . array_sum($result['rows']) . " enregistrements remis en place.\n";
            echo "[OK] L'état précédent est gardé dans {$result['safety']}.\n";
            break;
        case 'donner-gestion':
        case 'retirer-gestion':
            (new SiteAdmin($db))->setAdmin($input(), $argv[1] === 'donner-gestion');
            echo "[OK] Accès à la page de gestion mis à jour.\n";
            break;
        default:
            fwrite(STDERR, "Commande inconnue. Voir l'en-tête de scripts/manage.php.\n");
            exit(1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, '[ERREUR] ' . $e->getMessage() . "\n");
    exit(1);
}
