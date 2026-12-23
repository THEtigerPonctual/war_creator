<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Auth.php';
require_once dirname(__DIR__) . '/src/AccountData.php';
require_once dirname(__DIR__) . '/src/Mailer.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/CostCalculator.php';
require_once dirname(__DIR__) . '/src/V6Validator.php';
require_once dirname(__DIR__) . '/src/RulesEngine.php';
require_once dirname(__DIR__) . '/src/RosterInput.php';
require_once dirname(__DIR__) . '/src/RosterStore.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/Exporter.php';
require_once dirname(__DIR__) . '/src/Analytics.php';
require_once dirname(__DIR__) . '/src/ArmyGenerator.php';
require_once dirname(__DIR__) . '/src/CombatSimulator.php';

use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Auth;
use WarCreator\Repository;
use WarCreator\CostCalculator;
use WarCreator\V6Validator;
use WarCreator\RulesEngine;
use WarCreator\RosterStore;
use WarCreator\Exporter;
use WarCreator\Analytics;
use WarCreator\ArmyGenerator;
use WarCreator\CombatSimulator;

$repo = new Repository();
$calc = new CostCalculator($repo);
$validator = new V6Validator($repo, $calc);
$exporter = new Exporter();
$analytics = new Analytics();
$generator = new ArmyGenerator($repo, $validator);
$simulator = new CombatSimulator();

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $msg): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$msg}\n";
    } else {
        $failed++;
        echo "[FAIL] {$msg}\n";
    }
}

// 1. Intégrité des 25 armées (17 officielles + 8 spéciales), 10 objets communs, 21 domaines
$index = $repo->getArmiesIndex();
assertTrue(count($index) === 25, "25 armées V6 chargées (17 Livres d'Armée + 8 Armées Spéciales)");
$rules = $repo->getRules();
assertTrue(count($rules['common_magic_items']) === 10, "10 Objets Magiques Communs V6 (VF)");
assertTrue(count($rules['lores_of_magic']) === 21, "21 Domaines de Magie V6 (8 de base + 13 d'armée, 100 % VF)");
assertTrue(str_contains($rules['lores_of_magic'][0]['spells'][0]['name'], 'Boule de Feu'), "Sort de base traduit en français (Boule de Feu)");

foreach ($index as $meta) {
    $army = $repo->getArmy($meta['id']);
    assertTrue(count($army['units']) > 0, "Armée {$meta['id']} contient " . count($army['units']) . " unités");
    $missing = 0;
    foreach ($army['units'] as $u) {
        if (empty($u['profiles']) || ($u['base_cost'] === 0 && $u['model_cost'] === 0)) {
            $missing++;
        }
    }
    assertTrue($missing === 0, "Armée {$meta['id']} : 0 unité sans coût ni profil");
}

// 2. Liste Empire 2000 pts valide + coûts exacts + dés de magie
$empire = $repo->getArmy('empire');
$empireRoster = [
    'army_id' => 'empire',
    'name' => 'Ost du Reikland',
    'mode' => 'standard',
    'points_limit' => 2000,
    'allow_special_characters' => false,
    'entries' => [
        [
            'uid' => 'c1',
            'unit_id' => 'empire_elector_count',
            'size' => 1,
            'is_general' => true,
            'options' => ['full_plate_armour', 'great_weapon'],
            'mount' => 'empire_warhorse',
            'magic_items' => ['common_talisman_of_protection']
        ],
        [
            'uid' => 'c2',
            'unit_id' => 'empire_battle_wizard',
            'size' => 1,
            'wizard_level' => 2,
            'lore' => 'Domaine du Feu',
            'magic_items' => ['common_dispel_scroll_one_use_only', 'common_dispel_scroll_one_use_only']
        ],
        [
            'uid' => 'u1',
            'unit_id' => 'empire_swordsmen',
            'size' => 20,
            'command' => ['standard_bearer', 'musician', 'duelist'],
            'magic_items' => ['common_war_banner']
        ],
        [
            'uid' => 'u2',
            'unit_id' => 'empire_spearmen',
            'size' => 20,
            'options' => ['shield'],
            'command' => ['musician']
        ],
        [
            'uid' => 'u3',
            'unit_id' => 'empire_handgunners',
            'size' => 10
        ],
        [
            'uid' => 'u4',
            'unit_id' => 'empire_great_cannon',
            'size' => 1
        ],
    ]
];
$ev = $validator->validate($empire, $empireRoster);
assertTrue($ev['valid'] === true, "Liste Empire 2000 pts valide V6 (" . implode('; ', $ev['errors']) . ")");
assertTrue($ev['entries'][0]['costs']['total'] === 128, "Coût exact Comte Électeur = 128 pts");
assertTrue($ev['entries'][1]['costs']['total'] === 145, "Coût exact Sorcier Niv.2 + 2 Parchemins = 145 pts");
assertTrue($ev['entries'][3]['costs']['total'] === 145, "Coût exact 20 Lanciers + Boucliers + Musicien = 145 pts");
assertTrue($ev['magic_summary']['total_casting_dice'] === 4 && $ev['magic_summary']['total_dispel_dice'] === 3, "Magie Empire : 4D Pouvoir / 3D Dissipation");

// 3. Règle STRICTE du Général (plus haut Commandement obligatoire !)
$wrongGenRoster = $empireRoster;
$wrongGenRoster['entries'][0]['is_general'] = false; // Elector Count Cd 9
$wrongGenRoster['entries'][1]['is_general'] = true;  // Battle Wizard Cd 7 -> INTERDIT !
$evWrongGen = $validator->validate($empire, $wrongGenRoster);
assertTrue($evWrongGen['valid'] === false && count(array_filter($evWrongGen['errors'], fn($e) => str_contains($e, 'Commandement supérieur'))) > 0, "Règle V6 stricte : le Général doit avoir le plus haut Commandement");

// 4. Règle V6 : Armure Magique interdite aux Sorciers + Objet Cabalistique interdit aux non-Sorciers
$badMagicRoster = $empireRoster;
$badMagicRoster['entries'][1]['magic_items'] = ['common_enchanted_shield']; // Wizard + Bouclier Enchanté -> INTERDIT !
$badMagicRoster['entries'][0]['magic_items'] = ['common_dispel_scroll_one_use_only']; // Comte Électeur + Parchemin -> INTERDIT !
$evBadMagic = $validator->validate($empire, $badMagicRoster);
assertTrue(count(array_filter($evBadMagic['errors'], fn($e) => str_contains($e, 'armure magique'))) > 0, "Règle V6 stricte : armure magique interdite à un Sorcier");
assertTrue(count(array_filter($evBadMagic['errors'], fn($e) => str_contains($e, 'Objet Cabalistique'))) > 0, "Règle V6 stricte : Objet Cabalistique interdit à un non-Sorcier");

// 5. Règle V6 Empire : Joueurs d'Épée exigent Comte Électeur + max 1 bannière sur troupe régulière
$empireNoElector = [
    'army_id' => 'empire',
    'points_limit' => 2000,
    'entries' => [
        ['uid' => 'h1', 'unit_id' => 'empire_captain', 'size' => 1, 'is_general' => true],
        ['uid' => 'b1', 'unit_id' => 'empire_swordsmen', 'size' => 15, 'command' => ['standard_bearer'], 'magic_items' => ['common_war_banner']],
        ['uid' => 'b2', 'unit_id' => 'empire_spearmen', 'size' => 15],
        ['uid' => 'b3', 'unit_id' => 'empire_handgunners', 'size' => 10],
        ['uid' => 's1', 'unit_id' => 'empire_0_1_greatswords', 'size' => 15],
    ]
];
$evNoEl = $validator->validate($empire, $empireNoElector);
assertTrue(count(array_filter($evNoEl['errors'], fn($e) => str_contains($e, "Joueurs d'Épée"))) > 0, "Empire V6 : Joueurs d'Épée bloqués sans Comte Électeur");
assertTrue(count(array_filter($evNoEl['errors'], fn($e) => str_contains($e, 'troupes régulières'))) > 0, "Empire V6 : bannière magique sur troupe régulière bloquée sans Comte Électeur");

// 6. Règles V6 sous 2000 pts + doublon objet magique
$badRoster = $empireRoster;
$badRoster['points_limit'] = 1500;
$badRoster['entries'][1]['magic_items'] = ['common_talisman_of_protection'];
$evBad = $validator->validate($empire, $badRoster);
assertTrue(count(array_filter($evBad['errors'], fn($e) => str_contains($e, 'Seigneurs interdits'))) > 0, "Seigneurs interdits sous 2 000 pts");
assertTrue(count(array_filter($evBad['errors'], fn($e) => str_contains($e, 'doublon'))) > 0, "Objet magique unique en doublon bloqué");

// 7. Hauts Elfes : +1 Spécial / +1 Rare + Dragon (+1 choix Héros)
$he = $repo->getArmy('high_elves');
$heLimits = $validator->getLimits(2000, 'high_elves', 'standard');
assertTrue($heLimits['max_special'] === 5 && $heLimits['max_rare'] === 3, "Hauts Elfes à 2 000 pts : 0-5 Spécial et 0-3 Rare");
$evDragon = $validator->validate($he, [
    'army_id' => 'high_elves',
    'points_limit' => 2000,
    'entries' => [
        ['uid' => 'p1', 'unit_id' => 'high_elves_prince', 'size' => 1, 'is_general' => true, 'mount' => 'dragon'],
        ['uid' => 'c1', 'unit_id' => 'high_elves_silver_helms', 'size' => 5],
        ['uid' => 'c2', 'unit_id' => 'high_elves_silver_helms', 'size' => 5],
        ['uid' => 'c3', 'unit_id' => 'high_elves_archers', 'size' => 10],
    ]
]);
assertTrue($evDragon['slots']['lords'] === 1 && $evDragon['slots']['heroes'] === 1 && $evDragon['slots']['characters_total'] === 2, "Hauts Elfes : Prince sur Dragon occupe 1 Seigneur + 1 Héros (2 choix Perso.)");

// 8. Nains (2001 & 2006) : 4 Dés de Dissipation + Règle de l'Orgueil + Règle des 3 + Canon 90 pts + Runes d'Ingénierie
$dwarfs = $repo->getArmy('dwarfs_2001');
$evDw = $validator->validate($dwarfs, ['army_id' => 'dwarfs_2001', 'points_limit' => 2000, 'entries' => []]);
assertTrue($evDw['magic_summary']['total_dispel_dice'] === 4 && $evDw['magic_summary']['total_casting_dice'] === 0, "Nains (2001) : 4 Dés de Dissipation, 0 Pouvoir");
$cleavingRune = null;
$furyRune = null;
foreach ($dwarfs['magic_items'] as $mi) {
    if ($mi['category'] === 'runes_weapons' && str_contains(strtolower($mi['name_en']), 'cleaving')) $cleavingRune = $mi['id'];
    if ($mi['category'] === 'runes_weapons' && str_contains(strtolower($mi['name_en']), 'fury')) $furyRune = $mi['id'];
}
assertTrue($cleavingRune !== null && $furyRune !== null, "Nains (2001) : sous-catégories de Runes (runes_weapons) présentes");
if ($cleavingRune && $furyRune) {
    $evPride = $validator->validate($dwarfs, [
        'army_id' => 'dwarfs_2001',
        'points_limit' => 2000,
        'entries' => [
            ['uid' => 'd1', 'unit_id' => 'dwarfs_2001_dwarf_lord', 'size' => 1, 'is_general' => true, 'magic_items' => [$cleavingRune, $furyRune]],
            ['uid' => 'd2', 'unit_id' => 'dwarfs_2001_thane', 'size' => 1, 'magic_items' => [$cleavingRune, $furyRune]],
            ['uid' => 'w1', 'unit_id' => 'dwarfs_2001_warriors', 'size' => 15],
            ['uid' => 'w2', 'unit_id' => 'dwarfs_2001_warriors', 'size' => 15],
            ['uid' => 'w3', 'unit_id' => 'dwarfs_2001_thunderers', 'size' => 10],
        ]
    ]);
    assertTrue(count(array_filter($evPride['errors'], fn($e) => str_contains($e, "Règle de l'Orgueil"))) > 0, "Nains V6 : Règle de l'Orgueil bloque deux Armes Runiques identiques");

    $evRule3 = $validator->validate($dwarfs, [
        'army_id' => 'dwarfs_2001',
        'points_limit' => 2000,
        'entries' => [
            ['uid' => 'd1', 'unit_id' => 'dwarfs_2001_dwarf_lord', 'size' => 1, 'is_general' => true, 'magic_items' => [$cleavingRune, $cleavingRune, $furyRune, $furyRune]],
            ['uid' => 'w1', 'unit_id' => 'dwarfs_2001_warriors', 'size' => 15],
            ['uid' => 'w2', 'unit_id' => 'dwarfs_2001_warriors', 'size' => 15],
            ['uid' => 'w3', 'unit_id' => 'dwarfs_2001_thunderers', 'size' => 10],
        ]
    ]);
    assertTrue(count(array_filter($evRule3['errors'], fn($e) => str_contains($e, "Règle des 3"))) > 0, "Nains V6 : Règle des 3 bloque 4 runes sur une même Arme Runique");
}

$dwarfs06 = $repo->getArmy('dwarfs_2006');
$dw06Units = $repo->getUnitsById($dwarfs06);
assertTrue($dw06Units['dwarfs_2006_cannon']['base_cost'] === 90 && $dw06Units['dwarfs_2006_cannon']['model_cost'] === 0, "Nains (2006) : Canon = 90 pts exact (sans double coût Ingénieur)");
assertTrue(count($dw06Units['dwarfs_2006_dwarf_lord']['option_groups']) >= 3, "Nains (2006) : Seigneur Nain possède toutes ses options d'armes/armures/tir");

// 9. Rois des Tombes : coûts exacts personnages (sans double facturation Char/Arche) + Hiérophante obligatoire
$tk = $repo->getArmy('tomb_kings');
$tkUnits = $repo->getUnitsById($tk);
assertTrue(
    $tkUnits['tomb_kings_tomb_king']['base_cost'] === 170 && $tkUnits['tomb_kings_tomb_king']['model_cost'] === 0 &&
    $tkUnits['tomb_kings_tomb_prince']['base_cost'] === 100 && $tkUnits['tomb_kings_tomb_prince']['model_cost'] === 0 &&
    $tkUnits['tomb_kings_liche_high_priest']['base_cost'] === 245 && $tkUnits['tomb_kings_liche_high_priest']['model_cost'] === 0 &&
    $tkUnits['tomb_kings_liche_priest']['base_cost'] === 115 && $tkUnits['tomb_kings_liche_priest']['model_cost'] === 0 &&
    $tkUnits['tomb_kings_bone_giant']['base_cost'] === 220,
    "Rois des Tombes : coûts exacts Roi(170), Prince(100), Grand Prêtre(245), Prêtre(115), Géant d'Os(220)"
);
$evTk = $validator->validate($tk, [
    'army_id' => 'tomb_kings',
    'points_limit' => 2000,
    'entries' => [
        ['uid' => 'tk1', 'unit_id' => 'tomb_kings_tomb_king', 'size' => 1, 'is_general' => true],
        ['uid' => 'tk2', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 16],
        ['uid' => 'tk3', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 16],
        ['uid' => 'tk4', 'unit_id' => 'tomb_kings_chariots', 'size' => 3],
    ]
]);
assertTrue($evTk['valid'] === false && count(array_filter($evTk['errors'], fn($e) => str_contains($e, 'Hiérophante'))) > 0, "Rois des Tombes : Hiérophante obligatoire détecté");

// 9b. Comtes Vampires : 33 Pouvoirs de Lignée (LA 2001), Anneau des Carstein, Arc Aspic, Bannière Infernale, Drakenhof 50 pts + conflit lignées
$vc = $repo->getArmy('vampire_counts');
$blPowers = array_values(array_filter($vc['magic_items'], fn($m) => $m['category'] === 'bloodlines'));
assertTrue(count($blPowers) === 33, "Comtes Vampires : 33 Pouvoirs de Lignée officiels LA 2001 chargés");
$vcItemsById = $repo->getMagicItemsForArmy($vc);
assertTrue(
    isset($vcItemsById['vampire_counts_talismans_the_carstein_ring']) && $vcItemsById['vampire_counts_talismans_the_carstein_ring']['cost'] === 100 &&
    isset($vcItemsById['vampire_counts_weapons_asp_bow']) && $vcItemsById['vampire_counts_weapons_asp_bow']['cost'] === 30 &&
    isset($vcItemsById['vampire_counts_banners_hell_banner']) && $vcItemsById['vampire_counts_banners_hell_banner']['cost'] === 65 &&
    isset($vcItemsById['vampire_counts_banners_drakenhof_banner']) && $vcItemsById['vampire_counts_banners_drakenhof_banner']['cost'] === 50,
    "Comtes Vampires (LA 2001) : Anneau des Carstein (100), Arc Aspic (30), Bannière Infernale (65), Drakenhof (50)"
);
$bdPower = array_values(array_filter($blPowers, fn($m) => str_contains($m['name'], 'Dragon de Sang')))[0]['id'] ?? null;
$vcPower = array_values(array_filter($blPowers, fn($m) => str_contains($m['name'], 'Von Carstein')))[0]['id'] ?? null;
if ($bdPower && $vcPower) {
    $evBl = $validator->validate($vc, [
        'army_id' => 'vampire_counts',
        'points_limit' => 2000,
        'entries' => [
            ['uid' => 'v1', 'unit_id' => 'vampire_counts_0_1_vampire_lord', 'size' => 1, 'is_general' => true, 'magic_items' => [$bdPower]],
            ['uid' => 'v2', 'unit_id' => 'vampire_counts_vampire_thrall', 'size' => 1, 'magic_items' => [$vcPower]],
            ['uid' => 'v3', 'unit_id' => 'vampire_counts_skeletons', 'size' => 15],
            ['uid' => 'v4', 'unit_id' => 'vampire_counts_zombies', 'size' => 20],
            ['uid' => 'v5', 'unit_id' => 'vampire_counts_ghouls', 'size' => 10],
        ]
    ]);
    assertTrue(count(array_filter($evBl['errors'], fn($e) => str_contains($e, 'même lignée'))) > 0, "Comtes Vampires V6 : conflit de Lignées (Dragon de Sang vs Von Carstein) bloqué");
    $evRingMix = $validator->validate($vc, [
        'army_id' => 'vampire_counts', 'points_limit' => 2000,
        'entries' => [['uid' => 'v1', 'unit_id' => 'vampire_counts_0_1_vampire_lord', 'size' => 1, 'is_general' => true, 'magic_items' => ['vampire_counts_talismans_the_carstein_ring', $bdPower]]]
    ]);
    assertTrue(count(array_filter($evRingMix['errors'], fn($e) => str_contains($e, 'mélange deux lignées'))) > 0, "Comtes Vampires V6 : Anneau des Carstein interdit sur un Dragon de Sang");
}

// 9c. Vérification que TOUS les personnages standards non-Nains/non-Esprits/non-Démons/non-Assassin/non-Verminarque ont accès à leurs catégories de base + zéro monture sur non-personnages
$badCatChars = 0;
$nonCharMounts = 0;
foreach ($index as $meta) {
    $a = $repo->getArmy($meta['id']);
    foreach ($a['units'] as $u) {
        if (!in_array($u['slot'], ['lord', 'hero'], true) && !empty($u['mounts'])) {
            $nonCharMounts++;
        }
        if (in_array($u['slot'], ['lord', 'hero'], true) && empty($u['is_special_character'])) {
            $rnL = strtolower($u['name_en']);
            $isRestrictedCat = in_array($meta['id'], ['dwarfs_2001', 'dwarfs_2006', 'slayer_army'], true)
                || str_contains($rnL, 'branchwraith')
                || str_contains($rnL, 'treeman ancient')
                || str_contains($rnL, 'slann')
                || (in_array($meta['id'], ['forces_of_chaos', 'cult_of_slaanesh'], true) && (str_contains($rnL, 'daemon') || str_contains($rnL, 'demon')))
                || ($meta['id'] === 'dark_elves' && str_contains($rnL, 'assassin'))
                || ($meta['id'] === 'skaven' && str_contains($rnL, 'vermin lord'));
            if (!$isRestrictedCat) {
                if (!in_array('weapons', $u['allowed_magic_categories'], true) || !in_array('talismans', $u['allowed_magic_categories'], true)) {
                    $badCatChars++;
                }
            }
        }
    }
}
assertTrue($badCatChars === 0, "Tous les Seigneurs/Héros standards ont accès à leurs catégories d'objets magiques officielles V6");
assertTrue($nonCharMounts === 0, "Aucune unité non-personnage (cavalerie, char) n'a de fausse monture de personnage");

// 10. Bretonnie : Paladin GB gratuit obligatoire + Chevaliers du Royaume
$bret = $repo->getArmy('bretonnia');
$evBret = $validator->validate($bret, [
    'army_id' => 'bretonnia',
    'points_limit' => 2000,
    'entries' => [
        ['uid' => 'b1', 'unit_id' => 'bretonnia_bretonnian_lord', 'size' => 1, 'is_general' => true],
        ['uid' => 'b2', 'unit_id' => 'bretonnia_paladin_battle_standard_bearer', 'size' => 1, 'is_bsb' => true],
        ['uid' => 'b3', 'unit_id' => 'bretonnia_knights_of_the_realm', 'size' => 6],
        ['uid' => 'b4', 'unit_id' => 'bretonnia_men_at_arms', 'size' => 16],
        ['uid' => 'b5', 'unit_id' => 'bretonnia_peasant_bowmen', 'size' => 10],
    ]
]);
assertTrue($evBret['valid'] === true && $evBret['slots']['characters_total'] === 1, "Bretonnie 2000 pts : Paladin GB gratuit + Chevaliers du Royaume valide");

// 11. Chaos : Général Homme-Bête (Hardes en Base) + conflit de Marques du Chaos
$chaos = $repo->getArmy('forces_of_chaos');
$evChaos = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos',
    'points_limit' => 2000,
    'entries' => [
        ['uid' => 'ch1', 'unit_id' => 'forces_of_chaos_beastlord', 'size' => 1, 'is_general' => true],
        ['uid' => 'ch2', 'unit_id' => 'forces_of_chaos_beast_herd', 'size' => 12],
        ['uid' => 'ch3', 'unit_id' => 'forces_of_chaos_beast_herd', 'size' => 12],
        ['uid' => 'ch4', 'unit_id' => 'forces_of_chaos_tuskgor_chariot', 'size' => 1],
    ]
]);
assertTrue($evChaos['chaos_general_faction'] === 'beast' && $evChaos['slots']['core_counted'] === 3 && $evChaos['valid'] === true, "Chaos Général Homme-Bête : Hardes & Char à Sangleboucs comptent en Base");

$evChaosMarkConflict = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos',
    'points_limit' => 3000,
    'entries' => [
        ['uid' => 'cm1', 'unit_id' => 'forces_of_chaos_greater_demon_bloodthirster', 'size' => 1, 'is_general' => true], // Khorne
        ['uid' => 'cm2', 'unit_id' => 'forces_of_chaos_plaguebearers', 'size' => 10], // Nurgle -> CONFLIT !
    ]
]);
assertTrue(count(array_filter($evChaosMarkConflict['errors'], fn($e) => str_contains($e, 'Marques du Chaos'))) > 0, "Chaos V6 : conflit de Marques entre Général Khorne et unité Nurgle bloqué");

// 12. Elfes Sylvains : Gardes Éternels passent en Base si Général Seigneur Sylvain
$we = $repo->getArmy('wood_elves');
$evWe = $validator->validate($we, [
    'army_id' => 'wood_elves',
    'points_limit' => 2000,
    'entries' => [
        ['uid' => 'we1', 'unit_id' => 'wood_elves_wood_elf_highborn', 'size' => 1, 'is_general' => true],
        ['uid' => 'we2', 'unit_id' => 'wood_elves_eternal_guard', 'size' => 12],
        ['uid' => 'we3', 'unit_id' => 'wood_elves_glade_guard', 'size' => 10],
        ['uid' => 'we4', 'unit_id' => 'wood_elves_dryads', 'size' => 10],
    ]
]);
assertTrue($evWe['entries'][1]['slot'] === 'core' && $evWe['valid'] === true, "Elfes Sylvains V6 : Gardes Éternels passent en Base avec un Seigneur Sylvain Général");

// 13. Patrouille Frontalière 500 pts
$evBp = $validator->validate($empire, [
    'army_id' => 'empire',
    'mode' => 'border_patrol',
    'points_limit' => 500,
    'entries' => [
        ['uid' => 'bp1', 'unit_id' => 'empire_captain', 'size' => 1, 'is_general' => true, 'options' => ['heavy_armour', 'great_weapon']],
        ['uid' => 'bp2', 'unit_id' => 'empire_swordsmen', 'size' => 15, 'command' => ['musician']],
        ['uid' => 'bp3', 'unit_id' => 'empire_handgunners', 'size' => 10],
        ['uid' => 'bp4', 'unit_id' => 'empire_great_cannon', 'size' => 1],
    ]
]);
assertTrue($evBp['valid'] === true, "Patrouille Frontalière 500 pts Empire valide");

// 14. Export & Persistence
$txt = $exporter->toPlainText($empire, $empireRoster, $ev);
$bbc = $exporter->toBBCode($empire, $empireRoster, $ev);
assertTrue(str_contains($txt, 'OST DU REIKLAND') && str_contains($bbc, '[b]'), "Exports Texte clair et BBCode générés");

$testDbCfg = new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:']);
$testDb = new Database($testDbCfg);
$testAuth = new Auth($testDb, false);
$testUser = $testAuth->register('KarlFranz', 'karl@altdorf.emp', 'Reikland123!');
$store = new RosterStore($testDb);
$saved = $store->saveRoster($testUser['id'], $empireRoster, $empire, $ev);
$loaded = $store->loadRoster($saved['id'], $testUser['id']);
assertTrue($loaded['name'] === 'Ost du Reikland' && count($loaded['entries']) === 6 && $loaded['is_owner'] === true, "Sauvegarde et chargement BDD RosterStore (PDO)");
assertTrue($store->deleteRoster($testUser['id'], $saved['id']) === true, "Suppression BDD RosterStore (PDO)");

// 15. Validation Domaine de Magie interdit & Groupe d'options exclusif (max 1)
$badLoreRoster = $empireRoster;
$badLoreRoster['entries'][1]['lore'] = 'Nécromancie'; // Interdit à l'Empire !
$evBadLore = $validator->validate($empire, $badLoreRoster);
assertTrue(count(array_filter($evBadLore['errors'], fn($e) => str_contains($e, 'Domaine'))) > 0, "Règle V6 : Domaine de Magie non autorisé (Nécromancie sur Empire) bloqué");

$badOptRoster = $empireRoster;
$badOptRoster['entries'][0]['options'] = ['full_plate_armour', 'heavy_armour']; // 2 armures dans le même groupe max 1 !
$evBadOpt = $validator->validate($empire, $badOptRoster);
assertTrue(count(array_filter($evBadOpt['errors'], fn($e) => str_contains($e, "qu'une seule option"))) > 0, "Règle V6 : double choix dans un groupe exclusif (Armures max 1) bloqué");

// 16. Analyse Tactique V6
$an = $analytics->analyze($empire, $ev);
assertTrue($an['total_unit_strength'] >= 50 && $an['deployment_drops'] === 4 && count($an['category_breakdown']) === 5, "Analyse Tactique V6 : PU={$an['total_unit_strength']}, poses={$an['deployment_drops']}");

// 17. Simulateur Officiel de Corps à Corps & Tir V6
$sim1 = $simulator->simulate(['mode' => 'melee', 'attacks' => 10, 'ws_att' => 4, 'ws_def' => 3, 'strength' => 4, 'toughness' => 3, 'armour_save' => 5]);
assertTrue($sim1['to_hit'] === '3+' && $sim1['to_wound'] === '3+' && $sim1['armour_modifier'] === '-1' && $sim1['effective_armour_save'] === '6+', "Simulateur V6 CàC (CC4 vs CC3 -> 3+, F4 vs E3 -> 3+, Svg 5+ -> 6+)");
$sim2 = $simulator->simulate(['mode' => 'melee', 'attacks' => 10, 'ws_att' => 3, 'ws_def' => 7, 'strength' => 3, 'toughness' => 7, 'armour_save' => 4]);
assertTrue($sim2['to_hit'] === '5+' && $sim2['to_wound'] === 'Impossible' && $sim2['expected_casualties'] == 0.0, "Simulateur V6 CàC (CC3 vs CC7 -> 5+, F3 vs E7 -> Impossible)");

// 18. Tous les Modèles Prédéfinis V6 doivent être 100 % valides !
foreach ($generator->getTemplates() as $tpl) {
    $tplArmy = $repo->getArmy($tpl['army_id']);
    $evTpl = $validator->validate($tplArmy, $tpl['roster']);
    assertTrue($evTpl['valid'] === true, "Modèle prédéfini « {$tpl['title']} » valide V6 ({$evTpl['total_points']} pts" . (empty($evTpl['errors']) ? '' : ' ; ERR: ' . implode('; ', $evTpl['errors'])) . ")");
}

// 19. Générateur Automatique d'Armée V6 testé sur LES 17 ARMÉES à 2000 pts !
foreach ($index as $meta) {
    $a = $repo->getArmy($meta['id']);
    $gen = $generator->generate($a, 2000, 'equilibree', 'standard');
    $evGen = $gen['evaluation'];
    assertTrue($evGen['valid'] === true, "Générateur V6 2000 pts pour {$meta['id']} -> VALIDE ({$evGen['total_points']} pts" . (empty($evGen['errors']) ? '' : ' ; ERR: ' . implode('; ', $evGen['errors'])) . ")");
}

// 20. Décompte officiel V6 des Seigneurs (1 Perso standard vs exceptions V6 1 Seign. + 1 Héros)
$evEmp4Chars = $validator->validate($empire, [
    'army_id' => 'empire',
    'points_limit' => 2000,
    'entries' => [
        ['uid' => 'ec1', 'unit_id' => 'empire_elector_count', 'size' => 1, 'is_general' => true],
        ['uid' => 'ec2', 'unit_id' => 'empire_captain', 'size' => 1],
        ['uid' => 'ec3', 'unit_id' => 'empire_battle_wizard', 'size' => 1, 'lore' => 'Domaine du Feu'],
        ['uid' => 'ec4', 'unit_id' => 'empire_warrior_priest', 'size' => 1],
        ['uid' => 'eb1', 'unit_id' => 'empire_swordsmen', 'size' => 15],
        ['uid' => 'eb2', 'unit_id' => 'empire_spearmen', 'size' => 15],
        ['uid' => 'eb3', 'unit_id' => 'empire_handgunners', 'size' => 10],
    ]
]);
assertTrue(
    $evEmp4Chars['valid'] === true && $evEmp4Chars['slots']['lords'] === 1 && $evEmp4Chars['slots']['heroes'] === 3 && $evEmp4Chars['slots']['characters_total'] === 4,
    "Règle V6 : 1 Seigneur standard = 1 Perso. (1 Seigneur + 3 Héros = 4/4 valide à 2 000 pts)"
);

$de = $repo->getArmy('dark_elves');
$evMalus = $validator->validate($de, [
    'army_id' => 'dark_elves', 'points_limit' => 2000, 'allow_special_characters' => true,
    'entries' => [['uid' => 'm1', 'unit_id' => 'dark_elves_malus_darkblade', 'size' => 1, 'is_general' => true]]
]);
assertTrue(
    $evMalus['slots']['lords'] === 1 && $evMalus['slots']['heroes'] === 0 && $evMalus['slots']['characters_total'] === 1,
    "Elfes Noirs V6 : Malus Darkblade compte pour 1 seul choix (1 Seigneur = 1 Perso.)"
);

$evRakarthFoot = $validator->validate($de, [
    'army_id' => 'dark_elves', 'points_limit' => 2000, 'allow_special_characters' => true,
    'entries' => [['uid' => 'r1', 'unit_id' => 'dark_elves_rakarth_the_beastlord', 'size' => 1, 'is_general' => true]]
]);
$evRakarthDrag = $validator->validate($de, [
    'army_id' => 'dark_elves', 'points_limit' => 2000, 'allow_special_characters' => true,
    'entries' => [['uid' => 'r2', 'unit_id' => 'dark_elves_rakarth_the_beastlord', 'size' => 1, 'is_general' => true, 'mount' => 'black_dragon']]
]);
assertTrue(
    $evRakarthFoot['slots']['characters_total'] === 1 && $evRakarthDrag['slots']['lords'] === 1 && $evRakarthDrag['slots']['heroes'] === 1 && $evRakarthDrag['slots']['characters_total'] === 2,
    "Elfes Noirs V6 : Rakarth = 1 Perso. à pied, 1 Seign. + 1 Héros (2 Perso.) sur Dragon Noir"
);

$evVcLord = $validator->validate($vc, [
    'army_id' => 'vampire_counts', 'points_limit' => 2000,
    'entries' => [['uid' => 'vl1', 'unit_id' => 'vampire_counts_0_1_vampire_lord', 'size' => 1, 'is_general' => true]]
]);
$evVcLordDrag = $validator->validate($vc, [
    'army_id' => 'vampire_counts', 'points_limit' => 2000,
    'entries' => [['uid' => 'vl2', 'unit_id' => 'vampire_counts_0_1_vampire_lord', 'size' => 1, 'is_general' => true, 'mount' => 'zombie_dragon']]
]);
$evVcCount = $validator->validate($vc, [
    'army_id' => 'vampire_counts', 'points_limit' => 2000,
    'entries' => [['uid' => 'vc1', 'unit_id' => 'vampire_counts_vampire_count', 'size' => 1, 'is_general' => true]]
]);
assertTrue(
    $evVcCount['slots']['characters_total'] === 1 && $evVcLord['slots']['lords'] === 1 && $evVcLord['slots']['heroes'] === 1 && $evVcLord['slots']['characters_total'] === 2 && $evVcLordDrag['slots']['characters_total'] === 3,
    "Comtes Vampires V6 : Comte Vampire = 1 Perso., Seigneur Vampire = 1 Seign. + 1 Héros (2 Perso., 3 sur Dragon Zombie)"
);

// 21. Hommes-Lézards V6 (LA 2003 p. 49) : Générations Slann, Kroak, Kuraq Kaq & Carnosaure
$liz = $repo->getArmy('lizardmen');
$evSlann5 = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 's5', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'is_bsb' => true, 'lore' => 'Domaine des Cieux'],
        ['uid' => 'lc1', 'unit_id' => 'lizardmen_saurus_warriors', 'size' => 16],
        ['uid' => 'lc2', 'unit_id' => 'lizardmen_skink_skirmishers', 'size' => 10],
        ['uid' => 'lc3', 'unit_id' => 'lizardmen_skink_skirmishers', 'size' => 10],
    ]
]);
$evSlann4 = $validator->validate($liz, ['army_id' => 'lizardmen', 'points_limit' => 2000, 'entries' => [['uid' => 's4', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'options' => ['fourth_generation']]]]);
$evSlann3 = $validator->validate($liz, ['army_id' => 'lizardmen', 'points_limit' => 2000, 'entries' => [['uid' => 's3', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'options' => ['third_generation']]]]);
$evSlann2 = $validator->validate($liz, ['army_id' => 'lizardmen', 'points_limit' => 2000, 'entries' => [['uid' => 's2', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'options' => ['second_generation']]]]);
$evKroak = $validator->validate($liz, ['army_id' => 'lizardmen', 'points_limit' => 2000, 'allow_special_characters' => true, 'entries' => [['uid' => 'kr', 'unit_id' => 'lizardmen_venerable_lord_kroak', 'size' => 1, 'is_general' => true]]]);
$evCarno = $validator->validate($liz, ['army_id' => 'lizardmen', 'points_limit' => 2000, 'entries' => [['uid' => 'ob', 'unit_id' => 'lizardmen_saurus_oldblood', 'size' => 1, 'is_general' => true, 'mount' => 'carnosaur']]]);
assertTrue(
    $evSlann5['valid'] === true && $evSlann5['slots']['lords'] === 1 && $evSlann5['slots']['heroes'] === 0 && $evSlann5['slots']['characters_total'] === 1 && $evSlann4['slots']['characters_total'] === 1,
    "Hommes-Lézards V6 : Slann 5e & 4e Gén. = 1 Seigneur uniquement (1 Perso.) + Général & Grande Bannière autorisé"
);
assertTrue(
    $evSlann3['slots']['lords'] === 1 && $evSlann3['slots']['heroes'] === 1 && $evSlann3['slots']['rare'] === 0 &&
    $evSlann2['slots']['lords'] === 1 && $evSlann2['slots']['heroes'] === 1 && $evSlann2['slots']['rare'] === 1 &&
    $evKroak['slots']['lords'] === 1 && $evKroak['slots']['heroes'] === 1 && $evKroak['slots']['rare'] === 1,
    "Hommes-Lézards V6 : Slann 3e Gén. (1S+1H), Slann 2e Gén. & Vénérable Kroak (1S+1H+1R)"
);
assertTrue(
    $evCarno['slots']['lords'] === 1 && $evCarno['slots']['heroes'] === 1 && $evCarno['slots']['characters_total'] === 2,
    "Hommes-Lézards V6 : Kuraq Kaq sur Carnosaure = 1 Seigneur + 1 Héros (2 Perso.)"
);

// 22. Nains 2001 vs 2006 (Enclume du Destin), Chaos (Démon Exalté), O&G (Orques Noirs & Char), Nains du Chaos (Grand Taurus)
$evAnv01 = $validator->validate($dwarfs, ['army_id' => 'dwarfs_2001', 'points_limit' => 2000, 'entries' => [['uid' => 'a1', 'unit_id' => 'dwarfs_2001_rune_lord', 'size' => 1, 'is_general' => true, 'mount' => 'anvil_of_doom']]]);
$evAnv06 = $validator->validate($dwarfs06, ['army_id' => 'dwarfs_2006', 'points_limit' => 2000, 'entries' => [['uid' => 'a2', 'unit_id' => 'dwarfs_2006_runelord', 'size' => 1, 'is_general' => true, 'mount' => '0_1_anvil_of_doom']]]);
assertTrue(
    $evAnv01['slots']['lords'] === 1 && $evAnv01['slots']['heroes'] === 0 && $evAnv01['slots']['rare'] === 1 &&
    $evAnv06['slots']['lords'] === 1 && $evAnv06['slots']['heroes'] === 1 && $evAnv06['slots']['rare'] === 0,
    "Nains V6 : Enclume du Destin = +1 Rare en LA 2001, +1 Héros en LA révisé 2006"
);

$evExDaem = $validator->validate($chaos, ['army_id' => 'forces_of_chaos', 'points_limit' => 2000, 'entries' => [['uid' => 'ed', 'unit_id' => 'forces_of_chaos_exalted_daemon', 'size' => 1, 'is_general' => true]]]);
assertTrue($evExDaem['slots']['heroes'] === 2 && $evExDaem['slots']['characters_total'] === 2, "Hordes du Chaos V6 : Démon Exalté occupe 2 choix Héros");

$og = $repo->getArmy('orcs_and_goblins');
$evBoWb = $validator->validate($og, ['army_id' => 'orcs_and_goblins', 'points_limit' => 2000, 'entries' => [['uid' => 'bo1', 'unit_id' => 'orcs_and_goblins_black_orc_warboss', 'size' => 1, 'is_general' => true, 'mount' => 'orc_boar_chariot']]]);
$evBoBb = $validator->validate($og, ['army_id' => 'orcs_and_goblins', 'points_limit' => 2000, 'entries' => [['uid' => 'bo2', 'unit_id' => 'orcs_and_goblins_black_orc_bigboss', 'size' => 1, 'is_general' => true]]]);
assertTrue(
    $evBoWb['slots']['lords'] === 1 && $evBoWb['slots']['heroes'] === 1 && $evBoWb['slots']['special'] === 1 && $evBoBb['slots']['heroes'] === 2,
    "Orques & Gobelins V6 (LA 2000) : Chef de Guerre Orque Noir sur Char = 1 Seign. + 1 Héros + 1 Spécial ; Grand Chef Orque Noir = 2 Héros"
);

$cd = $repo->getArmy('chaos_dwarfs');
$evCdTaurus = $validator->validate($cd, ['army_id' => 'chaos_dwarfs', 'points_limit' => 2000, 'entries' => [['uid' => 'ct', 'unit_id' => 'chaos_dwarfs_chaos_dwarf_lord', 'size' => 1, 'is_general' => true, 'mount' => 'great_taurus']]]);
assertTrue($evCdTaurus['slots']['lords'] === 1 && $evCdTaurus['slots']['heroes'] === 0 && $evCdTaurus['slots']['characters_total'] === 1, "Nains du Chaos (Hordes Sauvages 2000) : Seigneur sur Grand Taurus = 1 Perso. uniquement");

// 23. Objets Magiques Spéciaux V6 : Plaques Sacrées (Slann), Dons de Khaine (Elfes Noirs), Clans Sylvains, Cœur Pur (Hauts Elfes), Dons Démoniaques (Chaos), Verminarque (Skavens)
$lizPlaques = array_values(array_filter($liz['magic_items'], fn($m) => $m['category'] === 'plaques'));
assertTrue(count($lizPlaques) === 4, "Hommes-Lézards V6 : 4 Plaques Sacrées des Anciens chargées");
$evSlannPlaques = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sp1', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'lore' => 'Domaine des Cieux', 'magic_items' => ['lizardmen_plaques_plaque_of_tepok', 'lizardmen_plaques_plaque_of_dominion']],
        ['uid' => 'sp2', 'unit_id' => 'lizardmen_saurus_warriors', 'size' => 16],
        ['uid' => 'sp3', 'unit_id' => 'lizardmen_skink_skirmishers', 'size' => 10],
        ['uid' => 'sp4', 'unit_id' => 'lizardmen_skink_skirmishers', 'size' => 10],
    ]
]);
assertTrue(
    $evSlannPlaques['valid'] === true && $evSlannPlaques['entries'][0]['costs']['magic_items'] === 65 &&
    $evSlannPlaques['magic_summary']['total_casting_dice'] === 7 && $evSlannPlaques['magic_summary']['total_dispel_dice'] === 5,
    "Hommes-Lézards V6 : Slann cumule Plaque de Tepok (15) + Plaque de Domination (50, +1D Pouvoir/+1D Dissip.)"
);
$evBadPlaque = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [['uid' => 'bp', 'unit_id' => 'lizardmen_saurus_oldblood', 'size' => 1, 'is_general' => true, 'magic_items' => ['lizardmen_plaques_plaque_of_tepok']]]
]);
assertTrue(count(array_filter($evBadPlaque['errors'], fn($e) => str_contains($e, 'Plaque Sacrée'))) > 0, "Hommes-Lézards V6 : Plaque Sacrée interdite à un Kuraq Kaq (Slann uniquement)");

$deKhaine = array_values(array_filter($de['magic_items'], fn($m) => $m['category'] === 'gifts'));
assertTrue(count($deKhaine) === 9 && count(array_filter($deKhaine, fn($m) => str_contains($m['name'], 'Khaine') || str_contains($m['name'], 'Lotus Noir'))) >= 3, "Elfes Noirs V6 : 9 Dons & Poisons du Temple de Khaine officiels chargés");
$evDeAssBad = $validator->validate($de, ['army_id' => 'dark_elves', 'points_limit' => 2000, 'entries' => [['uid' => 'a1', 'unit_id' => 'dark_elves_assassin', 'size' => 1, 'magic_items' => ['common_sword_of_might']]]]);
assertTrue(count(array_filter($evDeAssBad['errors'], fn($e) => str_contains($e, 'Temple de Khaine'))) > 0, "Elfes Noirs V6 : Assassin limité aux Dons & Poisons de Khaine");

$weUnits = $repo->getUnitsById($we);
$weHbGrps = array_map(fn($g) => $g['name'], $weUnits['wood_elves_wood_elf_highborn']['option_groups']);
assertTrue(in_array('Clan Sylvain (Kindred)', $weHbGrps, true), "Elfes Sylvains V6 : Clans Sylvains (Kindreds) disponibles sur Seigneur Sylvain");

$heItems = $repo->getMagicItemsForArmy($he);
assertTrue(isset($heItems['high_elves_honours_pure_of_heart']) && $heItems['high_elves_honours_pure_of_heart']['cost'] === 0, "Hauts Elfes V6 : Honneur Cœur Pur (0 pt) présent");

$chItems = $repo->getMagicItemsForArmy($chaos);
$evDaemBad = $validator->validate($chaos, ['army_id' => 'forces_of_chaos', 'points_limit' => 2000, 'entries' => [['uid' => 'dm1', 'unit_id' => 'forces_of_chaos_daemon_prince', 'size' => 1, 'is_general' => true, 'magic_items' => ['common_sword_of_might']]]]);
assertTrue(isset($chItems['forces_of_chaos_gifts_tzeentch_s_will']) && count(array_filter($evDaemBad['errors'], fn($e) => str_contains($e, 'Dons Démoniaques'))) > 0, "Hordes du Chaos V6 : Volonté de Tzeentch présente & Démons limités aux Dons Démoniaques");

$skUnits = $repo->getUnitsById($repo->getArmy('skaven'));
assertTrue(
    $skUnits['skaven_vermin_lord']['magic']['is_wizard'] === true &&
    $skUnits['skaven_vermin_lord']['magic']['base_level'] === 4 &&
    $skUnits['skaven_vermin_lord']['magic_allowance'] === 0 &&
    ($skUnits['skaven_vermin_lord']['slot_weights']['lord'] ?? 0) === 1 &&
    ($skUnits['skaven_vermin_lord']['slot_weights']['hero'] ?? 0) === 1 &&
    ($skUnits['skaven_vermin_lord']['slot_weights']['rare'] ?? 0) === 1,
    "Skavens V6 : Verminarque = Sorcier Niv. 4 sans objets magiques (1 Seign. + 1 Héros + 1 Rare)"
);

// 24. Audit Zéro-Confiance de TOUS les Personnages (17 armées — LA V6 2000-2006)
// 24a. Hommes-Lézards : Prêtre Skink & Chef Skink SANS Marque Sacrée de base, seulement Sotek (20) & Anciens (35), Stégadon (+1 Rare), Kuraq Saurus (Lance 4 pts, max 2 Marques), Ten-zlati = 1 Héros
$lizUnits = $repo->getUnitsById($liz);
$skPriest = $lizUnits['lizardmen_skink_priest'];
$skChief = $lizUnits['lizardmen_skink_chief'];
assertTrue(
    count(array_filter($skPriest['default_equipment'], fn($e) => str_contains(strtolower($e), 'marque') || str_contains(strtolower($e), 'huanchi'))) === 0 &&
    count(array_filter($skChief['default_equipment'], fn($e) => str_contains(strtolower($e), 'marque') || str_contains(strtolower($e), 'huanchi'))) === 0,
    "Hommes-Lézards V6 : Prêtre Skink & Chef Skink n'ont AUCUNE Marque Sacrée par défaut"
);
$skPriestMarks = array_values(array_filter($skPriest['option_groups'], fn($g) => str_contains(strtolower($g['name']), 'marque')))[0]['options'] ?? [];
assertTrue(
    count($skPriestMarks) === 2 &&
    count(array_filter($skPriestMarks, fn($o) => $o['id'] === 'blessed_spawning_of_sotek' && $o['cost'] === 20)) === 1 &&
    count(array_filter($skPriestMarks, fn($o) => $o['id'] === 'blessed_mark_of_the_old_ones' && $o['cost'] === 35)) === 1,
    "Hommes-Lézards V6 : Prêtre Skink a accès uniquement à Sotek (20 pts) ou Marque des Anciens (35 pts)"
);
$evSkSteg = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [['uid' => 'ss', 'unit_id' => 'lizardmen_skink_chief', 'size' => 1, 'is_general' => true, 'mount' => 'stegadon']]
]);
assertTrue($evSkSteg['slots']['heroes'] === 1 && $evSkSteg['slots']['rare'] === 1, "Hommes-Lézards V6 : Chef Skink sur Stégadon = 1 Héros + 1 Rare");
$evOldOnesDup = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'o1', 'unit_id' => 'lizardmen_skink_priest', 'size' => 1, 'is_general' => true, 'options' => ['blessed_mark_of_the_old_ones']],
        ['uid' => 'o2', 'unit_id' => 'lizardmen_skink_chief', 'size' => 1, 'options' => ['blessed_mark_of_the_old_ones']],
    ]
]);
assertTrue(count(array_filter($evOldOnesDup['errors'], fn($e) => str_contains($e, 'Marque Sacrée des Anciens'))) > 0, "Hommes-Lézards V6 : Marque Sacrée des Anciens limitée à 0-1 par armée");
assertTrue(
    ($lizUnits['lizardmen_ten_zlati_the_oracle_of_lord_kroak']['slot_weights']['hero'] ?? 0) === 1 &&
    empty($lizUnits['lizardmen_ten_zlati_the_oracle_of_lord_kroak']['slot_weights']['lord']) &&
    $lizUnits['lizardmen_venerable_lord_kroak']['magic']['is_wizard'] === true,
    "Hommes-Lézards V6 : Ten-zlati = 1 Héros uniquement ; Vénérable Kroak = Sorcier Niv. 4"
);

// 24b. Armure + Bouclier combinables partout (ex: Comte Électeur Armure de plates + Bouclier, Dynaste Armure légère + Cape Dragon des Mers + Bouclier)
$evEmpArmShield = $validator->validate($empire, [
    'army_id' => 'empire', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'e1', 'unit_id' => 'empire_elector_count', 'size' => 1, 'is_general' => true, 'options' => ['full_plate_armour', 'shield']],
        ['uid' => 'e2', 'unit_id' => 'empire_swordsmen', 'size' => 15],
        ['uid' => 'e3', 'unit_id' => 'empire_spearmen', 'size' => 15],
        ['uid' => 'e4', 'unit_id' => 'empire_handgunners', 'size' => 10],
    ]
]);
assertTrue($evEmpArmShield['valid'] === true, "Règle V6 : Comte Électeur peut combiner Armure de plates complète + Bouclier");

// 24c. Nains 2006 : profils distincts corrigés + Porteurs de Bouclier (+25 pts) sur Seigneur Nain
assertTrue(
    $dw06Units['dwarfs_2006_runelord']['profiles'][0]['CC'] === '6' &&
    $dw06Units['dwarfs_2006_runesmith']['profiles'][0]['CC'] === '5' &&
    $dw06Units['dwarfs_2006_master_engineer']['profiles'][0]['CT'] === '5' &&
    $dw06Units['dwarfs_2006_daemon_slayer']['profiles'][0]['I'] === '5' &&
    count(array_filter($dw06Units['dwarfs_2006_dwarf_lord']['mounts'], fn($m) => $m['id'] === 'shieldbearers' && $m['cost'] === 25)) === 1,
    "Nains (LA 2006) : profils exacts Runelord/Runesmith/Ingénieur/Tueur + Porteurs de Bouclier (+25 pts)"
);

// 24d. Bretonnie (Prophétesse/Damoiselle jamais Général), Rois des Tombes (Grand Prêtre jamais Général & Niv. 3 fixe, Porte-Enseigne GB=0), Ogres (Chasseur jamais Général)
$bretUnits = $repo->getUnitsById($bret);
$ogreUnits = $repo->getUnitsById($repo->getArmy('ogre_kingdoms'));
assertTrue(
    $bretUnits['bretonnia_prophetess_of_the_lady']['can_be_general'] === false &&
    $bretUnits['bretonnia_damsel_of_the_lady']['can_be_general'] === false &&
    $bretUnits['bretonnia_paladin']['can_be_bsb'] === false,
    "Bretonnie V6 : Prophétesse & Damoiselle interdites en Général ; Paladin GB dédié unique"
);
assertTrue(
    $tkUnits['tomb_kings_liche_high_priest']['can_be_general'] === false &&
    $tkUnits['tomb_kings_liche_high_priest']['magic']['max_level'] === 3 &&
    $tkUnits['tomb_kings_icon_bearer']['can_be_general'] === false &&
    $tkUnits['tomb_kings_icon_bearer']['can_be_bsb'] === true &&
    $tkUnits['tomb_kings_icon_bearer']['bsb_cost'] === 0,
    "Rois des Tombes V6 : Grand Prêtre Liche jamais Général (Niv. 3 fixe) ; Porte-Enseigne GB incluse (0 pt)"
);
assertTrue($ogreUnits['ogre_kingdoms_hunter']['can_be_general'] === false, "Royaumes Ogres V6 : Chasseur interdit en Général");

// 24e. Nains du Chaos (Héros budget 50 pts + Grand Taurus/Lammasu/Loup en montures), Mercenaires (Asarnil 460 Rare+Héros, Oracle/Émissaire Rare+Héros Niv. 3)
$cdUnits = $repo->getUnitsById($cd);
$dowUnits = $repo->getUnitsById($repo->getArmy('dogs_of_war'));
assertTrue(
    $cdUnits['chaos_dwarfs_chaos_dwarf_hero']['magic_allowance'] === 50 &&
    $cdUnits['chaos_dwarfs_bull_centaur_hero']['magic_allowance'] === 50 &&
    $cdUnits['chaos_dwarfs_hobgoblin_hero']['magic_allowance'] === 50 &&
    count($cdUnits['chaos_dwarfs_chaos_dwarf_lord']['mounts']) >= 1 &&
    count($cdUnits['chaos_dwarfs_chaos_dwarf_sorcerer_lord']['mounts']) >= 1,
    "Nains du Chaos (HS 2000) : Héros budget 50 pts + Grand Taurus & Lammasu en montures avec profils"
);
assertTrue(
    $dowUnits['dogs_of_war_asarnil_the_dragonlord']['base_cost'] === 460 &&
    $dowUnits['dogs_of_war_asarnil_the_dragonlord']['slot'] === 'rare' &&
    $dowUnits['dogs_of_war_truthsayer']['magic']['base_level'] === 3 &&
    $dowUnits['dogs_of_war_dark_emissary']['magic']['base_level'] === 3 &&
    $dowUnits['dogs_of_war_wizard_lord']['profiles'][0]['PV'] === '3',
    "Mercenaires V6 : Asarnil (460 pts, Rare+Héros), Oracle/Émissaire (Niv. 3, Rare+Héros), Seigneur Sorcier PV 3"
);

// 24f. Comtes Vampires (Seigneur Vampire Niv. 2->3 = +50 pts), Elfes Sylvains (Hamadryade Niv. 1 +50 pts dynamique, Noble Coursier 12 pts, pas de doublon Kindreds), Skavens (Technomage Lames de Malepierre), Chaos (Tzeentch & Montures dédiées)
$vcUnits = $repo->getUnitsById($vc);
assertTrue(
    $vcUnits['vampire_counts_0_1_vampire_lord']['magic']['level_upgrade_cost'] === 50 &&
    $vcUnits['vampire_counts_0_1_vampire_lord']['magic']['base_level'] === 2 &&
    $vcUnits['vampire_counts_0_1_vampire_lord']['magic']['max_level'] === 3,
    "Comtes Vampires V6 : Seigneur Vampire Niv. 2 -> Niv. 3 = +50 pts exact"
);
$evBrBase = $validator->validate($we, ['army_id' => 'wood_elves', 'points_limit' => 2000, 'entries' => [['uid' => 'bw1', 'unit_id' => 'wood_elves_branchwraith', 'size' => 1, 'is_general' => true]]]);
$evBrWiz = $validator->validate($we, ['army_id' => 'wood_elves', 'points_limit' => 2000, 'entries' => [['uid' => 'bw2', 'unit_id' => 'wood_elves_branchwraith', 'size' => 1, 'is_general' => true, 'options' => ['level_1_wizard'], 'lore' => "Domaine d'Athel Loren"]]]);
assertTrue(
    $evBrBase['entries'][0]['is_wizard'] === false && $evBrBase['magic_summary']['total_casting_dice'] === 2 &&
    $evBrWiz['entries'][0]['is_wizard'] === true && $evBrWiz['entries'][0]['costs']['total'] === 115 &&
    $evBrWiz['magic_summary']['total_casting_dice'] === 3 && $evBrWiz['magic_summary']['total_dispel_dice'] === 3,
    "Elfes Sylvains V6 : Hamadryade = 65 pts non-sorcier de base, +50 pts (115 pts) Sorcier Niv. 1 dynamique"
);
$weNobleSteed = array_values(array_filter($weUnits['wood_elves_wood_elf_noble']['mounts'], fn($m) => $m['id'] === 'elven_steed'))[0] ?? null;
$weHbKindredGroups = array_values(array_filter($weUnits['wood_elves_wood_elf_highborn']['option_groups'], fn($g) => str_contains(strtolower($g['name']), 'clan')));
assertTrue(
    $weNobleSteed !== null && $weNobleSteed['cost'] === 12 && count($weHbKindredGroups) === 1,
    "Elfes Sylvains V6 : Noble Coursier elfique = 12 pts & aucun doublon de groupe Clan Sylvain"
);

$sk = $repo->getArmy('skaven');
$evWarlock0 = $validator->validate($sk, ['army_id' => 'skaven', 'points_limit' => 2000, 'entries' => [['uid' => 'wl0', 'unit_id' => 'skaven_warlock_engineer', 'size' => 1, 'is_general' => true]]]);
$evWarlock1 = $validator->validate($sk, ['army_id' => 'skaven', 'points_limit' => 2000, 'entries' => [['uid' => 'wl1', 'unit_id' => 'skaven_warlock_engineer', 'size' => 1, 'is_general' => true, 'options' => ['warp_blades', 'super_charged_warp_power_accumulator']]]]);
assertTrue(
    $evWarlock0['entries'][0]['is_wizard'] === false && $evWarlock0['magic_summary']['total_casting_dice'] === 2 &&
    $evWarlock1['entries'][0]['is_wizard'] === true && $evWarlock1['magic_summary']['total_casting_dice'] === 4 && $evWarlock1['magic_summary']['total_dispel_dice'] === 3,
    "Skavens V6 : Technomage sans Lames = 0 dé ; avec Lames de Malepierre + Accumulateur = +2D Pouvoir / +1D Dissip."
);

$evChaosTz = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos', 'points_limit' => 2000,
    'entries' => [['uid' => 'tz', 'unit_id' => 'forces_of_chaos_lord_of_chaos', 'size' => 1, 'is_general' => true, 'options' => ['lord_of_tzeentch'], 'mount' => 'disc_of_tzeentch', 'lore' => 'Domaine de Tzeentch']]
]);
$evChaosBadMount = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos', 'points_limit' => 2000,
    'entries' => [['uid' => 'km', 'unit_id' => 'forces_of_chaos_lord_of_chaos', 'size' => 1, 'is_general' => true, 'mount' => 'juggernaut_of_khorne']]
]);
$evDaemonPrinceWiz = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos', 'points_limit' => 2000,
    'entries' => [['uid' => 'dp', 'unit_id' => 'forces_of_chaos_daemon_prince', 'size' => 1, 'is_general' => true, 'options' => ['level_2'], 'lore' => 'Domaine du Feu']]
]);
assertTrue(
    $evChaosTz['entries'][0]['is_wizard'] === true && $evChaosTz['entries'][0]['wizard_level'] === 4 &&
    $evChaosTz['magic_summary']['total_casting_dice'] === 6 && $evChaosTz['magic_summary']['total_dispel_dice'] === 4 &&
    $evDaemonPrinceWiz['entries'][0]['is_wizard'] === true && $evDaemonPrinceWiz['entries'][0]['wizard_level'] === 2 &&
    count(array_filter($evChaosBadMount['errors'], fn($e) => str_contains($e, 'Marque de Khorne'))) > 0,
    "Hordes du Chaos V6 : Seigneur de Tzeentch (Niv. 4) & Prince Démon (Niv. 2) dynamiques ; Juggernaut exige Marque de Khorne"
);

// 24g. Elfes Noirs : Dynaste peut combiner Armure lourde + Cape Dragon des Mers + Bouclier !
$evDeArmCombo = $validator->validate($de, [
    'army_id' => 'dark_elves', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'de1', 'unit_id' => 'dark_elves_highborn', 'size' => 1, 'is_general' => true, 'options' => ['heavy_armour', 'sea_dragon_cloak', 'shield']],
        ['uid' => 'de2', 'unit_id' => 'dark_elves_dark_elf_warriors', 'size' => 16],
        ['uid' => 'de3', 'unit_id' => 'dark_elves_dark_elf_warriors', 'size' => 16],
        ['uid' => 'de4', 'unit_id' => 'dark_elves_dark_riders', 'size' => 5],
    ]
]);
assertTrue($evDeArmCombo['valid'] === true, "Elfes Noirs V6 : Dynaste peut combiner Armure lourde + Cape en Peau de Dragon des Mers + Bouclier");

// 24h. Empire Archidiacre (+2D Dissip.), Capitaine sans Svg fantôme, Elfes Noirs sans Svg:11
$empUnits = $repo->getUnitsById($empire);
$deUnits = $repo->getUnitsById($de);
assertTrue(
    $empUnits['empire_arch_lector_of_sigmar']['magic']['base_dispel_dice'] === 2 &&
    $empUnits['empire_captain']['profiles'][0]['Svg'] === '' &&
    $deUnits['dark_elves_highborn']['profiles'][0]['Svg'] === '',
    "Empire & Elfes Noirs V6 : Archidiacre (+2D Dissip.), Capitaine & Dynaste sans Svg corrompue"
);

// 25. Audit Zéro-Confiance de TOUTES les Règles V6 + Purge totale des FAQ + 21 Domaines vérifiés
$faqCount = 0;
foreach ($index as $meta) {
    $a = $repo->getArmy($meta['id']);
    foreach ($a['units'] as $u) {
        foreach ($u['rules'] ?? [] as $r) {
            $rl = strtolower(($r['name'] ?? '') . ' ' . ($r['description'] ?? ''));
            if (str_contains($rl, 'faq') || str_contains($rl, '**q.**') || str_contains($rl, 'direwolf')) {
                $faqCount++;
            }
        }
    }
}
assertTrue($faqCount === 0, "Purge complète : 0 entrée FAQ dans les règles spéciales des 17 armées (470 unités)");

// 25b. Domaines V6 vérifiés (Haute Magie Anathème de Vaul, Nécromancie Vigueur Infernale + 3+/7+/11+, Magie Noire Domination, Kislev Pluie d'Éclats)
$loresById = [];
foreach ($rules['lores_of_magic'] as $l) $loresById[$l['id']] = $l;
assertTrue(
    count($loresById['high_magic']['spells']) === 7 &&
    str_contains(json_encode($loresById['high_magic'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Anathème de Vaul') &&
    str_contains(json_encode($loresById['necromancy'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Vigueur Infernale') &&
    str_contains(json_encode($loresById['necromancy'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '3+/7+/11+') &&
    count($loresById['dark_magic']['spells']) === 7 &&
    str_contains(json_encode($loresById['dark_magic'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Domination') &&
    str_contains(json_encode($loresById['ice_magic'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "Pluie d'Éclats"),
    "21 Domaines de Magie V6 vérifiés : Haute Magie, Nécromancie, Magie Noire, Glace 100 % authentiques V6"
);

// 25c. Bêtes du Chaos : Général Seigneur Minotaure (Doombull) passe les Minotaures en Base !
$evDoombull = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'db1', 'unit_id' => 'forces_of_chaos_doombull', 'size' => 1, 'is_general' => true],
        ['uid' => 'db2', 'unit_id' => 'forces_of_chaos_minotaurs', 'size' => 3],
        ['uid' => 'db3', 'unit_id' => 'forces_of_chaos_minotaurs', 'size' => 3],
        ['uid' => 'db4', 'unit_id' => 'forces_of_chaos_beast_herd', 'size' => 12],
    ]
]);
assertTrue($evDoombull['entries'][1]['slot'] === 'core' && $evDoombull['slots']['core_counted'] === 3 && $evDoombull['valid'] === true, "Bêtes du Chaos V6 : Général Seigneur Minotaure (Doombull) passe les Minotaures en Base");

// 25d. Hommes-Lézards : Gardes des Temples exigent un Slann + Slann GB peut cumuler Bannière Magique & Plaques Sacrées
$evTgNoSlann = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'ls1', 'unit_id' => 'lizardmen_saurus_oldblood', 'size' => 1, 'is_general' => true],
        ['uid' => 'ls2', 'unit_id' => 'lizardmen_temple_guard', 'size' => 16],
    ]
]);
$evSlannBsbPlaque = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sb1', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'is_bsb' => true, 'lore' => 'Domaine des Cieux', 'magic_items' => ['common_war_banner', 'lizardmen_plaques_plaque_of_tepok']],
        ['uid' => 'sb2', 'unit_id' => 'lizardmen_saurus_warriors', 'size' => 16],
        ['uid' => 'sb3', 'unit_id' => 'lizardmen_skink_skirmishers', 'size' => 10],
        ['uid' => 'sb4', 'unit_id' => 'lizardmen_skink_skirmishers', 'size' => 10],
    ]
]);
assertTrue(
    count(array_filter($evTgNoSlann['errors'], fn($e) => str_contains($e, 'Gardes du Temple'))) > 0 &&
    $evSlannBsbPlaque['valid'] === true,
    "Hommes-Lézards V6 : Gardes du Temple (0-1 par Slann) & Slann GB cumule Bannière + Plaque Sacrée"
);

// 25e. Skavens : Encenseurs à Peste <= Moines de la Peste (règle Disciples)
$evSkCenser = $validator->validate($sk, [
    'army_id' => 'skaven', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sc1', 'unit_id' => 'skaven_warlord', 'size' => 1, 'is_general' => true],
        ['uid' => 'sc2', 'unit_id' => 'skaven_plague_censer_bearers', 'size' => 5],
    ]
]);
assertTrue(count(array_filter($evSkCenser['errors'], fn($e) => str_contains($e, 'Encenseurs à Peste'))) > 0, "Skavens V6 (Disciples) : Encenseurs à Peste bloqués sans Moines de la Peste");

// 25f. Royaumes Ogres : Trappeurs Gnoblars = 0-1 + 1 par Chasseur (donc 2 autorisés avec 1 Chasseur !)
$ogreArmy = $repo->getArmy('ogre_kingdoms');
$evOgreTrappers = $validator->validate($ogreArmy, [
    'army_id' => 'ogre_kingdoms', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'og1', 'unit_id' => 'ogre_kingdoms_tyrant', 'size' => 1, 'is_general' => true],
        ['uid' => 'og2', 'unit_id' => 'ogre_kingdoms_hunter', 'size' => 1],
        ['uid' => 'og3', 'unit_id' => 'ogre_kingdoms_ogre_bulls', 'size' => 4],
        ['uid' => 'og4', 'unit_id' => 'ogre_kingdoms_ogre_bulls', 'size' => 4],
        ['uid' => 'og5', 'unit_id' => 'ogre_kingdoms_ironguts', 'size' => 4],
        ['uid' => 'og6', 'unit_id' => 'ogre_kingdoms_gnoblar_trappers', 'size' => 8],
        ['uid' => 'og7', 'unit_id' => 'ogre_kingdoms_gnoblar_trappers', 'size' => 8],
    ]
]);
assertTrue($evOgreTrappers['valid'] === true, "Royaumes Ogres V6 : 2 unités de Trappeurs Gnoblars autorisées avec 1 Chasseur (0-1 + 1/Chasseur)");

// 25g. Hauts Elfes : Honneurs (hors Cœur Pur) partageables entre personnages différents
$seerHonour = array_values(array_filter($he['magic_items'], fn($m) => $m['category'] === 'honours' && $m['id'] !== 'high_elves_honours_pure_of_heart'))[0]['id'] ?? null;
if ($seerHonour) {
    $evHeHonours = $validator->validate($he, [
        'army_id' => 'high_elves', 'points_limit' => 2000,
        'entries' => [
            ['uid' => 'he1', 'unit_id' => 'high_elves_prince', 'size' => 1, 'is_general' => true, 'magic_items' => [$seerHonour, 'high_elves_honours_pure_of_heart']],
            ['uid' => 'he2', 'unit_id' => 'high_elves_commander', 'size' => 1, 'magic_items' => [$seerHonour]],
            ['uid' => 'he3', 'unit_id' => 'high_elves_silver_helms', 'size' => 5],
            ['uid' => 'he4', 'unit_id' => 'high_elves_silver_helms', 'size' => 5],
            ['uid' => 'he5', 'unit_id' => 'high_elves_archers', 'size' => 10],
        ]
    ]);
    assertTrue($evHeHonours['valid'] === true, "Hauts Elfes V6 : un même Honneur (hors Cœur Pur) peut être pris par plusieurs personnages différents");
}

// 25h. Comtes Vampires : Dragon de Sang (-1 Dé de Pouvoir) & Nécrarque Acolyte Noir (+1 Dé de Pouvoir)
$evVcBd = $validator->validate($vc, [
    'army_id' => 'vampire_counts', 'points_limit' => 2000,
    'entries' => [['uid' => 'bd1', 'unit_id' => 'vampire_counts_vampire_count', 'size' => 1, 'is_general' => true, 'magic_items' => ['vampire_counts_bloodlines_red_fury']]]
]);
$evVcNec = $validator->validate($vc, [
    'army_id' => 'vampire_counts', 'points_limit' => 2000,
    'entries' => [['uid' => 'nc1', 'unit_id' => 'vampire_counts_vampire_count', 'size' => 1, 'is_general' => true, 'magic_items' => ['vampire_counts_bloodlines_dark_acolyte']]]
]);
assertTrue(
    $evVcBd['entries'][0]['casting_dice'] === 0 && $evVcBd['entries'][0]['dispel_dice'] === 1 &&
    $evVcNec['entries'][0]['casting_dice'] === 2,
    "Comtes Vampires V6 : Dragon de Sang (-1D Pouvoir, Dissip. intacte) & Nécrarque Acolyte Noir (+1D Pouvoir)"
);

// 25i. Patrouille Frontalière interdit les Personnages Spéciaux + Analytics PU exacte (Prince sur Dragon = 7, Comte à pied = 1)
$evBpSc = $validator->validate($empire, [
    'army_id' => 'empire', 'mode' => 'border_patrol', 'points_limit' => 500, 'allow_special_characters' => true,
    'entries' => [['uid' => 'bp1', 'unit_id' => 'empire_valten_champion_of_sigmar', 'size' => 1, 'is_general' => true]]
]);
$anDragon = $analytics->analyze($he, $evDragon);
assertTrue(
    count(array_filter($evBpSc['errors'], fn($e) => str_contains($e, 'Personnages Spéciaux'))) > 0 &&
    $anDragon['total_unit_strength'] === (7 + 10 + 10 + 10),
    "Patrouille Frontalière interdit Perso. Spéciaux & PU V6 exacte (Prince sur Dragon = 7, 10 Heaumes = 20, 10 Archers = 10 -> 37)"
);

// 26. Vérification exhaustive des règles d'armée & limites conditionnelles (17 armées V6)
$dw2006 = $repo->getArmy('dwarfs_2006');
$bret = $repo->getArmy('bretonnia');
$tk = $repo->getArmy('tomb_kings');
$we = $repo->getArmy('wood_elves');
$de = $repo->getArmy('dark_elves');
$dow = $repo->getArmy('dogs_of_war');
$cd = $repo->getArmy('chaos_dwarfs');

// 26a. Hommes-Lézards : 2 Slanns + 2 Gardes du Temple à 3 000 pts = VALIDE (0-1 par Slann, pas 0-1 par armée !) + Marques Sacrées décalent Base->Spécial->Rare
$evLiz2Slann = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 3000,
    'entries' => [
        ['uid' => 'l1', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'lore' => 'Domaine des Cieux'],
        ['uid' => 'l2', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'lore' => 'Domaine de la Vie'],
        ['uid' => 'l3', 'unit_id' => 'lizardmen_temple_guard', 'size' => 16],
        ['uid' => 'l4', 'unit_id' => 'lizardmen_temple_guard', 'size' => 16],
        ['uid' => 'l5', 'unit_id' => 'lizardmen_saurus_warriors', 'size' => 16],
        ['uid' => 'l6', 'unit_id' => 'lizardmen_skink_skirmishers', 'size' => 10],
        ['uid' => 'l7', 'unit_id' => 'lizardmen_saurus_warriors', 'size' => 16, 'options' => ['blessed_spawning_of_sotek_the_serpent_god']],
        ['uid' => 'l8', 'unit_id' => 'lizardmen_saurus_warriors', 'size' => 16, 'options' => ['blessed_spawning_of_sotek_the_serpent_god', 'blessed_spawning_of_quetzl_the_protector_god']],
    ]
]);
assertTrue(
    $evLiz2Slann['valid'] === true &&
    $evLiz2Slann['entries'][6]['slot'] === 'special' &&
    $evLiz2Slann['entries'][7]['slot'] === 'rare',
    "Hommes-Lézards V6 : 2 Slanns + 2 Gardes du Temple (3 000 pts) VALIDE & Marques Sacrées (1->Spécial, 2->Rare)"
);

// 26b. Empire : Chevaliers des Ordres illimités en Base, mais Cercle Intérieur passe en Spécial et est strictement 0-1
$evEmpKnights = $validator->validate($empire, [
    'army_id' => 'empire', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'ek1', 'unit_id' => 'empire_elector_count', 'size' => 1, 'is_general' => true],
        ['uid' => 'ek2', 'unit_id' => 'empire_knights_of_the_knightly_orders', 'size' => 6, 'options' => ['knights_of_the_inner_circle']],
        ['uid' => 'ek3', 'unit_id' => 'empire_knights_of_the_knightly_orders', 'size' => 6],
        ['uid' => 'ek4', 'unit_id' => 'empire_knights_of_the_knightly_orders', 'size' => 6],
        ['uid' => 'ek5', 'unit_id' => 'empire_knights_of_the_knightly_orders', 'size' => 6],
    ]
]);
$evEmp2Ic = $validator->validate($empire, [
    'army_id' => 'empire', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'ek1', 'unit_id' => 'empire_elector_count', 'size' => 1, 'is_general' => true],
        ['uid' => 'ek2', 'unit_id' => 'empire_knights_of_the_knightly_orders', 'size' => 6, 'options' => ['knights_of_the_inner_circle']],
        ['uid' => 'ek3', 'unit_id' => 'empire_knights_of_the_knightly_orders', 'size' => 6, 'options' => ['knights_of_the_inner_circle']],
        ['uid' => 'ek4', 'unit_id' => 'empire_swordsmen', 'size' => 20],
    ]
]);
assertTrue(
    $evEmpKnights['valid'] === true &&
    $evEmpKnights['entries'][1]['slot'] === 'special' &&
    $evEmpKnights['entries'][2]['slot'] === 'core' &&
    count(array_filter($evEmp2Ic['errors'], fn($e) => str_contains($e, 'Cercle Intérieur'))) > 0,
    "Empire V6 : Chevaliers des Ordres illimités en Base, Cercle Intérieur passe en Spécial & strictement 0-1"
);

// 26c. Nains (LA 2006) : 2 Longues-Barbes autorisés avec 2 Guerriers Nains + 0-1 Rangers max
$evDw06Lb = $validator->validate($dw2006, [
    'army_id' => 'dwarfs_2006', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'dl1', 'unit_id' => 'dwarfs_2006_dwarf_lord', 'size' => 1, 'is_general' => true],
        ['uid' => 'dl2', 'unit_id' => 'dwarfs_2006_dwarf_warriors', 'size' => 16, 'options' => ['rangers']],
        ['uid' => 'dl3', 'unit_id' => 'dwarfs_2006_dwarf_warriors', 'size' => 16],
        ['uid' => 'dl4', 'unit_id' => 'dwarfs_2006_longbeards', 'size' => 16],
        ['uid' => 'dl5', 'unit_id' => 'dwarfs_2006_longbeards', 'size' => 16],
    ]
]);
$evDw062Rangers = $validator->validate($dw2006, [
    'army_id' => 'dwarfs_2006', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'dl1', 'unit_id' => 'dwarfs_2006_dwarf_lord', 'size' => 1, 'is_general' => true],
        ['uid' => 'dl2', 'unit_id' => 'dwarfs_2006_dwarf_warriors', 'size' => 16, 'options' => ['rangers']],
        ['uid' => 'dl3', 'unit_id' => 'dwarfs_2006_quarrellers', 'size' => 12, 'options' => ['rangers']],
        ['uid' => 'dl4', 'unit_id' => 'dwarfs_2006_dwarf_warriors', 'size' => 16],
    ]
]);
assertTrue(
    $evDw06Lb['valid'] === true &&
    count(array_filter($evDw062Rangers['errors'], fn($e) => str_contains($e, 'Rangers'))) > 0,
    "Nains (LA 2006) : 2 Longues-Barbes valides avec 2 Guerriers Nains & amélioration Rangers strictement 0-1"
);

// 26d. Bretonnie : 2 Chevaliers Pégases autorisés si Général sur Pégase Royal + Reliquaire du Graal exige Serment du Graal
$evBretPeg = $validator->validate($bret, [
    'army_id' => 'bretonnia', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'bp1', 'unit_id' => 'bretonnia_bretonnian_lord', 'size' => 1, 'is_general' => true, 'mount' => 'royal_pegasus'],
        ['uid' => 'bp2', 'unit_id' => 'bretonnia_paladin_battle_standard_bearer', 'size' => 1, 'is_bsb' => true],
        ['uid' => 'bp3', 'unit_id' => 'bretonnia_knights_of_the_realm', 'size' => 6],
        ['uid' => 'bp4', 'unit_id' => 'bretonnia_knights_of_the_realm', 'size' => 6],
        ['uid' => 'bp5', 'unit_id' => 'bretonnia_knight_errant', 'size' => 6],
        ['uid' => 'bp6', 'unit_id' => 'bretonnia_pegasus_knights', 'size' => 3],
        ['uid' => 'bp7', 'unit_id' => 'bretonnia_pegasus_knights', 'size' => 3],
    ]
]);
$evBretReliqBad = $validator->validate($bret, [
    'army_id' => 'bretonnia', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'br1', 'unit_id' => 'bretonnia_bretonnian_lord', 'size' => 1, 'is_general' => true],
        ['uid' => 'br2', 'unit_id' => 'bretonnia_paladin_battle_standard_bearer', 'size' => 1, 'is_bsb' => true],
        ['uid' => 'br3', 'unit_id' => 'bretonnia_knights_of_the_realm', 'size' => 6],
        ['uid' => 'br4', 'unit_id' => 'bretonnia_knights_of_the_realm', 'size' => 6],
        ['uid' => 'br5', 'unit_id' => 'bretonnia_knight_errant', 'size' => 6],
        ['uid' => 'br6', 'unit_id' => 'bretonnia_grail_reliquae_with_battle_pilgrims', 'size' => 6],
    ]
]);
assertTrue(
    $evBretPeg['valid'] === true &&
    count(array_filter($evBretReliqBad['errors'], fn($e) => str_contains($e, 'Reliquaire du Graal'))) > 0,
    "Bretonnie V6 : 2 Chevaliers Pégases valides avec Pégase Royal & Reliquaire du Graal bloqué sans Serment du Graal"
);

// 26e. Rois des Tombes : Chars = Spécial avec Prince des Tombes seul, Base avec Roi des Tombes + Arche des Âmes Damnées (165 pts Rare)
$evTkPrince = $validator->validate($tk, [
    'army_id' => 'tomb_kings', 'points_limit' => 1500,
    'entries' => [
        ['uid' => 'tp1', 'unit_id' => 'tomb_kings_tomb_prince', 'size' => 1, 'is_general' => true],
        ['uid' => 'tp2', 'unit_id' => 'tomb_kings_liche_priest', 'size' => 1, 'lore' => 'Incantations de Nehekhara'],
        ['uid' => 'tp3', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 16],
        ['uid' => 'tp4', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 16],
        ['uid' => 'tp5', 'unit_id' => 'tomb_kings_chariots', 'size' => 3],
    ]
]);
$evTkKing = $validator->validate($tk, [
    'army_id' => 'tomb_kings', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'tk1', 'unit_id' => 'tomb_kings_tomb_king', 'size' => 1, 'is_general' => true],
        ['uid' => 'tk2', 'unit_id' => 'tomb_kings_liche_priest', 'size' => 1, 'lore' => 'Incantations de Nehekhara'],
        ['uid' => 'tk3', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 16],
        ['uid' => 'tk4', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 16],
        ['uid' => 'tk5', 'unit_id' => 'tomb_kings_chariots', 'size' => 3],
        ['uid' => 'tk6', 'unit_id' => 'tomb_kings_casket_of_souls', 'size' => 1],
    ]
]);
assertTrue(
    $evTkPrince['entries'][4]['slot'] === 'special' &&
    $evTkKing['entries'][4]['slot'] === 'core' &&
    $evTkKing['entries'][5]['costs']['total'] === 165 &&
    $evTkKing['valid'] === true,
    "Rois des Tombes V6 : Chars Spécial (Prince) / Base (Roi des Tombes) & Arche des Âmes Damnées (165 pts Rare)"
);

// 26f. Skavens (Unité Principale) : Jezzails / Rats-Ogres / Globadiers ≤ Guerriers des Clans & Globadiers hors min Base
$evSkMainBad = $validator->validate($sk, [
    'army_id' => 'skaven', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sm1', 'unit_id' => 'skaven_warlord', 'size' => 1, 'is_general' => true],
        ['uid' => 'sm2', 'unit_id' => 'skaven_clanrats', 'size' => 20],
        ['uid' => 'sm3', 'unit_id' => 'skaven_poisoned_wind_globadiers', 'size' => 5],
        ['uid' => 'sm4', 'unit_id' => 'skaven_warplock_jezzails', 'size' => 3],
        ['uid' => 'sm5', 'unit_id' => 'skaven_warplock_jezzails', 'size' => 3],
    ]
]);
assertTrue(
    $evSkMainBad['slots']['core_counted'] === 1 &&
    count(array_filter($evSkMainBad['errors'], fn($e) => str_contains($e, 'Jezzails'))) > 0,
    "Skavens V6 (Unité Principale) : Jezzails ≤ Guerriers des Clans & Globadiers hors minimum de Base"
);

// 26g. Hordes & Bêtes du Chaos : Bestigors ≤ Hardes (Base avec Général Bête), 2 Enfants = 1 Rare, Chiens/Veneuses/Nurglings non 0-1, Élus 0-1
$evChaosRules = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'cr1', 'unit_id' => 'forces_of_chaos_beastlord', 'size' => 1, 'is_general' => true],
        ['uid' => 'cr2', 'unit_id' => 'forces_of_chaos_beast_herd', 'size' => 12],
        ['uid' => 'cr3', 'unit_id' => 'forces_of_chaos_beast_herd', 'size' => 12],
        ['uid' => 'cr4', 'unit_id' => 'forces_of_chaos_bestigor_herd', 'size' => 12],
        ['uid' => 'cr5', 'unit_id' => 'forces_of_chaos_flesh_hounds', 'size' => 5],
        ['uid' => 'cr6', 'unit_id' => 'forces_of_chaos_flesh_hounds', 'size' => 5],
        ['uid' => 'cr7', 'unit_id' => 'forces_of_chaos_spawn_of_chaos', 'size' => 1],
        ['uid' => 'cr8', 'unit_id' => 'forces_of_chaos_spawn_of_chaos', 'size' => 1],
    ]
]);
$evChaos2Chosen = $validator->validate($chaos, [
    'army_id' => 'forces_of_chaos', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'cc1', 'unit_id' => 'forces_of_chaos_lord_of_chaos', 'size' => 1, 'is_general' => true],
        ['uid' => 'cc2', 'unit_id' => 'forces_of_chaos_warriors_of_chaos', 'size' => 12, 'options' => ['chosen']],
        ['uid' => 'cc3', 'unit_id' => 'forces_of_chaos_warriors_of_chaos', 'size' => 12, 'options' => ['chosen']],
        ['uid' => 'cc4', 'unit_id' => 'forces_of_chaos_marauders_of_chaos', 'size' => 16],
    ]
]);
assertTrue(
    $evChaosRules['valid'] === true &&
    $evChaosRules['entries'][3]['slot'] === 'core' &&
    $evChaosRules['slots']['rare'] === 1 &&
    count(array_filter($evChaos2Chosen['errors'], fn($e) => str_contains($e, 'Élus du Chaos'))) > 0,
    "Chaos V6 : Bestigors Base (Général Bête), Chiens de Khorne illimités, 2 Enfants = 1 Rare & Élus 0-1"
);

// 26h. Royaumes Ogres : Désosseur exige Tyran, 1+ Buffles obligatoire, Lance-Ferraille ≤ unités Gnoblars
$evOgreBad = $validator->validate($ogreArmy, [
    'army_id' => 'ogre_kingdoms', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'ob1', 'unit_id' => 'ogre_kingdoms_slaughtermaster', 'size' => 1, 'is_general' => true, 'lore' => 'Gastromancie'],
        ['uid' => 'ob2', 'unit_id' => 'ogre_kingdoms_ironguts', 'size' => 4],
        ['uid' => 'ob3', 'unit_id' => 'ogre_kingdoms_gnoblar_scraplauncher', 'size' => 1],
    ]
]);
assertTrue(
    count(array_filter($evOgreBad['errors'], fn($e) => str_contains($e, 'Buffles Ogres'))) > 0 &&
    count(array_filter($evOgreBad['errors'], fn($e) => str_contains($e, 'Tyran'))) > 0 &&
    count(array_filter($evOgreBad['errors'], fn($e) => str_contains($e, 'Lance-Ferrailles'))) > 0,
    "Royaumes Ogres V6 : 1+ Buffles obligatoire, Désosseur exige Tyran & Lance-Ferraille ≤ unités Gnoblars"
);

// 26i. Elfes Sylvains : 1+ Gardes Sylvains obligatoire & Éclaireurs ≤ Gardes Sylvains
$evWeBad = $validator->validate($we, [
    'army_id' => 'wood_elves', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'wb1', 'unit_id' => 'wood_elves_highborn', 'size' => 1, 'is_general' => true],
        ['uid' => 'wb2', 'unit_id' => 'wood_elves_dryads', 'size' => 10],
        ['uid' => 'wb3', 'unit_id' => 'wood_elves_glade_guard_scouts', 'size' => 5],
    ]
]);
assertTrue(
    count(array_filter($evWeBad['errors'], fn($e) => str_contains($e, 'Gardes Sylvains (1+)'))) > 0 &&
    count(array_filter($evWeBad['errors'], fn($e) => str_contains($e, 'Éclaireurs Sylvains'))) > 0,
    "Elfes Sylvains V6 : 1+ Gardes Sylvains obligatoire & Éclaireurs ≤ Gardes Sylvains"
);

// 26j. Hauts Elfes : Garde Maritime illimitée en Base, Honneur Garde du Lion -> Lions Blancs en Spécial, Demoiselles exigent Alarielle
$evHeNew = $validator->validate($he, [
    'army_id' => 'high_elves', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'hn1', 'unit_id' => 'high_elves_prince', 'size' => 1, 'is_general' => true, 'magic_items' => ['high_elves_honours_lion_guard', 'high_elves_honours_pure_of_heart']],
        ['uid' => 'hn2', 'unit_id' => 'high_elves_lothern_sea_guard', 'size' => 12],
        ['uid' => 'hn3', 'unit_id' => 'high_elves_lothern_sea_guard', 'size' => 12],
        ['uid' => 'hn4', 'unit_id' => 'high_elves_archers', 'size' => 10],
        ['uid' => 'hn5', 'unit_id' => 'high_elves_0_1_white_lions', 'size' => 12],
    ]
]);
$evHeHandBad = $validator->validate($he, [
    'army_id' => 'high_elves', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'hh1', 'unit_id' => 'high_elves_prince', 'size' => 1, 'is_general' => true],
        ['uid' => 'hh2', 'unit_id' => 'high_elves_handmaidens_of_the_everqueen', 'size' => 10],
    ]
]);
assertTrue(
    $evHeNew['valid'] === true &&
    $evHeNew['entries'][4]['slot'] === 'special' &&
    count(array_filter($evHeHandBad['errors'], fn($e) => str_contains($e, 'Alarielle'))) > 0,
    "Hauts Elfes V6 : Garde Maritime illimitée, Garde du Lion -> Lions Blancs Spécial & Demoiselles exigent Alarielle"
);

// 26k. Elfes Noirs : 2 Chars à Sang-Froid = 1 Spécial, Garde Noire 0-1 sauf Malekith, Morathi/Hellebron exclusives
$evDeNew = $validator->validate($de, [
    'army_id' => 'dark_elves', 'points_limit' => 3000, 'allow_special_characters' => true,
    'entries' => [
        ['uid' => 'dn1', 'unit_id' => 'dark_elves_malekith_witch_king_of_naggaroth', 'size' => 1, 'is_general' => true, 'lore' => 'Magie Noire'],
        ['uid' => 'dn2', 'unit_id' => 'dark_elves_dark_elf_warriors', 'size' => 16],
        ['uid' => 'dn3', 'unit_id' => 'dark_elves_dark_elf_warriors', 'size' => 16],
        ['uid' => 'dn4', 'unit_id' => 'dark_elves_dark_riders', 'size' => 5],
        ['uid' => 'dn5', 'unit_id' => 'dark_elves_dark_riders', 'size' => 5],
        ['uid' => 'dn6', 'unit_id' => 'dark_elves_cold_one_chariots', 'size' => 1],
        ['uid' => 'dn7', 'unit_id' => 'dark_elves_cold_one_chariots', 'size' => 1],
        ['uid' => 'dn8', 'unit_id' => 'dark_elves_black_guard', 'size' => 12],
        ['uid' => 'dn9', 'unit_id' => 'dark_elves_black_guard', 'size' => 12],
    ]
]);
assertTrue(
    $evDeNew['valid'] === true &&
    $evDeNew['slots']['special'] === 1,
    "Elfes Noirs V6 : 2 Chars à Sang-Froid = 1 choix Spécial & Malekith lève le 0-1 de la Garde Noire"
);

// 26l. Orques & Gobelins : Kostos exige unité normale du même type & Géant (205 pts Rare) présent sans doublon Trolls
$ogArmy = $repo->getArmy('orcs_and_goblins');
$ogUnits = $repo->getUnitsById($ogArmy);
$evOgBigUnBad = $validator->validate($ogArmy, [
    'army_id' => 'orcs_and_goblins', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'ob1', 'unit_id' => 'orcs_and_goblins_orc_warboss', 'size' => 1, 'is_general' => true],
        ['uid' => 'ob2', 'unit_id' => 'orcs_and_goblins_orc_big_uns', 'size' => 15],
    ]
]);
assertTrue(
    count(array_filter($evOgBigUnBad['errors'], fn($e) => str_contains($e, 'Kostos Orques'))) > 0 &&
    isset($ogUnits['orcs_and_goblins_giant']) &&
    $ogUnits['orcs_and_goblins_giant']['slot'] === 'rare' &&
    $ogUnits['orcs_and_goblins_giant']['base_cost'] === 205 &&
    !isset($ogUnits['orcs_and_goblins_stone_trolls']),
    "Orques & Gobelins V6 : Kostos exige unité normale équivalente & Géant (205 pts Rare) présent"
);

// 26n. Audit global intégrité BDD : Roue Infernale (150), Cannibale fixe (75), Nains 2006 (CC5 F4 / Cd10), Bronzino (165), Hobgobelins hors min Base, 0 bug 2-pour-1
$skUnits2 = $repo->getUnitsById($sk);
$ogreUnits2 = $repo->getUnitsById($ogreArmy);
$dw06Units2 = $repo->getUnitsById($dw2006);
$dowUnits2 = $repo->getUnitsById($dow);
$vcUnits2 = $repo->getUnitsById($vc);
$twoForOneBug = 0;
foreach ($index as $meta) {
    $a = $repo->getArmy($meta['id']);
    foreach ($a['units'] as $u) {
        foreach (($u['slot_weights'] ?? []) as $w) {
            if ($w == 0.5 && !empty($u['variable_size'])) $twoForOneBug++;
        }
    }
}
assertTrue(
    $skUnits2['skaven_doomwheel']['base_cost'] === 150 &&
    $ogreUnits2['ogre_kingdoms_gorger']['base_cost'] === 75 &&
    $ogreUnits2['ogre_kingdoms_gorger']['variable_size'] === false &&
    $dw06Units2['dwarfs_2006_ironbreakers']['profiles'][0]['CC'] === '5' &&
    $dw06Units2['dwarfs_2006_hammerers']['profiles'][0]['F'] === '4' &&
    $dw06Units2['dwarfs_2006_slayers']['profiles'][0]['Cd'] === '10' &&
    $dowUnits2['dogs_of_war_bronzino_s_galloper_guns']['base_cost'] === 165 &&
    $vcUnits2['vampire_counts_0_1_black_coach']['profiles'][0]['E'] === '6' &&
    $twoForOneBug === 0,
    "Audit intégrité BDD 17 armées : Roue 150, Cannibale 75 fixe, Nains 2006 CC5/F4/Cd10, Bronzino 165, Carrosse E6 & 0 bug 2-pour-1"
);

// 26m. Mercenaires (Albion), Nains du Chaos (Seigneur non 0-1) & Kislev (Katarin/Boris exclusifs)
$evDowAlbion = $validator->validate($dow, [
    'army_id' => 'dogs_of_war', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'da1', 'unit_id' => 'dogs_of_war_mercenary_general', 'size' => 1, 'is_general' => true],
        ['uid' => 'da2', 'unit_id' => 'dogs_of_war_paymaster', 'size' => 1],
        ['uid' => 'da3', 'unit_id' => 'dogs_of_war_fenbeasts', 'size' => 1],
    ]
]);
$kisArmy = $repo->getArmy('kislev');
$evKisExcl = $validator->validate($kisArmy, [
    'army_id' => 'kislev', 'points_limit' => 3000, 'allow_special_characters' => true,
    'entries' => [
        ['uid' => 'ke1', 'unit_id' => 'kislev_tzarina_katarin_the_ice_queen', 'size' => 1, 'is_general' => true, 'lore' => 'Magie de Glace'],
        ['uid' => 'ke2', 'unit_id' => 'kislev_boris_ursus_the_red_tzar', 'size' => 1],
    ]
]);
$cdUnits2 = $repo->getUnitsById($cd);
assertTrue(
    count(array_filter($evDowAlbion['errors'], fn($e) => str_contains($e, 'Géants des Marais'))) > 0 &&
    $cdUnits2['chaos_dwarfs_chaos_dwarf_lord']['max_per_army'] === null &&
    $cdUnits2['chaos_dwarfs_bull_centaur_lord']['max_per_army'] === 1 &&
    count(array_filter($evKisExcl['errors'], fn($e) => str_contains($e, 'Katarin'))) > 0,
    "Mercenaires (Albion), Nains du Chaos (Seigneur illimité / Centaure 0-1) & Kislev (Katarin/Boris exclusifs)"
);

// 27. Mercenaires en choix Rare dans les autres armées V6 + restrictions officielles par armée & régiment
$empMercs = $repo->getMercenaryUnitsForArmy($empire);
$bretMercs = $repo->getMercenaryUnitsForArmy($bret);
$lizMercs = $repo->getMercenaryUnitsForArmy($liz);
$chaosMercs = $repo->getMercenaryUnitsForArmy($chaos);
$vcMercs = $repo->getMercenaryUnitsForArmy($vc);
$tichiLiz = array_values(array_filter($lizMercs, fn($m) => str_contains(strtolower($m['name_en']), 'tichi')))[0] ?? null;
$asarnilEmp = array_values(array_filter($empMercs, fn($m) => str_contains(strtolower($m['name_en']), 'asarnil')))[0] ?? null;
$longDrongChaos = array_filter($chaosMercs, fn($m) => str_contains(strtolower($m['name_en']), 'long drong'));
$cursedVc = array_filter($vcMercs, fn($m) => str_contains(strtolower($m['name_en']), 'cursed company'));
$evEmpWithMerc = $validator->validate($empire, [
    'army_id' => 'empire', 'points_limit' => 2000, 'allow_special_characters' => true,
    'entries' => [
        ['uid' => 'm1', 'unit_id' => 'empire_elector_count', 'size' => 1, 'is_general' => true],
        ['uid' => 'm2', 'unit_id' => 'empire_swordsmen', 'size' => 20],
        ['uid' => 'm3', 'unit_id' => 'empire_spearmen', 'size' => 20],
        ['uid' => 'm4', 'unit_id' => 'empire_handgunners', 'size' => 10],
        ['uid' => 'm5', 'unit_id' => 'merc__dogs_of_war_pikemen', 'size' => 15],
        ['uid' => 'm6', 'unit_id' => 'merc__dogs_of_war_gotrek_and_felix', 'size' => 2],
    ]
]);
assertTrue(
    count($empMercs) >= 25 &&
    count($bretMercs) === 0 &&
    $tichiLiz !== null && $tichiLiz['slot'] === 'special' &&
    $asarnilEmp !== null && ($asarnilEmp['slot_weights']['rare'] ?? 0) === 2 &&
    count($longDrongChaos) === 0 &&
    count($cursedVc) === 0 &&
    $evEmpWithMerc['valid'] === true && $evEmpWithMerc['slots']['rare'] === 2 && $evEmpWithMerc['slots']['heroes'] === 1,
    "Mercenaires V6 alliés : Rare Empire (Piquiers + Gotrek & Félix), interdit Bretonnie, Tichi-Huichi Spécial HL, Asarnil 2 Rares, exclusions Chaos/CV"
);

// 28. Personnages Spéciaux V6 ajoutés & corrigés (Vlad & Isabella 580, Tehenhauin 350, Oxyotl 140, Grom 335, Kurt 370, Ar-Ulric 275, Eltharion 255, Korhil 180, Be'lakor 650, Nurglitch 575, Malakai 130, Gotrek & Félix 475, Marco 155)
$vcUnits3 = $repo->getUnitsById($repo->getArmy('vampire_counts'));
$lizUnits3 = $repo->getUnitsById($repo->getArmy('lizardmen'));
$ogUnits3 = $repo->getUnitsById($repo->getArmy('orcs_and_goblins'));
$empUnits3 = $repo->getUnitsById($repo->getArmy('empire'));
$heUnits3 = $repo->getUnitsById($repo->getArmy('high_elves'));
$focUnits3 = $repo->getUnitsById($repo->getArmy('forces_of_chaos'));
$skUnits3 = $repo->getUnitsById($repo->getArmy('skaven'));
$dw06Units3 = $repo->getUnitsById($repo->getArmy('dwarfs_2006'));
$dowUnits3 = $repo->getUnitsById($repo->getArmy('dogs_of_war'));
assertTrue(
    $vcUnits3['vampire_counts_vlad_isabella_von_carstein']['base_cost'] === 580 &&
    $vcUnits3['vampire_counts_vlad_isabella_von_carstein']['can_be_general'] === true &&
    $lizUnits3['lizardmen_tehenhauin']['base_cost'] === 350 &&
    $lizUnits3['lizardmen_oxyotl']['base_cost'] === 140 &&
    $ogUnits3['orcs_and_goblins_grom_the_paunch']['base_cost'] === 335 &&
    $empUnits3['empire_kurt_helborg']['base_cost'] === 370 &&
    $empUnits3['empire_ar_ulric_emil_valgeir']['base_cost'] === 275 &&
    $heUnits3['high_elves_eltharion_swordmaster']['base_cost'] === 255 &&
    $heUnits3['high_elves_korhil']['base_cost'] === 180 &&
    $focUnits3['forces_of_chaos_belakor']['base_cost'] === 650 &&
    $skUnits3['skaven_nurglitch']['base_cost'] === 575 &&
    $dw06Units3['dwarfs_2006_malakai_goblin_hewer']['base_cost'] === 130 &&
    $dowUnits3['dogs_of_war_gotrek_and_felix']['base_cost'] === 475 &&
    $dowUnits3['dogs_of_war_marco_colombo']['base_cost'] === 155,
    "Personnages Spéciaux V6 : Vlad/Isabella corrigés (580) + 13 nouveaux persos vérifiés (Tehenhauin, Oxyotl, Grom, Kurt, Ar-Ulric, Eltharion, Korhil, Be'lakor, Nurglitch, Malakai, Gotrek/Félix, Marco)"
);

// 29. Armées Spéciales V6 : Hommes-Lézards des Terres du Sud (LA p. 74-75), Culte de Sotek, Clan Pestilens, Armée Tueuse, Culte de Slaanesh, Middenland, Sylvanie, Patrouille Maritime
$south = $repo->getArmy('lizardmen_southlands');
$evSouthOk = $validator->validate($south, [
    'army_id' => 'lizardmen_southlands', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 's1', 'unit_id' => 'lizardmen_southlands_scar_veteran', 'size' => 1, 'is_general' => true],
        ['uid' => 's2', 'unit_id' => 'lizardmen_southlands_skink_cohorts', 'size' => 16],
        ['uid' => 's3', 'unit_id' => 'lizardmen_southlands_skink_skirmishers', 'size' => 10],
        ['uid' => 's4', 'unit_id' => 'lizardmen_southlands_skink_skirmishers', 'size' => 10],
        ['uid' => 's5', 'unit_id' => 'lizardmen_southlands_horned_one_riders', 'size' => 5],
        ['uid' => 's6', 'unit_id' => 'lizardmen_southlands_saurus_warriors', 'size' => 16],
    ]
]);
$evSouthTooManySaurus = $validator->validate($south, [
    'army_id' => 'lizardmen_southlands', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 's1', 'unit_id' => 'lizardmen_southlands_slann', 'size' => 1, 'is_general' => true, 'lore' => 'Domaine des Cieux'],
        ['uid' => 's2', 'unit_id' => 'lizardmen_southlands_saurus_warriors', 'size' => 16],
    ]
]);
assertTrue(
    $evSouthOk['valid'] === true &&
    $evSouthOk['entries'][4]['costs']['total'] === 105 && // 5x21 pts Sang-Froid Cornus
    count(array_filter($evSouthTooManySaurus['errors'], fn($e) => str_contains($e, 'Kuraq Saurus'))) > 0,
    "Terres du Sud V6 (LA p. 74-75) : Sang-Froid Cornus (21 pts/fig), Saurus 0-1 par Kuraq & Slann 4e/5e gén."
);

$slayer = $repo->getArmy('slayer_army');
$evSlayerOk = $validator->validate($slayer, [
    'army_id' => 'slayer_army', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sl1', 'unit_id' => 'slayer_army_daemon_slayer', 'size' => 1, 'is_general' => true],
        ['uid' => 'sl2', 'unit_id' => 'slayer_army_troll_slayers', 'size' => 15],
        ['uid' => 'sl3', 'unit_id' => 'slayer_army_troll_slayers', 'size' => 15],
        ['uid' => 'sl4', 'unit_id' => 'slayer_army_doomseeker', 'size' => 1],
        ['uid' => 'sl5', 'unit_id' => 'slayer_army_goblin_hewer', 'size' => 1],
    ]
]);
$evSlayerTooManyDoom = $validator->validate($slayer, [
    'army_id' => 'slayer_army', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sl1', 'unit_id' => 'slayer_army_daemon_slayer', 'size' => 1, 'is_general' => true],
        ['uid' => 'sl2', 'unit_id' => 'slayer_army_troll_slayers', 'size' => 15],
        ['uid' => 'sl3', 'unit_id' => 'slayer_army_doomseeker', 'size' => 1],
        ['uid' => 'sl4', 'unit_id' => 'slayer_army_doomseeker', 'size' => 1],
    ]
]);
assertTrue(
    $evSlayerOk['valid'] === true &&
    $evSlayerOk['magic_summary']['total_dispel_dice'] === 4 &&
    count(array_filter($evSlayerTooManyDoom['errors'], fn($e) => str_contains($e, 'Chercheurs de Mort'))) > 0,
    "Armée Tueuse de Karak Kadrin (Tempête du Chaos) : 4D Dissip., Faucheuse Malakai & limite Chercheurs de Mort"
);

$sylv = $repo->getArmy('army_of_sylvania');
$evSylv = $validator->validate($sylv, [
    'army_id' => 'army_of_sylvania', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sy1', 'unit_id' => 'army_of_sylvania_vampire_count', 'size' => 1, 'is_general' => true, 'lore' => 'Nécromancie'],
        ['uid' => 'sy2', 'unit_id' => 'army_of_sylvania_militia', 'size' => 15, 'options' => ['crossbows']],
        ['uid' => 'sy3', 'unit_id' => 'army_of_sylvania_dire_wolves', 'size' => 5],
        ['uid' => 'sy4', 'unit_id' => 'army_of_sylvania_dire_wolves', 'size' => 5],
        ['uid' => 'sy5', 'unit_id' => 'army_of_sylvania_grave_guard', 'size' => 15, 'options' => ['drakenhof_guard']],
    ]
]);
$sea = $repo->getArmy('high_elf_sea_patrol');
$evSeaBad = $validator->validate($sea, [
    'army_id' => 'high_elf_sea_patrol', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'sp1', 'unit_id' => 'high_elf_sea_patrol_sea_lord', 'size' => 1, 'is_general' => true],
        ['uid' => 'sp2', 'unit_id' => 'high_elf_sea_patrol_sea_guard', 'size' => 15],
        ['uid' => 'sp3', 'unit_id' => 'high_elf_sea_patrol_sea_guard', 'size' => 15],
        ['uid' => 'sp4', 'unit_id' => 'high_elf_sea_patrol_sea_guard', 'size' => 15],
        ['uid' => 'sp5', 'unit_id' => 'high_elf_sea_patrol_sea_rangers', 'size' => 5],
    ]
]);
$slaan = $repo->getArmy('cult_of_slaanesh');
$evSlaanBadGen = $validator->validate($slaan, [
    'army_id' => 'cult_of_slaanesh', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'cs1', 'unit_id' => 'cult_of_slaanesh_druchii_anointed', 'size' => 1, 'is_general' => true],
        ['uid' => 'cs2', 'unit_id' => 'cult_of_slaanesh_devoted', 'size' => 12],
    ]
]);
$pest = $repo->getArmy('clan_pestilens');
$evPestBad = $validator->validate($pest, [
    'army_id' => 'clan_pestilens', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'cp1', 'unit_id' => 'clan_pestilens_plague_lord', 'size' => 1, 'is_general' => true],
        ['uid' => 'cp2', 'unit_id' => 'clan_pestilens_rotten_rodents', 'size' => 20],
    ]
]);
assertTrue(
    $evSylv['valid'] === true && $evSylv['slots']['core_counted'] === 3 &&
    $evSeaBad['limits']['max_special'] === 5 && count(array_filter($evSeaBad['errors'], fn($e) => str_contains($e, 'Rangers Maritimes'))) > 0 &&
    count(array_filter($evSlaanBadGen['errors'], fn($e) => str_contains($e, 'Sorcière'))) > 0 &&
    count(array_filter($evPestBad['errors'], fn($e) => str_contains($e, 'Moines de la Peste'))) > 0,
    "Armées Spéciales V6 (Sylvanie, Patrouille Maritime, Culte de Slaanesh, Clan Pestilens) : toutes règles officielles validées"
);

// 30. Retours utilisateurs V6 : compte d'unités hors personnages, étendards/bannières, profils montures (Sang-Froid), Flegme (Sang Froid) partout, Mercenaires manquants, Contemplation Slann & Itzl
// 30a. Compte d'unités exclut les personnages
assertTrue(
    $ev['character_count'] === 2 && $ev['unit_count'] === 4 && $ev['entry_count'] === 6,
    "Compte d'unités hors personnages : Empire = 2 personnages, 4 unités de troupes (6 entrées)"
);

// 30b. Profils de montures & équipages présents (Cavaliers sur Sang-Froid, Stégadon, Salamandres, Bretonnie, Empire, Chaos, EN, HE, Skavens)
$lizAllUnits = $repo->getUnitsById($liz);
$focAllUnits = $repo->getUnitsById($chaos);
$bretAllUnits = $repo->getUnitsById($bret);
$deAllUnits = $repo->getUnitsById($de);
$heAllUnits = $repo->getUnitsById($he);
$hasExactProf = static fn(array $u, string $exact): bool => count(array_filter($u['profiles'] ?? [], fn($p) => mb_strtolower(trim($p['name'] ?? ''), 'UTF-8') === mb_strtolower($exact, 'UTF-8'))) > 0;
$hasProf = static fn(array $u, string $kw): bool => count(array_filter($u['profiles'] ?? [], fn($p) => str_contains(mb_strtolower($p['name'] ?? '', 'UTF-8'), mb_strtolower($kw, 'UTF-8')))) > 0;
assertTrue(
    $hasExactProf($lizAllUnits['lizardmen_saurus_cavalry'], 'Sang-Froid') &&
    $hasProf($lizAllUnits['lizardmen_stegadon'], 'skink') &&
    $hasProf($lizAllUnits['lizardmen_salamander_hunting_packs'], 'skink') &&
    $hasExactProf($deAllUnits['dark_elves_cold_one_knights'], 'Sang-Froid') &&
    $hasProf($bretAllUnits['bretonnia_knights_of_the_realm'], 'destrier') &&
    $hasExactProf($bretAllUnits['bretonnia_pegasus_knights'], 'Pégase') &&
    $hasProf($heAllUnits['high_elves_silver_helms'], 'coursier') &&
    $hasProf($focAllUnits['forces_of_chaos_knights_of_chaos'], 'destrier') &&
    $hasProf($focAllUnits['forces_of_chaos_marauder_horsemen'], 'destrier'),
    "Profils de montures & équipages complets (Sang-Froid HL/EN, Skinks Stégadon/Salamandres, Destriers/Pégase/Coursier)"
);

// 30c. Flegme (Sang Froid) présent sur TOUTES les unités Hommes-Lézards + 0 unité sans règle sur les 25 armées
$missingCb = 0;
foreach (['lizardmen', 'lizardmen_southlands', 'cult_of_sotek'] as $laid) {
    $la = $repo->getArmy($laid);
    foreach ($la['units'] as $u) {
        $foundCb = count(array_filter($u['rules'] ?? [], fn($r) => str_contains(mb_strtolower($r['name'] ?? '', 'UTF-8'), 'sang froid'))) > 0;
        if (!$foundCb) $missingCb++;
    }
}
$zeroRulesGlobal = 0;
foreach ($index as $meta) {
    $a = $repo->getArmy($meta['id']);
    foreach ($a['units'] as $u) {
        if (empty($u['rules'])) $zeroRulesGlobal++;
    }
}
assertTrue(
    $missingCb === 0 && $zeroRulesGlobal === 0,
    "Règles spéciales complètes : Flegme (Sang Froid) sur 100 % des unités Hommes-Lézards & 0 unité sans règle sur les 25 armées"
);

// 30d. Étendards, états-majors & bannières magiques officiels V6
$hasCmd = static fn(array $u, string $kw): bool => count(array_filter($u['command_group'] ?? [], fn($c) => str_contains(mb_strtolower(($c['name_en'] ?? '') . ' ' . ($c['name'] ?? ''), 'UTF-8'), $kw))) > 0;
$southUnits = $repo->getUnitsById($south);
assertTrue(
    $hasCmd($focAllUnits['forces_of_chaos_marauder_horsemen'], 'standard') &&
    $hasCmd($focAllUnits['forces_of_chaos_daemonettes'], 'standard') &&
    $hasCmd($focAllUnits['forces_of_chaos_plaguebearers'], 'standard') &&
    $hasCmd($focAllUnits['forces_of_chaos_minotaurs'], 'standard') &&
    $hasCmd($southUnits['lizardmen_southlands_skink_cohorts'], 'standard') &&
    !$hasCmd($skUnits['skaven_clanrat_slaves'], 'standard') &&
    !$hasCmd($ogreUnits['ogre_kingdoms_leadbelchers'], 'standard') &&
    $ogUnits['orcs_and_goblins_savage_orc_big_uns']['unit_banner_allowance'] === 50 &&
    $bretAllUnits['bretonnia_pegasus_knights']['unit_banner_allowance'] === 0 &&
    $deAllUnits['dark_elves_corsairs']['unit_banner_allowance'] === 25 &&
    $deAllUnits['dark_elves_black_guard']['unit_banner_allowance'] === 50,
    "Étendards & Bannières V6 : Chaos (Cavaliers/Démonettes/Portepestes/Minotaures), Cohortes Skinks, Kostos Sauvages (50), Esclaves/Crache-Plomb sans étendard"
);

// 30e. Nouveaux Mercenaires V6 (Géants d'Albion 450 pts 2 Rares DoW seul, Amazones d'Anakonda 125 pts, Faucheuse de Malakai 130 pts, Asarnil visible)
$dowAll = $repo->getUnitsById($dow);
$lizMercs2 = $repo->getMercenaryUnitsForArmy($liz);
$heMercs2 = $repo->getMercenaryUnitsForArmy($he);
$empMercs2 = $repo->getMercenaryUnitsForArmy($empire);
$hasMercNamed = static fn(array $list, string $kw): bool => count(array_filter($list, fn($m) => str_contains(strtolower($m['name_en'] ?? ''), $kw))) > 0;
$evDowGiants = $validator->validate($dow, [
    'army_id' => 'dogs_of_war', 'points_limit' => 2000,
    'entries' => [
        ['uid' => 'g1', 'unit_id' => 'dogs_of_war_mercenary_general', 'size' => 1, 'is_general' => true],
        ['uid' => 'g2', 'unit_id' => 'dogs_of_war_paymaster', 'size' => 1, 'is_bsb' => true],
        ['uid' => 'g3', 'unit_id' => 'dogs_of_war_pikemen', 'size' => 15],
        ['uid' => 'g4', 'unit_id' => 'dogs_of_war_pikemen', 'size' => 15],
        ['uid' => 'g5', 'unit_id' => 'dogs_of_war_crossbowmen', 'size' => 10],
        ['uid' => 'g6', 'unit_id' => 'dogs_of_war_giants_of_albion', 'size' => 3],
        ['uid' => 'g7', 'unit_id' => 'dogs_of_war_anakonda_s_amazons', 'size' => 5],
    ]
]);
assertTrue(
    isset($dowAll['dogs_of_war_giants_of_albion']) &&
    isset($dowAll['dogs_of_war_anakonda_s_amazons']) &&
    isset($dowAll['dogs_of_war_malakai_makaisson_s_goblin_hewer']) &&
    $dowAll['dogs_of_war_asarnil_the_dragonlord']['is_special_character'] === false &&
    $evDowGiants['valid'] === true &&
    $evDowGiants['slots']['rare'] === 2 &&
    $evDowGiants['entries'][5]['costs']['total'] === 450 &&
    $evDowGiants['entries'][6]['costs']['total'] === 125 &&
    !$hasMercNamed($empMercs2, 'giants of albion') &&
    $hasMercNamed($lizMercs2, 'anakonda') &&
    $hasMercNamed($empMercs2, 'malakai') &&
    !$hasMercNamed($heMercs2, 'mengil'),
    "Mercenaires V6 complets : Géants d'Albion (450 pts, 2 Rares, DoW seul), Amazones d'Anakonda (125 pts, alliées HL), Faucheuse de Malakai (Empire), Mengil interdit HE"
);

// 30f. Hommes-Lézards V6 strict : Contemplation Slann (interdit Arme Magique) & Marque d'Itzl obligatoire pour Carnosaure / Sang-Froid
$evSlannSword = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [['uid' => 'sw', 'unit_id' => 'lizardmen_slann_mage_priest', 'size' => 1, 'is_general' => true, 'lore' => 'Domaine des Cieux', 'magic_items' => ['common_sword_of_might']]]
]);
$evCarnoNoItzl = $validator->validate($liz, [
    'army_id' => 'lizardmen', 'points_limit' => 2000,
    'entries' => [['uid' => 'ci', 'unit_id' => 'lizardmen_saurus_oldblood', 'size' => 1, 'is_general' => true, 'mount' => 'carnosaur']]
]);
assertTrue(
    count(array_filter($evSlannSword['errors'], fn($e) => str_contains($e, 'Contemplation'))) > 0 &&
    count(array_filter($evCarnoNoItzl['errors'], fn($e) => str_contains($e, "Marque Sacrée d'Itzl"))) > 0,
    "Hommes-Lézards V6 : Contemplation interdit Arme Magique au Slann & Marque d'Itzl requise pour Carnosaure/Sang-Froid"
);

// 31. Comptes utilisateurs, Base de données, Partage Public/Privé & Configuration alwaysdata
$adCfg = new Config(null, [
    'APP_ENV' => 'production',
    'DB_HOST' => 'mysql-demo.alwaysdata.net',
    'DB_NAME' => 'demo_war_creator',
    'DB_USER' => 'demo',
    'DB_PASS' => 'secret#pass',
]);
$adDb = $adCfg->dbConfig();
assertTrue(
    $adCfg->isProduction() === true &&
    $adDb['driver'] === 'mysql' &&
    $adDb['host'] === 'mysql-demo.alwaysdata.net' &&
    $adDb['database'] === 'demo_war_creator' &&
    $adDb['charset'] === 'utf8mb4',
    "Config alwaysdata : auto-détection MySQL + utf8mb4 + production"
);

$prevProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
assertTrue($adCfg->isHttpsRequest() === true, "Config alwaysdata : détection HTTPS via reverse proxy (X-Forwarded-Proto)");
if ($prevProto === null) unset($_SERVER['HTTP_X_FORWARDED_PROTO']); else $_SERVER['HTTP_X_FORWARDED_PROTO'] = $prevProto;

$dbOnline = new Database(new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:']));
$health = $dbOnline->healthCheck();
assertTrue($health['connected'] === true && $health['driver'] === 'sqlite', "Database::healthCheck() opérationnel");

$authA = new Auth($dbOnline, false);
$authB = new Auth($dbOnline, false);
$storeOnline = new RosterStore($dbOnline);

$uA = $authA->register('EmpereurKarl', 'karl@empire.v6', 'MotDePasseFort1');
$uB = $authB->register('ThorgrimRoi', 'thorgrim@karaz.v6', 'BarbeLongue99');
assertTrue($uA['id'] > 0 && $uB['id'] > 0 && $uA['id'] !== $uB['id'], "Auth : création de deux comptes distincts");

// Doublon email ou pseudo rejeté
$dupBlocked = false;
try {
    $authB->register('empereurkarl', 'autre@empire.v6', 'MotDePasseFort1');
} catch (\Throwable $e) {
    $dupBlocked = $e->getCode() === 409;
}
assertTrue($dupBlocked, "Auth : doublon de pseudo (insensible à la casse) bloqué (409)");

// Connexion par e-mail et par pseudo + rejet mauvais mot de passe
$authA->logout();
assertTrue($authA->currentUser() === null, "Auth : déconnexion efface la session");
$loggedEmail = $authA->login('karl@empire.v6', 'MotDePasseFort1');
assertTrue($loggedEmail['username'] === 'EmpereurKarl', "Auth : connexion par e-mail réussie");
$authA->logout();
$loggedUser = $authA->login('EmpereurKarl', 'MotDePasseFort1');
assertTrue($loggedUser['email'] === 'karl@empire.v6', "Auth : connexion par pseudo réussie");

$badPwdBlocked = false;
try {
    $authA->login('karl@empire.v6', 'MauvaisMotDePasse');
} catch (\Throwable $e) {
    $badPwdBlocked = $e->getCode() === 401;
}
assertTrue($badPwdBlocked, "Auth : mauvais mot de passe rejeté (401)");

// Protection CSRF
$csrf = $authA->getCsrfToken();
$csrfOk = true;
try { $authA->verifyCsrfToken($csrf); } catch (\Throwable $e) { $csrfOk = false; }
$csrfBadBlocked = false;
try { $authA->verifyCsrfToken('faux_jeton'); } catch (\Throwable $e) { $csrfBadBlocked = $e->getCode() === 403; }
assertTrue($csrfOk && $csrfBadBlocked, "Auth : vérification CSRF valide acceptée et faux jeton bloqué (403)");

// Isolation des listes privées vs partage public
$savedA = $storeOnline->saveRoster($uA['id'], $empireRoster, $empire, $ev);
assertTrue(count($storeOnline->listRostersForUser($uA['id'])) === 1 && count($storeOnline->listRostersForUser($uB['id'])) === 0, "RosterStore : isolation stricte des listes par compte");

$privBlocked = false;
try {
    $storeOnline->loadRoster($savedA['id'], $uB['id']);
} catch (\Throwable $e) {
    $privBlocked = $e->getCode() === 403;
}
assertTrue($privBlocked, "RosterStore : liste privée inaccessible aux autres comptes (403)");

// Passage en public -> lisible par B et invité, mais sauvegarde par B crée une copie sans écraser A
assertTrue($storeOnline->setVisibility($uA['id'], $savedA['id'], true) === true, "RosterStore : passage de la liste en mode public");
$publicLoadedByGuest = $storeOnline->loadRoster($savedA['id'], null);
assertTrue($publicLoadedByGuest['is_public'] === true && $publicLoadedByGuest['is_owner'] === false && $publicLoadedByGuest['author_username'] === 'EmpereurKarl', "RosterStore : liste publique lisible par un visiteur avec auteur");

$clonedByB = $storeOnline->saveRoster($uB['id'], array_merge($empireRoster, ['id' => $savedA['id'], 'name' => 'Copie de Thorgrim']), $empire, $ev);
assertTrue($clonedByB['id'] !== $savedA['id'] && $clonedByB['user_id'] === $uB['id'], "RosterStore : sauvegarder la liste publique d'un autre joueur crée une copie personnelle sans écraser l'original");
assertTrue($storeOnline->deleteRoster($uB['id'], $savedA['id']) === false, "RosterStore : un utilisateur ne peut pas supprimer la liste d'un autre compte");

// Mise à jour profil, changement de mot de passe & suppression compte en cascade
$updProf = $authA->updateProfile($uA['id'], 'KarlFranz_V6', 'empereur@altdorf.v6');
assertTrue($updProf['username'] === 'KarlFranz_V6' && $updProf['email'] === 'empereur@altdorf.v6', "Auth : mise à jour du profil");
$authA->changePassword($uA['id'], 'MotDePasseFort1', 'NouveauPassV6!');
$authA->logout();
$relog = $authA->login('empereur@altdorf.v6', 'NouveauPassV6!');
assertTrue($relog['id'] === $uA['id'], "Auth : changement de mot de passe effectif");

$authA->deleteAccount($uA['id'], 'NouveauPassV6!');
$cascadedGone = false;
try {
    $storeOnline->loadRoster($savedA['id'], null);
} catch (\Throwable $e) {
    $cascadedGone = $e->getCode() === 404;
}
assertTrue($authA->currentUser() === null && $cascadedGone, "Auth : suppression du compte supprime aussi ses listes en cascade (FK ON DELETE CASCADE)");

// =========================================================================
// TESTS TABLES SQL ARMÉES, MULTI-ÉDITIONS (V6/V7/V8/TOW) & WARHAMMER 40,000
// =========================================================================
$repoSql = new Repository(null, $dbOnline);
$syncInfo = $repoSql->syncCatalogToDatabase(true);
$sqlStats = $dbOnline->tableStats();
assertTrue($sqlStats['game_editions'] === 20, "SQL game_editions : 20 éditions synchronisées (9 Battle, 11 Warhammer 40K)");
assertTrue($sqlStats['armies'] === 33, "SQL armies : 33 armées en table SQL (25 Battle + 8 Warhammer 40K)");
assertTrue($sqlStats['army_units'] >= 650, "SQL army_units : {$sqlStats['army_units']} unités indexées en SQL");
assertTrue($sqlStats['army_magic_items'] >= 1000, "SQL army_magic_items : {$sqlStats['army_magic_items']} objets/reliques indexés en SQL");

$armies40k = $repoSql->getArmiesIndex('w40k');
assertTrue(count($armies40k) === 8, "Warhammer 40,000 : 8 factions officielles chargées depuis SQL");
foreach ($armies40k as $m40k) {
    $a40k = $repoSql->getArmy($m40k['id']);
    $ok40k = count($a40k['units']) >= 8;
    foreach ($a40k['units'] as $u40) {
        if (empty($u40['profiles'][0]['M_v10']) || empty($u40['profiles'][0]['CO_v10'])) {
            $ok40k = false;
        }
    }
    assertTrue($ok40k, "40K {$m40k['id']} : " . count($a40k['units']) . " unités avec profils classiques V4/V5 + V10 complets");
}

$bestiary40k = $repoSql->getBestiary('w40k');
assertTrue(count($bestiary40k) >= 75, "Bestiaire SQL 40K : " . count($bestiary40k) . " fiches techniques récupérées via JOIN SQL");

$calcSql = new CostCalculator($repoSql);
$v6Sql = new V6Validator($repoSql, $calcSql);
$rulesEngine = new RulesEngine($repoSql, $calcSql, $v6Sql);
$genMulti = new ArmyGenerator($repoSql, $v6Sql, $rulesEngine);

// Test WFB V8 (Pourcentages : Base >= 25%, Seigneurs <= 25%)
$v8UnderCore = $empireRoster;
$v8UnderCore['edition_id'] = 'wfb_v8';
$v8UnderCore['points_limit'] = 2000;
$evV8 = $rulesEngine->validate($empire, $v8UnderCore);
assertTrue($evV8['schema_type'] === 'percentages' && !$evV8['valid'] && count(array_filter($evV8['errors'], fn($e) => str_contains($e, '25 %'))) > 0, "Règles V8 : bloque une liste Empire sous le minimum de 25 % de Base");

// Test WFB The Old World (Personnages réunis <= 50%, GB + objets autorisée)
$evTow = $rulesEngine->validate($empire, array_merge($empireRoster, ['edition_id' => 'wfb_tow', 'points_limit' => 1200]));
assertTrue($evTow['edition_id'] === 'wfb_tow' && $evTow['schema_type'] === 'percentages' && $evTow['valid'] === true, "Règles The Old World : liste Empire valide en pourcentages TOW (Perso <= 50%, Base >= 25%)");

// Test Règles personnalisées (Custom Rules : autoriser un Seigneur sous 2000 pts en V6)
$lordUnder2000 = $empireRoster;
$lordUnder2000['points_limit'] = 1500;
$evV6Strict1500 = $rulesEngine->validate($empire, $lordUnder2000);
$lordUnder2000Custom = array_merge($lordUnder2000, ['custom_rules' => ['allow_lords_under_2000' => true]]);
$evV6Custom1500 = $rulesEngine->validate($empire, $lordUnder2000Custom);
assertTrue(!$evV6Strict1500['valid'] && $evV6Custom1500['valid'] && $evV6Custom1500['has_custom_rules'] === true, "Règles personnalisées : activer « Seigneur sous 2000 pts » rend valide la liste à 1500 pts");

// Test Warhammer 40,000 V4/V5 (FOC classique : 1-2 QG, 2-6 Troupes)
$smArmy = $repoSql->getArmy('w40k_space_marines');
$smRoster = [
    'game_system' => 'w40k',
    'edition_id' => 'w40k_v4',
    'army_id' => 'w40k_space_marines',
    'name' => 'Compagnie Ultramarines',
    'mode' => 'standard',
    'points_limit' => 1500,
    'entries' => [
        ['uid' => 'hq1', 'unit_id' => 'sm_captain', 'size' => 1, 'is_general' => true, 'magic_items' => ['sm_honour_vehement']],
        ['uid' => 'tr1', 'unit_id' => 'sm_intercessors', 'size' => 10, 'options' => ['sm_plasma']],
        ['uid' => 'tr2', 'unit_id' => 'sm_intercessors', 'size' => 10],
        ['uid' => 'el1', 'unit_id' => 'sm_terminators', 'size' => 5],
        ['uid' => 'hs1', 'unit_id' => 'sm_predator', 'size' => 1],
    ]
];
$ev40kV4 = $rulesEngine->validate($smArmy, $smRoster);
assertTrue($ev40kV4['valid'] === true && $ev40kV4['schema_type'] === 'foc_40k', "40K V4/V5 (FOC) : liste Space Marines valide (" . implode('; ', $ev40kV4['errors']) . ")");

// Test Warhammer 40,000 V10 (Règle des 3 + Max 1 Amélioration/Perso)
$smV10Bad = $smRoster;
$smV10Bad['edition_id'] = 'w40k_v10';
$smV10Bad['points_limit'] = 2000;
$smV10Bad['entries'][] = ['uid' => 'el2', 'unit_id' => 'sm_terminators', 'size' => 5];
$smV10Bad['entries'][] = ['uid' => 'el3', 'unit_id' => 'sm_terminators', 'size' => 5];
$smV10Bad['entries'][] = ['uid' => 'el4', 'unit_id' => 'sm_terminators', 'size' => 5]; // 4e unité Terminator -> interdit par Règle des 3 !
$ev40kV10Bad = $rulesEngine->validate($smArmy, $smV10Bad);
assertTrue(!$ev40kV10Bad['valid'] && count(array_filter($ev40kV10Bad['errors'], fn($e) => str_contains($e, 'Règle des 3'))) > 0, "40K V10 : Règle des 3 bloque une 4e escouade de Terminators");

// Auto-générateur 40K valide sur les 8 factions
$gen40kOk = 0;
foreach ($armies40k as $m40k) {
    $a40k = $repoSql->getArmy($m40k['id']);
    $g40k = $genMulti->generate($a40k, 1500, 'equilibree', 'standard', 'w40k_v10');
    if ($g40k['evaluation']['valid'] && $g40k['evaluation']['total_points'] > 0 && $g40k['evaluation']['total_points'] <= 1500) {
        $gen40kOk++;
    }
}
assertTrue($gen40kOk === 8, "Générateur Auto 40K V10 : {$gen40kOk}/8 factions génèrent une liste 100 % valide");

// Coûts V10 : paliers officiels et équipement gratuit, sans effet sur V4/V5
$cost40k = function (string $armyId, string $unitId, int $size, string $edition, array $options = []) use ($repoSql, $rulesEngine): int {
    return $rulesEngine->validate($repoSql->getArmy($armyId), [
        'edition_id' => $edition, 'points_limit' => 2000,
        'entries' => [['uid' => 'x', 'unit_id' => $unitId, 'size' => $size, 'options' => $options]],
    ])['total_points'];
};
assertTrue(
    $cost40k('w40k_orks', 'ork_boyz', 10, 'w40k_v10') === 80
    && $cost40k('w40k_orks', 'ork_boyz', 11, 'w40k_v10') === 170
    && $cost40k('w40k_orks', 'ork_boyz', 20, 'w40k_v10') === 170,
    "40K V10 : une escouade incomplète paie le palier supérieur"
);
assertTrue(
    $cost40k('w40k_space_marines', 'sm_intercessors', 5, 'w40k_v10', ['sm_plasma']) === 80
    && $cost40k('w40k_space_marines', 'sm_intercessors', 5, 'w40k_v4', ['sm_plasma']) === 100
    && $cost40k('w40k_tyranids', 'tyr_hive_tyrant', 1, 'w40k_v10', ['tyr_wings']) === 170,
    "40K V10 : équipement gratuit sauf écart officiel, payant en V4/V5"
);
// Fiches V4/V5 : points des codex 2006 à 2011
$codex = [
    ['w40k_space_marines', 'sm_intercessors', 5, 90], ['w40k_space_marines', 'sm_assault_intercessors', 10, 190],
    ['w40k_space_marines', 'sm_terminators', 5, 200], ['w40k_astra_militarum', 'am_kasrkin', 10, 165],
    ['w40k_orks', 'ork_boyz', 30, 180], ['w40k_tyranids', 'tyr_carnifex', 1, 160],
    ['w40k_aeldari', 'eld_wraithguard', 3, 105], ['w40k_necrons', 'nec_monolith', 1, 200],
];
$codexBad = array_filter($codex, fn($c) => $cost40k($c[0], $c[1], $c[2], 'w40k_v4') !== $c[3]);
assertTrue($codexBad === [], "40K V4/V5 : points des codex appliqués (" . count($codex) . " unités)");
$termV4 = CostCalculator::unitForEdition($repoSql->getUnitsById($smArmy)['sm_terminators'], 'w40k_v4');
assertTrue($termV4['profiles'][0]['PV'] === '1' && $termV4['profiles'][0]['Inv'] === '5+', "40K V4/V5 : un Terminator a 1 PV et une invulnérable de 5+");
$exocrine = $rulesEngine->validate($repoSql->getArmy('w40k_tyranids'), [
    'edition_id' => 'w40k_v4', 'entries' => [['uid' => 'x', 'unit_id' => 'tyr_exocrine', 'size' => 1]],
]);
assertTrue(count(array_filter($exocrine['errors'], fn($e) => str_contains($e, "n'existe pas en"))) === 1, "40K V4/V5 : une unité réservée à la V10 est refusée");
// Battle : profils et prix recoupés avec les livres d'armée V6
$battle = fn(string $army, string $unit): array => $repo->getUnitsById($repo->getArmy($army))["{$army}_{$unit}"];
assertTrue(
    $battle('high_elves', 'repeater_bolt_thrower')['profiles'][0]['PV'] === '3'
    && $battle('ogre_kingdoms', 'gorger')['profiles'][0]['I'] === '2'
    && $battle('orcs_and_goblins', 'savage_orc_shaman')['base_cost'] === 67
    && $battle('kislev', 'ice_witch')['base_cost'] === 60,
    "Battle V6 : profils et points corrigés (balistes 3 PV, Cannibale I2, Chaman Orque Sauvage 67, Sorcière de Glace 60)"
);
$valten = $battle('empire', 'valten_exalted_of_sigmar');
assertTrue(
    in_array('Ghal Maraz (Arme Magique)', $valten['default_equipment'], true) && $valten['option_groups'] === []
    && $repo->getMagicItemsForArmy($repo->getArmy('high_elves'))['common_war_banner']['cost'] === 20
    && $repo->getMagicItemsForArmy($repo->getArmy('empire'))['common_war_banner']['cost'] === 25,
    "Battle V6 : équipement compris des personnages spéciaux non refacturé, prix propres aux Hauts Elfes"
);
$ogrePatrol = $generator->generate($repo->getArmy('ogre_kingdoms'), 500, 'equilibree', 'border_patrol')['evaluation'];
assertTrue($ogrePatrol['valid'] && $ogrePatrol['total_points'] <= 500, "Générateur Auto : Patrouille Frontalière Ogre valide ({$ogrePatrol['total_points']} pts)");
$genV4Ok = 0;
foreach ($armies40k as $m40k) {
    $gV4 = $genMulti->generate($repoSql->getArmy($m40k['id']), 1500, 'equilibree', 'standard', 'w40k_v4');
    $genV4Ok += (int)($gV4['evaluation']['valid'] && $gV4['evaluation']['total_points'] <= 1500);
}
assertTrue($genV4Ok === 8, "Générateur Auto 40K V4/V5 : {$genV4Ok}/8 factions génèrent une liste valide");
$oblits = $rulesEngine->validate($repoSql->getArmy('w40k_chaos_space_marines'), [
    'edition_id' => 'w40k_v10', 'entries' => [['uid' => 'x', 'unit_id' => 'csm_obliterators', 'size' => 4]],
]);
assertTrue(count(array_filter($oblits['errors'], fn($e) => str_contains($e, 'effectif maximal'))) === 1, "40K V10 : effectif maximal de la fiche technique appliqué");

// Toutes les éditions : années, catalogue emprunté, schéma d'armée et générateur
$allEditions = $repoSql->getEditions();
$editionIds = array_column($allEditions, 'id');
foreach ($allEditions as $edition) {
    assertTrue(
        in_array($edition['catalog'] ?? $edition['id'], $editionIds, true)
        && ($edition['id'] === ($edition['catalog'] ?? $edition['id']) || ($edition['catalog_notice'] ?? '') !== '')
        && array_diff(array_column($edition['presets'], 'mode'), array_column($edition['modes'], 'id')) === [],
        "Édition {$edition['name']} ({$edition['years']}) : catalogue connu, emprunt signalé, formats cohérents"
    );
    $invalid = [];
    foreach ($repoSql->getArmiesIndex($edition['game_system']) as $meta) {
        foreach ($edition['modes'] as $m) {
            // La Patrouille Frontalière garde ses propres règles, testées plus haut
            if ($m['id'] === 'border_patrol') {
                continue;
            }
            $pts = ['brigade' => 3000, 'double_foc' => 3000, 'incursion' => 1000][$m['id']] ?? 2000;
            $evalGen = $genMulti->generate($repoSql->getArmy($meta['id']), $pts, 'equilibree', $m['id'], $edition['id'])['evaluation'];
            if (!$evalGen['valid'] || $evalGen['edition_id'] !== $edition['id']) {
                $invalid[] = "{$meta['id']}/{$m['id']} : " . implode(' ', $evalGen['errors']);
            }
        }
    }
    assertTrue($invalid === [], "Générateur {$edition['name']} : listes valides pour toutes les armées et tous les formats" . ($invalid ? ' — ' . implode(' | ', $invalid) : ''));
}

// Le générateur dépense le budget et respecte aussi les pourcentages de l'édition
foreach ([['wfb_v6', 'orcs_and_goblins', 2000, 'standard'], ['wfb_v8', 'lizardmen_southlands', 2500, 'standard'], ['wfb_v8', 'forces_of_chaos', 2500, 'standard'],
          ['w40k_v10', 'w40k_orks', 2000, 'standard'], ['w40k_v7', 'w40k_tau_empire', 3000, 'double_foc']] as [$edId, $genArmy, $genPts, $genMode]) {
    foreach (['equilibree', 'magie'] as $genStyle) {
        $ev = $genMulti->generate($repoSql->getArmy($genArmy), $genPts, $genStyle, $genMode, $edId)['evaluation'];
        assertTrue($ev['valid'] && $ev['total_points'] >= $genPts * 0.8, "Générateur {$edId} {$genArmy} ({$genStyle}) : liste valide de {$ev['total_points']} / {$genPts} pts");
    }
}

assertTrue($repoSql->getEdition('inconnue')['id'] === 'wfb_v6', 'Édition inconnue : repli sur Battle V6');
$bestiaryById = array_column($bestiary40k, null, 'id');
assertTrue(
    CostCalculator::unitForEdition($bestiaryById['sm_assault_intercessors'], 'w40k_v10')['base_cost'] === 75
    && CostCalculator::unitForEdition($bestiaryById['sm_assault_intercessors'], 'w40k_v4')['slot'] === 'fast_attack',
    'Bestiaire 40K : points V10 et fiche V4/V5 fournis pour chaque édition'
);

// Contrôles propres aux éditions ajoutées
$errorsOf = fn(string $armyId, string $edition, string $mode, array $entries): string => implode(' ', $rulesEngine->validate($repoSql->getArmy($armyId), [
    'edition_id' => $edition, 'mode' => $mode, 'points_limit' => 1000,
    'entries' => array_map(fn($e, $i) => ['uid' => "e{$i}", 'unit_id' => $e, 'size' => 5], $entries, array_keys($entries)),
])['errors']);
$cannons = $errorsOf('empire', 'wfb_v4', 'standard', array_fill(0, 3, 'empire_great_cannon'));
assertTrue(str_contains($cannons, 'Machines') && str_contains($cannons, 'Régiments') && str_contains($cannons, 'Aucun Général'), "Battle V4 : machines de guerre limitées à 25 %, régiments à 25 % minimum, Général obligatoire");
assertTrue($errorsOf('empire', 'wfb_v1', 'standard', ['empire_great_cannon']) === '', "Battle V1 : seule la limite de points est contrôlée");
$terminators = array_merge(['sm_captain'], array_fill(0, 3, 'sm_terminators'));
assertTrue(
    str_contains($errorsOf('w40k_space_marines', 'w40k_v11', 'incursion', $terminators), 'Règle des 2')
    && !str_contains($errorsOf('w40k_space_marines', 'w40k_v11', 'standard', $terminators), 'Règle des'),
    "40K V11 : 2 exemplaires par fiche en Incursion, 3 en Force de Frappe"
);
assertTrue(str_contains($errorsOf('w40k_space_marines', 'w40k_v8', 'brigade', $terminators), 'minimum 6 choix de Troupes'), "40K V8 : minimums de la Brigade appliqués");
$tauV2 = $rulesEngine->validate($repoSql->getArmy('w40k_tau_empire'), ['edition_id' => 'w40k_v2', 'entries' => []]);
assertTrue(str_contains($tauV2['catalog_notice'], "pas encore de livre"), "40K V2 : signale que les Tau n'existaient pas encore");

// Points et profils propres à chaque édition (data/unit_editions/)
$unitEditionErrors = [];
foreach (glob(dirname(__DIR__) . '/data/unit_editions/*.json') as $path) {
    $edId = basename($path, '.json');
    $sheet = json_decode((string)file_get_contents($path), true);
    $known = [];
    foreach ($repo->getArmiesIndex(explode('_', $edId)[0]) as $meta) {
        foreach ($repo->getArmy($meta['id'])['units'] as $u) {
            $known[$u['id']] = array_column(array_merge(...array_column($u['option_groups'] ?? [], 'options') ?: [[]]), 'id');
        }
    }
    foreach ($sheet['units'] as $unitId => $own) {
        $ok = isset($known[$unitId]) && in_array($own['sources'], [1, 2], true)
            && $own['base_cost'] + $own['model_cost'] * $own['min_size'] > 0
            && $own['min_size'] >= 1 && $own['max_size'] >= $own['min_size'] && $own['variable_size'] === ($own['max_size'] > $own['min_size'])
            && array_diff(array_keys($own['option_costs'] ?? []), $known[$unitId]) === [];
        if (!$ok) {
            $unitEditionErrors[] = "{$edId}/{$unitId}";
        }
    }
}
assertTrue($unitEditionErrors === [], 'Points par édition : unités et options connues, tailles et coûts cohérents ' . implode(', ', $unitEditionErrors));
$listOf = fn(string $armyId, string $edition, array $entries): array => $rulesEngine->validate($repoSql->getArmy($armyId), [
    'edition_id' => $edition, 'points_limit' => 3000, 'allow_special_characters' => true,
    'entries' => array_map(fn($e, $i) => ['uid' => "e{$i}", 'unit_id' => $e[0], 'size' => $e[1], 'options' => $e[2] ?? []], $entries, array_keys($entries)),
]);
$editionCosts = [
    ['w40k_space_marines', 'w40k_v8', 'sm_terminators', 5, [], 165], ['w40k_space_marines', 'w40k_v9', 'sm_intercessors', 10, [], 180],
    ['w40k_space_marines', 'w40k_v11', 'sm_intercessors', 10, [], 150], ['w40k_space_marines', 'w40k_v2', 'sm_terminators', 5, [], 325],
    ['w40k_tau_empire', 'w40k_v9', 'tau_strike', 10, [], 80], ['w40k_necrons', 'w40k_v7', 'nec_warriors', 10, [], 130],
    ['w40k_necrons', 'w40k_v11', 'nec_warriors', 11, [], 180], ['skaven', 'wfb_v8', 'skaven_clanrats', 45, [], 180],
    ['empire', 'wfb_v8', 'empire_halberdiers', 20, [], 120],
    ['w40k_necrons', 'w40k_v5', 'nec_lychguard', 5, ['nec_lych_shield'], 225], ['w40k_necrons', 'w40k_v8', 'nec_lychguard', 5, ['nec_lych_shield'], 130],
    ['w40k_necrons', 'w40k_v9', 'nec_triarch_stalker', 1, ['nec_stalker_gauss'], 125], ['w40k_necrons', 'w40k_v11', 'nec_flayed_ones', 10, [], 100],
];
$editionCostErrors = [];
foreach ($editionCosts as [$armyId, $edId, $unitId, $size, $options, $expected]) {
    $entry = $listOf($armyId, $edId, [[$unitId, $size, $options]])['entries'][0] ?? null;
    if ($entry['costs']['total'] !== $expected) {
        $editionCostErrors[] = "{$edId}/{$unitId} : {$entry['costs']['total']} au lieu de {$expected}";
    }
}
assertTrue($editionCostErrors === [], 'Points par édition : coûts appliqués ' . implode(', ', $editionCostErrors));
$rhinos = $listOf('w40k_space_marines', 'w40k_v11', array_fill(0, 4, ['sm_rhino', 1]));
assertTrue($rhinos['total_points'] === 4 * 75 + 10, '40K V11 : le 4e Rhino coûte 10 points de plus');
$items = $repoSql->getMagicItemsForArmy($repoSql->getArmy('w40k_space_marines'));
assertTrue(
    $items['sm_artificer_plate']['cost'] === 10 && $items['sm_artificer_plate']['cost_by_edition']['w40k_v11'] === 15
    && $items['sm_honour_vehement']['absent_editions'] === ['w40k_v11'],
    "40K : prix d'une Amélioration propre à la V11"
);
$mixed = $listOf('empire', 'wfb_v8', [['empire_halberdiers', 20], ['empire_0_1_reiksguard_on_foot_wd_310_uk', 10]]);
assertTrue(
    array_column($mixed['entries'], 'points_source') === ['confirmed', 'borrowed'] && str_contains($mixed['catalog_notice'], 'empruntés à Warhammer Battle V6')
    && $listOf('empire', 'wfb_v8', [['empire_halberdiers', 20]])['catalog_notice'] === '' && $listOf('bretonnia', 'wfb_v8', [['bretonnia_men_at_arms', 10]])['catalog_notice'] === '',
    "Points par édition : seules les unités empruntées sont signalées, un livre encore en vigueur ne l'est pas"
);
assertTrue(str_contains($errorsOf('w40k_astra_militarum', 'w40k_v8', 'standard', ['am_leontus']), "n'existe pas en"), "40K V8 : Leontus n'existait pas encore");

// Coût recopié du livre par le joueur
$costEntry = ['uid' => 'x', 'unit_id' => 'empire_swordsmen', 'size' => 20];
$costOf = fn(array $extra): array => $rulesEngine->validate($empire, ['edition_id' => 'wfb_v4', 'points_limit' => 1000, 'entries' => \WarCreator\RosterInput::entries([$costEntry + $extra])]);
$typed = $costOf(['custom_cost' => '333']);
assertTrue(
    $typed['total_points'] === 333 && $typed['category_points']['core'] === 333 && $typed['limits']['bands'][1]['points'] === 333
    && $typed['entries'][0]['costs']['is_custom'] && $typed['entries'][0]['costs']['catalog_total'] === $costOf([])['total_points'],
    "Coût saisi : repris dans le total, les catégories et les pourcentages"
);
assertTrue($costOf(['custom_cost' => 'x'])['total_points'] === $costOf([])['total_points'] && $costOf(['custom_cost' => -5])['total_points'] === 0, "Coût saisi : valeur non numérique ignorée, négative ramenée à 0");
$savedCost = $storeOnline->saveRoster($uB['id'], \WarCreator\RosterInput::roster(['army_id' => 'empire', 'edition_id' => 'wfb_v4', 'name' => 'V4', 'entries' => [$costEntry + ['custom_cost' => 333]]]), $empire, $typed);
assertTrue($storeOnline->loadRoster($savedCost['id'], $uB['id'])['entries'][0]['custom_cost'] === 333, "Coût saisi : conservé après sauvegarde");

$lostModes = [];
foreach ($allEditions as $edition) {
    foreach ($edition['modes'] as $m) {
        $savedMode = $storeOnline->saveRoster($uB['id'], ['army_id' => 'empire', 'edition_id' => $edition['id'], 'mode' => $m['id'], 'name' => 'Format', 'entries' => []], $empire, $typed);
        if ($storeOnline->loadRoster($savedMode['id'], $uB['id'])['mode'] !== $m['id']) {
            $lostModes[] = "{$edition['id']}/{$m['id']}";
        }
        $storeOnline->deleteRoster($uB['id'], $savedMode['id']);
    }
}
$savedMode = $storeOnline->saveRoster($uB['id'], ['army_id' => 'empire', 'edition_id' => 'wfb_v6', 'mode' => 'brigade', 'name' => 'Format', 'entries' => []], $empire, $typed);
assertTrue($lostModes === [] && $savedMode['mode'] === 'standard', 'Format de jeu : conservé à la sauvegarde pour toutes les éditions, inconnu ramené à standard ' . implode(' ', $lostModes));
$storeOnline->deleteRoster($uB['id'], $savedMode['id']);

// Synchronisation du catalogue : rien à faire si les JSON n'ont pas bougé, reprise sinon
$syncIdle = (new Repository(null, $dbOnline))->syncCatalogToDatabase(false);
$dbOnline->pdo()->exec("UPDATE armies SET name = 'périmé' WHERE id = 'empire'");
$dbOnline->setMeta('catalog_fingerprint', 'ancienne');
$repoStale = new Repository(null, $dbOnline);
assertTrue(
    $syncIdle['synced'] === false && $repoStale->getArmiesIndex('wfb')[0]['name'] !== 'périmé' && $repoStale->syncCatalogToDatabase(false)['synced'] === false,
    "SQL catalogue : resynchronisé uniquement quand les fichiers JSON changent"
);

// Sauvegarde en SQL liée au compte avec game_system, edition_id et custom_rules
$saved40k = $storeOnline->saveRoster($uB['id'], array_merge($smRoster, ['edition_id' => 'w40k_v10', 'custom_rules' => ['max_enhancements' => 4]]), $smArmy, $ev40kV4);
$loaded40k = $storeOnline->loadRoster($saved40k['id'], $uB['id']);
assertTrue(
    $loaded40k['game_system'] === 'w40k'
    && $loaded40k['edition_id'] === 'w40k_v10'
    && ($loaded40k['custom_rules']['max_enhancements'] ?? 0) === 4,
    "RosterStore SQL : sauvegarde & chargement d'une liste 40K V10 + règles personnalisées liée au compte"
);

// =========================================================================
// SÉCURITÉ : contenu des listes partagées, sessions, essais de mot de passe, messages d'erreur
// =========================================================================
$xss = '"><img src=x onerror=alert(1)>';
$hostile = $storeOnline->saveRoster($uB['id'], ['army_id' => 'empire', 'name' => 'Piège', 'custom_rules' => ['x"y' => 1, 'ok' => [1]], 'entries' => [
    ['uid' => 'a' . $xss, 'unit_id' => 'empire_swordsmen', 'size' => $xss, 'wizard_level' => $xss, 'options' => $xss, 'command' => [[$xss]], 'inconnu' => $xss], 'pas une unité',
]], $empire, $ev);
$hostileEntry = $storeOnline->loadRoster($hostile['id'], $uB['id'])['entries'][0];
assertTrue($hostileEntry['size'] === 1 && $hostileEntry['wizard_level'] === 0 && $hostileEntry['options'] === [] && $hostileEntry['command'] === []
    && !isset($hostileEntry['inconnu']) && preg_match('/^[\w-]+$/', $hostileEntry['uid']) === 1 && count($hostile['entries']) === 1 && $hostile['custom_rules'] === [],
    "RosterInput : HTML glissé dans l'effectif, l'identifiant ou les options d'une liste retiré");
$cleanIn = [['uid' => 'u_1', 'unit_id' => 'empire_swordsmen', 'custom_name' => "Garde d'Altdorf", 'size' => 24, 'options' => ['shield'], 'command' => ['musician'], 'mount' => null, 'wizard_level' => 0, 'lore' => '', 'is_general' => false, 'is_bsb' => false, 'magic_items' => ['a', 'a']]];
assertTrue(\WarCreator\RosterInput::entries($cleanIn) === $cleanIn, "RosterInput : une unité normale ressort inchangée");

$phone = new Auth($dbOnline, false);
$phone->login('thorgrim@karaz.v6', 'BarbeLongue99');
$authB->changePassword($uB['id'], 'BarbeLongue99', 'BarbeLongue100');
assertTrue($authB->currentUser() !== null && $phone->currentUser() === null, "Auth : changer le mot de passe déconnecte les autres appareils");

// Mot de passe oublié
$failCode = static function (callable $run): int {
    try { $run(); } catch (\Throwable $e) { return (int)$e->getCode(); }
    return 0;
};
$resetPdo = $dbOnline->pdo();
assertTrue($authB->createPasswordReset('inconnu@karaz.v6') === null, "Mot de passe oublié : aucune erreur pour une adresse inconnue");
$oldLink = $authB->createPasswordReset('Thorgrim@Karaz.v6');
$link = $authB->createPasswordReset('thorgrim@karaz.v6');
$storedHash = $resetPdo->query('SELECT token_hash FROM password_resets')->fetchAll(PDO::FETCH_COLUMN);
assertTrue($storedHash === [hash('sha256', $link['token'])], "Mot de passe oublié : un seul lien par compte, gardé sous forme d'empreinte");
assertTrue($failCode(fn() => $authB->resetPassword($oldLink['token'], 'BarbeLongue101')) === 400, "Mot de passe oublié : l'ancien lien ne marche plus");
assertTrue($failCode(fn() => $authB->resetPassword($link['token'], 'court')) === 400 && $authB->currentUser() !== null, "Mot de passe oublié : un mot de passe trop court ne consomme pas le lien");
$authB->resetPassword($link['token'], 'BarbeLongue101');
assertTrue($authB->currentUser() === null && $phone->login('thorgrim@karaz.v6', 'BarbeLongue101')['id'] === $uB['id'], "Mot de passe oublié : nouveau mot de passe actif, anciennes sessions fermées");
assertTrue($failCode(fn() => $authB->resetPassword($link['token'], 'BarbeLongue102')) === 400, "Mot de passe oublié : le lien ne sert qu'une fois");
$link = $authB->createPasswordReset('thorgrim@karaz.v6');
$resetPdo->exec('UPDATE password_resets SET expires_at = ' . (time() - 1));
assertTrue($failCode(fn() => $authB->resetPassword($link['token'], 'BarbeLongue102')) === 400, "Mot de passe oublié : lien expiré refusé");
assertTrue($failCode(fn() => $authB->createPasswordReset('thorgrim@karaz.v6')) === 429, "Mot de passe oublié : demandes limitées par adresse");
$resetPdo->exec("DELETE FROM auth_attempts");
$link = $authB->createPasswordReset('thorgrim@karaz.v6');
$phone->changePassword($uB['id'], 'BarbeLongue101', 'BarbeLongue100');
assertTrue($failCode(fn() => $authB->resetPassword($link['token'], 'BarbeLongue102')) === 400, "Mot de passe oublié : changer le mot de passe annule le lien");
$phone->logout();
$_SERVER['HTTP_HOST'] = 'pirate.example';
$noUrl = new \WarCreator\Config(sys_get_temp_dir(), ['APP_URL' => '']);
assertTrue($noUrl->publicUrl() === 'https://war-creator.alwaysdata.net' && (new \WarCreator\Mailer($noUrl))->sender() === 'war-creator@alwaysdata.net', "E-mail : le lien ignore l'en-tête Host du visiteur");
unset($_SERVER['HTTP_HOST']);

$lastCode = 0;
for ($i = 0; $i < 11; $i++) {
    $_SERVER['REMOTE_ADDR'] = "10.0.0.{$i}";
    try { $phone->login($i % 2 ? 'ThorgrimRoi' : 'thorgrim@karaz.v6', $i < 10 ? 'x' : 'BarbeLongue100'); } catch (\Throwable $e) { $lastCode = $e->getCode(); }
}
unset($_SERVER['REMOTE_ADDR']);
assertTrue($lastCode === 429 && $phone->currentUser() === null, "Auth : essais limités par compte même en changeant d'adresse IP");

$previousLog = ini_set('error_log', '/dev/null');
assertTrue(!str_contains(\WarCreator\Http::publicMessage(new PDOException('SQLSTATE secret')), 'secret') && \WarCreator\Http::publicMessage(new RuntimeException('Liste introuvable')) === 'Liste introuvable', "Http : les erreurs SQL ne sont pas montrées aux visiteurs");
ini_set('error_log', (string)$previousLog);

// =========================================================================
// JOURNAL DE PARTIES
// =========================================================================
require_once dirname(__DIR__) . '/src/GameJournal.php';
$journal = new \WarCreator\GameJournal($dbOnline, $authA);
$journalRefuses = static function (callable $task): int {
    try {
        $task();
    } catch (RuntimeException $e) {
        return $e->getCode();
    }
    return 0;
};
$dbOnline->pdo()->exec("INSERT INTO users (id, username, email, password_hash, created_at, updated_at) VALUES (9001, 'rival', 'rival@example.test', 'h', '2026', '2026')");
$game = ['roster_id' => $saved40k['id'], 'roster_name' => 'Ma liste', 'game_system' => 'w40k', 'edition_id' => 'w40k_v10', 'army_name' => 'Space Marines',
    'points' => 2000, 'opponent' => 'Léa', 'opponent_army' => 'Orks', 'played_on' => '2026-12-20', 'result' => 'win', 'score_for' => '72', 'score_against' => ''];
$journal->save($uB['id'], $game);
$logged = $journal->listForUser($uB['id'])[0];
assertTrue($logged['score_for'] === 72 && $logged['score_against'] === null && $logged['roster_id'] === $saved40k['id'], "Journal : partie enregistrée avec sa liste, score adverse laissé vide");
$journal->save($uB['id'], ['id' => $logged['id'], 'result' => 'draw', 'score_against' => 72] + $game);
assertTrue(count($journal->listForUser($uB['id'])) === 1 && $journal->listForUser($uB['id'])[0]['result'] === 'draw', "Journal : correction d'une partie sans doublon");
$journal->save(9001, $game);
assertTrue($journal->listForUser(9001)[0]['roster_id'] === null, "Journal : la liste d'un autre compte n'est pas rattachée");
assertTrue(
    $journalRefuses(fn() => $journal->delete(9001, $logged['id'])) === 404 && $journalRefuses(fn() => $journal->save(9001, ['id' => $logged['id']] + $game)) === 404,
    "Journal : un autre compte ne peut ni modifier ni supprimer la partie"
);
assertTrue(
    $journalRefuses(fn() => $journal->save($uB['id'], ['played_on' => '2026-02-31'] + $game)) === 400 && $journalRefuses(fn() => $journal->save($uB['id'], ['result' => 'x'] + $game)) === 400,
    "Journal : date ou résultat invalide refusé"
);
$losses = ['turns' => 5, 'units' => [
    ['uid' => 'u1', 'unit_id' => 'sm_intercessors', 'name' => 'Intercessors', 'points' => 80, 'size' => 5, 'alive' => 12, 'wounds_lost' => 1, 'status' => 'half', 'kills' => 2, 'html' => '<b>'],
    ['uid' => 'u2', 'status' => 'inconnu'], 'x',
]];
$journal->save(9001, ['played_on' => '2026-12-21', 'losses' => $losses] + $game);
$played = $journal->listForUser(9001)[0];
assertTrue(
    $played['losses'] === ['turns' => 5, 'units' => [['uid' => 'u1', 'unit_id' => 'sm_intercessors', 'name' => 'Intercessors', 'points' => 80, 'size' => 5, 'alive' => 5, 'wounds_lost' => 1, 'status' => 'half', 'kills' => 2]]],
    "Journal : les pertes du mode partie sont gardées, bornées et sans champ inconnu"
);
$journal->save(9001, ['id' => $played['id'], 'result' => 'loss'] + $game);
$corrected = array_values(array_filter($journal->listForUser(9001), static fn(array $g): bool => $g['id'] === $played['id']))[0];
assertTrue($corrected['result'] === 'loss' && $corrected['losses'] === $played['losses'], "Journal : corriger une partie garde ses pertes");
$storeOnline->deleteRoster($uB['id'], $saved40k['id']);
$orphan = $journal->listForUser($uB['id'])[0];
assertTrue($orphan['roster_id'] === null && $orphan['roster_name'] === 'Ma liste', "Journal : la partie survit à la suppression de la liste");

// =========================================================================
// COLLECTION ET PEINTURE
// =========================================================================
require_once dirname(__DIR__) . '/src/Collection.php';
$collectionRepo = new Repository();
$collection = new \WarCreator\Collection($dbOnline, $authA, $collectionRepo, new CostCalculator($collectionRepo));
$owner = $uB['id'];
$collection->save($owner, [
    ['unit_id' => 'dwarfs_2001_warriors', 'army_id' => 'dwarfs_2001', 'to_build' => 5, 'to_paint' => '10', 'painted' => 15],
    ['unit_id' => 'dogs_of_war_cannon', 'army_id' => 'dogs_of_war', 'painted' => 1],
]);
$warriors2006 = ['army_id' => 'dwarfs_2006', 'edition_id' => 'wfb_v6', 'entries' => [
    ['unit_id' => 'dwarfs_2006_dwarf_warriors', 'size' => 20], ['unit_id' => 'dwarfs_2006_dwarf_warriors', 'size' => 20],
    ['unit_id' => 'dwarfs_2006_cannon', 'size' => 1],
]];
$checked = $collection->check($owner, $warriors2006);
assertTrue(
    count($checked['units']) === 2 && $checked['units'][0]['needed'] === 40 && $checked['units'][0]['owned'] === 30 && $checked['units'][0]['missing'] === 10
        && $checked['units'][0]['painted'] === 15 && $checked['missing'] === 11,
    "Collection : deux régiments s'additionnent, les Guerriers Nains servent aux deux livres, un canon mercenaire n'est pas un canon nain"
);
$mercRoster = ['army_id' => 'empire', 'edition_id' => 'wfb_v6', 'entries' => [['unit_id' => 'merc__dogs_of_war_cannon']]];
$mercCheck = $collection->check($owner, $mercRoster);
assertTrue($mercCheck['missing'] === 0 && $mercCheck['units'][0]['unit_id'] === 'dogs_of_war_cannon', "Collection : un mercenaire recruté par une autre armée est reconnu");
assertTrue($collection->check(9001, $mercRoster)['missing'] === 1 && $collection->listForUser(9001) === [], "Collection : propre à chaque compte");
$collection->save($owner, [['unit_id' => 'dogs_of_war_cannon', 'army_id' => 'dogs_of_war', 'to_build' => -3]]);
assertTrue(array_column($collection->listForUser($owner), 'unit_id') === ['dwarfs_2001_warriors'], "Collection : une unité à zéro disparaît");
$failsBefore = $collection->listForUser($owner);
assertTrue(
    $journalRefuses(fn() => $collection->save($owner, [['unit_id' => 'dwarfs_2001_warriors', 'army_id' => 'dwarfs_2001', 'painted' => 1], ['unit_id' => 'inconnue', 'army_id' => 'empire', 'painted' => 1]])) === 400
        && $journalRefuses(fn() => $collection->save($owner, [['unit_id' => 'x', 'army_id' => '../empire', 'painted' => 1]])) === 400
        && $journalRefuses(fn() => $collection->save($owner, 'x')) === 400 && $collection->listForUser($owner) === $failsBefore,
    "Collection : une unité inconnue est refusée sans rien enregistrer"
);
$keys = static fn(string ...$armies): array => array_map(static fn(string $a): string => \WarCreator\Collection::modelKey($a, 'Spearmen'), $armies);
assertTrue($keys('empire')[0] === $keys('army_of_middenland')[0] && $keys('empire')[0] !== $keys('high_elves')[0], "Collection : les Lanciers de l'Empire ne sont pas ceux des Hauts Elfes");

// =========================================================================
// DONNÉES PERSONNELLES
// =========================================================================
$weak = static function (string $password) use ($authA): bool {
    try {
        $authA->register('Faible', 'faible@reikland.v6', $password);
    } catch (\Throwable $e) {
        return $e->getCode() === 400;
    }
    return false;
};
assertTrue($weak('motdepasse') && $weak('Motdepasse') && $weak('motdepasse1'), "Auth : un mot de passe de moins de 3 types de caractères est refusé");

$accounts = new \WarCreator\AccountData($dbOnline);
$export = $accounts->export($uB['id']);
assertTrue($export['compte']['email'] === 'thorgrim@karaz.v6' && count($export['journal']) === 1 && $export['collection'][0]['painted'] === 15 && !str_contains((string)json_encode($export), '$2y$'), "Compte : l'export contient le profil et le journal, sans le mot de passe");

$pdoAcc = $dbOnline->pdo();
$now = strtotime('2026-12-22 12:00:00 UTC');
$addUser = static function (int $id, string $lastLogin) use ($pdoAcc): void {
    $pdoAcc->prepare('INSERT INTO users (id, username, email, password_hash, created_at, updated_at, last_login_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$id, "dormeur{$id}", "dormeur{$id}@example.test", 'h', '2020-01-01 00:00:00', '2020-01-01 00:00:00', $lastLogin]);
};
$exists = static fn(int $id): bool => (bool)$pdoAcc->query("SELECT COUNT(*) FROM users WHERE id = {$id}")->fetchColumn();
$pdoAcc->exec("UPDATE users SET created_at = '2026-12-01 00:00:00', last_login_at = '2026-12-01 00:00:00'");
$addUser(9101, '2020-06-01 00:00:00');
$addUser(9102, '2025-06-01 00:00:00');
$mails = [];
$post = static function (string $to) use (&$mails): bool {
    $mails[] = $to;
    return true;
};
$accounts->removeInactive(static fn(): bool => false, $now);
$accounts->removeInactive(static fn(): bool => false, $now + 90 * 86400);
assertTrue($exists(9101), "Comptes inactifs : rien n'est supprimé si l'avertissement n'est pas parti");
$accounts->removeInactive($post, $now);
$accounts->removeInactive($post, $now + 29 * 86400);
assertTrue($mails === ['dormeur9101@example.test'] && $exists(9101), "Comptes inactifs : un seul avertissement, et 30 jours pour réagir");
$pdoAcc->exec("UPDATE users SET last_login_at = '2026-12-30 00:00:00' WHERE id = 9101");
$accounts->removeInactive($post, $now + 31 * 86400);
assertTrue($exists(9101), "Comptes inactifs : une connexion garde le compte");
$pdoAcc->exec("UPDATE users SET last_login_at = '2020-06-01 00:00:00' WHERE id = 9101");
$accounts->removeInactive($post, $now + 31 * 86400);
assertTrue(!$exists(9101) && $exists(9102) && $exists($uB['id']), "Comptes inactifs : seul le compte averti et resté inactif est supprimé");

$addUser(9201, '2026-12-01 00:00:00');
$addUser(9202, '2026-12-01 00:00:00');
$stamp = "'2026-12-01 00:00:00', '2026-12-01 00:00:00'";
foreach ([9201, 9202] as $uid) {
    $pdoAcc->exec("INSERT INTO necro_gangs (id, user_id, name, gang_id, data_json, created_at, updated_at) VALUES ('g{$uid}', {$uid}, 'Gang', 'x', '{}', {$stamp})");
    $pdoAcc->exec("INSERT INTO necro17_gangs (id, user_id, name, house_id, data_json, created_at, updated_at) VALUES ('h{$uid}', {$uid}, 'Gang', 'x', '{}', {$stamp})");
}
foreach (['partagee', 'seule'] as $camp) {
    $pdoAcc->exec("INSERT INTO necro_campaigns (id, owner_id, name, notes, join_code, status, created_at, updated_at) VALUES ('{$camp}', 9201, 'C', '', '{$camp}', 'open', {$stamp})");
    $pdoAcc->exec("INSERT INTO necro17_campaigns (id, owner_id, name, join_code, territories_json, notes, created_at, updated_at) VALUES ('{$camp}', 9201, 'C', '{$camp}', '[]', '', {$stamp})");
}
$pdoAcc->exec("INSERT INTO necro_campaign_gangs (gang_id, campaign_id, joined_at, arbiter_writes) VALUES ('g9201', 'partagee', '2026-12-01', 1), ('g9202', 'partagee', '2026-12-02', 1)");
$pdoAcc->exec("UPDATE necro17_gangs SET campaign_id = 'partagee' WHERE id IN ('h9201', 'h9202')");
$accounts->delete(9201);
$owners = static fn(string $table): array => $pdoAcc->query("SELECT id, owner_id FROM {$table} WHERE id IN ('partagee', 'seule')")->fetchAll(PDO::FETCH_KEY_PAIR);
assertTrue(
    $owners('necro_campaigns') == ['partagee' => 9202] && $owners('necro17_campaigns') == ['partagee' => 9202] && !$exists(9201)
        && (int)$pdoAcc->query("SELECT arbiter_writes FROM necro_campaign_gangs WHERE gang_id = 'g9202'")->fetchColumn() === 0,
    "Suppression de compte : la campagne partagée passe à un autre joueur, sans hériter de l'accord d'écriture"
);

require_once dirname(__DIR__) . '/src/SqliteImporter.php';
$oldDb = new Database(new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:']));
$oldUser = static fn(int $id) => $oldDb->pdo()->exec("INSERT INTO users (id, username, email, password_hash, created_at, updated_at) VALUES ({$id}, 'u{$id}', 'u{$id}@example.test', 'h', '2026', '2026')");
$oldUser(9102);
$complete = \WarCreator\SqliteImporter::missingRows($oldDb->pdo(), $pdoAcc);
$oldUser(9999);
assertTrue($complete === [] && \WarCreator\SqliteImporter::missingRows($oldDb->pdo(), $pdoAcc) === ['users' => 1], "Ancienne base SQLite : un compte absent de MySQL empêche son effacement");

// =========================================================================
// SAUVEGARDES ET GESTION DU SITE
// =========================================================================
$backupDir = sys_get_temp_dir() . '/wc_backup_' . bin2hex(random_bytes(4));
$dbSave = new Database(new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:', 'BACKUP_DIR' => $backupDir]));
$pdoSave = $dbSave->pdo();
$addPlayer = static function (int $id) use ($pdoSave): void {
    $pdoSave->exec("INSERT INTO users (id, username, email, password_hash, created_at, updated_at) VALUES ({$id}, 'joueur{$id}', 'j{$id}@example.test', 'h', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
    $pdoSave->exec("INSERT INTO rosters (id, user_id, name, army_id, army_name, notes, entries_json, created_at, updated_at) VALUES ('r{$id}', {$id}, 'Été ⚔️ \"l''ost\"\nligne 2', 'empire', 'Empire', '', '[]', '2026', '2026')");
};
$addPlayer(1);
$addPlayer(2);
$addPlayer(3);
$backup = new \WarCreator\Backup($dbSave);
$t0 = time() - 60;
$first = $backup->create('manuelle', $t0);
$content = (string)gzdecode((string)file_get_contents($backup->path($first)));
assertTrue(
    str_contains($content, '"rosters"') && !str_contains($content, '"t":"armies"') && (fileperms($backup->path($first)) & 0777) === 0600,
    'Sauvegarde : contient les données des joueurs, pas le catalogue, et reste lisible par le site seul'
);
$dump = static fn(): array => [$pdoSave->query('SELECT * FROM users ORDER BY id')->fetchAll(), $pdoSave->query('SELECT * FROM rosters ORDER BY id')->fetchAll()];
$before = $dump();
$pdoSave->exec('DELETE FROM users WHERE id = 1');
$pdoSave->exec("UPDATE rosters SET name = 'abîmée' WHERE id = 'r2'");
$addPlayer(4);
$restored = $backup->restore($first);
assertTrue($dump() === $before && $pdoSave->query('PRAGMA foreign_keys')->fetchColumn() == 1, 'Restauration : chaque compte et chaque liste revient à l\'identique');
$backup->restore($restored['safety']);
assertTrue((int)$pdoSave->query('SELECT COUNT(*) FROM users WHERE id = 4')->fetchColumn() === 1, "Restauration : l'état précédent est gardé et peut être remis");
$backup->restore($first);
(new \WarCreator\AccountData($dbSave))->delete(3);
$pdoSave->exec('DELETE FROM users');
$restored = $backup->restore($first);
assertTrue(
    $pdoSave->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) == [1, 2] && $restored['deleted_again'] === 1
        && (int)$pdoSave->query("SELECT COUNT(*) FROM rosters WHERE id = 'r3'")->fetchColumn() === 0,
    'Restauration : un compte supprimé par son propriétaire ne revient pas'
);

$before = $dump();
$cut = "{$backupDir}/2026-12-20-101010-manuelle.jsonl.gz";
$lines = explode("\n", trim($content));
$failsWith = static function (callable $task): string {
    try {
        $task();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
};
file_put_contents($cut, gzencode(implode("\n", array_slice($lines, 0, -1))));
$truncated = $failsWith(fn() => $backup->restore(basename($cut)));
file_put_contents($cut, gzencode(str_replace('"army_name"', '"colonne_inconnue"', $content)));
$badColumn = $failsWith(fn() => $backup->restore(basename($cut)));
assertTrue(
    str_contains($truncated, 'incomplète') && str_contains($badColumn, 'rien n\'a été modifié') && $dump() === $before,
    'Restauration : un fichier coupé ou incompatible est refusé sans rien changer'
);
assertTrue($failsWith(fn() => $backup->path('../../.env')) !== '' && $failsWith(fn() => $backup->path("{$first}\n")) !== '', 'Sauvegarde : seul un fichier de sauvegarde peut être téléchargé');

array_map('unlink', glob("{$backupDir}/*") ?: []);
$start = strtotime('2026-10-01 08:00:00 UTC');
for ($day = 0; $day < 60; $day++) {
    $backup->daily($start + $day * 86400);
    $repeat = $backup->daily($start + $day * 86400 + 3600);
}
$end = $start + 59 * 86400;
$ages = array_map(static fn(array $f): int => intdiv($end - $f['time'], 86400), $backup->list());
assertTrue($repeat === null && array_slice($ages, 0, 7) === range(0, 6) && count($ages) <= 12 && max($ages) >= 20 && max($ages) < 30, 'Sauvegarde : une par jour sur 7 jours, puis une par semaine, 30 jours au plus');

$siteAdmin = new \WarCreator\SiteAdmin($dbSave);
$report = ['topic' => 'w40k', 'subject' => 'Orks', 'message' => 'Le coût des Boyz est faux <b>', 'page' => 'index.php', 'status' => 'done', 'user_id' => 2];
$siteAdmin->addReport(null, $report);
$siteAdmin->addReport(1, ['topic' => 'pirate'] + $report);
$reports = $siteAdmin->reports();
assertTrue(count($reports) === 2 && $reports[0]['topic'] === 'autre' && $reports[1]['username'] === null && $reports[1]['status'] === 'open', 'Signalement : enregistré avec ou sans compte, champs imposés ignorés');
assertTrue($failsWith(fn() => $siteAdmin->addReport(null, ['message' => 'court'])) !== '' && $failsWith(fn() => $siteAdmin->addReport(null, ['message' => ['x']])) !== '', 'Signalement : message vide ou invalide refusé');
$siteAdmin->setReportStatus((int)$reports[0]['id'], true);
assertTrue((int)$siteAdmin->reports()[0]['id'] === (int)$reports[1]['id'], 'Signalement : ceux à traiter passent devant');
$alerts = [];
$postAlert = static function (string $to) use (&$alerts): bool { $alerts[] = $to; return true; };
$siteAdmin->alert('report', 's', 't', $postAlert);
$siteAdmin->setAdmin('Joueur1', true);
$siteAdmin->alert('report', 's', 't', $postAlert);
$siteAdmin->alert('report', 's', 't', $postAlert);
assertTrue($alerts === ['j1@example.test'] && $failsWith(fn() => $siteAdmin->setAdmin('inconnu', true)) !== '', "Gestion : seul l'éditeur est prévenu, une fois par jour");
assertTrue($siteAdmin->stats()['Comptes'] === 2 && $siteAdmin->stats()['Listes Battle'] === 2, 'Gestion : totaux du site');
(new \WarCreator\AccountData($dbSave))->delete(1);
$siteAdmin->deleteOldReports(time() + 200 * 86400);
assertTrue($siteAdmin->reports() === [], "Signalement : effacé avec le compte, ou après 6 mois");
array_map('unlink', glob("{$backupDir}/*") ?: []);
rmdir($backupDir);

require_once dirname(__DIR__) . '/src/Seo.php';
assertTrue(
    file_get_contents(dirname(__DIR__) . '/public/sitemap.xml') === \WarCreator\Seo::sitemap(new Repository()),
    "sitemap.xml contient toutes les armées (sinon : php scripts/build_sitemap.php)"
);
$_GET = ['roster' => 'x'];
$sharedHead = \WarCreator\Seo::head('T', 'D', '');
$_GET = [];
assertTrue(
    str_contains($sharedHead, 'noindex') && !str_contains(\WarCreator\Seo::head('T', 'D', ''), 'noindex'),
    "Référencement : les listes partagées restent hors des moteurs, pas les pages du site"
);

// Hors réseau, sw.js garde les fichiers par adresse : un « ?v= » oublié mélangerait deux versions du site
$public = dirname(__DIR__) . '/public';
$versions = [];
$missing = [];
foreach (glob("{$public}/assets/js/*.js") ?: [] as $script) {
    preg_match_all('/from \'\.\/([\w.]+)\?v=([\d.]+)\'/', (string)file_get_contents($script), $imports, PREG_SET_ORDER);
    foreach ($imports as [, $file, $version]) {
        $versions[$version] = true;
        if (!is_file("{$public}/assets/js/{$file}")) {
            $missing[] = $file;
        }
    }
}
preg_match_all('/assets\/(?:js|css)\/[\w.]+\?v=([\d.]+)/', (string)file_get_contents("{$public}/index.php") . file_get_contents(dirname(__DIR__) . '/src/NecromundaPage.php'), $pageVersions);
assertTrue(
    count($versions) === 1 && $missing === [] && array_unique($pageVersions[1]) === [(string)array_key_first($versions)],
    'Scripts et styles : un seul numéro de version, aucun fichier manquant'
);
$manifest = json_decode((string)file_get_contents("{$public}/manifest.webmanifest"), true);
assertTrue(
    is_array($manifest) && array_filter($manifest['icons'], static fn(array $i): bool => !is_file("{$public}/{$i['src']}")) === [],
    'Application installable : manifeste lisible, icônes présentes'
);

echo "\n====================================\n";
echo "RÉSULTAT : {$passed} PASS / {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
