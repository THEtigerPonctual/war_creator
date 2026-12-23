<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Auth.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/CostCalculator.php';
require_once dirname(__DIR__) . '/src/V6Validator.php';
require_once dirname(__DIR__) . '/src/RulesEngine.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/RosterInput.php';
require_once dirname(__DIR__) . '/src/RosterStore.php';
require_once dirname(__DIR__) . '/src/Analytics.php';

use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Auth;
use WarCreator\Repository;
use WarCreator\CostCalculator;
use WarCreator\V6Validator;
use WarCreator\RulesEngine;
use WarCreator\Http;
use WarCreator\RosterInput;
use WarCreator\RosterStore;
use WarCreator\Analytics;

Http::sendPageHeaders();
header('X-Robots-Tag: noindex');

$config = new Config();
$db = new Database($config);
$auth = new Auth($db);
$repo = new Repository(null, $db);
$calculator = new CostCalculator($repo);
$v6Validator = new V6Validator($repo, $calculator);
$validator = new RulesEngine($repo, $calculator, $v6Validator);
$store = new RosterStore($db);
$analyticsEngine = new Analytics();

$roster = null;
$error = null;
$army = null;
$eval = null;
$analytics = null;
$usedLores = [];
$armyRules = [];

try {
    if (!empty($_POST['payload'])) {
        $decoded = json_decode((string)$_POST['payload'], true);
        if (is_array($decoded)) {
            $roster = RosterInput::roster($decoded);
        }
    } elseif (!empty($_GET['id'])) {
        $auth->startSession();
        $roster = $store->loadRoster((string)$_GET['id'], $auth->currentUser()['id'] ?? null);
    }

    if ($roster === null) {
        throw new RuntimeException("Aucune liste d'armée fournie pour l'impression.");
    }

    $army = $repo->getArmy((string)($roster['army_id'] ?? ''));
    $eval = $validator->validate($army, $roster);
    $analytics = $analyticsEngine->analyze($army, $eval);

    $armyRules = !empty($army['special_rules']) ? $army['special_rules'] : ($army['army_rules'] ?? []);

    $sys = (string)($army['game_system'] ?? 'wfb');
    $loresByName = [];
    foreach ($repo->getRules($sys)['lores_of_magic'] ?? [] as $l) {
        $loresByName[$l['name']] = $l;
    }
    foreach ($eval['entries'] as $e) {
        if (!empty($e['lore']) && isset($loresByName[$e['lore']])) {
            $usedLores[$e['lore']] = $loresByName[$e['lore']];
        }
    }
} catch (\Throwable $e) {
    $error = Http::publicMessage($e);
}

$is40kPrint = (($army['game_system'] ?? ($eval['game_system'] ?? 'wfb')) === 'w40k');
$isV10Print = ($eval['profile_format'] ?? '') === '40k_v10';
$slotOrder = $is40kPrint ? [
    'hq' => ['label' => 'QG / Personnages', 'is_char' => true, 'color' => '#9e2121'],
    'troops' => ['label' => 'Troupes / Ligne', 'is_char' => false, 'color' => '#1f6b3a'],
    'elites' => ['label' => 'Élite', 'is_char' => false, 'color' => '#1f568c'],
    'fast_attack' => ['label' => 'Attaque Rapide', 'is_char' => false, 'color' => '#b05e1a'],
    'heavy_support' => ['label' => 'Soutien Lourd', 'is_char' => false, 'color' => '#66308a'],
    'transport' => ['label' => 'Transports Assignés', 'is_char' => false, 'color' => '#475569'],
] : [
    'lord' => ['label' => 'Seigneurs', 'is_char' => true, 'color' => '#9e2121'],
    'hero' => ['label' => 'Héros', 'is_char' => true, 'color' => '#b05e1a'],
    'core' => ['label' => 'Unités de Base', 'is_char' => false, 'color' => '#1f6b3a'],
    'special' => ['label' => 'Unités Spéciales', 'is_char' => false, 'color' => '#1f568c'],
    'rare' => ['label' => 'Unités Rares', 'is_char' => false, 'color' => '#66308a'],
];

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function formatSlotWeightTag(string $slot, array $weights): string
{
    $keys = array_keys(array_filter($weights, fn($v) => (float)$v > 0));
    if (count($keys) === 0 && in_array($slot, ['lord', 'hero'], true)) {
        return 'Hors quota Perso.';
    }
    $lords = (float)($weights['lord'] ?? 0);
    $heroes = (float)($weights['hero'] ?? 0);
    $special = (float)($weights['special'] ?? 0);
    $rare = (float)($weights['rare'] ?? 0);
    $is2for1 = in_array(0.5, array_map('floatval', $weights), true);
    if ($is2for1) {
        return '2 pour 1 choix';
    }
    $hasExtra = count($keys) > 1 || $lords > 1 || $heroes > 1 || $rare > 1 || $special > 1;
    if (!$hasExtra) {
        return '';
    }
    $parts = [];
    if ($lords > 0) $parts[] = $lords . ' Seign.';
    if ($heroes > 0) $parts[] = $heroes . ' Héros';
    if ($special > 0) $parts[] = $special . ' Spé.';
    if ($rare > 0) $parts[] = $rare . ' Rare';
    return implode(' + ', $parts);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <link rel="icon" type="image/png" href="assets/img/logo-128.png">
    <title><?= $error ? 'Erreur' : h(($roster['name'] ?? 'Liste') . ' — Fiche d\'Armée War Creator') ?></title>
    <style>
        :root {
            --ink: #1a1612;
            --muted: #52473c;
            --gold: #8c6620;
            --border: #c9bca5;
            --border-light: #e5dccb;
            --parchment: #f8f4ea;
            --paper: #ffffff;
            --danger: #9e2121;
            --ok: #1f6b3a;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 20px;
            background: #24201c;
            color: var(--ink);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            font-size: 12.5px;
            line-height: 1.42;
        }
        .no-print {
            max-width: 960px;
            margin: 0 auto 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            background: #171411;
            color: #efe6d5;
            padding: 11px 16px;
            border-radius: 8px;
            border: 1px solid #4d3f2e;
        }
        .toolbar-toggles {
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
            font-size: 12px;
        }
        .toolbar-toggles label {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
            user-select: none;
        }
        .toolbar-toggles input { accent-color: #d4a84f; cursor: pointer; }
        .no-print button {
            background: #d4a84f;
            color: #1a140e;
            border: none;
            padding: 7px 14px;
            border-radius: 6px;
            font-weight: 700;
            font-size: 12.5px;
            cursor: pointer;
            margin-left: 6px;
        }
        .no-print button.secondary {
            background: #362e26;
            color: #efe6d5;
        }

        .sheet {
            max-width: 960px;
            margin: 0 auto;
            background: var(--paper);
            padding: 24px 30px;
            border: 2px solid var(--gold);
            box-shadow: 0 14px 38px rgba(0, 0, 0, 0.45);
        }
        .sheet-header {
            border-bottom: 3px double var(--gold);
            padding-bottom: 12px;
            margin-bottom: 14px;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
        }
        .sheet-header h1 {
            margin: 0 0 4px;
            font-family: 'Georgia', 'Times New Roman', serif;
            font-size: 22px;
            letter-spacing: 0.4px;
            text-transform: uppercase;
            color: #16120e;
        }
        .sheet-meta { color: var(--muted); font-size: 12px; }
        .sheet-totals {
            text-align: right;
            background: var(--parchment);
            border: 1px solid var(--border);
            border-right: 4px solid var(--gold);
            padding: 9px 14px;
            border-radius: 4px;
            min-width: 260px;
        }
        .sheet-totals .pts {
            font-family: 'Georgia', serif;
            font-size: 21px;
            font-weight: 700;
            color: var(--ink);
            line-height: 1.15;
        }
        .sheet-totals .counts {
            margin-top: 3px;
            font-size: 11.5px;
            color: var(--muted);
            font-weight: 600;
        }
        .badge-ok { color: var(--ok); font-weight: 700; font-size: 12px; margin-top: 3px; }
        .badge-err { color: var(--danger); font-weight: 700; font-size: 12px; margin-top: 3px; }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 9px;
            margin-bottom: 14px;
        }
        .summary-box {
            background: var(--parchment);
            border: 1px solid var(--border);
            padding: 7px 10px;
            border-radius: 4px;
            font-size: 11px;
            color: var(--muted);
        }
        .summary-box strong {
            display: block;
            font-size: 12.5px;
            color: var(--ink);
            margin-top: 2px;
        }

        .army-rules-panel {
            background: #f5f0e2;
            border: 1px solid var(--border);
            border-left: 4px solid var(--gold);
            padding: 8px 12px;
            margin-bottom: 14px;
            border-radius: 3px;
            page-break-inside: avoid;
        }
        .army-rules-panel .panel-title {
            font-size: 11.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #5e4211;
            margin-bottom: 4px;
        }
        .army-rules-panel ul {
            margin: 0;
            padding-left: 17px;
            font-size: 11.5px;
            color: #2c241d;
        }
        .army-rules-panel li { margin: 2px 0; }

        .notes-panel {
            background: #fdfaf2;
            border: 1px solid var(--border);
            border-left: 4px solid #3c5d82;
            padding: 8px 12px;
            margin-bottom: 14px;
            font-size: 11.5px;
            border-radius: 3px;
            page-break-inside: avoid;
        }
        .errors-box {
            background: #fdf0f0;
            border: 1px solid #d98c8c;
            border-left: 4px solid var(--danger);
            color: var(--danger);
            padding: 9px 13px;
            margin-bottom: 14px;
            font-size: 11.5px;
            border-radius: 3px;
        }

        .section-title {
            background: #231d18;
            color: #f6e7c3;
            padding: 6px 12px;
            font-family: 'Georgia', serif;
            font-size: 13px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.9px;
            margin: 16px 0 8px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-left: 5px solid var(--gold);
            page-break-after: avoid;
        }
        .section-title small {
            font-family: 'Segoe UI', system-ui, sans-serif;
            font-size: 11px;
            font-weight: 600;
            opacity: 0.88;
            text-transform: none;
            letter-spacing: 0;
        }

        .unit-card {
            border: 1px solid var(--border);
            border-left: 4px solid var(--gold);
            border-radius: 3px;
            margin-bottom: 10px;
            padding: 9px 12px;
            page-break-inside: avoid;
            break-inside: avoid;
            background: #ffffff;
        }
        .unit-head {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            gap: 10px;
            border-bottom: 1px solid var(--border-light);
            padding-bottom: 5px;
            margin-bottom: 7px;
        }
        .unit-title-wrap {
            display: flex;
            align-items: baseline;
            flex-wrap: wrap;
            gap: 5px;
        }
        .unit-name {
            font-family: 'Georgia', serif;
            font-size: 14.5px;
            font-weight: 700;
            color: #16120e;
        }
        .unit-tag {
            display: inline-block;
            font-size: 10px;
            padding: 1px 6px;
            border-radius: 3px;
            background: #f2e8cf;
            border: 1px solid #c9ab6b;
            color: #4d3710;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .unit-tag.tag-gen { background: #231d18; color: #f6d57a; border-color: #8c6620; }
        .unit-tag.tag-bsb { background: #fbe9e9; color: #8c1c1c; border-color: #cc7a7a; }
        .unit-tag.tag-wiz { background: #e8f0fa; color: #1d4b82; border-color: #8bb0dc; }
        .unit-tag.tag-merc { background: #fbf2dc; color: #7a4f0a; border-color: #d4a84f; }
        .unit-pts {
            font-family: 'Georgia', serif;
            font-size: 15px;
            font-weight: 700;
            white-space: nowrap;
            color: #1a1612;
        }

        table.stat-table {
            width: 100%;
            border-collapse: collapse;
            margin: 0 0 8px;
            font-size: 11.5px;
        }
        table.stat-table th, table.stat-table td {
            border: 1px solid #cfc3ae;
            padding: 3px 5px;
            text-align: center;
        }
        table.stat-table th {
            background: #eee5d3;
            font-weight: 700;
            color: #2b231b;
            font-size: 10.5px;
            text-transform: uppercase;
        }
        table.stat-table tbody tr:nth-child(even) td {
            background: #faf7f0;
        }
        table.stat-table td:first-child, table.stat-table th:first-child {
            text-align: left;
            padding-left: 7px;
            width: 34%;
        }

        .unit-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px 16px;
            font-size: 11.5px;
            color: #2a231c;
        }
        .unit-grid.single-col {
            grid-template-columns: 1fr;
        }
        .detail-line {
            margin: 2px 0;
        }
        .detail-label {
            font-weight: 700;
            color: #4b3d2c;
        }
        .cmd-pill {
            display: inline-block;
            background: #f0ebe0;
            border: 1px solid #cfc2ab;
            border-radius: 3px;
            padding: 0 5px;
            margin: 1px 3px 1px 0;
            font-size: 11px;
            font-weight: 600;
        }
        .rule-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            margin-top: 2px;
        }
        .rule-pill {
            display: inline-block;
            background: #edf4f1;
            border: 1px solid #9ec2b3;
            color: #174936;
            border-radius: 3px;
            padding: 1px 6px;
            font-size: 10.5px;
            font-weight: 700;
        }
        .rule-details-list {
            margin: 5px 0 0;
            padding: 5px 8px;
            background: #faf8f2;
            border: 1px dashed #d8ccb8;
            border-radius: 3px;
            font-size: 10.5px;
            color: #463c32;
        }
        .rule-details-list div { margin: 2px 0; }
        .magic-item-box {
            background: #fcf8ec;
            border: 1px solid #dec996;
            border-radius: 3px;
            padding: 5px 8px;
            margin-bottom: 5px;
        }
        .magic-item-entry { margin: 2px 0; }
        .magic-item-desc { color: var(--muted); font-style: italic; font-size: 11px; }

        .lores-section {
            margin-top: 16px;
            page-break-inside: avoid;
        }
        .lore-box {
            border: 1px solid var(--border);
            background: #fcfaf5;
            padding: 8px 12px;
            margin-bottom: 8px;
            border-radius: 3px;
            page-break-inside: avoid;
        }
        .lore-box h4 {
            margin: 0 0 5px;
            font-family: 'Georgia', serif;
            font-size: 12.5px;
            color: #231d18;
            border-bottom: 1px solid var(--border-light);
            padding-bottom: 3px;
        }
        .lore-spell {
            font-size: 11px;
            margin: 2px 0;
        }

        .footer-note {
            margin-top: 18px;
            border-top: 1px solid var(--border);
            padding-top: 7px;
            font-size: 10.5px;
            color: var(--muted);
            display: flex;
            justify-content: space-between;
        }

        /* Toggle states */
        body.hide-rule-details .rule-details-list { display: none; }
        body.hide-lores .lores-section { display: none; }
        body.compact-mode .unit-card { padding: 6px 10px; margin-bottom: 7px; }
        body.compact-mode table.stat-table th, body.compact-mode table.stat-table td { padding: 2px 4px; font-size: 10.5px; }
        body.compact-mode .unit-name { font-size: 13.5px; }
        body.compact-mode .unit-grid { font-size: 10.5px; }

        @media screen and (max-width: 480px) {
            table.stat-table th, table.stat-table td { padding: 4px 1px; }
            .sheet { padding-inline: 10px !important; }
            .no-print button { min-height: 40px; margin: 0 6px 6px 0; }
        }
        @media (max-width: 720px) {
            .sheet { padding: 14px; }
            .sheet-header { flex-direction: column; }
            .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .unit-grid { grid-template-columns: 1fr; }
        }
        @media print {
            body { background: #fff; padding: 0; font-size: 11.5px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .no-print { display: none !important; }
            .sheet { border: none; box-shadow: none; padding: 0; max-width: none; }
        }
    </style>
</head>
<body>
<?php if ($error): ?>
    <div class="sheet">
        <h1>Erreur d'impression</h1>
        <p><?= h($error) ?></p>
    </div>
<?php else: ?>
    <div class="no-print">
        <div class="toolbar-toggles">
            <strong>Options de la fiche :</strong>
            <label><input type="checkbox" id="chkRuleDetails" checked> Détail des règles spéciales</label>
            <?php if (!empty($usedLores)): ?>
                <label><input type="checkbox" id="chkShowLores" checked> Sorts des Domaines utilisés</label>
            <?php endif; ?>
            <label><input type="checkbox" id="chkCompact"> Mode compact</label>
        </div>
        <div>
            <button type="button" class="secondary" id="btnClosePrint">Fermer</button>
            <button type="button" id="btnPrintNow">🖨️ Imprimer / Enregistrer PDF</button>
        </div>
    </div>

    <div class="sheet">
        <div class="sheet-header">
            <div style="display:flex;align-items:center;gap:12px;">
                <img src="assets/img/logo-128.png" alt="War Creator" style="width:52px;height:52px;border-radius:8px;border:1.5px solid #8a6421;object-fit:cover;flex-shrink:0;">
                <div>
                    <h1><?= h(trim((string)($roster['name'] ?? '')) ?: ('Armée ' . $army['name'])) ?></h1>
                    <div class="sheet-meta">
                        <strong><?= h(($army['emblem'] ?? '') . ' ' . $army['name']) ?></strong> — <?= h($army['book']) ?><br>
                        Format : <?= h($eval['limits']['label']) ?> • <?= h($eval['edition_name'] ?? 'Warhammer Battle V6') ?><?php if (!empty($roster['author_username'])): ?> • Général : <strong><?= h((string)$roster['author_username']) ?></strong><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="sheet-totals">
                <div class="pts"><?= (int)$eval['total_points'] ?> / <?= (int)$eval['limits']['points_limit'] ?> pts</div>
                <div class="counts">
                    <?= (int)$eval['character_count'] ?> personnage(s) • <?= (int)$eval['unit_count'] ?> unité(s) • <?= (int)$eval['total_models'] ?> fig(s)
                </div>
                <div class="<?= $eval['valid'] ? 'badge-ok' : 'badge-err' ?>">
                    <?= $eval['valid'] ? ('✓ Liste Conforme (' . h($eval['edition_short'] ?? 'V6') . ')') : '✗ ' . count($eval['errors']) . ' erreur(s)' ?>
                </div>
            </div>
        </div>

        <div class="summary-grid">
            <?php if (!empty($eval['ribbon_slots'])): ?>
                <div class="summary-box" style="grid-column: span 2;">
                    Schéma d'Armée (<?= h($eval['edition_name'] ?? '') ?>)
                    <strong><?= h(implode(' • ', array_map(fn($r) => $r['label'] . ' ' . $r['value'], $eval['ribbon_slots']))) ?></strong>
                </div>
            <?php else: ?>
                <div class="summary-box">
                    Personnages (Seigneurs + Héros)
                    <strong><?= (int)($eval['slots']['characters_total'] ?? 0) ?> / <?= (int)($eval['limits']['max_characters'] ?? 0) ?></strong>
                </div>
                <div class="summary-box">
                    Unités de Troupes
                    <strong>Base <?= (int)($eval['slots']['core_counted'] ?? 0) ?>/<?= (int)($eval['limits']['min_core'] ?? 0) ?>+ • Spé <?= (int)($eval['slots']['special'] ?? 0) ?>/<?= (int)($eval['limits']['max_special'] ?? 0) ?> • Rare <?= (int)($eval['slots']['rare'] ?? 0) ?>/<?= (int)($eval['limits']['max_rare'] ?? 0) ?></strong>
                </div>
            <?php endif; ?>
            <?php if (!$is40kPrint): ?>
                <div class="summary-box">
                    Phase de Magie
                    <strong>
                        <?= !empty($eval['magic_summary']['is_khemri_incantations'])
                            ? ('Incantations (auto) • ' . (int)$eval['magic_summary']['total_dispel_dice'] . 'D Dissip.')
                            : ((int)$eval['magic_summary']['total_casting_dice'] . 'D Pouvoir • ' . (int)$eval['magic_summary']['total_dispel_dice'] . 'D Dissip.') ?>
                    </strong>
                </div>
            <?php else: ?>
                <div class="summary-box">
                    Effectifs & Commandement
                    <strong><?= (int)$eval['character_count'] ?> QG/Perso. • <?= (int)$eval['unit_count'] ?> unité(s) • <?= (int)$eval['total_models'] ?> fig(s)</strong>
                </div>
            <?php endif; ?>
            <div class="summary-box">
                <?= $is40kPrint ? 'Déploiement' : "Puissance d'Unité & Déploiement" ?>
                <strong><?= $is40kPrint ? ((int)($analytics['deployment_drops'] ?? 0) . ' pose(s)') : ('PU totale : ' . (int)($analytics['total_unit_strength'] ?? 0) . ' • ' . (int)($analytics['deployment_drops'] ?? 0) . ' pose(s)') ?></strong>
            </div>
        </div>

        <?php if (!empty($armyRules)): ?>
            <div class="army-rules-panel">
                <div class="panel-title">📜 Règles Spéciales de l'Armée — <?= h($army['name']) ?></div>
                <ul>
                    <?php foreach ($armyRules as $ar): ?>
                        <li><?= h($ar) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($eval['catalog_notice'])): ?>
            <div class="notes-panel"><strong>📖 <?= h($eval['catalog_notice']) ?></strong></div>
        <?php endif; ?>

        <?php if (!empty($eval['errors'])): ?>
            <div class="errors-box">
                <strong>Erreurs de validation (<?= h($eval['edition_short'] ?? 'V6') ?>) :</strong>
                <ul style="margin:4px 0 0 18px;padding:0;">
                    <?php foreach ($eval['errors'] as $err): ?>
                        <li><?= h($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty(trim((string)($roster['notes'] ?? '')))): ?>
            <div class="notes-panel">
                <strong>📝 Notes tactiques & Plan de déploiement :</strong><br>
                <?= nl2br(h(trim((string)$roster['notes']))) ?>
            </div>
        <?php endif; ?>

        <?php
        $bySlot = ['lord' => [], 'hero' => [], 'core' => [], 'special' => [], 'rare' => []];
        foreach ($eval['entries'] as $e) {
            $bySlot[$e['slot']][] = $e;
        }
        ?>

        <?php foreach ($slotOrder as $slotKey => $slotMeta): ?>
            <?php if (empty($bySlot[$slotKey])) continue; ?>
            <?php $cnt = count($bySlot[$slotKey]); ?>
            <div class="section-title" style="border-left-color: <?= h($slotMeta['color']) ?>;">
                <span>
                    <?= h($slotMeta['label']) ?>
                    <small>(<?= $cnt ?> <?= $slotMeta['is_char'] ? ($cnt > 1 ? 'personnages' : 'personnage') : ($cnt > 1 ? 'unités' : 'unité') ?>)</small>
                </span>
                <span><?= (int)($eval['category_points'][$slotKey] ?? 0) ?> pts</span>
            </div>

            <?php foreach ($bySlot[$slotKey] as $e): ?>
                <?php
                $weightTag = formatSlotWeightTag($e['slot'], $e['slot_weights'] ?? []);
                $allProfiles = $e['profiles'] ?? [];
                foreach ($e['resolved_command'] ?? [] as $cmd) {
                    foreach ($cmd['profiles'] ?? [] as $cp) {
                        $allProfiles[] = $cp;
                    }
                }
                if (!empty($e['resolved_mount']['profiles'])) {
                    foreach ($e['resolved_mount']['profiles'] as $mp) {
                        $allProfiles[] = $mp;
                    }
                }
                $hasLeftCol = !empty($e['default_equipment']) || !empty($e['resolved_options']) || !empty($e['resolved_command']) || !empty($e['resolved_mount']);
                $hasRightCol = !empty($e['resolved_magic_items']) || !empty($e['rules']);
                ?>
                <div class="unit-card" style="border-left-color: <?= h($slotMeta['color']) ?>;">
                    <div class="unit-head">
                        <div class="unit-title-wrap">
                            <span class="unit-name">
                                <?= $e['variable_size'] ? ((int)$e['size'] . '× ') : '' ?>
                                <?= h($e['custom_name'] !== '' ? "{$e['custom_name']} ({$e['name']})" : $e['name']) ?>
                            </span>
                            <?php if ($e['is_general']): ?><span class="unit-tag tag-gen">👑 Général</span><?php endif; ?>
                            <?php if ($e['is_bsb']): ?><span class="unit-tag tag-bsb">🚩 Grande Bannière</span><?php endif; ?>
                            <?php if ($e['wizard_level'] > 0): ?>
                                <span class="unit-tag tag-wiz">✨ Sorcier Niv. <?= (int)$e['wizard_level'] ?><?= $e['lore'] !== '' ? ' • ' . h($e['lore']) : '' ?></span>
                            <?php endif; ?>
                            <?php if ($e['costs']['is_custom']): ?><span class="unit-tag">✏️ Coût saisi</span><?php endif; ?>
                            <?php if (!empty($e['is_mercenary'])): ?><span class="unit-tag tag-merc">💰 Mercenaire</span><?php endif; ?>
                            <?php if ($weightTag !== ''): ?><span class="unit-tag"><?= h($weightTag) ?></span><?php endif; ?>
                        </div>
                        <div class="unit-pts"><?= (int)$e['costs']['total'] ?> pts</div>
                    </div>

                    <?php if (!empty($allProfiles)): ?>
                        <table class="stat-table">
                            <thead>
                                <tr>
                                    <th>Profil</th><?php foreach ($isV10Print ? ['M', 'E', 'Svg', 'PV', 'Cd', 'CO'] : ['M', 'CC', 'CT', 'F', 'E', 'PV', 'I', 'A', 'Cd', 'Svg'] as $col): ?><th><?= $col ?></th><?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allProfiles as $p): ?>
                                    <tr>
                                        <td><strong><?= h($p['name'] ?? '') ?></strong></td>
                                        <?php if ($isV10Print): ?>
                                        <td><?= h($p['M_v10'] ?? '-') ?></td>
                                        <td><?= h($p['E_v10'] ?? '-') ?></td>
                                        <td><?= h(($p['Svg_v10'] ?? '-') . (!empty($p['Inv_v10']) ? ' / ' . $p['Inv_v10'] . ' Inv' : '')) ?></td>
                                        <td><?= h($p['PV_v10'] ?? '-') ?></td>
                                        <td><?= h($p['Cd_v10'] ?? '-') ?></td>
                                        <td><?= h($p['CO_v10'] ?? '-') ?></td>
                                        <?php else: ?>
                                        <td><?= h($p['M'] ?? '-') ?></td>
                                        <td><?= h($p['CC'] ?? '-') ?></td>
                                        <td><?= h($p['CT'] ?? '-') ?></td>
                                        <td><?= h($p['F'] ?? '-') ?></td>
                                        <td><?= h($p['E'] ?? '-') ?></td>
                                        <td><?= h($p['PV'] ?? '-') ?></td>
                                        <td><?= h($p['I'] ?? '-') ?></td>
                                        <td><?= h($p['A'] ?? '-') ?></td>
                                        <td><?= h($p['Cd'] ?? '-') ?></td>
                                        <td><?= h(($p['Svg'] ?: '-') . (!empty($p['Inv']) ? ' / ' . $p['Inv'] . (str_ends_with((string)$p['Inv'], '+') ? ' Inv' : '+ Inv') : '')) ?></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                    <?php if ($hasLeftCol || $hasRightCol): ?>
                        <div class="unit-grid <?= ($hasLeftCol && $hasRightCol) ? '' : 'single-col' ?>">
                            <?php if ($hasLeftCol): ?>
                                <div>
                                    <?php if (!empty($e['default_equipment'])): ?>
                                        <div class="detail-line"><span class="detail-label">Équipement de base :</span> <?= h(implode(', ', $e['default_equipment'])) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($e['resolved_options'])): ?>
                                        <div class="detail-line"><span class="detail-label">Options :</span> <?= h(implode(', ', array_map(fn($o) => $o['cost'] > 0 ? "{$o['name']} (+{$o['cost']} pts)" : $o['name'], $e['resolved_options']))) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($e['resolved_command'])): ?>
                                        <div class="detail-line">
                                            <span class="detail-label">État-major :</span>
                                            <?php foreach ($e['resolved_command'] as $c): ?>
                                                <span class="cmd-pill"><?= h($c['name']) ?><?= $c['cost'] > 0 ? ' (+' . (int)$c['cost'] . ' pts)' : ' (inclus)' ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($e['resolved_mount'])): ?>
                                        <div class="detail-line"><span class="detail-label">Monture :</span> <strong><?= h($e['resolved_mount']['name']) ?></strong> (+<?= (int)$e['resolved_mount']['cost'] ?> pts)</div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($hasRightCol): ?>
                                <div>
                                    <?php if (!empty($e['resolved_magic_items'])): ?>
                                        <div class="magic-item-box">
                                            <div class="detail-label" style="margin-bottom:2px;">✨ Objets Magiques / Runes / Pouvoirs :</div>
                                            <?php foreach ($e['resolved_magic_items'] as $mi): ?>
                                                <div class="magic-item-entry">
                                                    <strong><?= h($mi['name']) ?></strong> (<?= (int)$mi['cost'] ?> pts)<?php if (!empty($mi['description'])): ?> <span class="magic-item-desc">— <?= h($mi['description']) ?></span><?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if (!empty($e['rules'])): ?>
                                        <div class="detail-line">
                                            <span class="detail-label">Règles spéciales :</span>
                                            <div class="rule-badges">
                                                <?php foreach ($e['rules'] as $r): ?>
                                                    <span class="rule-pill"><?= h($r['name']) ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                            <?php
                                            $describedRules = array_values(array_filter($e['rules'], fn($r) => !empty(trim((string)($r['description'] ?? '')))));
                                            ?>
                                            <?php if (!empty($describedRules)): ?>
                                                <div class="rule-details-list">
                                                    <?php foreach ($describedRules as $r): ?>
                                                        <div><strong><?= h($r['name']) ?> :</strong> <?= h($r['description']) ?></div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <?php if (!empty($usedLores)): ?>
            <div class="lores-section">
                <div class="section-title" style="border-left-color: #1f568c;">
                    <span>📖 Aide-Mémoire — Domaines de Magie Utilisés</span>
                    <small><?= count($usedLores) ?> domaine(s)</small>
                </div>
                <?php foreach ($usedLores as $lore): ?>
                    <div class="lore-box">
                        <h4><?= h($lore['name']) ?></h4>
                        <?php foreach ($lore['spells'] ?? [] as $sp): ?>
                            <div class="lore-spell"><strong><?= h($sp['name']) ?> :</strong> <?= h($sp['description'] ?? '') ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="footer-note">
            <span>Généré par War Creator — <?= h($eval['edition_name'] ?? 'Warhammer Battle V6') ?></span>
            <span>Date : <?= date('d/m/Y H:i') ?></span>
        </div>
    </div>

    <script type="module" src="assets/js/print.js?v=<?= filemtime(__DIR__ . '/assets/js/print.js') ?>"></script>
<?php endif; ?>
</body>
</html>
