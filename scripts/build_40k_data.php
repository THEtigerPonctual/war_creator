<?php
declare(strict_types=1);

/**
 * Génère les 8 armées officielles Warhammer 40,000 dans data/armies_40k/
 * ainsi que data/armies_40k_index.json.
 * Chaque unité comporte un profil moderne (V10) et, si elle existait, sa fiche V4/V5
 * (clé « classic », voir data_40k_classic.php).
 */

$baseDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data';
$outDir = $baseDir . DIRECTORY_SEPARATOR . 'armies_40k';
if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}

function p40k(
    string $name,
    string $m,
    string $cc,
    string $ct,
    string $f,
    string $e,
    string $pv,
    string $i,
    string $a,
    string $cd,
    string $svg,
    string $inv = '',
    string $co = '1',
    string $v10m = '',
    string $v10e = '',
    string $v10pv = '',
    string $v10cd = '6+'
): array {
    return [
        'name' => $name,
        // Profil classique V4/V5 (et compatible colonnes WFB)
        'M' => $m,
        'CC' => $cc,
        'CT' => $ct,
        'F' => $f,
        'E' => $e,
        'PV' => $pv,
        'I' => $i,
        'A' => $a,
        'Cd' => $cd,
        'Svg' => $svg,
        'Inv' => $inv,
        'PU' => '1',
        // Champs dédiés V10
        'M_v10' => $v10m !== '' ? $v10m : $m,
        'E_v10' => $v10e !== '' ? $v10e : $e,
        'Svg_v10' => $svg,
        'Inv_v10' => $inv,
        'PV_v10' => $v10pv !== '' ? $v10pv : $pv,
        'Cd_v10' => $v10cd,
        'CO_v10' => $co,
    ];
}

function opt(string $id, string $name, int $cost = 0, int $perModel = 0): array
{
    return [
        'id' => $id,
        'name' => $name,
        'name_en' => $name,
        'cost' => $cost,
        'cost_per_model' => $perModel,
        'included' => false,
        'casting_dice' => 0,
        'dispel_dice' => 0,
        'profiles' => [],
        'banner_allowance' => 0,
    ];
}

function cmd(string $id, string $name, int $cost = 0, bool $included = false): array
{
    return [
        'id' => $id,
        'name' => $name,
        'name_en' => $name,
        'cost' => $cost,
        'included' => $included,
        'profiles' => [],
    ];
}

function rel(string $id, string $name, int $cost, string $desc): array
{
    return [
        'id' => $id,
        'name' => $name,
        'name_en' => $name,
        'category' => 'enhancements',
        'category_fr' => 'Améliorations & Reliques',
        'cost' => $cost,
        'common' => false,
        'multiple_allowed' => false,
        'description' => $desc,
    ];
}

function u40k(array $cfg): array
{
    $slot = $cfg['slot'];
    $isChar = ($slot === 'hq');
    $isSpecial = !empty($cfg['is_special_character']);
    return [
        'id' => $cfg['id'],
        'name' => $cfg['name'],
        'name_en' => $cfg['name_en'] ?? $cfg['name'],
        'slot' => $slot,
        'slot_weights' => [$slot => 1],
        'is_special_character' => $isSpecial,
        'is_epic_hero' => $isSpecial,
        'is_battleline' => ($slot === 'troops'),
        'is_dedicated_transport' => ($slot === 'transport'),
        'chaos_faction' => null,
        'counts_toward_core' => ($slot === 'troops'),
        'max_per_army' => $cfg['max_per_army'] ?? ($isSpecial ? 1 : null),
        'is_war_machine' => !empty($cfg['is_vehicle']),
        'is_chariot' => false,
        'base_cost' => $cfg['base_cost'] ?? 0,
        'model_cost' => $cfg['model_cost'] ?? 0,
        'min_size' => $cfg['min_size'] ?? 1,
        'max_size' => $cfg['max_size'] ?? 1,
        'variable_size' => $cfg['variable_size'] ?? false,
        'profiles' => $cfg['profiles'],
        'rules' => $cfg['rules'] ?? [],
        'default_equipment' => $cfg['default_equipment'] ?? [],
        'option_groups' => $cfg['option_groups'] ?? [],
        'command_group' => $cfg['command_group'] ?? [],
        'mounts' => $cfg['mounts'] ?? [],
        'magic' => $cfg['magic'] ?? [
            'is_wizard' => false,
            'base_level' => 0,
            'max_level' => 0,
            'level_upgrade_cost' => 25,
            'base_casting_dice' => 0,
            'base_dispel_dice' => 0,
        ],
        'can_be_general' => $cfg['can_be_general'] ?? $isChar,
        'can_be_bsb' => false,
        'bsb_cost' => 0,
        'magic_allowance' => $isChar && !$isSpecial ? ($cfg['magic_allowance'] ?? 50) : 0,
        'allowed_magic_categories' => $isChar && !$isSpecial ? ['enhancements'] : [],
        'unit_banner_allowance' => 0,
    ];
}

$armies = [
    // 1. SPACE MARINES
    [
        'id' => 'w40k_space_marines',
        'game_system' => 'w40k',
        'name' => 'Space Marines (Adeptus Astartes)',
        'name_en' => 'Space Marines',
        'book' => 'Codex : Space Marines (V5 — 2008, V10 — 2023)',
        'year' => 2023,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#2b5ca8',
        'emblem' => '🦅',
        'description' => "Anges de la Mort de l'Empereur : guerriers génétiquement modifiés en armure énergétique, polyvalents, disciplinés et dotés d'un arsenal blindé redoutable.",
        'special_rules' => [
            "Et Ils Ne Connaîtront Pas la Peur (V4/V5) / Serment de l'Instant (V10) : relance des jets de touche contre une cible prioritaire désignée.",
            "Doctrines de Combat : adaptation tactique entre Doctrine Dévastateur, Tactique et Assaut.",
            "Transports Assignés : les Rhinos, Impulsors et Modules d'Atterrissage accompagnent les escouades Astartes."
        ],
        'lore_access' => ['w40k_librarius'],
        'magic_items' => [
            rel('sm_honour_vehement', 'Honneur Véhément', 15, "+1 Attaque et +1 Force en mêlée (+2 en Doctrine d'Assaut)."),
            rel('sm_bolter_discipline', 'Discipline de Tir', 25, "L'unité du porteur obtient Touches Soutenues 1 sur ses armes de tir."),
            rel('sm_artificer_plate', "Armure d'Artificier", 10, "Sauvegarde 2+ et Insensible à la Douleur 5+."),
            rel('sm_adept_codex', 'Adepte du Codex', 20, "Permet à l'unité du porteur de battre en retraite et de tirer/charger."),
        ],
        'units' => [
            u40k([
                'id' => 'sm_captain', 'name' => 'Capitaine Space Marine', 'name_en' => 'Space Marine Captain', 'slot' => 'hq',
                'base_cost' => 80,
                'profiles' => [p40k('Capitaine', '6"', '6', '5', '4', '4', '3', '5', '3', '10', '3+', '4+', '1', '6"', '4', '5', '6+')],
                'default_equipment' => ['Armure énergétique', 'Pistolet Bolter', 'Épée tronçonneuse Astartes', 'Halo de Fer (4+ Inv.)'],
                'option_groups' => [
                    ['name' => 'Armes de mêlée', 'max' => 1, 'options' => [opt('sm_pfist', 'Gantelet énergétique', 15), opt('sm_psword', 'Épée énergétique de maître', 10), opt('sm_relic_blade', 'Lame Relique', 20)]],
                    ['name' => 'Armes de tir', 'max' => 1, 'options' => [opt('sm_plasma_p', 'Pistolet à plasma', 10), opt('sm_combi_melta', 'Combi-fuseur', 10), opt('sm_storm_shield', 'Bouclier Tempête', 15)]],
                    ['name' => 'Armure & Mobilité', 'max' => 1, 'options' => [opt('sm_jump_pack', 'Réacteur dorsal (M12")', 15), opt('sm_tda', 'Armure Terminator (Svg 2+)', 20)]],
                ],
                'rules' => [['name' => 'Rites de Bataille', 'description' => 'Permet de réduire de 1 PC le coût d\'un Stratagème sur son unité une fois par tour.']],
            ]),
            u40k([
                'id' => 'sm_librarian', 'name' => 'Archiviste Space Marine', 'name_en' => 'Space Marine Librarian', 'slot' => 'hq',
                'base_cost' => 65,
                'profiles' => [p40k('Archiviste', '6"', '5', '4', '4', '4', '2', '4', '2', '10', '3+', '', '1', '6"', '4', '4', '6+')],
                'default_equipment' => ['Armure énergétique', 'Arme de Force', 'Coiffe psychique', 'Pistolet Bolter'],
                'magic' => ['is_wizard' => true, 'base_level' => 1, 'max_level' => 2, 'level_upgrade_cost' => 25, 'base_casting_dice' => 1, 'base_dispel_dice' => 1],
                'option_groups' => [
                    ['name' => 'Armure', 'max' => 1, 'options' => [opt('sm_lib_tda', 'Armure Terminator (Svg 2+/4+i)', 15), opt('sm_lib_jp', 'Réacteur dorsal', 15)]],
                ],
                'rules' => [['name' => 'Coiffe Psychique', 'description' => "Confère Insensible à la Douleur 4+ contre les attaques psychiques à l'unité."]],
            ]),
            u40k([
                'id' => 'sm_chaplain', 'name' => 'Chapelain Space Marine', 'name_en' => 'Space Marine Chaplain', 'slot' => 'hq',
                'base_cost' => 60,
                'profiles' => [p40k('Chapelain', '6"', '5', '4', '4', '4', '2', '4', '3', '10', '3+', '4+', '1', '6"', '4', '4', '5+')],
                'default_equipment' => ['Armure énergétique', 'Crozius Arcanum', 'Rosarius (4+ Inv.)', 'Pistolet Absolvor'],
                'option_groups' => [
                    ['name' => 'Mobilité', 'max' => 1, 'options' => [opt('sm_chap_jp', 'Réacteur dorsal', 15), opt('sm_chap_bike', 'Moto Astartes', 20)]],
                ],
                'rules' => [['name' => 'Litanies de la Haine', 'description' => "+1 aux jets de blessure en mêlée pour l'unité rejointe."]],
            ]),
            u40k([
                'id' => 'sm_calgar', 'name' => 'Marneus Calgar (Maître des Ultramarines)', 'name_en' => 'Marneus Calgar', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 185,
                'profiles' => [p40k('Marneus Calgar', '6"', '6', '5', '4', '6', '4', '5', '4', '10', '2+', '4+', '1', '6"', '6', '6', '6+')],
                'default_equipment' => ["Armure d'Antilochus", "Gantelets d'Ultramar"],
                'rules' => [['name' => 'Maître Tacticien', 'description' => "Génère +1 Point de Commandement au début de votre phase de Commandement."]],
            ]),
            u40k([
                'id' => 'sm_intercessors', 'name' => 'Escouade Tactique / Intercessors', 'name_en' => 'Tactical / Intercessor Squad', 'slot' => 'troops',
                'model_cost' => 16, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Space Marine', '6"', '4', '4', '4', '4', '1', '4', '1', '8', '3+', '', '2', '6"', '4', '2', '6+')],
                'default_equipment' => ['Armure énergétique', 'Fusil Bolter', 'Pistolet Bolter', 'Grenades Frag & Antichars'],
                'command_group' => [cmd('sm_sgt', 'Sergent Space Marine (inclus)', 0, true)],
                'option_groups' => [
                    ['name' => 'Arme spéciale / Lourde', 'max' => 2, 'options' => [
                        opt('sm_plasma', 'Fusil à plasma', 10), opt('sm_melta', 'Fuseur', 10), opt('sm_flamer', 'Lance-flammes', 5),
                        opt('sm_missile', 'Lance-missiles', 15), opt('sm_lascannon', 'Canon laser', 20), opt('sm_grenade_l', 'Lance-grenades Astartes', 5),
                    ]],
                    ['name' => 'Équipement du Sergent', 'max' => 1, 'options' => [opt('sm_sgt_pf', 'Gantelet énergétique', 15), opt('sm_sgt_ps', 'Épée énergétique', 10)]],
                ],
                'rules' => [['name' => 'Objectif Sécurisé', 'description' => "L'objectif reste contrôlé même après le départ de l'escouade."]],
            ]),
            u40k([
                'id' => 'sm_assault_intercessors', 'name' => "Escouade d'Assaut", 'name_en' => 'Assault Intercessor Squad', 'slot' => 'troops',
                'model_cost' => 15, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k("Marine d'Assaut", '6"', '4', '4', '4', '4', '1', '4', '2', '8', '3+', '', '2', '6"', '4', '2', '6+')],
                'default_equipment' => ['Armure énergétique', 'Pistolet Bolter Lourd', 'Épée tronçonneuse Astartes'],
                'command_group' => [cmd('sm_asgt', "Sergent d'Assaut (inclus)", 0, true)],
                'option_groups' => [
                    ['name' => 'Options du Sergent', 'max' => 1, 'options' => [opt('sm_asgt_pf', 'Gantelet énergétique', 10), opt('sm_asgt_th', 'Marteau Thunder', 15)]],
                ],
                'rules' => [['name' => 'Troupes de Choc', 'description' => "Relance les jets de blessure de 1 en mêlée (tous sur un objectif)."]],
            ]),
            u40k([
                'id' => 'sm_terminators', 'name' => 'Escouade Terminator', 'name_en' => 'Terminator Squad', 'slot' => 'elites',
                'model_cost' => 35, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Terminator', '5"', '4', '4', '4', '4', '2', '4', '2', '9', '2+', '4+', '1', '5"', '5', '3', '6+')],
                'default_equipment' => ['Armure Tactique Dreadnought (2+/4+i)', 'Fulgurant (Storm Bolter)', 'Gantelet énergétique'],
                'command_group' => [cmd('sm_tsgt', 'Sergent Terminator (Épée énergétique)', 0, true)],
                'option_groups' => [
                    ['name' => 'Arme lourde (1 par 5 figs)', 'max' => 2, 'options' => [opt('sm_assault_cannon', "Canon d'assaut", 15), opt('sm_cyclone', 'Lance-missiles Cyclone', 20), opt('sm_hflamer', 'Lance-flammes lourd', 10)]],
                    ['name' => 'Équipement', 'max' => 1, 'options' => [opt('sm_chainfists', 'Poings tronçonneurs (anti-véhicules)', 0, 2)]],
                ],
                'rules' => [['name' => 'Frappe en Profondeur', 'description' => 'Téléportation tactique possible à plus de 9" des ennemis.']],
            ]),
            u40k([
                'id' => 'sm_dreadnought', 'name' => 'Dreadnought Redemptor / Castraferrum', 'name_en' => 'Dreadnought', 'slot' => 'elites',
                'is_vehicle' => true, 'base_cost' => 185,
                'profiles' => [p40k('Dreadnought', '8"', '4', '4', '6', '7', '8', '4', '4', '10', '2+', '', '4', '8"', '10', '12', '6+')],
                'default_equipment' => ['Poing de Dreadnought', 'Canon Gatling Onslaught Lourd', 'Lance-grenades Fragstorm'],
                'option_groups' => [
                    ['name' => 'Arme principale', 'max' => 1, 'options' => [opt('sm_macro_plasma', 'Macro-incinérateur à plasma', 15), opt('sm_twin_las', 'Canons laser jumelés', 20)]],
                ],
                'rules' => [['name' => 'Devoir Éternel', 'description' => "Réduit de 1 les Dégâts subis par chaque attaque ennemie."]],
            ]),
            u40k([
                'id' => 'sm_outriders', 'name' => 'Escouade de Motards / Outriders', 'name_en' => 'Outrider Squad', 'slot' => 'fast_attack',
                'model_cost' => 27, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('Motard Astartes', '12"', '4', '4', '4', '5', '2', '4', '2', '8', '3+', '', '2', '12"', '5', '4', '6+')],
                'default_equipment' => ['Moto Astartes', 'Fusils Bolters jumelés', 'Épée tronçonneuse Astartes'],
                'option_groups' => [['name' => 'Soutien rapide', 'max' => 1, 'options' => [opt('sm_atv', 'Quad Invader (Multi-fuseur)', 60)]]],
                'rules' => [['name' => 'Turbo-boost', 'description' => "Avance automatique de 6\" sans jeter le dé."]],
            ]),
            u40k([
                'id' => 'sm_devastators', 'name' => 'Escouade Devastator / Hellblasters', 'name_en' => 'Devastator / Hellblaster Squad', 'slot' => 'heavy_support',
                'model_cost' => 23, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Devastator', '6"', '4', '4', '4', '4', '1', '4', '1', '8', '3+', '', '1', '6"', '4', '2', '6+')],
                'default_equipment' => ['Armure énergétique', 'Incinérateur à plasma / Armes lourdes Astartes'],
                'option_groups' => [
                    ['name' => 'Armement lourd (jusqu\'à 4)', 'max' => 4, 'options' => [opt('sm_dev_las', 'Canon laser', 15), opt('sm_dev_mm', 'Multi-fuseur', 15), opt('sm_dev_hb', 'Bolter lourd', 10), opt('sm_dev_pc', 'Canon à plasma', 15)]],
                ],
                'rules' => [['name' => 'Surcharge de Plasma', 'description' => "Tir de riposte automatique sur 3+ lorsqu'une figurine est détruite."]],
            ]),
            u40k([
                'id' => 'sm_predator', 'name' => 'Char Predator Destructor / Annihilator', 'name_en' => 'Predator Tank', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 130,
                'profiles' => [p40k('Predator (Bl. 13/11/10)', '10"', '-', '4', '6', '8', '10', '-', '-', '10', '3+', '', '3', '10"', '10', '11', '6+')],
                'default_equipment' => ['Autocanon Predator', 'Blindage céramite'],
                'option_groups' => [
                    ['name' => 'Tourelle', 'max' => 1, 'options' => [opt('sm_pred_las', 'Canons laser jumelés (Annihilator)', 15)]],
                    ['name' => 'Tourelles latérales', 'max' => 1, 'options' => [opt('sm_spons_hb', '2× Bolters lourds', 15), opt('sm_spons_las', '2× Canons laser', 30)]],
                ],
                'rules' => [['name' => 'Chasseur de Blindés', 'description' => 'Relance les jets de dégâts contre les Monstres et Véhicules.']],
            ]),
            u40k([
                'id' => 'sm_land_raider', 'name' => 'Land Raider', 'name_en' => 'Land Raider', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 240,
                'profiles' => [p40k('Land Raider (Bl. 14/14/14)', '10"', '-', '4', '8', '10', '16', '-', '-', '10', '2+', '', '5', '10"', '12', '16', '6+')],
                'default_equipment' => ['2× Canons laser Godhammer jumelés', 'Bolter lourd jumelé', 'Rampe d\'Assaut (Transport 12)'],
                'option_groups' => [['name' => 'Options véhicule', 'max' => 2, 'options' => [opt('sm_lr_mm', 'Multi-fuseur de tourelle', 15), opt('sm_lr_hk', 'Missile Traqueur', 10)]]],
                'rules' => [['name' => "Rampe d'Assaut", 'description' => "Les unités débarquées après mouvement peuvent charger ce tour."]],
            ]),
            u40k([
                'id' => 'sm_rhino', 'name' => 'Rhino / Impulsor Astartes', 'name_en' => 'Rhino / Impulsor', 'slot' => 'transport',
                'is_vehicle' => true, 'base_cost' => 75,
                'profiles' => [p40k('Rhino (Bl. 11/11/10)', '12"', '-', '4', '6', '7', '10', '-', '-', '10', '3+', '', '2', '12"', '9', '10', '6+')],
                'default_equipment' => ['Fulgurant (Storm Bolter)', 'Fumigènes', 'Capacité : 10 Space Marines'],
                'option_groups' => [['name' => 'Options', 'max' => 1, 'options' => [opt('sm_rhino_hk', 'Missile Traqueur', 10), opt('sm_imp_dome', 'Dôme Bouclier (5+ Inv.)', 10)]]],
                'rules' => [['name' => 'Réparation Automatique', 'description' => "Récupère 1 PV à chaque phase de Commandement."]],
            ]),
        ],
    ],

    // 2. ASTRA MILITARUM
    [
        'id' => 'w40k_astra_militarum',
        'game_system' => 'w40k',
        'name' => 'Astra Militarum (Garde Impériale)',
        'name_en' => 'Astra Militarum',
        'book' => 'Codex : Garde Impériale (V5 — 2009), Astra Militarum (V10)',
        'year' => 2023,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#5c7848',
        'emblem' => '🎖️',
        'description' => "Le Marteau de l'Empereur : des masses infinies de Gardes Impériaux soutenues par des ordres vocaux, des blindés Leman Russ et une artillerie écrasante.",
        'special_rules' => [
            "Voix de Commandement : les Officiers donnent des Ordres (Premier Rang Feu !, En Avant !, Fixez les Baïonnettes !).",
            "Escadrons de Chars : les Leman Russ et Sentinelles forment la colonne vertébrale blindée de l'Imperium."
        ],
        'lore_access' => ['w40k_sanctic'],
        'magic_items' => [
            rel('am_grand_strategist', 'Grand Stratège', 15, "L'Officier peut donner 1 Ordre supplémentaire par tour."),
            rel('am_drill_commander', "Maître d'Exercice", 20, ''),
            rel('am_reactive_command', 'Commandement Réactif', 15, ''),
            rel('am_death_mask', "Masque Mortuaire d'Ollanius", 10, "Sauvegarde invulnérable 4+ et conserve le contrôle d'objectif même ébranlé."),
        ],
        'units' => [
            u40k([
                'id' => 'am_command_squad', 'name' => 'Escouade de Commandement Cadienne', 'name_en' => 'Cadian Command Squad', 'slot' => 'hq',
                'base_cost' => 65,
                'profiles' => [p40k('Commandant', '6"', '4', '4', '3', '3', '3', '4', '3', '9', '5+', '', '1', '6"', '3', '3', '7+')],
                'default_equipment' => ['Commandant + 4 Vétérans (Radio, Médic, Étendard)', 'Pistolet laser', 'Épée tronçonneuse'],
                'option_groups' => [
                    ['name' => 'Arme du Commandant', 'max' => 1, 'options' => [opt('am_cmd_pf', 'Gantelet énergétique', 10), opt('am_cmd_plasma', 'Pistolet à plasma', 5)]],
                ],
                'rules' => [['name' => 'Voix de Commandement', 'description' => 'Donne 1 Ordre à 24" grâce au Maître-Vox.']],
            ]),
            u40k([
                'id' => 'am_commissar', 'name' => 'Commissaire Impérial', 'name_en' => 'Commissar', 'slot' => 'hq',
                'base_cost' => 35,
                'profiles' => [p40k('Commissaire', '6"', '4', '4', '3', '3', '3', '4', '3', '10', '5+', '', '1', '6"', '3', '3', '6+')],
                'default_equipment' => ['Pistolet bolter', 'Épée énergétique'],
                'rules' => [['name' => 'Exécution Sommaire', 'description' => "Détruit 1 figurine de l'unité pour dissiper immédiatement l'Ébranlement."]],
            ]),
            u40k([
                'id' => 'am_psyker', 'name' => 'Psyker Primaris', 'name_en' => 'Primaris Psyker', 'slot' => 'hq',
                'base_cost' => 60,
                'profiles' => [p40k('Psyker Primaris', '6"', '3', '3', '3', '3', '2', '3', '2', '9', '5+', '', '1', '6"', '3', '3', '7+')],
                'default_equipment' => ['Bâton de Force', 'Pistolet laser'],
                'magic' => ['is_wizard' => true, 'base_level' => 1, 'max_level' => 2, 'level_upgrade_cost' => 25, 'base_casting_dice' => 1, 'base_dispel_dice' => 1],
                'rules' => [['name' => 'Barrière Psychique', 'description' => "Sauvegarde invulnérable 4+ contre les tirs pour son escouade."]],
            ]),
            u40k([
                'id' => 'am_leontus', 'name' => 'Seigneur Solaire Leontus', 'name_en' => 'Lord Solar Leontus', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 125,
                'profiles' => [p40k('Leontus', '12"', '5', '5', '4', '4', '6', '5', '5', '10', '3+', '4+', '2', '12"', '4', '8', '6+')],
                'default_equipment' => ['Conquête (Épée relique)', "Pistolet d'Archéotechnologie", 'Konstantin (destrier cybernétique)'],
                'rules' => [['name' => 'Seigneur Solaire', 'description' => "Donne 3 Ordres par tour à n'importe quelle unité Astra Militarum et génère +1 PC."]],
            ]),
            u40k([
                'id' => 'am_cadians', 'name' => "Escouade d'Infanterie Cadienne", 'name_en' => 'Cadian Shock Troops', 'slot' => 'troops',
                'model_cost' => 6, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Garde Impérial', '6"', '3', '3', '3', '3', '1', '3', '1', '7', '5+', '', '2', '6"', '3', '1', '7+')],
                'default_equipment' => ['Fusil laser', 'Armure pare-éclats (5+)', 'Grenades Frag'],
                'command_group' => [cmd('am_csgt', 'Sergent Cadien (inclus)', 0, true), cmd('am_vox', 'Opérateur Vox', 5)],
                'option_groups' => [
                    ['name' => 'Armes spéciales (max 2)', 'max' => 2, 'options' => [opt('am_plasma', 'Fusil à plasma', 10), opt('am_melta', 'Fuseur', 10), opt('am_flamer', 'Lance-flammes', 5), opt('am_gl', 'Lance-grenades', 5)]],
                ],
                'rules' => [['name' => 'Troupes de Choc', 'description' => 'Contrôle persistant des objectifs capturés.']],
            ]),
            u40k([
                'id' => 'am_kasrkin', 'name' => 'Troupes de Choc Kasrkin', 'name_en' => 'Kasrkin', 'slot' => 'elites',
                'min_size' => 10, 'max_size' => 10, 'variable_size' => false, 'base_cost' => 110,
                'profiles' => [p40k('Kasrkin', '6"', '3', '4', '3', '3', '1', '3', '1', '8', '4+', '', '1', '6"', '3', '1', '7+')],
                'default_equipment' => ['Armure carapace (4+)', 'Fusil radiant laser', 'Mine à fusion'],
                'option_groups' => [['name' => 'Armes spéciales', 'max' => 2, 'options' => [opt('am_k_plasma', '2× Fusils à plasma', 15), opt('am_k_volley', '2× Fusils radiants à salve', 10)]]],
                'rules' => [['name' => 'Élite Guerrière', 'description' => "Peut s'auto-appliquer un Ordre supplémentaire en plus de celui d'un Officier."]],
            ]),
            u40k([
                'id' => 'am_sentinels', 'name' => 'Escadron de Sentinelles Blindées', 'name_en' => 'Armoured Sentinels', 'slot' => 'fast_attack',
                'model_cost' => 65, 'min_size' => 1, 'max_size' => 3, 'variable_size' => true, 'is_vehicle' => true,
                'profiles' => [p40k('Sentinelle (Bl. 12/10/10)', '8"', '3', '3', '5', '6', '7', '3', '2', '8', '2+', '', '2', '8"', '8', '7', '7+')],
                'default_equipment' => ['Multilaser', 'Tronçonneuse de Sentinelle'],
                'option_groups' => [['name' => 'Armement principal', 'max' => 1, 'options' => [opt('am_sent_las', 'Canon laser', 10), opt('am_sent_ac', 'Autocanon', 5), opt('am_sent_pc', 'Canon à plasma', 10)]]],
                'rules' => [['name' => 'Marcheur de Reconnaissance', 'description' => 'Mouvement d\'avant-garde ou relance des blessures contre véhicules.']],
            ]),
            u40k([
                'id' => 'am_leman_russ', 'name' => 'Char de Combat Leman Russ', 'name_en' => 'Leman Russ Battle Tank', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 170,
                'profiles' => [p40k('Leman Russ (Bl. 14/13/10)', '10"', '-', '3', '7', '9', '13', '-', '-', '8', '2+', '', '3', '10"', '11', '13', '7+')],
                'default_equipment' => ['Obusier Leman Russ', 'Canon laser de coque'],
                'option_groups' => [
                    ['name' => 'Variante de Tourelle', 'max' => 1, 'options' => [opt('am_lr_demo', 'Canon Démolisseur', 20), opt('am_lr_exec', 'Canon à plasma Executioner', 15), opt('am_lr_vanq', 'Obusier Vanquisher', 10)]],
                    ['name' => 'Tourelles latérales', 'max' => 1, 'options' => [opt('am_lr_hb', '2× Bolters lourds', 15), opt('am_lr_mm', '2× Multi-fuseurs', 25), opt('am_lr_pc', '2× Canons à plasma', 20)]],
                ],
                'rules' => [['name' => 'Blindage Frontal Renforcé', 'description' => 'Relance les jets de touche de 1 (tous contre unités sur objectif).']],
            ]),
            u40k([
                'id' => 'am_basilisk', 'name' => 'Basilisk (Artillerie Lourde)', 'name_en' => 'Basilisk', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 140,
                'profiles' => [p40k('Basilisk (Bl. 12/10/10)', '10"', '-', '3', '6', '8', '11', '-', '-', '8', '3+', '', '3', '10"', '9', '11', '7+')],
                'default_equipment' => ['Canon Séisme (portée 240", Tir Indirect)', 'Bolter lourd de coque'],
                'rules' => [['name' => 'Obus Séisme', 'description' => "L'infanterie touchée subit -2\" en Mouvement, Avance et Charge."]],
            ]),
            u40k([
                'id' => 'am_chimera', 'name' => 'Chimère (VTT Blindé)', 'name_en' => 'Chimera', 'slot' => 'transport',
                'is_vehicle' => true, 'base_cost' => 70,
                'profiles' => [p40k('Chimère (Bl. 12/10/10)', '10"', '-', '3', '6', '7', '11', '-', '-', '8', '3+', '', '2', '10"', '9', '11', '7+')],
                'default_equipment' => ['Multilaser', 'Bolter lourd de coque', 'Capacité : 12 figurines', 'Poste de Tir 2'],
                'rules' => [['name' => 'Véhicule de Commandement Mobile', 'description' => 'Un Officier embarqué peut donner ses Ordres depuis la Chimère.']],
            ]),
        ],
    ],

    // 3. SPACE MARINES DU CHAOS
    [
        'id' => 'w40k_chaos_space_marines',
        'game_system' => 'w40k',
        'name' => 'Space Marines du Chaos',
        'name_en' => 'Chaos Space Marines',
        'book' => 'Codex : Space Marines du Chaos (V4 — 2007, V10 — 2024)',
        'year' => 2024,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#9e242c',
        'emblem' => '✴️',
        'description' => "Légions renégates de la Longue Guerre : guerriers surhumains bénis par les Dieux Sombres, machines-démons et cultistes fanatiques.",
        'special_rules' => [
            "Pactes Sombres : chaque unité peut conclure un Pacte (Touches Fatales ou Touches Soutenues 1) au risque de subir D3 blessures mortelles.",
            "Marques du Chaos : Khorne, Tzeentch, Nurgle, Slaanesh ou Chaos Universel."
        ],
        'lore_access' => ['w40k_dark_hereticus'],
        'magic_items' => [
            rel('csm_eye_tzeentch', 'Œil de Tzeentch', 15, "Génère +1 PC sur un test de Pacte Sombre réussi."),
            rel('csm_talisman_blood', 'Talisman de Sang Ardent', 15, "+D3 Force et +D3 Attaques en mêlée (Khorne)."),
            rel('csm_elixir', 'Élixir Enivrant', 15, "Confère Insensible à la Douleur 5+ au porteur (Slaanesh)."),
        ],
        'units' => [
            u40k([
                'id' => 'csm_lord', 'name' => 'Seigneur du Chaos', 'name_en' => 'Chaos Lord', 'slot' => 'hq',
                'base_cost' => 90,
                'profiles' => [p40k('Seigneur du Chaos', '6"', '6', '5', '4', '4', '3', '5', '4', '10', '3+', '4+', '1', '6"', '4', '5', '6+')],
                'default_equipment' => ['Armure énergétique', 'Marteau Démon / Arme maudite', 'Pistolet à plasma'],
                'option_groups' => [['name' => 'Marque du Chaos', 'max' => 1, 'options' => [opt('csm_m_k', 'Marque de Khorne', 10), opt('csm_m_n', 'Marque de Nurgle', 10), opt('csm_m_s', 'Marque de Slaanesh', 10), opt('csm_m_t', 'Marque de Tzeentch', 10)]]],
                'rules' => [['name' => 'Chance de Gloire', 'description' => "Une fois par bataille, +1 A, +1 F, +1 PA et +1 Dégâts en mêlée."]],
            ]),
            u40k([
                'id' => 'csm_sorcerer', 'name' => 'Sorcier du Chaos', 'name_en' => 'Chaos Sorcerer', 'slot' => 'hq',
                'base_cost' => 60,
                'profiles' => [p40k('Sorcier du Chaos', '6"', '5', '4', '4', '4', '2', '4', '3', '10', '3+', '', '1', '6"', '4', '4', '6+')],
                'default_equipment' => ['Bâton de Force', 'Pistolet bolter'],
                'magic' => ['is_wizard' => true, 'base_level' => 1, 'max_level' => 2, 'level_upgrade_cost' => 25, 'base_casting_dice' => 1, 'base_dispel_dice' => 1],
                'rules' => [['name' => 'Prescience', 'description' => "-1 pour toucher les attaques visant l'unité du Sorcier."]],
            ]),
            u40k([
                'id' => 'csm_abaddon', 'name' => 'Abaddon le Fléau', 'name_en' => 'Abaddon the Despoiler', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 295,
                'profiles' => [p40k('Abaddon', '5"', '7', '5', '5', '5', '5', '6', '5', '10', '2+', '4+', '4', '5"', '5', '9', '5+')],
                'default_equipment' => ["Drach'nyen", "Serre d'Horus", 'Toutes les Marques du Chaos'],
                'rules' => [['name' => 'Maître de Guerre', 'description' => "Aura au choix : relance complète des touches, Inv. 4+ ou +1 Cd et +1 PC."]],
            ]),
            u40k([
                'id' => 'csm_legionaries', 'name' => 'Légionnaires (Space Marines du Chaos)', 'name_en' => 'Legionaries', 'slot' => 'troops',
                'model_cost' => 18, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Légionnaire', '6"', '4', '4', '4', '4', '1', '4', '2', '8', '3+', '', '2', '6"', '4', '2', '6+')],
                'default_equipment' => ['Armure énergétique', 'Bolter ou Épée tronçonneuse', 'Pistolet bolter'],
                'command_group' => [cmd('csm_champ', 'Aspirant Champion (inclus)', 0, true), cmd('csm_icon', 'Icône du Chaos', 10)],
                'option_groups' => [['name' => 'Armes spéciales / lourdes', 'max' => 2, 'options' => [opt('csm_las', 'Canon laser', 15), opt('csm_reaper', 'Autocanon Faucheur', 10), opt('csm_plasma', 'Fusil à plasma', 10), opt('csm_heavy_melee', 'Arme de mêlée lourde', 10)]]],
                'rules' => [['name' => 'Vétérans de la Longue Guerre', 'description' => 'Relance des jets de blessure de 1 en mêlée (tous sur objectif).']],
            ]),
            u40k([
                'id' => 'csm_cultists', 'name' => 'Bande de Cultistes du Chaos', 'name_en' => 'Cultist Mob', 'slot' => 'troops',
                'model_cost' => 5, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Cultiste', '6"', '3', '3', '3', '3', '1', '3', '1', '7', '6+', '', '1', '6"', '3', '1', '7+')],
                'default_equipment' => ['Pistolet mitrailleur', 'Arme d\'assaut brutale'],
                'rules' => [['name' => 'Pour les Dieux Sombres', 'description' => 'Contrôle persistant des objectifs.']],
            ]),
            u40k([
                'id' => 'csm_terminators', 'name' => 'Terminators du Chaos', 'name_en' => 'Chaos Terminator Squad', 'slot' => 'elites',
                'model_cost' => 37, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Terminator Chaos', '5"', '4', '4', '4', '4', '2', '4', '2', '9', '2+', '4+', '1', '5"', '5', '3', '6+')],
                'default_equipment' => ['Armure Terminator (2+/4+i)', 'Combi-bolter', 'Arme maudite'],
                'option_groups' => [['name' => 'Armes', 'max' => 2, 'options' => [opt('csm_t_pf', 'Gantelets énergétiques', 15), opt('csm_t_reaper', 'Autocanon Faucheur', 15)]]],
                'rules' => [['name' => 'Apothéose Impie', 'description' => 'Relance tous les jets de touche lors d\'un Pacte Sombre.']],
            ]),
            u40k([
                'id' => 'csm_raptors', 'name' => 'Raptors du Chaos', 'name_en' => 'Raptors', 'slot' => 'fast_attack',
                'model_cost' => 18, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Raptor', '12"', '4', '4', '4', '4', '1', '4', '2', '8', '3+', '', '1', '12"', '4', '2', '6+')],
                'default_equipment' => ['Réacteurs dorsaux', 'Pistolet bolter', 'Épée tronçonneuse Astartes'],
                'rules' => [['name' => 'Terrifiant', 'description' => '-1 au Commandement des ennemis à 6".']],
            ]),
            u40k([
                'id' => 'csm_obliterators', 'name' => 'Obliterators', 'name_en' => 'Obliterators', 'slot' => 'heavy_support',
                'model_cost' => 85, 'min_size' => 2, 'max_size' => 4, 'variable_size' => true,
                'profiles' => [p40k('Obliterator', '4"', '4', '4', '5', '5', '3', '4', '3', '9', '2+', '5+', '2', '4"', '7', '5', '6+')],
                'default_equipment' => ['Armes de Chairmétal (3 profils adaptatifs)', 'Poings broyeurs'],
                'rules' => [['name' => 'Tir Indirect Warp', 'description' => 'Une fois par bataille, leurs armes gagnent Tir Indirect.']],
            ]),
            u40k([
                'id' => 'csm_forgefiend', 'name' => 'Ferrocentaurus (Machine-Démon)', 'name_en' => 'Forgefiend', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 190,
                'profiles' => [p40k('Ferrocentaurus', '8"', '3', '3', '6', '8', '12', '3', '3', '8', '3+', '5+', '3', '8"', '10', '12', '6+')],
                'default_equipment' => ['3× Canons Ectoplasma (ou 2× Autocanon Hadès)', 'Mâchoires démoniaques'],
                'rules' => [['name' => 'Munitions Démoniaques', 'description' => 'Peut obtenir Blessures Dévastatrices au prix d\'un test de Surchauffe.']],
            ]),
            u40k([
                'id' => 'csm_rhino', 'name' => 'Rhino du Chaos', 'name_en' => 'Chaos Rhino', 'slot' => 'transport',
                'is_vehicle' => true, 'base_cost' => 75,
                'profiles' => [p40k('Rhino du Chaos', '12"', '-', '4', '6', '7', '10', '-', '-', '8', '3+', '', '2', '12"', '9', '10', '6+')],
                'default_equipment' => ['Combi-bolter', 'Capacité : 12 figurines'],
                'rules' => [['name' => 'Réparation Démoniaque', 'description' => 'Récupère 1 PV à chaque phase de Commandement.']],
            ]),
        ],
    ],

    // 4. ORKS
    [
        'id' => 'w40k_orks',
        'game_system' => 'w40k',
        'name' => 'Orks (La Waaagh!)',
        'name_en' => 'Orks',
        'book' => 'Codex : Orks (V5 — 2008, V10 — 2024)',
        'year' => 2024,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#4a8c3f',
        'emblem' => '🪓',
        'description' => "Marée verte brutale et imprévisible : des hordes de Boyz hurlant la Waaagh!, des engins bricolés rouges qui vont plus vite et des Big Boss colossaux.",
        'special_rules' => [
            "Waaagh! : une fois par bataille, toute l'armée peut Avancer et Charger, gagne +1 F, +1 A en mêlée et une Invulnérable 5+ !",
            "On est les Plus Forts : bonus massif au corps à corps."
        ],
        'lore_access' => ['w40k_waaagh'],
        'magic_items' => [
            rel('ork_kunnin', 'Ruzé mais Brutal', 15, "L'unité du Boss peut se désengager, tirer et charger."),
            rel('ork_killchoppa', "Kikoup' d'la Mort", 20, "Confère Blessures Dévastatrices aux armes de mêlée du Boss."),
            rel('ork_follow_me', "Suivez-Moi les Gars !", 25, "+2\" de Mouvement pour toute la bande du Boss."),
        ],
        'units' => [
            u40k([
                'id' => 'ork_warboss', 'name' => 'Big Boss Ork', 'name_en' => 'Warboss', 'slot' => 'hq',
                'base_cost' => 65,
                'profiles' => [p40k('Big Boss', '6"', '5', '2', '5', '5', '3', '4', '4', '9', '4+', '', '1', '6"', '5', '6', '6+')],
                'default_equipment' => ['Pince énergétique', 'Fling\' kombi', 'Squig d\'attaque'],
                'option_groups' => [['name' => 'Armure', 'max' => 1, 'options' => [opt('ork_mega', 'Méga-armure (Svg 2+)', 20)]]],
                'rules' => [['name' => 'Le Plus Gros et le Plus Fort', 'description' => '+4 Attaques pendant la Waaagh! et +1 pour toucher en mêlée pour sa bande.']],
            ]),
            u40k([
                'id' => 'ork_weirdboy', 'name' => 'Bizarboy', 'name_en' => 'Weirdboy', 'slot' => 'hq',
                'base_cost' => 55,
                'profiles' => [p40k('Bizarboy', '6"', '4', '2', '4', '4', '2', '3', '2', '8', '6+', '', '1', '6"', '5', '4', '7+')],
                'default_equipment' => ['Bâton d\'Bizarboy'],
                'magic' => ['is_wizard' => true, 'base_level' => 1, 'max_level' => 2, 'level_upgrade_cost' => 20, 'base_casting_dice' => 1, 'base_dispel_dice' => 1],
                'rules' => [['name' => 'Eul\' Saut', 'description' => 'Téléporte son unité de Boyz n\'importe où à 9" des ennemis.']],
            ]),
            u40k([
                'id' => 'ork_ghazghkull', 'name' => 'Ghazghkull Thraka', 'name_en' => 'Ghazghkull Thraka', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 235,
                'profiles' => [p40k('Ghazghkull', '5"', '6', '2', '6', '6', '6', '4', '6', '10', '2+', '4+', '4', '5"', '6', '10', '6+')],
                'default_equipment' => ['Griffe de Gork', "Gros Fling' de Mork", 'Makari (bannière 2+ Inv.)'],
                'rules' => [['name' => 'Prophète de la Grande Waaagh!', 'description' => "+1 pour toucher et blesser en mêlée pour son unité."]],
            ]),
            u40k([
                'id' => 'ork_boyz', 'name' => 'Bande de Boyz Orks', 'name_en' => 'Ork Boyz', 'slot' => 'troops',
                'model_cost' => 8, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Boy Ork', '6"', '4', '2', '4', '4', '1', '2', '2', '7', '5+', '', '2', '6"', '5', '1', '7+')],
                'default_equipment' => ["Kikoup'", "Automatik'"],
                'command_group' => [cmd('ork_nob', 'Boss Nob (Pince énergétique)', 0, true)],
                'option_groups' => [['name' => 'Armes spéciales', 'max' => 2, 'options' => [opt('ork_rokkit', 'Lance-rokettes', 5), opt('ork_bigshoota', "Gros Fling'", 5)]]],
                'rules' => [['name' => 'Objectif Kapturé', 'description' => 'Reste maître de l\'objectif même après avoir foncé dans la mêlée.']],
            ]),
            u40k([
                'id' => 'ork_gretchin', 'name' => 'Gretchins & Fouettard', 'name_en' => 'Gretchin', 'slot' => 'troops',
                'model_cost' => 4, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Gretchin', '6"', '2', '3', '2', '2', '1', '2', '1', '5', '7+', '', '2', '6"', '2', '1', '8+')],
                'default_equipment' => ['Pétoire Grot', 'Fouettard inclus'],
                'rules' => [['name' => 'Pillards de PC', 'description' => 'Génère +1 Point de Commandement sur 4+ en tenant un objectif.']],
            ]),
            u40k([
                'id' => 'ork_meganobz', 'name' => 'Méganobz', 'name_en' => 'Meganobz', 'slot' => 'elites',
                'model_cost' => 35, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('Méganob', '5"', '4', '2', '5', '5', '2', '2', '3', '8', '2+', '', '1', '5"', '6', '3', '7+')],
                'default_equipment' => ['Méga-armure (2+)', 'Pince énergétique', "Fling' kombi"],
                'rules' => [['name' => 'Blindage Lourd', 'description' => 'Insensible à la Douleur 4+ pendant la Waaagh!.']],
            ]),
            u40k([
                'id' => 'ork_deffkoptas', 'name' => 'Kopters Orks', 'name_en' => 'Deffkoptas', 'slot' => 'fast_attack',
                'model_cost' => 33, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('Kopter', '12"', '4', '2', '4', '5', '3', '3', '2', '7', '4+', '', '2', '12"', '6', '4', '7+')],
                'default_equipment' => ['Rokettes de Kopter jumelées', 'Lames rotatives'],
                'rules' => [['name' => 'Bombardement en Rase-Mottes', 'description' => 'Inflige des blessures mortelles en survolant l\'ennemi.']],
            ]),
            u40k([
                'id' => 'ork_battlewagon', 'name' => 'Chariot de Guerre', 'name_en' => 'Battlewagon', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 160,
                'profiles' => [p40k('Chariot de Guerre', '10"', '3', '2', '8', '9', '16', '-', '-', '8', '3+', '', '5', '10"', '12', '16', '7+')],
                'default_equipment' => ['Rouleau Kompresseur', 'Kanon Kitu', 'Capacité : 22 Boyz'],
                'rules' => [['name' => 'Éperonnage Brutal', 'description' => 'Dégâts massifs à la charge et plateforme de tir découverte.']],
            ]),
            u40k([
                'id' => 'ork_trukk', 'name' => 'Truk Ork', 'name_en' => 'Trukk', 'slot' => 'transport',
                'is_vehicle' => true, 'base_cost' => 65,
                'profiles' => [p40k('Truk (Bl. 10/10/10)', '12"', '-', '2', '6', '7', '10', '-', '-', '7', '4+', '', '2', '12"', '8', '10', '7+')],
                'default_equipment' => ["Gros Fling'", 'Boule Kikass\'', 'Capacité : 12 Boyz', 'Poste de Tir 12'],
                'rules' => [['name' => 'Brikolage Rapide', 'description' => 'Transport rapide et bon marché avec plateforme ouverte.']],
            ]),
        ],
    ],

    // 5. AELDARI
    [
        'id' => 'w40k_aeldari',
        'game_system' => 'w40k',
        'name' => 'Aeldari (Eldars des Vaisseaux-Mondes)',
        'name_en' => 'Aeldari',
        'book' => 'Codex : Eldars (V4 — 2006), Aeldari (V10)',
        'year' => 2023,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#2d8ab6',
        'emblem' => '🌙',
        'description' => "Guerriers séculaires hyper-spécialisés, maîtres de la vitesse antigrav, de la prescience psychique et des Guerriers Aspects.",
        'special_rules' => [
            "Fils du Destin : réserve de dés du destin pré-lancés pour remplacer des jets cruciaux.",
            "Vélocité Inégalée : relance d'un jet de touche et d'un jet de blessure par unité et par phase."
        ],
        'lore_access' => ['w40k_runes_of_fate'],
        'magic_items' => [
            rel('eld_phoenix_gem', 'Gemme du Phénix', 35, "Le porteur ressuscite à 1 PV sur 2+ la première fois qu'il est détruit."),
            rel('eld_timeless_strategist', 'Stratège Intemporel', 15, ''),
            rel('eld_gift_foresight', 'Don de Prescience', 15, ''),
            rel('eld_psychic_destroyer', 'Destructeur Psychique', 30, ''),
        ],
        'units' => [
            u40k([
                'id' => 'eld_farseer', 'name' => 'Grand Prophète', 'name_en' => 'Farseer', 'slot' => 'hq',
                'base_cost' => 80,
                'profiles' => [p40k('Grand Prophète', '7"', '5', '5', '3', '3', '3', '5', '2', '10', '6+', '4+', '1', '7"', '3', '4', '6+')],
                'default_equipment' => ['Armure runique (4+ Inv.)', 'Lame sorcière', 'Pistolet shuriken'],
                'magic' => ['is_wizard' => true, 'base_level' => 2, 'max_level' => 2, 'level_upgrade_cost' => 25, 'base_casting_dice' => 2, 'base_dispel_dice' => 2],
                'option_groups' => [['name' => 'Monture', 'max' => 1, 'options' => [opt('eld_skyrunner', 'Motojet Coureur Céleste (M14")', 15)]]],
                'rules' => [['name' => 'Divination', 'description' => 'Transforme un dé du Destin utilisé à 12" en 6 automatique.']],
            ]),
            u40k([
                'id' => 'eld_autarch', 'name' => 'Autarque Aeldari', 'name_en' => 'Autarch', 'slot' => 'hq',
                'base_cost' => 75,
                'profiles' => [p40k('Autarque', '7"', '6', '6', '3', '3', '3', '6', '3', '10', '3+', '4+', '1', '7"', '3', '4', '6+')],
                'default_equipment' => ['Glaive stellaire', 'Fuseur Dragon / Fusil faucheur'],
                'rules' => [['name' => 'Voie du Stratège', 'description' => 'Génère +1 Point de Commandement par tour s\'il est Seigneur de Guerre.']],
            ]),
            u40k([
                'id' => 'eld_eldrad', 'name' => 'Eldrad Ulthran', 'name_en' => 'Eldrad Ulthran', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 110,
                'profiles' => [p40k('Eldrad Ulthran', '7"', '5', '5', '3', '4', '3', '6', '3', '10', '6+', '4+', '1', '7"', '3', '5', '6+')],
                'default_equipment' => ["Bâton d'Ulthamar", 'Armure des Dernières Runes'],
                'magic' => ['is_wizard' => true, 'base_level' => 2, 'max_level' => 2, 'level_upgrade_cost' => 25, 'base_casting_dice' => 2, 'base_dispel_dice' => 2],
                'rules' => [['name' => 'Divination Suprême', 'description' => '+3 Dés du Destin au début de la partie et Malédiction psychique (+1 pour blesser).']],
            ]),
            u40k([
                'id' => 'eld_guardians', 'name' => 'Gardiens Défenseurs', 'name_en' => 'Guardian Defenders', 'slot' => 'troops',
                'base_cost' => 100, 'min_size' => 11, 'max_size' => 11, 'variable_size' => false,
                'profiles' => [p40k('Gardien', '7"', '3', '4', '3', '3', '1', '4', '1', '8', '4+', '', '2', '7"', '3', '1', '7+')],
                'default_equipment' => ['Catapulte shuriken', 'Plateforme d\'Arme Lourde (Lance Ardente incluse)'],
                'rules' => [['name' => 'Défenseurs du Destin', 'description' => 'Génère 1 dé du Destin sur objectif contrôlé.']],
            ]),
            u40k([
                'id' => 'eld_banshees', 'name' => 'Banshees Huantes', 'name_en' => 'Howling Banshees', 'slot' => 'elites',
                'model_cost' => 15, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Banshee', '8"', '5', '4', '3', '3', '1', '6', '2', '9', '4+', '5+', '1', '8"', '3', '1', '6+')],
                'default_equipment' => ['Épée énergétique', 'Pistolet shuriken', 'Masque de Banshee'],
                'command_group' => [cmd('eld_exarch', 'Exarque Banshee (incluse)', 0, true)],
                'rules' => [['name' => 'Combat en Premier', 'description' => 'Frappe toujours en premier et peut Avancer et Charger.']],
            ]),
            u40k([
                'id' => 'eld_wraithguard', 'name' => 'Gardes Fantômes', 'name_en' => 'Wraithguard', 'slot' => 'elites',
                'model_cost' => 38, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Garde Fantôme', '5"', '4', '4', '5', '6', '3', '4', '2', '10', '2+', '', '1', '5"', '7', '3', '6+')],
                'default_equipment' => ['Canon Fantôme (F14 PA-4 Dégâts D6)'],
                'rules' => [['name' => 'Riposte Spectrale', 'description' => 'Tire immédiatement en riposte lorsqu\'une unité ennemie lui tire dessus.']],
            ]),
            u40k([
                'id' => 'eld_windriders', 'name' => 'Motojets Gardiens du Vent', 'name_en' => 'Windriders', 'slot' => 'fast_attack',
                'model_cost' => 27, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('Gardien du Vent', '14"', '3', '4', '3', '4', '2', '4', '1', '8', '3+', '', '2', '14"', '4', '2', '7+')],
                'default_equipment' => ['Motojet antigrav', 'Canon shuriken'],
                'rules' => [['name' => 'Raid Rapide', 'description' => 'Relance les jets de touche de 1 (tous contre la cible la plus proche).']],
            ]),
            u40k([
                'id' => 'eld_fire_prism', 'name' => 'Char Antigrav Prisme de Feu', 'name_en' => 'Fire Prism', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 180,
                'profiles' => [p40k('Prisme de Feu (Bl. 12/12/10)', '14"', '-', '4', '6', '8', '12', '-', '-', '9', '3+', '', '3', '14"', '9', '12', '7+')],
                'default_equipment' => ['Canon Prisme (Dispersé ou Focalisé F18 PA-4 D6)', 'Catapultes shuriken jumelées'],
                'rules' => [['name' => 'Tir Lié', 'description' => 'Peut tracer sa ligne de vue depuis un autre Prisme de Feu allié.']],
            ]),
            u40k([
                'id' => 'eld_wave_serpent', 'name' => 'Serpent (Transport Antigrav)', 'name_en' => 'Wave Serpent', 'slot' => 'transport',
                'is_vehicle' => true, 'base_cost' => 120,
                'profiles' => [p40k('Serpent (Bl. 12/12/10)', '14"', '-', '4', '6', '8', '13', '-', '-', '9', '3+', '5+', '2', '14"', '9', '13', '7+')],
                'default_equipment' => ['Lances Ardentes jumelées', 'Bouclier Serpent (5+ Inv.)', 'Capacité : 12 figurines'],
                'rules' => [['name' => 'Décharge du Bouclier', 'description' => 'Inflige D3 blessures mortelles à une unité proche.']],
            ]),
        ],
    ],

    // 6. TYRANIDES
    [
        'id' => 'w40k_tyranids',
        'game_system' => 'w40k',
        'name' => 'Tyranides (Flottes-Ruches)',
        'name_en' => 'Tyranids',
        'book' => 'Codex : Tyranides (V5 — 2010, V10 — 2023)',
        'year' => 2023,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#7a2b8f',
        'emblem' => '🪲',
        'description' => "Le Grand Dévoreur : essaims bio-organiques innombrables coordonnés par l'Esprit de la Ruche et soutenus par des créatures monstrueuses colossales.",
        'special_rules' => [
            "Synapse : les unités à 6\" d'une créature Synapse réussissent leurs tests de Commandement/Ébranlement sur 3D6.",
            "Ombre dans le Warp : une fois par bataille, toute l'armée ennemie passe un test d'Ébranlement."
        ],
        'lore_access' => ['w40k_hive_mind'],
        'magic_items' => [
            rel('tyr_adaptive_bio', 'Biologie Adaptative', 25, "Confère Insensible à la Douleur 5+ (4+ une fois blessé)."),
            rel('tyr_synaptic_lynchpin', 'Pivot Synaptique', 20, "Étend la portée Synapse de ce monstre à 9\"."),
        ],
        'units' => [
            u40k([
                'id' => 'tyr_hive_tyrant', 'name' => 'Tyran des Ruches', 'name_en' => 'Hive Tyrant', 'slot' => 'hq',
                'base_cost' => 235,
                'profiles' => [p40k('Tyran des Ruches', '8"', '6', '4', '6', '6', '6', '5', '4', '10', '2+', '4+', '3', '8"', '10', '10', '7+')],
                'default_equipment' => ['Épée d\'os et Bio-knout', 'Canon Venin Lourd', 'Synapse'],
                'magic' => ['is_wizard' => true, 'base_level' => 2, 'max_level' => 2, 'level_upgrade_cost' => 25, 'base_casting_dice' => 2, 'base_dispel_dice' => 2],
                'option_groups' => [['name' => 'Biomorphe', 'max' => 1, 'options' => [opt('tyr_wings', 'Ailes (M12", Vol)', 15)]]],
                'rules' => [['name' => 'Volonté de l\'Esprit de la Ruche', 'description' => 'Aura d\'Armes d\'Assaut et réduction du coût d\'un Stratagème à 12".']],
            ]),
            u40k([
                'id' => 'tyr_swarmlord', 'name' => 'Le Maître des Essaims', 'name_en' => 'The Swarmlord', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 240,
                'profiles' => [p40k('Maître des Essaims', '8"', '8', '4', '6', '6', '6', '6', '5', '10', '2+', '4+', '3', '8"', '10', '10', '7+')],
                'default_equipment' => ['4× Sabres d\'Os', 'Impulsion Synaptique'],
                'magic' => ['is_wizard' => true, 'base_level' => 2, 'max_level' => 2, 'level_upgrade_cost' => 25, 'base_casting_dice' => 2, 'base_dispel_dice' => 2],
                'rules' => [['name' => 'Commandant de la Ruche', 'description' => '+1 Point de Commandement par tour.']],
            ]),
            u40k([
                'id' => 'tyr_termagants', 'name' => 'Essaim de Termagants', 'name_en' => 'Termagants', 'slot' => 'troops',
                'model_cost' => 6, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Termagant', '6"', '3', '3', '3', '3', '1', '4', '1', '6', '5+', '', '2', '6"', '3', '1', '8+')],
                'default_equipment' => ['Écorcheur (ou Dévoreur)', 'Griffes chitineuses'],
                'rules' => [['name' => 'Horreurs Grouillantes', 'description' => 'Mouvement réactif de D6" quand l\'ennemi s\'approche à 9".']],
            ]),
            u40k([
                'id' => 'tyr_hormagaunts', 'name' => 'Essaim d\'Hormagaunts', 'name_en' => 'Hormagaunts', 'slot' => 'troops',
                'model_cost' => 6, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Hormagaunt', '10"', '3', '3', '3', '3', '1', '5', '2', '6', '5+', '', '2', '10"', '3', '1', '8+')],
                'default_equipment' => ['Griffes tranchantes'],
                'rules' => [['name' => 'Bond Prédateur', 'description' => 'Peut Avancer et Charger au même tour.']],
            ]),
            u40k([
                'id' => 'tyr_warriors', 'name' => 'Guerriers Tyranides', 'name_en' => 'Tyranid Warriors', 'slot' => 'elites',
                'model_cost' => 25, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('Guerrier Tyranide', '6"', '5', '3', '5', '4', '3', '4', '3', '10', '4+', '', '2', '6"', '5', '3', '7+')],
                'default_equipment' => ['Bio-armes de mêlée / Crache-mort', 'Synapse'],
                'rules' => [['name' => 'Relais Synaptique', 'description' => 'Relance des jets de sauvegarde ou de touche de 1 en mêlée.']],
            ]),
            u40k([
                'id' => 'tyr_zoanthropes', 'name' => 'Zoanthropes', 'name_en' => 'Zoanthropes', 'slot' => 'elites',
                'model_cost' => 33, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('Zoanthrope', '5"', '3', '4', '4', '4', '3', '4', '1', '10', '5+', '4+', '1', '5"', '5', '3', '7+')],
                'default_equipment' => ['Éclair Warp (Focalisé F12 PA-3 D6+1 ou Sorcier Blast)', 'Synapse'],
                'rules' => [['name' => 'Champ Warp', 'description' => 'Confère une sauvegarde invulnérable de 6+ aux unités Tyranides à 6".']],
            ]),
            u40k([
                'id' => 'tyr_gargoyles', 'name' => 'Essaim de Gargouilles', 'name_en' => 'Gargoyles', 'slot' => 'fast_attack',
                'model_cost' => 8, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Gargouille', '12"', '3', '3', '3', '3', '1', '4', '1', '6', '6+', '', '2', '12"', '3', '1', '8+')],
                'default_equipment' => ['Écorcheur', 'Ailes (Vol, Frappe en Profondeur)'],
                'rules' => [['name' => 'Harcèlement Aérien', 'description' => 'Mouvement de 6" après avoir tiré.']],
            ]),
            u40k([
                'id' => 'tyr_carnifex', 'name' => 'Carnifex', 'name_en' => 'Carnifex', 'slot' => 'heavy_support',
                'model_cost' => 125, 'min_size' => 1, 'max_size' => 2, 'variable_size' => true,
                'profiles' => [p40k('Carnifex', '8"', '3', '3', '9', '6', '8', '2', '4', '10', '2+', '', '3', '8"', '9', '8', '8+')],
                'default_equipment' => ['Pinces broyeuses', 'Canon Venin Lourd / Dévoreurs'],
                'rules' => [['name' => 'Charge Broyante', 'description' => 'Mouvement réactif vers l\'ennemi lorsqu\'il est pris pour cible.']],
            ]),
            u40k([
                'id' => 'tyr_exocrine', 'name' => 'Exocrine', 'name_en' => 'Exocrine', 'slot' => 'heavy_support',
                'base_cost' => 135,
                'profiles' => [p40k('Exocrine', '8"', '3', '4', '7', '8', '14', '2', '3', '9', '3+', '', '4', '8"', '10', '14', '8+')],
                'default_equipment' => ['Canon Bio-plasmique (D6+3 tirs F8 PA-3 Dégâts 3)'],
                'rules' => [['name' => 'Ciblage Symbiotique', 'description' => 'Toute l\'armée relance les 1 pour toucher sur la cible touchée par l\'Exocrine.']],
            ]),
        ],
    ],

    // 7. NÉCRONS
    [
        'id' => 'w40k_necrons',
        'game_system' => 'w40k',
        'name' => 'Nécrons (Dynasties Éveillées)',
        'name_en' => 'Necrons',
        'book' => 'Codex : Nécrons (V5 — 2011, V10 — 2023)',
        'year' => 2023,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#28a86b',
        'emblem' => '⚱️',
        'description' => "Légions immortelles de métal vivant : phalanges implacables de Guerriers Nécrons, armes à fission désintégratrices et protocoles de réanimation.",
        'special_rules' => [
            "Protocoles de Réanimation : à chaque phase de Commandement, chaque unité Nécron récupère D3 PV / figurines détruites.",
            "Armes à Fission (Gauss) : Blessures Fatales sur un jet de touche critique de 6."
        ],
        'lore_access' => [],
        'magic_items' => [
            rel('nec_veil_darkness', 'Voile des Ténèbres', 20, "Une fois par bataille, téléporte le porteur et son unité n'importe où à plus de 9\"."),
            rel('nec_nether_realm', 'Coffret du Royaume Inférieur', 20, "Confère Discrétion (-1 pour toucher au tir) à l'unité du porteur."),
        ],
        'units' => [
            u40k([
                'id' => 'nec_overlord', 'name' => 'Tétrarque Nécron', 'name_en' => 'Necron Overlord', 'slot' => 'hq',
                'base_cost' => 85,
                'profiles' => [p40k('Tétrarque', '5"', '5', '5', '5', '5', '3', '2', '3', '10', '2+', '4+', '1', '5"', '5', '6', '6+')],
                'default_equipment' => ['Fauchard / Lame du Néant', 'Orbe de Résurrection', 'Champ de phase (4+ Inv.)'],
                'rules' => [['name' => 'Ma Volonté S\'Accomplira', 'description' => 'Réduit de 1 PC un Stratagème et Orbe de Résurrection (D6 PV récupérés).']],
            ]),
            u40k([
                'id' => 'nec_technomancer', 'name' => 'Technomancien (Cryptek)', 'name_en' => 'Technomancer', 'slot' => 'hq',
                'base_cost' => 85,
                'profiles' => [p40k('Technomancien', '10"', '4', '4', '4', '4', '3', '2', '2', '10', '4+', '', '1', '10"', '4', '4', '6+')],
                'default_equipment' => ['Bâton de Lumière', 'Cape Canoptek (Vol)'],
                'rules' => [['name' => 'Rites de Réanimation', 'description' => 'Confère Insensible à la Douleur 5+ à son unité et répare D3 PV d\'une figurine proche.']],
            ]),
            u40k([
                'id' => 'nec_imotekh', 'name' => 'Imotekh le Seigneur des Tempêtes', 'name_en' => 'Imotekh the Stormlord', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 100,
                'profiles' => [p40k('Imotekh', '5"', '6', '5', '5', '5', '4', '2', '4', '10', '2+', '4+', '1', '5"', '5', '6', '6+')],
                'default_equipment' => ['Bâton du Destructeur', 'Gantelet de Feu'],
                'rules' => [['name' => 'Grand Stratège', 'description' => '+1 Point de Commandement par tour et Appel de la Tempête (D3 mortelles en zone).']],
            ]),
            u40k([
                'id' => 'nec_warriors', 'name' => 'Phalange de Guerriers Nécrons', 'name_en' => 'Necron Warriors', 'slot' => 'troops',
                'model_cost' => 10, 'min_size' => 10, 'max_size' => 20, 'variable_size' => true,
                'profiles' => [p40k('Guerrier Nécron', '5"', '4', '4', '4', '4', '1', '2', '1', '10', '4+', '', '2', '5"', '4', '1', '7+')],
                'default_equipment' => ['Écorcheur Gauss (ou Faucheuse Gauss)'],
                'rules' => [['name' => 'Leur Nombre Est Légion', 'description' => 'Relance le jet de Protocoles de Réanimation.']],
            ]),
            u40k([
                'id' => 'nec_immortals', 'name' => 'Immortels Nécrons', 'name_en' => 'Immortals', 'slot' => 'troops',
                'model_cost' => 15, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Immortel', '5"', '4', '4', '4', '5', '1', '2', '1', '10', '3+', '', '2', '5"', '5', '1', '7+')],
                'default_equipment' => ['Éclateur Gauss ou Carabine Tesla'],
                'rules' => [['name' => 'Avancée Implacable', 'description' => 'Relance des 1 pour blesser (tous sur objectif).']],
            ]),
            u40k([
                'id' => 'nec_lychguard', 'name' => 'Factionnaires', 'name_en' => 'Lychguard', 'slot' => 'elites',
                'model_cost' => 17, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Factionnaire', '5"', '4', '4', '5', '5', '1', '2', '2', '10', '3+', '', '1', '5"', '5', '2', '7+')],
                'default_equipment' => ['Fauchard'],
                'option_groups' => [['name' => 'Arme (toute l\'unité)', 'max' => 1, 'options' => [opt('nec_lych_shield', 'Épée hyperphase et bouclier de dispersion (4+ Inv.)', 0)]]],
                'rules' => [['name' => 'Gardes du Corps', 'description' => 'Escorte d\'élite des nobles Nécrons, spécialisée dans la mêlée.']],
            ]),
            u40k([
                'id' => 'nec_deathmarks', 'name' => 'Deathmarks', 'name_en' => 'Deathmarks', 'slot' => 'elites',
                'model_cost' => 12, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Deathmark', '5"', '4', '4', '4', '4', '1', '2', '1', '10', '3+', '', '1', '5"', '5', '1', '7+')],
                'default_equipment' => ['Désintégrateur synaptique'],
                'rules' => [['name' => 'Tireurs d\'Élite', 'description' => 'Tireurs embusqués qui arrivent en Frappe en Profondeur.']],
            ]),
            u40k([
                'id' => 'nec_flayed_ones', 'name' => 'Dépeceurs', 'name_en' => 'Flayed Ones', 'slot' => 'elites',
                'model_cost' => 12, 'min_size' => 5, 'max_size' => 10, 'variable_size' => true,
                'profiles' => [p40k('Dépeceur', '5"', '4', '1', '4', '4', '1', '2', '3', '10', '4+', '', '1', '5"', '4', '1', '7+')],
                'default_equipment' => ['Griffes de dépeceur'],
                'rules' => [['name' => 'Chasseurs de Chair', 'description' => 'Infanterie de mêlée sans arme de tir, déployée au plus près de l\'ennemi.']],
            ]),
            u40k([
                'id' => 'nec_triarch_stalker', 'name' => 'Rôdeur du Triarcat', 'name_en' => 'Triarch Stalker', 'slot' => 'elites',
                'is_vehicle' => true, 'base_cost' => 110,
                'profiles' => [p40k('Rôdeur du Triarcat', '8"', '4', '4', '7', '8', '12', '2', '3', '10', '3+', '4+', '4', '8"', '8', '12', '7+')],
                'default_equipment' => ['Rayon thermique', 'Membres antérieurs'],
                'option_groups' => [['name' => 'Remplacer le rayon thermique', 'max' => 1, 'options' => [opt('nec_stalker_shredder', 'Broyeur à particules', 0), opt('nec_stalker_gauss', 'Canon gauss lourd jumelé', 0)]]],
                'rules' => [['name' => 'Relais de Ciblage', 'description' => 'Désigne une cible pour aider le tir des unités Nécrons proches.']],
            ]),
            u40k([
                'id' => 'nec_wraiths', 'name' => 'Spectres Canopteks', 'name_en' => 'Canoptek Wraiths', 'slot' => 'fast_attack',
                'model_cost' => 40, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('Spectre Canoptek', '10"', '4', '4', '6', '5', '3', '4', '3', '10', '3+', '4+', '2', '10"', '6', '4', '8+')],
                'default_equipment' => ['Griffes vicieuses', 'Projecteur de particules'],
                'rules' => [['name' => 'Forme Spectrale', 'description' => 'Traverse les décors et inflige des mortelles au survol.']],
            ]),
            u40k([
                'id' => 'nec_doomsday_ark', 'name' => 'Arche du Jugement Dernier', 'name_en' => 'Doomsday Ark', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 200,
                'profiles' => [p40k('Arche du Jugement', '10"', '-', '4', '6', '8', '14', '-', '-', '10', '3+', '4+', '5', '10"', '9', '14', '7+')],
                'default_equipment' => ['Canon Jugement Dernier (F18 PA-4 Dégâts 4)', '2× Bordées d\'Écorcheurs Gauss'],
                'rules' => [['name' => 'Blindage Quantique', 'description' => 'Invulnérable 4+ et Blessures Dévastatrices si immobile.']],
            ]),
            u40k([
                'id' => 'nec_monolith', 'name' => 'Monolithe Nécron', 'name_en' => 'Monolith', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 375,
                'profiles' => [p40k('Monolithe (Bl. 14/14/14)', '8"', '-', '4', '8', '10', '20', '-', '-', '10', '2+', '', '8', '8"', '13', '22', '7+')],
                'default_equipment' => ['Fouet à Particules', '4× Rayons de Mort / Flux Gauss', 'Portail d\'Éternité'],
                'rules' => [['name' => 'Portail d\'Éternité', 'description' => 'Téléporte une unité d\'infanterie Nécron directement devant le Monolithe.']],
            ]),
        ],
    ],

    // 8. EMPIRE T'AU
    [
        'id' => 'w40k_tau_empire',
        'game_system' => 'w40k',
        'name' => "Empire T'au (Le Bien Suprême)",
        'name_en' => "T'au Empire",
        'book' => "Codex : Empire Tau (V4 — 2006), T'au (V10 — 2024)",
        'year' => 2024,
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => '#c9882c',
        'emblem' => '🎯',
        'description' => "Armée haute technologie dévouée au Bien Suprême : puissance de feu longue portée, désignateurs laser, drones tactiques et exo-armures mobiles.",
        'special_rules' => [
            "Pour le Bien Suprême : les unités Observatrices guident les unités Tireuses (+1 CT et Ignore le Couvert via Désignateur Laser).",
            "Philosophies de Guerre : Kauyon (embuscade létale tours 3–5) ou Mont'ka (assaut éclair tours 1–3)."
        ],
        'lore_access' => [],
        'magic_items' => [
            rel('tau_exemplar_kauyon', 'Parangon du Kauyon', 20, "Active Touches Soutenues dès le tour 2 pour son unité."),
            rel('tau_puretide_chip', 'Puce Neuro-informatique de Puretide', 25, "Permet de réutiliser un Stratagème déjà employé."),
        ],
        'units' => [
            u40k([
                'id' => 'tau_commander', 'name' => 'Commandeur en Exo-armure Coldstar / Enforcer', 'name_en' => 'Commander in Coldstar Battlesuit', 'slot' => 'hq',
                'base_cost' => 110,
                'profiles' => [p40k('Commandeur T\'au', '12"', '4', '5', '5', '5', '4', '3', '3', '10', '3+', '4+', '2', '12"', '5', '6', '7+')],
                'default_equipment' => ['Exo-armure Coldstar (Vol, M12")', 'Canon à induction haute vélocité', 'Générateur de bouclier (4+i)'],
                'option_groups' => [['name' => 'Armes d\'Exo-armure', 'max' => 3, 'options' => [opt('tau_fusion', 'Éclateur à fusion', 10), opt('tau_plasma', 'Fusil à plasma', 10), opt('tau_missile', 'Nacelle de missiles', 10)]]],
                'rules' => [['name' => 'Assaut Coldstar', 'description' => 'Confère M12" et Armes d\'Assaut à son escorte d\'Exo-armures Crisis.']],
            ]),
            u40k([
                'id' => 'tau_ethereal', 'name' => 'Éthéré T\'au', 'name_en' => 'Ethereal', 'slot' => 'hq',
                'base_cost' => 50,
                'profiles' => [p40k('Éthéré', '6"', '4', '3', '3', '3', '3', '4', '2', '10', '5+', '5+', '1', '6"', '3', '3', '6+')],
                'default_equipment' => ['Lame de Duel', 'Drone de Bouclier'],
                'rules' => [['name' => 'Grâce Coordonnée', 'description' => 'Génère +1 Point de Commandement sur 4+ et Insensible à la Douleur 5+ pour son unité.']],
            ]),
            u40k([
                'id' => 'tau_shadowsun', 'name' => 'Commandeur Shadowsun', 'name_en' => 'Commander Shadowsun', 'slot' => 'hq',
                'is_special_character' => true, 'base_cost' => 100,
                'profiles' => [p40k('Shadowsun', '10"', '4', '5', '4', '4', '4', '4', '3', '10', '3+', '5+', '1', '10"', '4', '6', '6+')],
                'default_equipment' => ['2× Éclateurs à fusion haute énergie', 'Exo-armure XV22 Stealth (Agent Solitaire)'],
                'rules' => [['name' => 'Héroïne de l\'Empire', 'description' => 'Aura de relance des jets de touche de 1 à 6".']],
            ]),
            u40k([
                'id' => 'tau_breachers', 'name' => 'Équipe de Brècheurs (Guerriers de Feu)', 'name_en' => 'Breacher Team', 'slot' => 'troops',
                'base_cost' => 100, 'min_size' => 10, 'max_size' => 10, 'variable_size' => false,
                'profiles' => [p40k('Guerrier de Feu', '6"', '2', '3', '3', '3', '1', '2', '1', '7', '4+', '', '2', '6"', '3', '1', '7+')],
                'default_equipment' => ['Éclateur à impulsions (F6 PA-1)', 'Drone Gardien (-1 pour blesser)'],
                'rules' => [['name' => 'Assaut de Proximité', 'description' => 'Relance complète des jets de blessure contre une unité sur objectif.']],
            ]),
            u40k([
                'id' => 'tau_strike', 'name' => "Équipe d'Attaque (Guerriers de Feu)", 'name_en' => 'Strike Team', 'slot' => 'troops',
                'base_cost' => 80, 'min_size' => 10, 'max_size' => 10, 'variable_size' => false,
                'profiles' => [p40k('Guerrier de Feu', '6"', '2', '3', '3', '3', '1', '2', '1', '7', '4+', '', '2', '6"', '3', '1', '7+')],
                'default_equipment' => ['Fusil à impulsions (30")', 'Tourelle d\'Appui Tactique'],
                'rules' => [['name' => 'Tir de Suppression', 'description' => 'L\'infanterie touchée subit -1 aux jets de touche.']],
            ]),
            u40k([
                'id' => 'tau_crisis', 'name' => 'Exo-armures XV8 Crisis', 'name_en' => 'Crisis Battlesuits', 'slot' => 'elites',
                'model_cost' => 50, 'min_size' => 3, 'max_size' => 6, 'variable_size' => true,
                'profiles' => [p40k('XV8 Crisis', '10"', '3', '3', '5', '5', '4', '2', '2', '8', '3+', '4+', '2', '10"', '5', '4', '7+')],
                'default_equipment' => ['Exo-armures XV8 (Vol, Frappe en Profondeur)', 'Armes modulaires (Plasma / Fusion / Missiles)'],
                'rules' => [['name' => 'Chasseurs d\'Élite', 'description' => 'Relance des touches et blessures contre Véhicules/Monstres (Sunforge) ou Infanterie.']],
            ]),
            u40k([
                'id' => 'tau_pathfinders', 'name' => 'Équipe de Cibleurs', 'name_en' => 'Pathfinder Team', 'slot' => 'fast_attack',
                'base_cost' => 90, 'min_size' => 10, 'max_size' => 10, 'variable_size' => false,
                'profiles' => [p40k('Cibleur', '7"', '2', '3', '3', '3', '1', '2', '1', '7', '5+', '', '1', '7"', '3', '1', '7+')],
                'default_equipment' => ['Carabine à impulsions', 'Désignateurs laser', '3× Fusils Rail'],
                'rules' => [['name' => 'Éclaireurs Avancés', 'description' => 'Peut guider DEUX unités alliées par phase de tir.']],
            ]),
            u40k([
                'id' => 'tau_broadside', 'name' => 'Exo-armure XV88 Broadside', 'name_en' => 'Broadside Battlesuits', 'slot' => 'heavy_support',
                'model_cost' => 90, 'min_size' => 1, 'max_size' => 3, 'variable_size' => true,
                'profiles' => [p40k('XV88 Broadside', '5"', '3', '3', '5', '6', '8', '2', '2', '8', '2+', '', '2', '5"', '6', '8', '7+')],
                'default_equipment' => ['Fusil Rail Lourd (F12 PA-4 Dégâts D6+1)', 'Système de missiles autodirecteurs'],
                'rules' => [['name' => 'Châssis Blindé', 'description' => 'Insensible à la Douleur 4+ contre les blessures mortelles.']],
            ]),
            u40k([
                'id' => 'tau_hammerhead', 'name' => 'Char Antigrav Hammerhead', 'name_en' => 'Hammerhead Gunship', 'slot' => 'heavy_support',
                'is_vehicle' => true, 'base_cost' => 145,
                'profiles' => [p40k('Hammerhead (Bl. 13/12/10)', '10"', '-', '4', '6', '9', '14', '-', '-', '8', '3+', '', '3', '10"', '10', '14', '7+')],
                'default_equipment' => ['Canon Rail (F20 PA-5 Dégâts D6+6, Blessures Dévastatrices)', '2× Missiles Traqueurs'],
                'rules' => [['name' => 'Chasseur de Blindés', 'description' => '+1 pour toucher contre Monstres et Véhicules + 1 relance gratuite.']],
            ]),
            u40k([
                'id' => 'tau_devilfish', 'name' => 'Devilfish (Transport Antigrav)', 'name_en' => 'Devilfish', 'slot' => 'transport',
                'is_vehicle' => true, 'base_cost' => 85,
                'profiles' => [p40k('Devilfish (Bl. 11/10/10)', '12"', '-', '3', '6', '7', '13', '-', '-', '8', '3+', '', '2', '12"', '9', '13', '7+')],
                'default_equipment' => ['Canon à impulsions', '2× Drones de Carabines', 'Capacité : 12 figurines'],
                'rules' => [['name' => 'Débarquement Rapide', 'description' => 'Les unités embarquées peuvent débarquer même après que le Devilfish a Avancé.']],
            ]),
        ],
    ],
];

/**
 * Données V10 propres à chaque fiche (source : export Wahapedia wh40k10ed, décembre 2026).
 *  - points  : [figurines => coût] (paliers officiels du Munitorum Field Manual)
 *  - profile : corrections du profil V10 (le profil V4/V5 n'est pas touché)
 *  - options : écart de points en V10 ; toute option absente est gratuite en V10
 */
$v10Data = [
    // Aeldari
    'eld_farseer' => ['points' => [1 => 70], 'options' => ['eld_skyrunner' => 10]],
    'eld_autarch' => ['points' => [1 => 85]],
    'eld_eldrad' => ['points' => [1 => 120], 'profile' => ['E_v10' => '4']],
    'eld_guardians' => ['points' => [11 => 100]],
    'eld_banshees' => ['points' => [5 => 95, 10 => 190]],
    'eld_wraithguard' => ['points' => [5 => 160], 'profile' => ['M_v10' => '6"', 'E_v10' => '6', 'Cd_v10' => '8+']],
    'eld_windriders' => ['points' => [3 => 80, 6 => 160], 'profile' => ['Svg_v10' => '4+', 'Inv_v10' => '6+']],
    'eld_fire_prism' => ['points' => [1 => 150]],
    'eld_wave_serpent' => ['points' => [1 => 125]],
    // Astra Militarum
    'am_command_squad' => ['points' => [1 => 65]],
    'am_commissar' => ['points' => [1 => 30], 'profile' => ['Inv_v10' => '5+']],
    'am_psyker' => ['points' => [1 => 60]],
    'am_leontus' => ['points' => [1 => 130]],
    'am_cadians' => ['points' => [10 => 65, 20 => 120]],
    'am_kasrkin' => ['points' => [10 => 110]],
    'am_sentinels' => ['points' => [1 => 65, 2 => 130]],
    'am_leman_russ' => ['points' => [1 => 185], 'options' => ['am_lr_demo' => 5, 'am_lr_exec' => -15, 'am_lr_vanq' => -40]],
    'am_basilisk' => ['points' => [1 => 140]],
    'am_chimera' => ['points' => [1 => 85]],
    // Space Marines du Chaos
    'csm_lord' => ['points' => [1 => 90]],
    'csm_sorcerer' => ['points' => [1 => 60]],
    'csm_abaddon' => ['points' => [1 => 270]],
    'csm_legionaries' => ['points' => [5 => 90, 10 => 170]],
    'csm_cultists' => ['points' => [10 => 50, 20 => 100]],
    'csm_terminators' => ['points' => [5 => 180, 10 => 360]],
    'csm_raptors' => ['points' => [5 => 110, 10 => 210]],
    'csm_obliterators' => ['points' => [2 => 160]],
    'csm_forgefiend' => ['points' => [1 => 170]],
    'csm_rhino' => ['points' => [1 => 75]],
    // Nécrons
    'nec_overlord' => ['points' => [1 => 85]],
    'nec_technomancer' => ['points' => [1 => 80]],
    'nec_imotekh' => ['points' => [1 => 100]],
    'nec_warriors' => ['points' => [10 => 90, 20 => 200]],
    'nec_immortals' => ['points' => [5 => 70, 10 => 150]],
    'nec_lychguard' => ['points' => [5 => 85, 10 => 170]],
    'nec_deathmarks' => ['points' => [5 => 60, 10 => 120]],
    'nec_flayed_ones' => ['points' => [5 => 60, 10 => 120]],
    'nec_triarch_stalker' => ['points' => [1 => 110]],
    'nec_wraiths' => ['points' => [3 => 110, 6 => 220]],
    'nec_doomsday_ark' => ['points' => [1 => 200]],
    'nec_monolith' => ['points' => [1 => 400]],
    // Orks
    'ork_warboss' => ['points' => [1 => 75], 'profile' => ['Inv_v10' => '5+'], 'options' => ['ork_mega' => 5]],
    'ork_weirdboy' => ['points' => [1 => 65]],
    'ork_ghazghkull' => ['points' => [1 => 235]],
    'ork_boyz' => ['points' => [10 => 80, 20 => 170]],
    'ork_gretchin' => ['points' => [11 => 40, 22 => 80]],
    'ork_meganobz' => ['points' => [2 => 65, 3 => 95, 5 => 160, 6 => 190]],
    'ork_deffkoptas' => ['points' => [3 => 80, 6 => 160], 'profile' => ['Inv_v10' => '6+']],
    'ork_battlewagon' => ['points' => [1 => 160], 'profile' => ['E_v10' => '10', 'Inv_v10' => '6+']],
    'ork_trukk' => ['points' => [1 => 70], 'profile' => ['Inv_v10' => '6+']],
    // Space Marines
    'sm_captain' => ['points' => [1 => 80], 'options' => ['sm_jump_pack' => -5, 'sm_tda' => 15]],
    'sm_librarian' => ['points' => [1 => 65], 'options' => ['sm_lib_tda' => 10, 'sm_lib_jp' => 10]],
    'sm_chaplain' => ['points' => [1 => 60], 'options' => ['sm_chap_jp' => 15, 'sm_chap_bike' => 15]],
    'sm_calgar' => ['points' => [1 => 140]],
    'sm_intercessors' => ['points' => [5 => 80, 10 => 160]],
    'sm_assault_intercessors' => ['points' => [5 => 75, 10 => 150]],
    'sm_terminators' => ['points' => [5 => 170, 10 => 340]],
    'sm_dreadnought' => ['points' => [1 => 205]],
    'sm_outriders' => ['points' => [3 => 80, 6 => 160], 'options' => ['sm_atv' => 60]],
    'sm_devastators' => ['points' => [5 => 120, 10 => 200]],
    'sm_predator' => ['points' => [1 => 140], 'options' => ['sm_pred_las' => -5]],
    'sm_land_raider' => ['points' => [1 => 220]],
    'sm_rhino' => ['points' => [1 => 80]],
    // Empire T'au
    'tau_commander' => ['points' => [1 => 95], 'profile' => ['Inv_v10' => '']],
    'tau_ethereal' => ['points' => [1 => 50]],
    'tau_shadowsun' => ['points' => [1 => 100]],
    'tau_breachers' => ['points' => [10 => 90]],
    'tau_strike' => ['points' => [10 => 70]],
    'tau_crisis' => ['points' => [3 => 200, 6 => 400], 'profile' => ['Inv_v10' => '']],
    'tau_pathfinders' => ['points' => [10 => 90], 'profile' => ['Svg_v10' => '4+']],
    'tau_broadside' => ['points' => [1 => 80, 2 => 170, 3 => 270]],
    'tau_hammerhead' => ['points' => [1 => 145]],
    'tau_devilfish' => ['points' => [1 => 85]],
    // Tyranides
    'tyr_hive_tyrant' => ['points' => [1 => 195], 'options' => ['tyr_wings' => -25]],
    'tyr_swarmlord' => ['points' => [1 => 220]],
    'tyr_termagants' => ['points' => [10 => 60, 20 => 120]],
    'tyr_hormagaunts' => ['points' => [10 => 65, 20 => 130]],
    'tyr_warriors' => ['points' => [3 => 75, 6 => 150]],
    'tyr_zoanthropes' => ['points' => [3 => 100, 6 => 200]],
    'tyr_gargoyles' => ['points' => [10 => 85, 20 => 170]],
    'tyr_carnifex' => ['points' => [1 => 90, 2 => 180]],
    'tyr_exocrine' => ['points' => [1 => 140]],
];

$classicData = require __DIR__ . DIRECTORY_SEPARATOR . 'data_40k_classic.php';
$classicFields = ['CC', 'CT', 'F', 'E', 'PV', 'I', 'A', 'Cd', 'Svg', 'Inv'];

foreach ($armies as &$armyRef) {
    foreach ($armyRef['units'] as &$unitRef) {
        $uid = $unitRef['id'];
        $data = $v10Data[$uid] ?? throw new RuntimeException("Données V10 manquantes : {$uid}");
        foreach ($data['profile'] ?? [] as $field => $value) {
            $unitRef['profiles'][0][$field] = $value;
        }

        $tiers = [];
        foreach ($data['points'] as $models => $cost) {
            $tiers[] = ['models' => $models, 'cost' => $cost];
        }
        $unitRef['points_v10'] = $tiers;

        $knownOptions = [];
        foreach ($unitRef['option_groups'] as &$groupRef) {
            foreach ($groupRef['options'] as &$optionRef) {
                $optionRef['cost_v10'] = $data['options'][$optionRef['id']] ?? 0;
                $knownOptions[] = $optionRef['id'];
            }
            unset($optionRef);
        }
        unset($groupRef);
        if (array_diff(array_keys($data['options'] ?? []), $knownOptions) !== []) {
            throw new RuntimeException("Option V10 inconnue : {$uid}");
        }

        $classic = $classicData[$uid] ?? null;
        $unitRef['profiles'][0]['name'] = preg_replace('/ \(Bl\. [^)]*\)/', '', $unitRef['profiles'][0]['name']);
        if ($classic === null) {
            // Unité postérieure à la V5 : V10 uniquement, sans profil classique
            $unitRef['editions'] = ['w40k_v10'];
            $unitRef['base_cost'] = $tiers[0]['cost'];
            $unitRef['model_cost'] = 0;
            foreach ($classicFields as $field) {
                $unitRef['profiles'][0][$field] = '-';
            }
            continue;
        }
        unset($classicData[$uid]);

        $slot = $classic['slot'] ?? $unitRef['slot'];
        $size = $classic['size'] ?? [1, 1];
        $move = $classic['move'] ?? (isset($classic['armour']) ? '12"' : '6"');
        $unitRef['base_cost'] = $classic['base'] ?? 0;
        $unitRef['model_cost'] = $classic['model'] ?? 0;
        $unitRef['profiles'][0] = ['M' => $move] + array_combine($classicFields, $classic['profile']) + $unitRef['profiles'][0];
        $unitRef['profiles'][0] = ['name' => $unitRef['profiles'][0]['name']] + $unitRef['profiles'][0];

        $profiles = [$unitRef['profiles'][0]];
        $profiles[0]['name'] = $classic['name'] . (isset($classic['armour']) ? " (Bl. {$classic['armour']})" : '');
        foreach ($classic['extra_profiles'] ?? [] as $extraName => $extra) {
            $profiles[] = ['name' => $extraName, 'M' => '6"'] + array_combine($classicFields, $extra) + ['PU' => '1'];
        }
        $magic = $unitRef['magic'];
        $magic['max_level'] = isset($classic['psyker_upgrade']) ? 2 : $magic['base_level'];
        $magic['level_upgrade_cost'] = $classic['psyker_upgrade'] ?? 0;
        $unitRef['classic'] = [
            'name' => $classic['name'],
            'slot' => $slot,
            'slot_weights' => [$slot => 1],
            'counts_toward_core' => $slot === 'troops',
            'min_size' => $size[0],
            'max_size' => $size[1],
            'variable_size' => $size[0] !== $size[1],
            'profiles' => $profiles,
            'rules' => $classic['rules'] ?? [],
            'default_equipment' => $classic['equipment'],
            'option_groups' => $classic['options'] ?? [],
            'command_group' => $classic['command'] ?? [],
            'magic' => $magic,
            // Les Améliorations du catalogue sont des règles V10
            'magic_allowance' => 0,
            'allowed_magic_categories' => [],
        ];
    }
    unset($unitRef);
}
unset($armyRef);
if ($classicData !== []) {
    throw new RuntimeException('Fiches V4/V5 sans unité : ' . implode(', ', array_keys($classicData)));
}

$index = [];
foreach ($armies as $army) {
    $counts = [
        'hq' => 0,
        'troops' => 0,
        'elites' => 0,
        'fast_attack' => 0,
        'heavy_support' => 0,
        'transport' => 0,
        'special_char' => 0,
    ];
    foreach ($army['units'] as $u) {
        if (!empty($u['is_special_character'])) {
            $counts['special_char']++;
        } elseif (isset($counts[$u['slot']])) {
            $counts[$u['slot']]++;
        }
    }

    $armyFile = $outDir . DIRECTORY_SEPARATOR . $army['id'] . '.json';
    file_put_contents($armyFile, json_encode($army, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $index[] = [
        'id' => $army['id'],
        'game_system' => 'w40k',
        'name' => $army['name'],
        'name_en' => $army['name_en'],
        'book' => $army['book'],
        'year' => $army['year'],
        'era_2003' => false,
        'is_special_army' => false,
        'accent' => $army['accent'],
        'emblem' => $army['emblem'],
        'description' => $army['description'],
        'unit_count' => count($army['units']),
        'magic_item_count' => count($army['magic_items']),
        'counts' => $counts,
    ];
}

file_put_contents(
    $baseDir . DIRECTORY_SEPARATOR . 'armies_40k_index.json',
    json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);

echo "[OK] " . count($armies) . " armées Warhammer 40,000 générées dans data/armies_40k/ !\n";
