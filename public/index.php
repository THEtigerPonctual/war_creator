<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Repository.php';
use WarCreator\Repository;
$repo = new Repository();
$armies = $repo->getArmiesIndex();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>War Creator — Warhammer Battle V6 (2000–2006)</title>
    <link rel="stylesheet" href="assets/css/style.css?v=7.0">
</head>
<body>
<div class="app-shell">
    <!-- HEADER / TOP COMMAND BAR -->
    <header class="topbar">
        <div class="brand">
            <div class="brand-crest">⚔️</div>
            <div class="brand-text">
                <h1>WAR CREATOR <span class="edition-pill">V6 • 2000–2006</span></h1>
                <p>Créateur officiel de listes d'armée — Warhammer Fantasy Battles 6<sup>e</sup> édition</p>
            </div>
        </div>

        <div class="topbar-actions">
            <div class="btn-group-inline">
                <button type="button" class="btn btn-ghost btn-compact" id="btnUndo" title="Annuler la dernière modification (Ctrl+Z)" disabled>↩️</button>
                <button type="button" class="btn btn-ghost btn-compact" id="btnRedo" title="Rétablir (Ctrl+Y)" disabled>↪️</button>
            </div>
            <button type="button" class="btn btn-ghost" id="btnOpenGenerator" title="Générer une liste valide V6 ou charger un modèle">🎲 Armée Rapide</button>

            <div class="nav-dropdown" id="ddBattleTools">
                <button type="button" class="btn btn-ghost nav-dropdown-toggle" aria-expanded="false">⚔️ Outils Bataille <span class="caret">▾</span></button>
                <div class="nav-dropdown-menu" role="menu">
                    <button type="button" class="dropdown-item" id="btnOpenSimulator" title="Simulateur de Corps à Corps et de Tir officiel V6">⚔️ Simulateur Combat & Tir</button>
                    <button type="button" class="dropdown-item" id="btnOpenCombatRes" title="Résolveur de Résultat de Combat & Test de Moral V6 (BRB p. 73)">🛡️ Résultat Combat & Moral</button>
                    <button type="button" class="dropdown-item" id="btnOpenMagicAssist" title="Assistant Phase de Magie, Générateur de Sorts & Fiascos V6">🔮 Assistant Phase de Magie</button>
                    <button type="button" class="dropdown-item" id="btnOpenDeployment" title="Planificateur de Déploiement & Largeurs de Front (socles V6)">🗺️ Déploiement & Socles V6</button>
                    <button type="button" class="dropdown-item" id="btnOpenVictoryPts" title="Calculateur de Points de Victoire & Verdict V6 (BRB p. 198)">🏆 Points de Victoire (BRB)</button>
                    <button type="button" class="dropdown-item" id="btnOpenUnitCards" title="Cartes d'Unités de Table imprimables (sans FAQ)">🃏 Cartes d'Unités de Table</button>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item" id="btnOpenAnalytics" title="Analyse tactique, répartition et Puissance d'Unité">📊 Analyse Tactique & PU</button>
                </div>
            </div>

            <div class="nav-dropdown" id="ddCodex">
                <button type="button" class="btn btn-ghost nav-dropdown-toggle" aria-expanded="false">📚 Codex V6 <span class="caret">▾</span></button>
                <div class="nav-dropdown-menu" role="menu">
                    <button type="button" class="dropdown-item" id="btnOpenGrimoire" title="Consulter les 21 Domaines de Magie V6">📖 Grimoire (21 Domaines)</button>
                    <button type="button" class="dropdown-item" id="btnOpenMagicLib" title="Parcourir les Objets Magiques de l'armée">✨ Objets Magiques</button>
                    <button type="button" class="dropdown-item" id="btnOpenBestiary" title="Rechercher et comparer toutes les unités V6">🔎 Bestiaire & Comparateur</button>
                    <button type="button" class="dropdown-item" id="btnOpenReference" title="Tables officielles V6 (CC, F/E, Sauvegardes, Fiascos)">⚖️ Tables Officielles V6</button>
                </div>
            </div>

            <button type="button" class="btn btn-ghost" id="btnOpenRosters" title="Charger ou gérer vos listes sauvegardées">📂 Listes</button>
            <button type="button" class="btn btn-primary" id="btnSaveRoster" title="Sauvegarder la liste dans votre compte en ligne">💾 Sauvegarder</button>
            <button type="button" class="btn btn-accent" id="btnExportModal" title="Exporter en texte, BBCode ou JSON">📤 Exporter</button>
            <button type="button" class="btn btn-gold" id="btnPrintSheet" title="Ouvrir la fiche d'armée imprimable / PDF">🖨️ PDF</button>

            <button type="button" class="btn btn-account" id="btnAuthTrigger" title="Se connecter ou créer un compte">👤 Connexion</button>

            <div class="nav-dropdown hidden" id="ddAccount">
                <button type="button" class="btn btn-account nav-dropdown-toggle" aria-expanded="false">
                    👤 <span id="accountUsernameLabel">Compte</span> <span class="caret">▾</span>
                </button>
                <div class="nav-dropdown-menu nav-dropdown-right" role="menu">
                    <div class="account-menu-header">
                        <strong id="accountMenuName"></strong>
                        <small id="accountMenuEmail"></small>
                    </div>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item" id="btnAccountRosters">📂 Mes Listes (<span id="accountRosterCount">0</span>)</button>
                    <button type="button" class="dropdown-item" id="btnAccountSettings">⚙️ Mon compte &amp; sécurité</button>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item dropdown-item-danger" id="btnAccountLogout">🚪 Déconnexion</button>
                </div>
            </div>
        </div>
    </header>

    <!-- ROSTER CONFIGURATION BAR -->
    <section class="config-bar">
        <div class="config-group army-picker-group">
            <label for="armySelect">Armée officielle V6</label>
            <div class="army-picker-row">
                <select id="armySelect">
                    <optgroup label="Livres d'Armée Officiels V6">
                        <?php foreach ($armies as $a): if (!empty($a['is_special_army'])) continue; ?>
                            <option value="<?= htmlspecialchars($a['id'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($a['emblem'] . ' ' . $a['name'] . ' (' . $a['year'] . ')', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Armées Spéciales & Campagnes V6">
                        <?php foreach ($armies as $a): if (empty($a['is_special_army'])) continue; ?>
                            <option value="<?= htmlspecialchars($a['id'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($a['emblem'] . ' ' . $a['name'] . ' (' . $a['year'] . ')', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                </select>
                <label class="inline-check" title="Filtrer uniquement les 12 armées publiées entre 2000 et 2003">
                    <input type="checkbox" id="filterEra2003">
                    <span>Époque 2003</span>
                </label>
            </div>
        </div>

        <div class="config-group">
            <label for="rosterNameInput">Nom de la liste</label>
            <input type="text" id="rosterNameInput" value="Ost de l'Empire" placeholder="Nom de votre armée...">
        </div>

        <div class="config-group">
            <label for="modeSelect">Mode de jeu V6</label>
            <select id="modeSelect">
                <option value="standard">Bataille Standard V6</option>
                <option value="border_patrol">Patrouille Frontalière (500 pts)</option>
            </select>
        </div>

        <div class="config-group points-group">
            <label for="pointsLimitInput">Budget (pts)</label>
            <div class="points-input-row">
                <input type="number" id="pointsLimitInput" value="2000" min="100" max="10000" step="50">
                <div class="preset-btns">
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
            <label>Options V6</label>
            <div class="toggles-row">
                <label class="inline-check" title="Autoriser les Personnages Spéciaux nommés du Livre d'Armée">
                    <input type="checkbox" id="allowSpecialChars">
                    <span>Perso. Spéciaux</span>
                </label>
                <button type="button" class="btn btn-sm btn-danger-outline" id="btnNewRoster" title="Vider la liste actuelle">🗑️ Réinitialiser</button>
            </div>
        </div>
    </section>

    <!-- LIVE V6 FORCE ORGANIZATION RIBBON -->
    <section class="org-ribbon" id="orgRibbon">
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

        <div class="org-slots" id="orgSlots">
            <div class="slot-pill" id="slotChars" title="Total Personnages (Seigneurs + Héros réunis — un Seigneur standard compte pour 1 personnage)">
                <span class="slot-label">Perso. total</span>
                <strong class="slot-val">0 / 4</strong>
            </div>
            <div class="slot-pill" id="slotLords" title="Nombre de Seigneurs (déjà inclus dans Perso. total, ne s'additionne pas en double)">
                <span class="slot-label">dont Seign.</span>
                <strong class="slot-val">0 / 1</strong>
            </div>
            <div class="slot-pill" id="slotCore" title="Unités de Base (minimum requis)">
                <span class="slot-label">Base</span>
                <strong class="slot-val">0 / 3+</strong>
            </div>
            <div class="slot-pill" id="slotSpecial" title="Unités Spéciales (maximum autorisé)">
                <span class="slot-label">Spécial</span>
                <strong class="slot-val">0 / 4</strong>
            </div>
            <div class="slot-pill" id="slotRare" title="Unités Rares (maximum autorisé)">
                <span class="slot-label">Rare</span>
                <strong class="slot-val">0 / 2</strong>
            </div>
        </div>

        <div class="org-magic">
            <div class="magic-pill" title="Dés de Pouvoir par phase de magie">⚡ <strong id="castingDiceVal">2</strong>D Pouvoir</div>
            <div class="magic-pill" title="Dés de Dissipation par phase de magie">🛡️ <strong id="dispelDiceVal">2</strong>D Dissip.</div>
            <div class="magic-pill" title="Puissance d'Unité totale estimée">🚩 PU <strong id="totalPuVal">0</strong></div>
            <div class="magic-pill" title="Nombre total de figurines">🪖 <strong id="totalModelsVal">0</strong> figs</div>
        </div>

        <div class="org-status">
            <span id="validationBadge" class="status-badge status-warn">Liste vide</span>
        </div>
    </section>

    <!-- MAIN 3-COLUMN WORKSPACE -->
    <main class="workspace">
        <!-- LEFT PANEL: OFFICIAL ARMY CATALOGUE -->
        <aside class="panel catalog-panel">
            <div class="panel-header">
                <div>
                    <h2 id="catalogArmyTitle">L'Empire</h2>
                    <small id="catalogArmyBook">Livre d'Armée V6</small>
                </div>
                <button type="button" class="btn-icon" id="btnToggleArmyRules" title="Afficher / masquer les règles spéciales de l'armée">📜</button>
            </div>

            <div class="army-rules-box hidden" id="armyRulesBox"></div>

            <div class="catalog-controls">
                <input type="search" id="catalogSearch" placeholder="Rechercher une unité...">
                <div class="cat-tabs" id="catalogTabs">
                    <button type="button" class="cat-tab active" data-slot="all">Tous</button>
                    <button type="button" class="cat-tab" data-slot="lord">Seigneurs</button>
                    <button type="button" class="cat-tab" data-slot="hero">Héros</button>
                    <button type="button" class="cat-tab" data-slot="core">Base</button>
                    <button type="button" class="cat-tab" data-slot="special">Spécial</button>
                    <button type="button" class="cat-tab" data-slot="rare">Rare</button>
                    <button type="button" class="cat-tab" data-slot="mercenary" id="tabMercenaries">💰 Mercenaires</button>
                    <button type="button" class="cat-tab" data-slot="special_char">Perso. Spé.</button>
                </div>
            </div>

            <div class="catalog-list" id="catalogList">
                <div class="empty-state">Chargement du Livre d'Armée...</div>
            </div>
        </aside>

        <!-- CENTER PANEL: CURRENT ARMY ROSTER & LIVE VALIDATION -->
        <section class="panel roster-panel">
            <div class="panel-header">
                <div>
                    <h2>Composition de l'Armée</h2>
                    <small id="rosterFormatHint">Schéma officiel Warhammer Battle V6</small>
                </div>
                <div class="roster-header-stats">
                    <button type="button" class="btn btn-sm btn-ghost" id="btnToggleNotes" title="Afficher / masquer les notes tactiques">📝 Notes</button>
                    <span id="rosterHeaderStats"></span>
                </div>
            </div>

            <div class="notes-box hidden" id="rosterNotesBox">
                <label for="rosterNotesInput">Notes tactiques & Plan de déploiement (inclus dans la Fiche PDF)</label>
                <textarea id="rosterNotesInput" rows="3" placeholder="Ex : Flanc gauche tenu par les Chevaliers, Sorcier dans les Épéistes, Canons sur la colline centrale..."></textarea>
            </div>

            <div class="validation-panel" id="validationPanel"></div>

            <div class="roster-sections" id="rosterSections">
                <div class="empty-roster">
                    <div class="empty-icon">⚔️</div>
                    <h3>Votre ost attend ses ordres</h3>
                    <p>Sélectionnez des unités dans le Livre d'Armée à gauche ou cliquez sur <strong>🎲 Armée Rapide</strong> pour générer une liste valide V6.</p>
                </div>
            </div>
        </section>

        <!-- RIGHT PANEL: DETAILED UNIT EDITOR -->
        <aside class="panel editor-panel" id="editorPanel">
            <div class="panel-header">
                <div>
                    <h2 id="editorTitle">Éditeur d'Unité</h2>
                    <small id="editorSubtitle">Sélectionnez une unité dans votre liste</small>
                </div>
                <div id="editorTotalPts" class="editor-pts-badge hidden">0 pts</div>
            </div>

            <div class="editor-body" id="editorBody">
                <div class="empty-state">
                    <p>Cliquez sur une unité de votre liste d'armée pour modifier son effectif, ses équipements, son état-major, sa monture, son niveau de magie et ses objets magiques.</p>
                </div>
            </div>
        </aside>
    </main>
</div>

<!-- MODAL BACKDROP -->
<div class="modal-backdrop hidden" id="modalBackdrop">
    <div class="modal-dialog" role="dialog" aria-modal="true">
        <div class="modal-header">
            <h3 id="modalTitle">Titre</h3>
            <button type="button" class="btn-icon modal-close" id="btnCloseModal">✕</button>
        </div>
        <div class="modal-body" id="modalBody"></div>
    </div>
</div>

<!-- TOAST NOTIFICATION -->
<div class="toast-container" id="toastContainer"></div>

<!-- HIDDEN FORM FOR PRINTABLE SHEET -->
<form id="printForm" action="print.php" method="POST" target="_blank" class="hidden">
    <input type="hidden" name="payload" id="printPayloadInput">
</form>

<script type="module" src="assets/js/app.js?v=7.0"></script>
</body>
</html>
