<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#161310">
    <title>Necromunda : gangs et campagnes — War Creator</title>
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <link rel="stylesheet" href="assets/css/style.css?v=8.3">
    <link rel="stylesheet" href="assets/css/necromunda.css?v=1">
</head>
<body data-game="necromunda">
<div class="app-shell">
    <header class="topbar">
        <div class="brand">
            <div class="brand-crest"><img src="assets/img/logo.png" alt="" class="brand-logo-img"></div>
            <div class="brand-text">
                <h1>NECROMUNDA</h1>
                <p>Gangs et campagnes de la sous-ruche</p>
            </div>
        </div>
        <nav class="game-switch-group" aria-label="Système de jeu">
            <a class="game-switch-btn" href="index.php">⚔️ Battle et 40K</a>
            <a class="game-switch-btn active" href="necromunda.php" aria-current="page">⛓️ Necromunda</a>
        </nav>
        <div class="topbar-actions">
            <a class="btn btn-ghost" href="#/gangs" data-nav="gangs">Mes gangs</a>
            <a class="btn btn-ghost" href="#/campagnes" data-nav="campagnes">Campagnes</a>
            <button type="button" class="btn btn-account" id="btnNecroAccount">👤 Connexion</button>
        </div>
    </header>
    <main class="necro-main" id="necroMain"><p class="necro-empty">Chargement…</p></main>
</div>

<div class="modal-backdrop hidden" id="modalBackdrop">
    <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <div class="modal-header">
            <h3 id="modalTitle"></h3>
            <button type="button" class="btn-icon modal-close" id="btnCloseModal" aria-label="Fermer">✕</button>
        </div>
        <div class="modal-body" id="modalBody"></div>
    </div>
</div>
<div class="toast-container" id="toastContainer" role="status"></div>
<script type="module" src="assets/js/necromunda.js?v=1"></script>
</body>
</html>
