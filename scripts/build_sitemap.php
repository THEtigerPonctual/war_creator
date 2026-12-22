<?php
declare(strict_types=1);

// À relancer après l'ajout ou le retrait d'une armée : php scripts/build_sitemap.php
require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/Seo.php';

file_put_contents(dirname(__DIR__) . '/public/sitemap.xml', \WarCreator\Seo::sitemap(new \WarCreator\Repository()));
echo "public/sitemap.xml mis à jour.\n";
