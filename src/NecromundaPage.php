<?php
declare(strict_types=1);

namespace WarCreator;

/** Page Necromunda, la même pour toutes les éditions : seuls les règles et les gangs changent. */
class NecromundaPage
{
    /** Éditions proposées, avec leur adresse. */
    private const EDITIONS = [
        '2026' => [
            'path' => 'necromunda.php',
            'label' => 'Necromunda (2026)',
            'title' => 'Necromunda : créateur de gang et suivi de campagne | War Creator',
            'description' => 'Recrutez votre gang Necromunda, suivez son expérience, ses blessures et ses batailles, et jouez une campagne à plusieurs. Gratuit et en français.',
        ],
        '2017' => [
            'path' => 'necromunda2017.php',
            'label' => 'Gang War (2017)',
            'title' => 'Necromunda 2017 : gangs et campagnes | War Creator',
            'description' => 'Créez votre gang pour Necromunda édition 2017 (Gang War) : Cawdor, Delaque, Escher, Goliath ou Van Saar, avec territoires et suivi de campagne. Gratuit.',
        ],
    ];

    public static function show(string $edition): void
    {
        $page = self::EDITIONS[$edition];
        $h = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        Http::sendPageHeaders();
        ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#161310">
    <link rel="manifest" href="manifest.webmanifest">
    <?= Seo::head($page['title'], $page['description'], $page['path']) ?>
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <link rel="icon" type="image/png" href="assets/img/logo-128.png">
    <link rel="apple-touch-icon" href="assets/img/logo-180.png">
    <link rel="stylesheet" href="assets/css/style.css?v=9.8">
    <link rel="stylesheet" href="assets/css/necromunda.css?v=9.8">
    <?php foreach (Http::modulePreloads('necromunda.js') as $href): ?>
    <link rel="modulepreload" href="<?= $h($href) ?>">
    <?php endforeach; ?>
</head>
<body class="necro" data-game="necromunda" data-edition="<?= $h($edition) ?>">
<header class="topbar">
    <div class="brand">
        <div class="brand-crest">
            <img src="assets/img/logo-128.png" alt="" class="brand-logo-img">
        </div>
        <div class="brand-text">
            <h1>WAR CREATOR <span class="edition-pill">Necromunda <?= $h($edition) ?></span></h1>
            <p>Gangs, progression et suivi de campagne</p>
        </div>
    </div>

    <nav class="game-switch-group" aria-label="Système de jeu">
        <a class="game-switch-btn" href="index.php?jeu=wfb">⚔️ Battle</a>
        <a class="game-switch-btn" href="index.php?jeu=w40k">🦅 40K</a>
        <a class="game-switch-btn active" href="<?= $h($page['path']) ?>" aria-current="page">🏭 Necromunda</a>
    </nav>

    <div class="topbar-actions">
        <div class="nav-dropdown" id="ddNecroTools">
            <button type="button" class="btn btn-ghost nav-dropdown-toggle" aria-expanded="false" aria-label="Outils">⚔️ <span class="btn-label">Outils <span class="caret">▾</span></span></button>
            <div class="nav-dropdown-menu" role="menu">
                <button type="button" class="dropdown-item hidden" id="btnPrintGang" data-act="print">🖨️ Fiche du gang (PDF)</button>
                <button type="button" class="dropdown-item" data-act="new-campaign">🏆 Créer une campagne</button>
                <button type="button" class="dropdown-item" data-act="join-form">🔑 Rejoindre une campagne</button>
                <div class="dropdown-divider"></div>
                <button type="button" class="dropdown-item" data-act="app-settings">📲 Couleurs et application</button>
            </div>
        </div>
        <button type="button" class="btn btn-ghost" data-act="home" title="Ouvrir ou fonder un gang" aria-label="Mes gangs">📂 <span class="btn-label">Mes gangs <span id="gangCount"></span></span></button>
        <button type="button" class="btn btn-primary hidden" id="btnSaveGang" data-act="save" title="Sauvegarder le gang sur votre compte" aria-label="Sauvegarder">💾 <span class="btn-label">Sauvegarder</span></button>
        <button type="button" class="btn btn-primary hidden" id="btnCopyGang" data-act="copy-gang" title="Copier dans mes gangs" aria-label="Copier dans mes gangs">⧉ <span class="btn-label">Copier</span></button>
        <?= PageParts::account() ?>
    </div>
</header>

<section class="config-bar" aria-label="Édition">
    <div class="config-group">
        <label for="editionSelect">Version / Règles</label>
        <select id="editionSelect">
            <?php foreach (self::EDITIONS as $id => $e): ?>
            <option value="<?= $h($e['path']) ?>"<?= (string)$id === $edition ? ' selected' : '' ?>><?= $h($e['label']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <span class="sync" id="gangSync" role="status"></span>
</section>

<main id="necroApp" class="necro-main">
    <p class="necro-loading">Chargement…</p>
</main>

<?= LegalInfo::footer() ?>

<?= PageParts::dialogs() ?>

<script type="module" src="assets/js/necromunda.js?v=9.8"></script>
</body>
</html>
        <?php
    }
}
