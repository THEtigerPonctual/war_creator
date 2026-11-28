<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/CostCalculator.php';
require_once dirname(__DIR__) . '/src/V6Validator.php';
require_once dirname(__DIR__) . '/src/RosterStore.php';

use WarCreator\Repository;
use WarCreator\CostCalculator;
use WarCreator\V6Validator;
use WarCreator\RosterStore;

$repo = new Repository();
$calculator = new CostCalculator($repo);
$validator = new V6Validator($repo, $calculator);
$store = new RosterStore();

$roster = null;
$error = null;

try {
    if (!empty($_POST['payload'])) {
        $decoded = json_decode((string)$_POST['payload'], true);
        if (is_array($decoded)) {
            $roster = $decoded;
        }
    } elseif (!empty($_GET['id'])) {
        $roster = $store->loadRoster((string)$_GET['id']);
    }

    if ($roster === null) {
        throw new RuntimeException("Aucune liste d'armée fournie pour l'impression.");
    }

    $army = $repo->getArmy((string)($roster['army_id'] ?? ''));
    $eval = $validator->validate($army, $roster);
    $loresById = [];
    foreach ($repo->getRules()['lores_of_magic'] ?? [] as $l) {
        $loresById[$l['id']] = $l;
        $loresById[$l['name']] = $l;
    }
} catch (\Throwable $e) {
    $error = $e->getMessage();
}

$slotOrder = [
    'lord' => 'Seigneurs',
    'hero' => 'Héros',
    'core' => 'Unités de Base',
    'special' => 'Unités Spéciales',
    'rare' => 'Unités Rares',
];

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $error ? 'Erreur' : h(($roster['name'] ?? 'Liste') . ' — Fiche d\'Armée Warhammer V6') ?></title>
    <style>
        :root {
            --ink: #1e1915;
            --muted: #5a4f43;
            --gold: #8c6620;
            --border: #c5b69a;
            --parchment: #faf6ed;
            --paper: #ffffff;
            --danger: #9e2121;
            --ok: #1f6b3a;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 24px;
            background: #2b2622;
            color: var(--ink);
            font-family: 'Georgia', 'Times New Roman', serif;
            font-size: 13px;
            line-height: 1.45;
        }
        .no-print {
            max-width: 920px;
            margin: 0 auto 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #1c1815;
            color: #efe6d5;
            padding: 12px 18px;
            border-radius: 8px;
            border: 1px solid #4a3d2d;
            font-family: system-ui, sans-serif;
        }
        .no-print button {
            background: #c89d3c;
            color: #1a140e;
            border: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: 700;
            cursor: pointer;
            margin-left: 8px;
        }
        .no-print button.secondary {
            background: #3a3129;
            color: #efe6d5;
        }
        .sheet {
            max-width: 920px;
            margin: 0 auto;
            background: var(--paper);
            padding: 28px 34px;
            border: 2px solid var(--gold);
            box-shadow: 0 12px 35px rgba(0, 0, 0, 0.45);
        }
        .sheet-header {
            border-bottom: 3px double var(--gold);
            padding-bottom: 14px;
            margin-bottom: 18px;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
        }
        .sheet-header h1 {
            margin: 0 0 4px;
            font-size: 24px;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }
        .sheet-meta { color: var(--muted); font-size: 12.5px; }
        .sheet-totals {
            text-align: right;
            background: var(--parchment);
            border: 1px solid var(--border);
            padding: 10px 14px;
            border-radius: 4px;
            min-width: 230px;
        }
        .sheet-totals .pts { font-size: 22px; font-weight: bold; color: var(--ink); }
        .badge-ok { color: var(--ok); font-weight: bold; }
        .badge-err { color: var(--danger); font-weight: bold; }
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 18px;
        }
        .summary-box {
            background: var(--parchment);
            border: 1px solid var(--border);
            padding: 8px 10px;
            border-radius: 4px;
            font-family: system-ui, sans-serif;
            font-size: 11.5px;
            word-break: break-word;
        }
        .summary-box strong { display: block; font-size: 13.5px; color: var(--ink); margin-top: 2px; }
        @media (max-width: 720px) {
            .sheet { padding: 16px; }
            .sheet-header { flex-direction: column; }
            .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        .errors-box {
            background: #fdf0f0;
            border: 1px solid #d98c8c;
            color: var(--danger);
            padding: 10px 14px;
            margin-bottom: 16px;
            font-family: system-ui, sans-serif;
            font-size: 12px;
        }
        .section-title {
            background: #231d18;
            color: #f4e4bc;
            padding: 6px 12px;
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin: 18px 0 10px;
            display: flex;
            justify-content: space-between;
        }
        .unit-card {
            border: 1px solid var(--border);
            margin-bottom: 12px;
            padding: 10px 14px;
            page-break-inside: avoid;
            background: #fffdf9;
        }
        .unit-head {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            border-bottom: 1px solid #e6dcc8;
            padding-bottom: 5px;
            margin-bottom: 7px;
        }
        .unit-name { font-size: 15px; font-weight: bold; }
        .unit-tag {
            display: inline-block;
            font-family: system-ui, sans-serif;
            font-size: 10.5px;
            padding: 1px 6px;
            border-radius: 3px;
            margin-left: 6px;
            background: #efe3c6;
            border: 1px solid #c9ab6b;
            color: #4d3710;
            font-weight: 600;
        }
        .unit-pts { font-size: 15px; font-weight: bold; white-space: nowrap; }
        table.stat-table {
            width: 100%;
            border-collapse: collapse;
            margin: 6px 0 8px;
            font-family: system-ui, sans-serif;
            font-size: 11.5px;
        }
        table.stat-table th, table.stat-table td {
            border: 1px solid #d6cab4;
            padding: 3px 6px;
            text-align: center;
        }
        table.stat-table th {
            background: #efe6d5;
            font-weight: 700;
        }
        table.stat-table td:first-child, table.stat-table th:first-child {
            text-align: left;
            width: 34%;
        }
        .unit-details {
            font-family: system-ui, sans-serif;
            font-size: 11.5px;
            color: #362e27;
        }
        .unit-details div { margin: 2px 0; }
        .magic-item-desc { color: var(--muted); font-style: italic; }
        .footer-note {
            margin-top: 22px;
            border-top: 1px solid var(--border);
            padding-top: 8px;
            font-family: system-ui, sans-serif;
            font-size: 11px;
            color: var(--muted);
            display: flex;
            justify-content: space-between;
        }
        @media print {
            body { background: #fff; padding: 0; }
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
        <span>Fiche d'armée prête — utilisez <strong>Imprimer / Enregistrer en PDF</strong> depuis votre navigateur.</span>
        <div>
            <button type="button" class="secondary" onclick="window.close()">Fermer</button>
            <button type="button" onclick="window.print()">🖨️ Imprimer / Enregistrer PDF</button>
        </div>
    </div>

    <div class="sheet">
        <div class="sheet-header">
            <div>
                <h1><?= h(trim((string)($roster['name'] ?? '')) ?: ('Armée ' . $army['name'])) ?></h1>
                <div class="sheet-meta">
                    <strong><?= h($army['name']) ?></strong> — <?= h($army['book']) ?><br>
                    Format : <?= h($eval['limits']['label']) ?> • Warhammer Fantasy Battles 6<sup>e</sup> édition (V6)
                </div>
            </div>
            <div class="sheet-totals">
                <div class="pts"><?= (int)$eval['total_points'] ?> / <?= (int)$eval['limits']['points_limit'] ?> pts</div>
                <div><?= (int)$eval['total_models'] ?> figurines • <?= (int)$eval['unit_count'] ?> unité(s)</div>
                <div class="<?= $eval['valid'] ? 'badge-ok' : 'badge-err' ?>">
                    <?= $eval['valid'] ? '✓ Liste Conforme V6' : '✗ ' . count($eval['errors']) . ' erreur(s) V6' ?>
                </div>
            </div>
        </div>

        <div class="summary-grid">
            <div class="summary-box">
                Personnages / Seigneurs
                <strong><?= (int)$eval['slots']['characters_total'] ?> / <?= (int)$eval['limits']['max_characters'] ?> (Seign. <?= (int)$eval['slots']['lords'] ?>/<?= (int)$eval['limits']['max_lords'] ?>)</strong>
            </div>
            <div class="summary-box">
                Troupes (Base / Spé. / Rare)
                <strong>Base <?= (int)$eval['slots']['core_counted'] ?>/<?= (int)$eval['limits']['min_core'] ?>+ • Spé <?= (int)$eval['slots']['special'] ?>/<?= (int)$eval['limits']['max_special'] ?> • Rare <?= (int)$eval['slots']['rare'] ?>/<?= (int)$eval['limits']['max_rare'] ?></strong>
            </div>
            <div class="summary-box">
                Dés de Pouvoir
                <strong><?= !empty($eval['magic_summary']['is_khemri_incantations']) ? 'Incantations (auto)' : ((int)$eval['magic_summary']['total_casting_dice'] . ' Dés') ?></strong>
            </div>
            <div class="summary-box">
                Dés de Dissipation
                <strong><?= (int)$eval['magic_summary']['total_dispel_dice'] ?> Dés</strong>
            </div>
        </div>

        <?php if (!empty($eval['errors'])): ?>
            <div class="errors-box">
                <strong>Erreurs de validation V6 :</strong>
                <ul style="margin:4px 0 0 18px;padding:0;">
                    <?php foreach ($eval['errors'] as $err): ?>
                        <li><?= h($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty(trim((string)($roster['notes'] ?? '')))): ?>
            <div style="background:#faf6ed;border:1px solid #c5b69a;border-left:4px solid #8c6620;padding:8px 12px;margin-bottom:14px;font-family:system-ui,sans-serif;font-size:12px;">
                <strong>Notes tactiques & Plan de déploiement :</strong><br>
                <?= nl2br(h(trim((string)$roster['notes']))) ?>
            </div>
        <?php endif; ?>

        <?php
        $bySlot = ['lord' => [], 'hero' => [], 'core' => [], 'special' => [], 'rare' => []];
        foreach ($eval['entries'] as $e) {
            $bySlot[$e['slot']][] = $e;
        }
        ?>

        <?php foreach ($slotOrder as $slotKey => $slotLabel): ?>
            <?php if (empty($bySlot[$slotKey])) continue; ?>
            <div class="section-title">
                <span><?= h($slotLabel) ?></span>
                <span><?= (int)($eval['category_points'][$slotKey] ?? 0) ?> pts</span>
            </div>

            <?php foreach ($bySlot[$slotKey] as $e): ?>
                <div class="unit-card">
                    <div class="unit-head">
                        <div>
                            <span class="unit-name">
                                <?= $e['variable_size'] ? ((int)$e['size'] . '× ') : '' ?>
                                <?= h($e['custom_name'] !== '' ? "{$e['custom_name']} ({$e['name']})" : $e['name']) ?>
                            </span>
                            <?php if ($e['is_general']): ?><span class="unit-tag">GÉNÉRAL</span><?php endif; ?>
                            <?php if ($e['is_bsb']): ?><span class="unit-tag">GRANDE BANNIÈRE</span><?php endif; ?>
                            <?php if ($e['wizard_level'] > 0): ?>
                                <span class="unit-tag">Sorcier Niv. <?= (int)$e['wizard_level'] ?><?= $e['lore'] !== '' ? ' • ' . h($e['lore']) : '' ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="unit-pts"><?= (int)$e['costs']['total'] ?> pts</div>
                    </div>

                    <?php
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
                    ?>
                    <?php if (!empty($allProfiles)): ?>
                        <table class="stat-table">
                            <thead>
                                <tr>
                                    <th>Profil</th><th>M</th><th>CC</th><th>CT</th><th>F</th><th>E</th><th>PV</th><th>I</th><th>A</th><th>Cd</th><th>Svg</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allProfiles as $p): ?>
                                    <tr>
                                        <td><strong><?= h($p['name'] ?? '') ?></strong></td>
                                        <td><?= h($p['M'] ?? '-') ?></td>
                                        <td><?= h($p['CC'] ?? '-') ?></td>
                                        <td><?= h($p['CT'] ?? '-') ?></td>
                                        <td><?= h($p['F'] ?? '-') ?></td>
                                        <td><?= h($p['E'] ?? '-') ?></td>
                                        <td><?= h($p['PV'] ?? '-') ?></td>
                                        <td><?= h($p['I'] ?? '-') ?></td>
                                        <td><?= h($p['A'] ?? '-') ?></td>
                                        <td><?= h($p['Cd'] ?? '-') ?></td>
                                        <td><?= h(($p['Svg'] ?: '-') . ($p['Inv'] ? ' / ' . $p['Inv'] . 'i' : '')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                    <div class="unit-details">
                        <?php if (!empty($e['default_equipment'])): ?>
                            <div><strong>Équipement de base :</strong> <?= h(implode(', ', $e['default_equipment'])) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($e['resolved_options'])): ?>
                            <div><strong>Options :</strong> <?= h(implode(', ', array_map(fn($o) => "{$o['name']} (+{$o['cost']} pts)", $e['resolved_options']))) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($e['resolved_command'])): ?>
                            <div><strong>État-major :</strong> <?= h(implode(', ', array_map(fn($c) => "{$c['name']} (+{$c['cost']} pts)", $e['resolved_command']))) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($e['resolved_mount'])): ?>
                            <div><strong>Monture :</strong> <?= h($e['resolved_mount']['name']) ?> (+<?= (int)$e['resolved_mount']['cost'] ?> pts)</div>
                        <?php endif; ?>
                        <?php if (!empty($e['resolved_magic_items'])): ?>
                            <div>
                                <strong>Objets Magiques :</strong>
                                <?php foreach ($e['resolved_magic_items'] as $idx => $mi): ?>
                                    <?= $idx > 0 ? ' ; ' : '' ?>
                                    <strong><?= h($mi['name']) ?></strong> (<?= (int)$mi['cost'] ?> pts)<?php if (!empty($mi['description'])): ?> <span class="magic-item-desc">— <?= h(mb_strimwidth($mi['description'], 0, 140, '…')) ?></span><?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($e['rules'])): ?>
                            <div><strong>Règles spéciales :</strong> <?= h(implode(', ', array_map(fn($r) => $r['name'], array_slice($e['rules'], 0, 8)))) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <div class="footer-note">
            <span>Généré par War Creator — Warhammer Fantasy Battles 6e édition (2000–2006)</span>
            <span>Date : <?= date('d/m/Y H:i') ?></span>
        </div>
    </div>
<?php endif; ?>
</body>
</html>
