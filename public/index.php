<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/LegalInfo.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/Seo.php';

use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Http;
use WarCreator\LegalInfo;
use WarCreator\Repository;
use WarCreator\Seo;

Http::sendPageHeaders();

$config = new Config();
$db = new Database($config);
$repo = new Repository(null, $db);
$armies = $repo->getArmiesIndex('wfb');
$editions = $repo->getEditions('wfb');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#161310">
    <link rel="manifest" href="manifest.webmanifest">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <?= Seo::head(
        "Créateur de liste d'armée Warhammer Battle et 40K | War Creator",
        "Créez vos listes d'armée Warhammer Battle, The Old World et 40K, et vos gangs Necromunda : points calculés, règles vérifiées, fiche PDF. Gratuit, en français.",
        '',
        ['@graph' => [
            ['@type' => 'WebSite', 'name' => 'War Creator', 'url' => $config->publicUrl() . '/', 'inLanguage' => 'fr'],
            [
                '@type' => 'WebApplication', 'name' => 'War Creator', 'url' => $config->publicUrl() . '/', 'inLanguage' => 'fr',
                'applicationCategory' => 'GameApplication', 'operatingSystem' => 'Web',
                'description' => "Créateur de listes d'armée pour Warhammer Battle, Warhammer 40,000 et Necromunda.",
                'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'EUR'],
            ],
        ]]
    ) ?>
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <link rel="icon" type="image/png" href="assets/img/logo-128.png">
    <link rel="apple-touch-icon" href="assets/img/logo-180.png">
    <link rel="stylesheet" href="assets/css/style.css?v=9.6">
    <link rel="stylesheet" href="assets/css/journal.css?v=9.6">
    <link rel="stylesheet" href="assets/css/play.css?v=9.6">
    <link rel="stylesheet" href="assets/css/collection.css?v=9.6">
    <link rel="stylesheet" href="assets/css/war.css?v=9.6">
    <?php foreach (Http::modulePreloads('app.js') as $href): ?>
    <link rel="modulepreload" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>">
    <?php endforeach; ?>
</head>
<body data-game="wfb" data-mobile-tab="roster">
<div class="app-shell">
    <!-- HEADER / TOP COMMAND BAR -->
    <header class="topbar">
        <div class="brand">
            <div class="brand-crest" id="brandCrest">
                <img src="assets/img/logo-128.png" alt="Logo War Creator" class="brand-logo-img">
            </div>
            <div class="brand-text">
                <h1>WAR CREATOR <span class="edition-pill" id="headerEditionPill">V6 • 2000–2006</span></h1>
                <p id="headerSubtitle">Créateur de listes multi-éditions — Warhammer Battle &amp; Warhammer 40,000</p>
            </div>
        </div>

        <div class="game-switch-group" role="group" aria-label="Système de jeu">
            <button type="button" class="game-switch-btn active" data-game-switch="wfb" aria-pressed="true">⚔️ Battle</button>
            <button type="button" class="game-switch-btn" data-game-switch="w40k" aria-pressed="false">🦅 40K</button>
            <a class="game-switch-btn" href="necromunda.php">🏭 Necromunda</a>
        </div>

        <div class="topbar-actions">
            <div class="btn-group-inline desktop-only">
                <button type="button" class="btn btn-ghost btn-compact" id="btnUndo" title="Annuler la dernière modification (Ctrl+Z)" aria-label="Annuler la dernière modification" disabled>↩️</button>
                <button type="button" class="btn btn-ghost btn-compact" id="btnRedo" title="Rétablir (Ctrl+Y)" aria-label="Rétablir" disabled>↪️</button>
            </div>

            <button type="button" class="btn btn-ghost desktop-only" id="btnOpenGenerator" title="Générer une liste valide automatiquement">🎲 Auto</button>

            <div class="nav-dropdown desktop-only" id="ddBattleTools">
                <button type="button" class="btn btn-ghost nav-dropdown-toggle" aria-expanded="false">⚔️ Outils <span class="caret">▾</span></button>
                <div class="nav-dropdown-menu" role="menu">
                    <button type="button" class="dropdown-item" data-drawer-trigger="btnOpenGameMode">📱 Mode partie</button>
                    <button type="button" class="dropdown-item" id="btnOpenDraw">🎲 Mission et terrain</button>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item" id="btnOpenSimulator" data-only-game="wfb">⚔️ Simulateur Combat &amp; Tir</button>
                    <button type="button" class="dropdown-item" id="btnOpenCombatRes" data-only-game="wfb">🛡️ Résultat Combat &amp; Moral</button>
                    <button type="button" class="dropdown-item" id="btnOpenMagicAssist" data-only-game="wfb">🔮 Assistant Magie</button>
                    <button type="button" class="dropdown-item" id="btnOpenDeployment" data-only-game="wfb">🗺️ Déploiement &amp; Socles</button>
                    <button type="button" class="dropdown-item" id="btnOpenVictoryPts" data-only-game="wfb">🏆 Points de Victoire</button>
                    <button type="button" class="dropdown-item" id="btnOpenScore40k" data-only-game="w40k">🏆 Score de la partie</button>
                    <button type="button" class="dropdown-item" id="btnOpenJournal">📓 Journal de parties</button>
                    <button type="button" class="dropdown-item" id="btnOpenWar">🏰 Campagnes</button>
                    <button type="button" class="dropdown-item" id="btnOpenCollection">🎨 Ma collection &amp; peinture</button>
                    <button type="button" class="dropdown-item" id="btnOpenCompare">🆚 Comparer deux listes</button>
                    <div class="dropdown-divider" data-only-game="wfb"></div>
                    <button type="button" class="dropdown-item" id="btnOpenAnalytics">📊 Analyse Tactique</button>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item" id="btnOpenAppSettings">📲 Couleurs et application</button>
                </div>
            </div>

            <div class="nav-dropdown desktop-only" id="ddCodex">
                <button type="button" class="btn btn-ghost nav-dropdown-toggle" aria-expanded="false">📚 Codex <span class="caret">▾</span></button>
                <div class="nav-dropdown-menu" role="menu">
                    <button type="button" class="dropdown-item" id="btnOpenGrimoire"><span data-only-game="wfb">📖 Grimoire</span><span data-only-game="w40k">🧠 Pouvoirs psychiques</span></button>
                    <button type="button" class="dropdown-item" id="btnOpenMagicLib"><span data-only-game="wfb">✨ Objets magiques</span><span data-only-game="w40k">✨ Améliorations / Reliques</span></button>
                    <button type="button" class="dropdown-item" id="btnOpenBestiary">🔎 Bestiaire &amp; Comparateur</button>
                    <button type="button" class="dropdown-item" id="btnOpenReference" data-only-game="wfb">⚖️ Tables de Règles</button>
                </div>
            </div>

            <button type="button" class="btn btn-ghost desktop-only" id="btnOpenRosters" title="Charger ou gérer vos listes sauvegardées">📂 Mes listes <span id="accountRosterCount"></span></button>
            <button type="button" class="btn btn-primary" id="btnSaveRoster" title="Sauvegarder la liste sur votre compte" aria-label="Sauvegarder">💾 <span class="btn-label">Sauvegarder</span></button>
            <div class="nav-dropdown desktop-only" id="ddExport">
                <button type="button" class="btn btn-ghost nav-dropdown-toggle" aria-expanded="false">📤 Exporter <span class="caret">▾</span></button>
                <div class="nav-dropdown-menu" role="menu">
                    <button type="button" class="dropdown-item" id="btnPrintSheet">🖨️ Fiche d'armée (PDF)</button>
                    <button type="button" class="dropdown-item" id="btnOpenUnitCards">🃏 Cartes d'unités</button>
                    <button type="button" class="dropdown-item" id="btnExportModal">📋 Texte, forum, JSON ou code</button>
                </div>
            </div>

            <button type="button" class="btn btn-account" id="btnAuthTrigger" title="Se connecter ou créer un compte" aria-label="Connexion">👤 <span class="btn-label">Connexion</span></button>

            <div class="nav-dropdown hidden" id="ddAccount">
                <button type="button" class="btn btn-account nav-dropdown-toggle" aria-expanded="false" aria-label="Mon compte">
                    👤 <span id="accountUsernameLabel">Compte</span> <span class="caret">▾</span>
                </button>
                <div class="nav-dropdown-menu nav-dropdown-right" role="menu">
                    <div class="account-menu-header">
                        <strong id="accountMenuName"></strong>
                        <small id="accountMenuEmail"></small>
                    </div>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item" id="btnAccountSettings">⚙️ Mon compte &amp; sécurité</button>
                    <a class="dropdown-item hidden" id="linkSiteAdmin" href="gestion.php" style="text-decoration:none">🛠️ Gérer le site</a>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item dropdown-item-danger" id="btnAccountLogout">🚪 Déconnexion</button>
                </div>
            </div>
        </div>
    </header>

    <!-- MOBILE COMPACT SUMMARY BAR (visible uniquement sur téléphone) -->
    <div class="mobile-summary-bar" id="mobileSummaryBar">
        <button type="button" class="mobile-config-toggle" id="btnToggleMobileConfig" aria-expanded="false">
            <span class="mobile-army-pill" id="mobileArmySummary">🦅 L'Empire • V6</span>
            <span class="mobile-pts-pill" id="mobilePtsSummary">0 / 2 000 pts</span>
            <span class="mobile-caret">⚙️ ▾</span>
        </button>
    </div>

    <!-- ROSTER CONFIGURATION BAR -->
    <section class="config-bar" id="configBar" aria-label="Réglages de la liste">
        <div class="config-group edition-picker-group">
            <label for="editionSelect">Version / Règles</label>
            <div class="edition-picker-row">
                <select id="editionSelect">
                    <?php foreach ($editions as $ed): ?>
                        <option value="<?= htmlspecialchars($ed['id'], ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($ed['name'] . ' (' . $ed['years'] . ')', ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-sm btn-ghost" id="btnConfigRules" title="Adapter / personnaliser les règles de cette version">⚙️ Règles</button>
            </div>
        </div>

        <div class="config-group army-picker-group">
            <label for="armySelect" id="armySelectLabel">Armée officielle</label>
            <div class="army-picker-row">
                <select id="armySelect">
                    <optgroup label="Livres d'Armée Officiels">
                        <?php foreach ($armies as $a): if (!empty($a['is_special_army'])) continue; ?>
                            <option value="<?= htmlspecialchars($a['id'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($a['emblem'] . ' ' . $a['name'] . ' (' . $a['year'] . ')', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Armées Spéciales &amp; Campagnes">
                        <?php foreach ($armies as $a): if (empty($a['is_special_army'])) continue; ?>
                            <option value="<?= htmlspecialchars($a['id'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($a['emblem'] . ' ' . $a['name'] . ' (' . $a['year'] . ')', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                </select>
                <label class="inline-check" id="era2003Wrapper" title="Filtrer uniquement les <?= count(array_filter($armies, fn($a) => !empty($a['era_2003']))) ?> armées publiées entre 2000 et 2003">
                    <input type="checkbox" id="filterEra2003">
                    <span>2000–03</span>
                </label>
            </div>
        </div>

        <div class="config-group">
            <label for="rosterNameInput">Nom de la liste</label>
            <input type="text" id="rosterNameInput" value="Ost de l'Empire" placeholder="Nom de votre armée...">
        </div>

        <div class="config-group">
            <label for="modeSelect">Mode de jeu</label>
            <select id="modeSelect">
                <option value="standard">Bataille Standard V6</option>
                <option value="border_patrol">Patrouille Frontalière (500 pts)</option>
                <option value="narrative">Jeu Libre / Narratif</option>
            </select>
        </div>

        <div class="config-group points-group">
            <label for="pointsLimitInput">Budget (pts)</label>
            <div class="points-input-row">
                <input type="number" id="pointsLimitInput" value="2000" min="100" max="10000" step="50">
                <div class="preset-btns" id="presetBtnsContainer">
                    <button type="button" class="preset-btn" data-pts="500" data-mode="border_patrol">500</button>
                    <button type="button" class="preset-btn" data-pts="1000" data-mode="standard">1000</button>
                    <button type="button" class="preset-btn" data-pts="1500" data-mode="standard">1500</button>
                    <button type="button" class="preset-btn active" data-pts="2000" data-mode="standard">2000</button>
                    <button type="button" class="preset-btn" data-pts="3000" data-mode="standard">3000</button>
                </div>
            </div>
        </div>

        <div class="config-group chaos-group hidden" id="chaosFactionGroup">
            <label for="chaosFactionSelect">Général Chaos (Base)</label>
            <select id="chaosFactionSelect">
                <option value="mortal">Mortel (Hordes)</option>
                <option value="beast">Homme-Bête (Bêtes)</option>
                <option value="daemon">Démon (Légions)</option>
            </select>
        </div>

        <div class="config-group toggles-group">
            <label>Options</label>
            <div class="toggles-row">
                <label class="inline-check" title="Autoriser les Personnages Spéciaux / Héros Épiques nommés">
                    <input type="checkbox" id="allowSpecialChars">
                    <span id="specialCharsLabel">Perso. Spéciaux</span>
                </label>
            </div>
        </div>
    </section>

    <!-- LIVE FORCE ORGANIZATION RIBBON -->
    <section class="org-ribbon" id="orgRibbon" aria-label="Points et schéma d'armée">
        <div class="org-points">
            <div class="org-points-numbers">
                <span id="totalPointsDisplay" class="big-pts">0</span>
                <span class="pts-slash">/</span>
                <span id="limitPointsDisplay">2 000</span>
                <span class="pts-unit">pts</span>
                <span id="remainingPointsBadge" class="remaining-badge">2 000 restants</span>
            </div>
            <div class="pts-bar-track">
                <div class="pts-bar-fill" id="pointsBarFill" style="width: 0%"></div>
            </div>
        </div>

        <div class="org-slots" id="orgSlots" role="group" aria-label="Schéma d'armée" tabindex="0">
            <!-- Rempli dynamiquement selon la version (V6/V7 slots, V8/TOW %, 40K FOC, 40K V10) -->
        </div>

        <div class="org-magic" id="orgMagic">
            <div class="magic-pill" id="pillCastDice" title="Dés de Pouvoir par phase de magie">⚡ <strong id="castingDiceVal">2</strong>D Pouv.</div>
            <div class="magic-pill" id="pillDispelDice" title="Dés de Dissipation par phase de magie">🛡️ <strong id="dispelDiceVal">2</strong>D Diss.</div>
            <div class="magic-pill" id="pillUnitStrength" title="Puissance d'Unité totale estimée">🚩 PU <strong id="totalPuVal">0</strong></div>
            <div class="magic-pill" title="Nombre total de figurines">🪖 <strong id="totalModelsVal">0</strong> figs</div>
        </div>

        <div class="org-status">
            <span id="customRulesIndicator" class="mini-tag warn hidden" title="Règles personnalisées actives sur cette version">⚙️ Perso</span>
            <button type="button" id="validationBadge" class="status-badge status-warn" title="Voir le détail dans la liste">Liste vide</button>
        </div>
    </section>

    <!-- MAIN 3-COLUMN WORKSPACE (Tabs sur téléphone) -->
    <main class="workspace">
        <!-- LEFT PANEL: OFFICIAL ARMY CATALOGUE -->
        <aside class="panel catalog-panel" aria-label="Catalogue" data-panel="catalog">
            <div class="panel-header">
                <div>
                    <h2 id="catalogArmyTitle">L'Empire</h2>
                    <small id="catalogArmyBook">Livre d'Armée V6</small>
                </div>
                <button type="button" class="btn-icon" id="btnToggleArmyRules" title="Afficher / masquer les règles spéciales de l'armée" aria-label="Règles spéciales de l'armée">📜</button>
            </div>

            <div class="army-rules-box hidden" id="armyRulesBox"></div>

            <div class="catalog-controls">
                <input type="search" id="catalogSearch" placeholder="Rechercher une unité..." aria-label="Rechercher une unité">
                <div class="cat-tabs" id="catalogTabs">
                    <!-- Rempli dynamiquement (WFB ou 40K) -->
                </div>
            </div>

            <div class="catalog-list" id="catalogList">
                <div class="empty-state">Chargement du catalogue...</div>
            </div>
        </aside>

        <!-- CENTER PANEL: CURRENT ARMY ROSTER & LIVE VALIDATION -->
        <section class="panel roster-panel" aria-label="Ma liste" data-panel="roster">
            <div class="panel-header">
                <div>
                    <h2>Composition de l'Armée</h2>
                    <small id="rosterFormatHint">Schéma officiel</small>
                </div>
                <div class="roster-header-stats">
                    <button type="button" class="btn btn-sm btn-gold" id="btnOpenGameMode" title="Suivre la partie : pertes, mission et score">▶ Jouer</button>
                    <button type="button" class="btn btn-sm btn-ghost" id="btnCheckCollection" title="Voir les figurines qui me manquent pour cette liste">🎨 Figurines</button>
                    <button type="button" class="btn btn-sm btn-ghost" id="btnToggleNotes" title="Afficher / masquer les notes tactiques">📝 Notes</button>
                    <button type="button" class="btn btn-sm btn-danger-outline" id="btnNewRoster" title="Vider la liste actuelle">🗑️ Vider</button>
                    <span id="rosterHeaderStats"></span>
                </div>
            </div>

            <div class="notes-box hidden" id="rosterNotesBox">
                <label for="rosterNotesInput">Notes tactiques &amp; Plan de déploiement (inclus dans la Fiche PDF)</label>
                <textarea id="rosterNotesInput" rows="3" placeholder="Ex : Flanc gauche tenu par la cavalerie / Terminators en Frappe en Profondeur..."></textarea>
            </div>

            <div class="validation-panel" id="validationPanel"></div>

            <div class="roster-sections" id="rosterSections">
                <div class="empty-roster">
                    <div class="empty-icon">⚔️</div>
                    <h3>Votre armée attend ses ordres</h3>
                    <p>Sélectionnez des unités dans le catalogue ou cliquez sur <strong>🎲 Auto</strong> pour générer une liste valide.</p>
                </div>
            </div>
        </section>

        <!-- RIGHT PANEL: DETAILED UNIT EDITOR -->
        <aside class="panel editor-panel" aria-label="Éditeur d'unité" id="editorPanel" data-panel="editor">
            <div class="panel-header">
                <div class="editor-header-left">
                    <button type="button" class="btn btn-sm btn-ghost mobile-back-btn" id="btnMobileBackToRoster">← Liste</button>
                    <div>
                        <h2 id="editorTitle">Éditeur d'Unité</h2>
                        <small id="editorSubtitle">Sélectionnez une unité dans votre liste</small>
                    </div>
                </div>
                <div id="editorTotalPts" class="editor-pts-badge hidden">0 pts</div>
            </div>

            <div class="editor-body" id="editorBody">
                <div class="empty-state">
                    <p>Cliquez sur une unité de votre liste d'armée pour modifier son effectif, ses équipements, ses options, sa magie et ses objets/reliques.</p>
                </div>
            </div>
        </aside>
    </main>

    <?= LegalInfo::footer() ?>

    <!-- MOBILE BOTTOM NAVIGATION BAR -->
    <nav class="mobile-bottom-nav" id="mobileBottomNav" aria-label="Navigation mobile">
        <button type="button" class="mobile-nav-btn" data-mobile-nav="catalog">
            <span class="mnav-icon">📖</span>
            <span class="mnav-label">Catalogue</span>
        </button>
        <button type="button" class="mobile-nav-btn active" data-mobile-nav="roster">
            <span class="mnav-icon">⚔️</span>
            <span class="mnav-label">Ma Liste</span>
            <span class="mnav-badge" id="mobileRosterCountBadge">0</span>
        </button>
        <button type="button" class="mobile-nav-btn" data-mobile-nav="editor">
            <span class="mnav-icon">🔧</span>
            <span class="mnav-label">Éditeur</span>
        </button>
        <button type="button" class="mobile-nav-btn" id="btnOpenMobileMenu">
            <span class="mnav-icon">☰</span>
            <span class="mnav-label">Outils</span>
        </button>
    </nav>
</div>

<!-- MOBILE TOOLS SHEET / DRAWER -->
<div class="mobile-drawer-backdrop hidden" id="mobileDrawerBackdrop">
    <div class="mobile-drawer" role="dialog" aria-modal="true" aria-label="Menu outils mobile">
        <div class="mobile-drawer-header">
            <h3>⚔️ Menu &amp; Outils War Creator</h3>
            <button type="button" class="btn-icon" id="btnCloseMobileDrawer" aria-label="Fermer">✕</button>
        </div>
        <div class="mobile-drawer-body">
            <div class="mobile-drawer-section">
                <div class="mobile-drawer-title">Actions rapides</div>
                <div class="mobile-drawer-grid">
                    <button type="button" class="btn btn-primary" data-drawer-trigger="btnSaveRoster">💾 Sauvegarder</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenRosters">📂 Mes Listes</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnConfigRules">⚙️ Versions &amp; Règles</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenGenerator">🎲 Armée Auto</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnExportModal">📤 Exporter</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnPrintSheet">🖨️ Fiche PDF</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenUnitCards">🃏 Cartes</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnUndo">↩️ Annuler</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnRedo">↪️ Rétablir</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenAppSettings">📲 Couleurs, appli</button>
                </div>
            </div>
            <div class="mobile-drawer-section">
                <div class="mobile-drawer-title">Outils de Bataille</div>
                <div class="mobile-drawer-grid">
                    <button type="button" class="btn btn-gold" data-drawer-trigger="btnOpenGameMode">📱 Mode partie</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenDraw">🎲 Mission, terrain</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenAnalytics">📊 Analyse</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenSimulator" data-only-game="wfb">⚔️ Simulateur</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenCombatRes" data-only-game="wfb">🛡️ Combat &amp; Moral</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenMagicAssist" data-only-game="wfb">🔮 Magie</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenDeployment" data-only-game="wfb">🗺️ Déploiement</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenVictoryPts" data-only-game="wfb">🏆 Pts Victoire</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenScore40k" data-only-game="w40k">🏆 Score</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenJournal">📓 Journal</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenWar">🏰 Campagnes</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenCollection">🎨 Collection</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenCompare">🆚 Comparer</button>
                </div>
            </div>
            <div class="mobile-drawer-section">
                <div class="mobile-drawer-title">Codex &amp; Références</div>
                <div class="mobile-drawer-grid">
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenGrimoire"><span data-only-game="wfb">📖 Grimoire</span><span data-only-game="w40k">🧠 Pouvoirs psychiques</span></button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenMagicLib"><span data-only-game="wfb">✨ Objets magiques</span><span data-only-game="w40k">✨ Améliorations / Reliques</span></button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenBestiary">🔎 Bestiaire</button>
                    <button type="button" class="btn btn-ghost" data-drawer-trigger="btnOpenReference" data-only-game="wfb">⚖️ Tables</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL BACKDROP -->
<div class="modal-backdrop hidden" id="modalBackdrop">
    <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <div class="modal-header">
            <h3 id="modalTitle">Titre</h3>
            <button type="button" class="btn-icon modal-close" id="btnCloseModal" aria-label="Fermer">✕</button>
        </div>
        <div class="modal-body" id="modalBody" tabindex="0"></div>
    </div>
</div>

<!-- TOAST NOTIFICATION -->
<div class="toast-container" id="toastContainer" role="status"></div>

<!-- HIDDEN FORM FOR PRINTABLE SHEET -->
<form id="printForm" action="print.php" method="POST" target="_blank" class="hidden">
    <input type="hidden" name="payload" id="printPayloadInput">
</form>

<script type="module" src="assets/js/app.js?v=9.6"></script>
</body>
</html>
