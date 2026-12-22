#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Teste la connexion d'un fichier .env avant de l'installer.
 * Usage : php scripts/check_db.php <dossier contenant le .env à tester>
 * N'affiche ni l'hôte, ni l'utilisateur, ni le mot de passe.
 */

require_once dirname(__DIR__) . '/src/Config.php';

use WarCreator\Config;

$cfg = (new Config($argv[1] ?? dirname(__DIR__)))->dbConfig();
try {
    new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['database']),
        $cfg['username'],
        $cfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]
    );
    echo "[OK] Connexion MySQL réussie.\n";
    exit(0);
} catch (PDOException $e) {
    $code = (int)$e->getCode();
    $hint = match ($code) {
        1045 => 'utilisateur ou mot de passe refusé : vérifiez DB_USER et DB_PASS',
        1044 => "l'utilisateur n'a pas les droits sur cette base : vérifiez DB_NAME et les permissions",
        1049 => "cette base n'existe pas : vérifiez DB_NAME",
        2002, 2005 => 'serveur introuvable ou injoignable : vérifiez DB_HOST',
        default => 'erreur inattendue',
    };
    echo "::error::Connexion MySQL impossible (code {$code}) : {$hint}.\n";
    exit(1);
}
