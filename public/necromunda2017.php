<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/LegalInfo.php';
require_once dirname(__DIR__) . '/src/Seo.php';

use WarCreator\Http;
use WarCreator\LegalInfo;
use WarCreator\Seo;

Http::sendPageHeaders();
$version = '4';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#161310">
    <link rel="manifest" href="manifest.webmanifest">
    <?= Seo::head(
        'Necromunda 2017 : gangs et campagnes | War Creator',
        'Créez votre gang pour Necromunda édition 2017 (Gang War) : Cawdor, Delaque, Escher, Goliath ou Van Saar, avec territoires et suivi de campagne. Gratuit.',
        'necromunda2017.php'
    ) ?>
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <link rel="icon" type="image/png" href="assets/img/logo-128.png">
    <link rel="apple-touch-icon" href="assets/img/logo-180.png">
    <link rel="stylesheet" href="assets/css/style.css?v=9.6">
    <link rel="stylesheet" href="assets/css/necromunda2017.css?v=<?= $version ?>">
    <?php foreach (Http::modulePreloads('necromunda2017.js') as $href): ?>
    <link rel="modulepreload" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>">
    <?php endforeach; ?>
</head>
<body data-game="necromunda">
<div class="app-shell">
<header class="topbar">
    <div class="brand">
        <div class="brand-crest">
            <img src="assets/img/logo-128.png" alt="" class="brand-logo-img">
        </div>
        <div class="brand-text">
            <h1>WAR CREATOR <span class="edition-pill">Necromunda 2017</span></h1>
            <p>Édition Gang War : gangs et campagnes</p>
        </div>
    </div>
    <nav class="game-switch-group" aria-label="Système de jeu">
        <a class="game-switch-btn" href="index.php?jeu=wfb">⚔️ Battle</a>
        <a class="game-switch-btn" href="index.php?jeu=w40k">🦅 40K</a>
        <a class="game-switch-btn active" href="necromunda.php">🏭 Necromunda</a>
    </nav>
    <nav class="necro-editions" aria-label="Édition de Necromunda">
        <a class="btn btn-sm btn-ghost" href="necromunda.php">2026</a>
        <a class="btn btn-sm btn-gold" href="necromunda2017.php" aria-current="page">2017</a>
    </nav>
    <div class="topbar-actions">
        <a class="btn btn-ghost" href="#/gangs" data-nav="gangs">Mes gangs</a>
        <a class="btn btn-ghost" href="#/campagnes" data-nav="campagnes">Campagnes</a>
        <button type="button" class="btn btn-account" id="btnNecroAccount">👤 Connexion</button>
    </div>
</header>

<main id="necroMain" class="necro-main">
    <p class="necro-empty">Chargement…</p>
</main>
<?= LegalInfo::footer() ?>

</div>

<div class="modal-backdrop hidden" id="modalBackdrop">
    <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <div class="modal-header">
            <h3 id="modalTitle"></h3>
            <button type="button" class="btn-icon modal-close" id="btnCloseModal" aria-label="Fermer">✕</button>
        </div>
        <div class="modal-body" id="modalBody" tabindex="0"></div>
    </div>
</div>
<div class="toast-container" id="toastContainer" role="status"></div>

<script type="module" src="assets/js/necromunda2017.js?v=<?= $version ?>"></script>
</body>
</html>
