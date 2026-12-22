<?php
declare(strict_types=1);

/**
 * Fiches 40K V4/V5 : points, effectifs, profils et options des codex joués en 5e édition.
 * Eldars 2006, Empire Tau 2006, Space Marines du Chaos 2007, Orks 2008, Space Marines 2008,
 * Garde Impériale 2009, Tyranides 2010, Nécrons 2011.
 * Valeurs recoupées sur deux jeux de données communautaires indépendants.
 *
 * Profil : [CC, CT, F, E, PV, I, A, Cd, Svg, Inv]. Coût total = base + figurine × effectif :
 * la base contient le surcoût du sergent quand le codex l'inclut d'office.
 * Une unité absente de ce tableau n'existait pas en V4/V5 : elle est réservée à la V10.
 */

$o = fn(string $id, string $name, int $cost, int $perModel = 0): array => opt($id, $name, $cost, $perModel);
$g = fn(string $name, int $max, array $options): array => ['name' => $name, 'max' => $max, 'options' => $options];
$r = fn(string $name, string $text): array => ['name' => $name, 'description' => $text];

/** Répète un choix d'arme : un groupe par figurine qui peut la porter. */
$times = function (string $name, int $count, array $options) use ($g): array {
    $groups = [];
    for ($i = 1; $i <= $count; $i++) {
        $groups[] = $g("{$name} n°{$i}", 1, array_map(
            fn(array $option): array => $i === 1 ? $option : ['id' => "{$option['id']}_{$i}"] + $option,
            $options
        ));
    }
    return $groups;
};

$noFear = $r('Et Ils Ne Connaîtront Pas la Peur', "L'unité se regroupe toujours, même sous la moitié de son effectif.");
$combatSquads = $r('Escouades de Combat', "Une escouade de 10 figurines peut être déployée en deux escouades de 5.");
$deepStrike = $r('Frappe en Profondeur', "L'unité peut arriver de la réserve par téléportation ou par les airs.");
$synapse = $r('Créature Synapse', "Les Tyranides à 12 ps ou moins échappent aux Comportements Instinctifs et sont Sans Peur.");
$protocols = $r('Protocoles de Réanimation', "Une figurine retirée comme perte se relève sur 5+ à la fin de la phase.");
$waaagh = $r('Waaagh! & La Loi du Nombre', "Charge Furieuse. Le Commandement peut être remplacé par l'effectif de la bande.");
$antigrav = $r('Antigrav', "Ignore les décors et les figurines pendant son déplacement.");

return [
    // --- Space Marines (2008) ---
    'sm_captain' => [
        'name' => 'Capitaine Space Marine', 'base' => 100, 'profile' => ['6', '5', '4', '4', '3', '5', '3', '10', '3+', '4+'],
        'equipment' => ['Armure énergétique', 'Pistolet bolter', 'Épée tronçonneuse', 'Grenades Frag & Antichars', 'Halo de Fer (4+ Inv.)'],
        'options' => [
            $g('Armes de mêlée', 1, [$o('sm_psword', 'Arme énergétique', 15), $o('sm_lclaw', 'Griffe éclair', 15), $o('sm_pfist', 'Gantelet énergétique', 25), $o('sm_relic_blade', 'Lame Relique', 30), $o('sm_thammer', 'Marteau Tonnerre', 30)]),
            $g('Armes de tir & Bouclier', 1, [$o('sm_combi_melta', 'Combi-fuseur', 10), $o('sm_combi_plasma', 'Combi-plasma', 10), $o('sm_plasma_p', 'Pistolet à plasma', 15), $o('sm_storm_shield', 'Bouclier Tempête', 15)]),
            $g('Armure & Mobilité', 1, [$o('sm_artificer', "Armure d'artificier (2+)", 15), $o('sm_jump_pack', 'Réacteur dorsal', 25), $o('sm_bike', 'Moto Space Marine', 35), $o('sm_tda', 'Armure Terminator (2+/5+i)', 40)]),
        ],
        'rules' => [$noFear],
    ],
    'sm_librarian' => [
        'name' => 'Archiviste Space Marine', 'base' => 100, 'profile' => ['5', '4', '4', '4', '2', '4', '2', '10', '3+', ''], 'psyker_upgrade' => 50,
        'equipment' => ['Armure énergétique', 'Arme de force', 'Coiffe psychique', 'Pistolet bolter'],
        'options' => [$g('Armure & Mobilité', 1, [$o('sm_lib_tda', 'Armure Terminator (2+/5+i)', 25), $o('sm_lib_jp', 'Réacteur dorsal', 25), $o('sm_lib_bike', 'Moto Space Marine', 35)])],
        'rules' => [$noFear, $r('Épistolier', "Le niveau 2 représente l'Épistolier : deux pouvoirs psychiques par tour.")],
    ],
    'sm_chaplain' => [
        'name' => 'Chapelain Space Marine', 'base' => 100, 'profile' => ['5', '4', '4', '4', '2', '4', '2', '10', '3+', '4+'],
        'equipment' => ['Armure énergétique', 'Crozius Arcanum', 'Rosarius (4+ Inv.)', 'Pistolet bolter'],
        'options' => [$g('Armure & Mobilité', 1, [$o('sm_chap_jp', 'Réacteur dorsal', 15), $o('sm_chap_tda', 'Armure Terminator (2+)', 30), $o('sm_chap_bike', 'Moto Space Marine', 35)])],
        'rules' => [$r('Litanies de la Haine', "Le Chapelain et son escouade relancent leurs jets pour toucher ratés au tour où ils chargent.")],
    ],
    'sm_calgar' => [
        'name' => 'Marneus Calgar', 'base' => 250, 'profile' => ['6', '5', '4', '4', '4', '5', '4', '10', '3+', '4+'],
        'equipment' => ['Armure énergétique', "Gantelets d'Ultramar", 'Halo de Fer (4+ Inv.)'],
        'options' => [$g('Armure', 1, [$o('sm_antilochus', "Armure d'Antilochus (2+)", 15)])],
        'rules' => [$noFear, $r('Dieu de la Guerre', "L'armée choisit de réussir ou de rater ses tests de moral.")],
    ],
    'sm_intercessors' => [
        'name' => 'Escouade Tactique', 'base' => 10, 'model' => 16, 'size' => [5, 10], 'profile' => ['4', '4', '4', '4', '1', '4', '1', '8', '3+', ''],
        'equipment' => ['Armure énergétique', 'Bolter', 'Pistolet bolter', 'Grenades Frag & Antichars'],
        'command' => [cmd('sm_sgt', 'Sergent Space Marine (inclus)', 0, true)],
        'options' => [
            $g('Arme spéciale (10 figurines)', 1, [$o('sm_flamer', 'Lance-flammes', 0), $o('sm_melta', 'Fuseur', 5), $o('sm_plasma', 'Fusil à plasma', 10)]),
            $g('Arme lourde (10 figurines)', 1, [$o('sm_missile', 'Lance-missiles', 0), $o('sm_hbolter', 'Bolter lourd', 0), $o('sm_mmelta', 'Multi-fuseur', 0), $o('sm_pcannon', 'Canon à plasma', 5), $o('sm_lascannon', 'Canon laser', 10)]),
            $g('Équipement du Sergent', 1, [$o('sm_sgt_ps', 'Arme énergétique', 15), $o('sm_sgt_pp', 'Pistolet à plasma', 15), $o('sm_sgt_pf', 'Gantelet énergétique', 25)]),
        ],
        'rules' => [$noFear, $combatSquads],
    ],
    'sm_assault_intercessors' => [
        'name' => "Escouade d'Assaut", 'slot' => 'fast_attack', 'move' => '12"', 'base' => 10, 'model' => 18, 'size' => [5, 10], 'profile' => ['4', '4', '4', '4', '1', '4', '1', '8', '3+', ''],
        'equipment' => ['Armure énergétique', 'Pistolet bolter', 'Épée tronçonneuse', 'Réacteur dorsal', 'Grenades Frag & Antichars'],
        'command' => [cmd('sm_asgt', "Sergent d'Assaut (inclus)", 0, true)],
        'options' => [
            ...$times('Arme spéciale', 2, [$o('sm_as_flamer', 'Lance-flammes', 10), $o('sm_as_pp', 'Pistolet à plasma', 15)]),
            $g('Options du Sergent', 1, [$o('sm_asgt_ps', 'Arme énergétique', 15), $o('sm_asgt_pf', 'Gantelet énergétique', 25), $o('sm_asgt_th', 'Marteau Tonnerre', 30)]),
        ],
        'rules' => [$noFear, $combatSquads],
    ],
    'sm_terminators' => [
        'name' => 'Escouade Terminator', 'model' => 40, 'size' => [5, 10], 'profile' => ['4', '4', '4', '4', '1', '4', '2', '9', '2+', '5+'],
        'equipment' => ['Armure Terminator (2+/5+i)', 'Fulgurant', 'Gantelet énergétique'],
        'command' => [cmd('sm_tsgt', 'Sergent Terminator (Arme énergétique, inclus)', 0, true)],
        'options' => [
            ...$times('Arme lourde (1 par 5 figurines)', 2, [$o('sm_hflamer', 'Lance-flammes lourd', 5), $o('sm_assault_cannon', "Canon d'assaut", 30), $o('sm_cyclone', 'Lance-missiles Cyclone', 30)]),
            $g('Équipement', 1, [$o('sm_chainfists', "Poings tronçonneurs (toute l'escouade)", 0, 5)]),
        ],
        'rules' => [$noFear, $combatSquads, $deepStrike],
    ],
    'sm_dreadnought' => [
        'name' => 'Dreadnought', 'armour' => '12/12/10', 'move' => '6"', 'base' => 105, 'profile' => ['4', '4', '6', '-', '-', '4', '2', '-', '', ''],
        'equipment' => ['Arme de corps à corps de Dreadnought', 'Fulgurant jumelé intégré', 'Multi-fuseur', 'Fumigènes'],
        'options' => [
            $g('Remplacer le multi-fuseur', 1, [$o('sm_dr_hb', 'Bolters lourds jumelés', 5), $o('sm_dr_ac', 'Autocanons jumelés', 10), $o('sm_dr_assault', "Canon d'assaut", 10), $o('sm_macro_plasma', 'Canon à plasma', 10), $o('sm_twin_las', 'Canons laser jumelés', 30)]),
            $g("Remplacer l'arme de corps à corps", 1, [$o('sm_dr_ml', 'Lance-missiles', 10), $o('sm_dr_ac2', 'Autocanons jumelés', 10)]),
        ],
        'rules' => [$r('Marcheur', 'Se déplace comme l\'infanterie et combat en mêlée avec son Blindage.')],
    ],
    'sm_outriders' => [
        'name' => 'Escadron de Motards', 'move' => '12"', 'base' => 15, 'model' => 25, 'size' => [3, 8], 'profile' => ['4', '4', '4', '4(5)', '1', '4', '1', '8', '3+', ''],
        'equipment' => ['Armure énergétique', 'Moto Space Marine (bolters jumelés)', 'Pistolet bolter'],
        'options' => [
            ...$times('Arme spéciale', 2, [$o('sm_bk_flamer', 'Lance-flammes', 5), $o('sm_bk_melta', 'Fuseur', 10), $o('sm_bk_plasma', 'Fusil à plasma', 15)]),
            $g('Soutien', 1, [$o('sm_atv', "Moto d'assaut (bolter lourd)", 40), $o('sm_atv_mm', "Moto d'assaut (multi-fuseur)", 50)]),
        ],
        'rules' => [$noFear, $r('Turbo-boosters', "Peut se déplacer de 24 ps au lieu de tirer et de charger.")],
    ],
    'sm_devastators' => [
        'name' => 'Escouade Devastator', 'base' => 10, 'model' => 16, 'size' => [5, 10], 'profile' => ['4', '4', '4', '4', '1', '4', '1', '8', '3+', ''],
        'equipment' => ['Armure énergétique', 'Bolter', 'Pistolet bolter', 'Grenades Frag & Antichars'],
        'options' => [...$times('Arme lourde', 4, [$o('sm_dev_hb', 'Bolter lourd', 15), $o('sm_dev_mm', 'Multi-fuseur', 15), $o('sm_dev_ml', 'Lance-missiles', 15), $o('sm_dev_pc', 'Canon à plasma', 25), $o('sm_dev_las', 'Canon laser', 35)])],
        'rules' => [$noFear, $combatSquads, $r('Signum', "Le sergent peut porter à 5 la CT d'une figurine de l'escouade au lieu de tirer.")],
    ],
    'sm_predator' => [
        'name' => 'Predator', 'armour' => '13/11/10', 'base' => 60, 'profile' => ['-', '4', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Autocanon', 'Fumigènes', 'Projecteur'],
        'options' => [
            $g('Tourelle', 1, [$o('sm_pred_las', 'Canons laser jumelés (Annihilator)', 45)]),
            $g('Tourelles latérales', 1, [$o('sm_spons_hb', '2× Bolters lourds', 25), $o('sm_spons_las', '2× Canons laser', 60)]),
            $g('Options véhicule', 1, [$o('sm_pred_hk', 'Missile Traqueur', 10)]),
        ],
    ],
    'sm_land_raider' => [
        'name' => 'Land Raider', 'armour' => '14/14/14', 'base' => 250, 'profile' => ['-', '4', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['2× Canons laser jumelés', 'Bolters lourds jumelés', "Rampe d'assaut (Transport 12)"],
        'options' => [$g('Options véhicule', 2, [$o('sm_lr_mm', 'Multi-fuseur', 10), $o('sm_lr_hk', 'Missile Traqueur', 10)])],
        'rules' => [$r("Véhicule d'Assaut", "Les passagers peuvent charger au tour où ils débarquent.")],
    ],
    'sm_rhino' => [
        'name' => 'Rhino', 'armour' => '11/11/10', 'base' => 35, 'profile' => ['-', '4', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Fulgurant', 'Fumigènes', 'Projecteur', 'Transport 10'],
        'options' => [$g('Options', 1, [$o('sm_rhino_hk', 'Missile Traqueur', 10)])],
        'rules' => [$r('Réparation', "Immobilisé, il peut se réparer sur un 6 au lieu de tirer.")],
    ],

    // --- Garde Impériale (2009) ---
    'am_command_squad' => [
        'name' => 'Escouade de Commandement de Compagnie', 'base' => 50, 'profile' => ['4', '4', '3', '3', '3', '3', '3', '9', '5+', '5+'],
        'extra_profiles' => ['Vétéran (×4)' => ['3', '4', '3', '3', '1', '3', '1', '7', '5+', '']],
        'equipment' => ['Commandant (Champ réfracteur 5+ Inv.) + 4 Vétérans', 'Armure pare-balles', 'Fusils laser'],
        'options' => [
            $g('Arme du Commandant', 1, [$o('am_cmd_pw', 'Arme énergétique', 10), $o('am_cmd_plasma', 'Pistolet à plasma', 10), $o('am_cmd_pf', 'Gantelet énergétique', 15)]),
            $g('Spécialistes', 3, [$o('am_cmd_vox', 'Radio', 5), $o('am_cmd_std', 'Étendard régimentaire', 15), $o('am_cmd_medic', 'Médipack', 30)]),
            ...$times('Arme spéciale', 4, [$o('am_cmd_flamer', 'Lance-flammes', 5), $o('am_cmd_gl', 'Lance-grenades', 5), $o('am_cmd_melta', 'Fuseur', 10), $o('am_cmd_pg', 'Fusil à plasma', 15)]),
            $g("Équipement de l'escouade", 1, [$o('am_cmd_carapace', 'Armure carapace (4+)', 20)]),
        ],
        'rules' => [$r('Officier Supérieur', 'Donne deux ordres par tour aux unités à 12 ps ou moins.')],
    ],
    'am_commissar' => [
        'name' => 'Seigneur Commissaire', 'base' => 70, 'profile' => ['5', '5', '3', '3', '3', '3', '3', '10', '5+', '5+'],
        'equipment' => ['Armure pare-balles', 'Pistolet bolter', 'Arme de corps à corps', 'Champ réfracteur (5+ Inv.)'],
        'options' => [
            $g('Armes', 1, [$o('am_com_pw', 'Arme énergétique', 10), $o('am_com_pp', 'Pistolet à plasma', 10), $o('am_com_pf', 'Gantelet énergétique', 15)]),
            $g('Armure', 1, [$o('am_com_carapace', 'Armure carapace (4+)', 10)]),
        ],
        'rules' => [$r('Aura de Discipline', 'Les unités amies à 6 ps ou moins peuvent utiliser son Commandement.'), $r('Exécution Sommaire', "Exécute un membre de l'unité pour relancer un test de moral raté.")],
    ],
    'am_psyker' => [
        'name' => 'Psyker Primaris', 'base' => 70, 'profile' => ['4', '4', '3', '3', '2', '3', '3', '9', '5+', '5+'],
        'equipment' => ['Armure pare-balles', 'Arme de force', 'Pistolet laser', 'Champ réfracteur (5+ Inv.)'],
    ],
    'am_cadians' => [
        'name' => "Escouade d'Infanterie", 'base' => 50, 'size' => [10, 10], 'profile' => ['3', '3', '3', '3', '1', '3', '1', '7', '5+', ''],
        'equipment' => ['Fusil laser', 'Armure pare-balles', 'Grenades Frag'],
        'command' => [cmd('am_csgt', 'Sergent (inclus)', 0, true), cmd('am_vox', 'Radio', 5)],
        'options' => [
            $g('Arme spéciale', 1, [$o('am_flamer', 'Lance-flammes', 5), $o('am_gl', 'Lance-grenades', 5), $o('am_melta', 'Fuseur', 10), $o('am_plasma', 'Fusil à plasma', 15)]),
            $g('Équipement', 2, [$o('am_krak', 'Grenades antichars', 10), $o('am_sgt_pw', 'Arme énergétique du sergent', 10)]),
        ],
        'rules' => [$r("Peloton d'Infanterie", "Dans le codex, un choix de Troupes réunit une escouade de commandement (30 pts) et 2 à 5 de ces escouades. Ici, chaque escouade compte comme un choix.")],
    ],
    'am_kasrkin' => [
        'name' => 'Troupes de Choc (Kasrkin)', 'base' => 5, 'model' => 16, 'size' => [5, 10], 'profile' => ['3', '4', '3', '3', '1', '3', '1', '7', '4+', ''],
        'equipment' => ['Armure carapace (4+)', 'Fusil radiant laser', 'Pistolet radiant laser', 'Grenades Frag & Antichars'],
        'command' => [cmd('am_ksgt', 'Sergent (inclus)', 0, true)],
        'options' => [...$times('Arme spéciale', 2, [$o('am_k_flamer', 'Lance-flammes', 5), $o('am_k_gl', 'Lance-grenades', 5), $o('am_k_melta', 'Fuseur', 10), $o('am_k_plasma', 'Fusil à plasma', 15)])],
        'rules' => [$r('Opérations Spéciales', "L'escouade choisit une mission : frappe en profondeur, infiltration ou assaut.")],
    ],
    'am_sentinels' => [
        'name' => 'Escadron de Sentinelles Blindées', 'armour' => '12/10/10', 'move' => '6"', 'model' => 55, 'size' => [1, 3], 'profile' => ['3', '3', '5', '-', '-', '3', '1', '-', '', ''],
        'equipment' => ['Multilaser'],
        'options' => [
            $g('Remplacer le multilaser (tout l\'escadron)', 1, [$o('am_sent_hf', 'Lance-flammes lourd', 0, 5), $o('am_sent_ac', 'Autocanon', 0, 5), $o('am_sent_ml', 'Lance-missiles', 0, 10), $o('am_sent_las', 'Canon laser', 0, 15), $o('am_sent_pc', 'Canon à plasma', 0, 20)]),
            $g('Options véhicule', 1, [$o('am_sent_hk', 'Missile Traqueur', 0, 10)]),
        ],
        'rules' => [$r('Marcheur', 'Se déplace comme l\'infanterie et combat en mêlée avec son Blindage.')],
    ],
    'am_leman_russ' => [
        'name' => 'Char de Combat Leman Russ', 'armour' => '14/13/10', 'base' => 150, 'profile' => ['-', '3', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Obusier de bataille', 'Bolter lourd de coque', 'Fumigènes', 'Projecteur'],
        'options' => [
            $g('Variante', 1, [$o('am_lr_exter', 'Exterminator', 0), $o('am_lr_vanq', 'Vanquisher', 5), $o('am_lr_erad', 'Eradicator', 10), $o('am_lr_demo', 'Demolisher (arrière 11)', 15), $o('am_lr_punisher', 'Punisher (arrière 11)', 30), $o('am_lr_exec', 'Executioner (arrière 11)', 40)]),
            $g('Tourelles latérales', 1, [$o('am_lr_hb', '2× Bolters lourds', 20), $o('am_lr_hf', '2× Lance-flammes lourds', 20), $o('am_lr_mm', '2× Multi-fuseurs', 30), $o('am_lr_pc', '2× Canons à plasma', 40)]),
            $g('Options véhicule', 2, [$o('am_lr_las', 'Canon laser de coque', 15), $o('am_lr_hk', 'Missile Traqueur', 10)]),
        ],
        'rules' => [$r('Mastodonte', "Peut tirer avec sa tourelle en plus de ses autres armes, mais ne se déplace pas à vitesse de manœuvre.")],
    ],
    'am_basilisk' => [
        'name' => 'Basilisk', 'armour' => '12/10/10', 'base' => 125, 'profile' => ['-', '3', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Canon Séisme', 'Bolter lourd de coque', 'Fumigènes', 'Projecteur'],
        'rules' => [$r('Véhicule Découvert', "Les tirs qui l'endommagent ajoutent +1 au jet de dégâts.")],
    ],
    'am_chimera' => [
        'name' => 'Chimère', 'armour' => '12/10/10', 'base' => 55, 'profile' => ['-', '3', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Multilaser', 'Bolter lourd de coque', 'Fumigènes', 'Projecteur', 'Transport 12'],
        'options' => [$g('Options véhicule', 1, [$o('am_chim_hk', 'Missile Traqueur', 10)])],
    ],

    // --- Space Marines du Chaos (2007) ---
    'csm_lord' => [
        'name' => 'Seigneur du Chaos', 'base' => 90, 'profile' => ['6', '5', '4', '4', '3', '5', '3', '10', '3+', ''],
        'equipment' => ['Armure énergétique', 'Pistolet bolter', 'Arme de corps à corps', 'Grenades Frag & Antichars'],
        'options' => [
            $g('Marque du Chaos', 1, [$o('csm_m_s', 'Marque de Slaanesh', 5), $o('csm_m_k', 'Marque de Khorne', 10), $o('csm_m_t', 'Marque de Tzeentch', 15), $o('csm_m_n', 'Marque de Nurgle', 20)]),
            $g('Armes', 1, [$o('csm_l_pw', 'Arme énergétique', 15), $o('csm_l_pf', 'Gantelet énergétique', 25), $o('csm_l_claws', 'Paire de griffes éclair', 30), $o('csm_l_daemon', 'Arme démon', 40)]),
            $g('Mobilité', 1, [$o('csm_l_jp', 'Réacteur dorsal', 20), $o('csm_l_wings', 'Ailes', 20), $o('csm_l_bike', 'Moto', 30)]),
        ],
        'rules' => [$r('Sans Peur', "Réussit d'office ses tests de moral et de pilonnage.")],
    ],
    'csm_sorcerer' => [
        'name' => 'Sorcier du Chaos', 'base' => 100, 'profile' => ['5', '5', '4', '4', '3', '5', '3', '10', '3+', ''],
        'equipment' => ['Armure énergétique', 'Arme de force', 'Pistolet bolter', 'Grenades Frag & Antichars'],
        'options' => [
            $g('Marque du Chaos', 1, [$o('csm_so_s', 'Marque de Slaanesh', 5), $o('csm_so_n', 'Marque de Nurgle', 20), $o('csm_so_t', 'Marque de Tzeentch', 30)]),
            $g('Pouvoirs psychiques', 2, [$o('csm_so_doom', 'Éclair Fatal', 10), $o('csm_so_warptime', 'Distorsion Temporelle', 25), $o('csm_so_wind', 'Vent du Chaos', 30), $o('csm_so_gift', 'Don du Chaos', 30)]),
            $g('Mobilité', 1, [$o('csm_so_jp', 'Réacteur dorsal', 20), $o('csm_so_wings', 'Ailes', 20), $o('csm_so_bike', 'Moto', 30)]),
        ],
        'rules' => [$r('Sorcier', "Choisit au moins un pouvoir psychique. La Marque de Tzeentch permet d'en employer deux par tour.")],
    ],
    'csm_abaddon' => [
        'name' => 'Abaddon le Fléau', 'base' => 275, 'profile' => ['7', '5', '4(8)', '4(5)', '4', '6', '4', '10', '2+', '4+'],
        'equipment' => ['Armure Terminator', "Drach'nyen (Arme démon)", "Griffe d'Horus"],
        'rules' => [$r('Marque du Chaos Absolu', 'Cumule les effets des quatre Marques du Chaos (déjà comptés dans le profil).'), $r('Sans Peur', "Réussit d'office ses tests de moral et de pilonnage.")],
    ],
    'csm_legionaries' => [
        'name' => 'Space Marines du Chaos', 'model' => 15, 'size' => [5, 20], 'profile' => ['4', '4', '4', '4', '1', '4', '1', '9', '3+', ''],
        'equipment' => ['Armure énergétique', 'Bolter', 'Pistolet bolter', 'Arme de corps à corps', 'Grenades Frag & Antichars'],
        'command' => [cmd('csm_champ', 'Aspirant Champion', 15)],
        'options' => [
            $g('Icône', 1, [$o('csm_icon_glory', 'Icône de Gloire du Chaos', 10), $o('csm_icon_s', 'Icône de Slaanesh', 20), $o('csm_icon_k', 'Icône de Khorne', 30), $o('csm_icon_t', 'Icône de Tzeentch', 40), $o('csm_icon_n', 'Icône de Nurgle', 50)]),
            $g('Arme spéciale', 1, [$o('csm_sp_flamer', 'Lance-flammes', 5), $o('csm_sp_melta', 'Fuseur', 10), $o('csm_plasma', 'Fusil à plasma', 15)]),
            $g('2e arme spéciale ou arme lourde (10 figurines)', 1, [$o('csm_sp_flamer_2', 'Lance-flammes', 5), $o('csm_sp_melta_2', 'Fuseur', 10), $o('csm_plasma_2', 'Fusil à plasma', 15), $o('csm_autocannon', 'Autocanon', 10), $o('csm_hbolter', 'Bolter lourd', 10), $o('csm_missile', 'Lance-missiles', 10), $o('csm_las', 'Canon laser', 20)]),
            $g('Équipement du Champion', 1, [$o('csm_ch_pw', 'Arme énergétique', 15), $o('csm_ch_pf', 'Gantelet énergétique', 25)]),
        ],
    ],
    'csm_terminators' => [
        'name' => 'Terminators du Chaos', 'model' => 30, 'size' => [3, 10], 'profile' => ['4', '4', '4', '4', '1', '4', '2', '10', '2+', '5+'],
        'equipment' => ['Armure Terminator (2+/5+i)', 'Bolters jumelés', 'Arme énergétique'],
        'command' => [cmd('csm_tchamp', 'Champion Terminator', 10)],
        'options' => [
            $g('Icône', 1, [$o('csm_ti_glory', 'Icône de Gloire du Chaos', 10), $o('csm_ti_s', 'Icône de Slaanesh', 15), $o('csm_ti_k', 'Icône de Khorne', 30), $o('csm_ti_t', 'Icône de Tzeentch', 35), $o('csm_ti_n', 'Icône de Nurgle', 40)]),
            ...$times('Arme lourde (1 par 5 figurines)', 2, [$o('csm_t_hf', 'Lance-flammes lourd', 5), $o('csm_t_reaper', 'Autocanon Faucheur', 25)]),
            $g("Armes de mêlée (toute l'escouade)", 1, [$o('csm_t_fists', 'Gantelets énergétiques', 0, 10), $o('csm_t_claws', 'Paires de griffes éclair', 0, 10), $o('csm_t_chain', 'Poings tronçonneurs', 0, 15)]),
        ],
        'rules' => [$deepStrike],
    ],
    'csm_raptors' => [
        'name' => 'Raptors', 'move' => '12"', 'model' => 20, 'size' => [5, 20], 'profile' => ['4', '4', '4', '4', '1', '4', '1', '9', '3+', ''],
        'equipment' => ['Armure énergétique', 'Réacteur dorsal', 'Pistolet bolter', 'Arme de corps à corps', 'Grenades Frag & Antichars'],
        'command' => [cmd('csm_rchamp', 'Aspirant Champion', 15)],
        'options' => [...$times('Arme spéciale', 2, [$o('csm_r_flamer', 'Lance-flammes', 5), $o('csm_r_melta', 'Fuseur', 10), $o('csm_r_plasma', 'Fusil à plasma', 15)])],
        'rules' => [$deepStrike],
    ],
    'csm_obliterators' => [
        'name' => 'Oblitérators', 'model' => 75, 'size' => [1, 3], 'profile' => ['4', '4', '4', '4', '2', '4', '2', '9', '2+', '5+'],
        'equipment' => ['Armes oblitérator (une arme lourde au choix chaque tour)', 'Gantelet énergétique'],
        'rules' => [$r('Lent et Méthodique', 'Se déplace comme en terrain difficile et compte toujours comme immobile pour tirer.'), $deepStrike],
    ],
    'csm_rhino' => [
        'name' => 'Rhino du Chaos', 'armour' => '11/11/10', 'base' => 35, 'profile' => ['-', '4', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Bolters jumelés', 'Fumigènes', 'Projecteur', 'Transport 10'],
        'options' => [$g('Options', 2, [$o('csm_rh_havoc', 'Lanceur Havoc', 15), $o('csm_rh_poss', 'Possession démoniaque', 20)])],
    ],

    // --- Nécrons (2011) ---
    'nec_overlord' => [
        'name' => 'Tétrarque Nécron', 'base' => 90, 'profile' => ['4', '4', '5', '5', '3', '2', '3', '10', '3+', ''],
        'equipment' => ['Bâton de lumière'],
        'options' => [
            $g('Arme', 1, [$o('nec_ov_gauntlet', 'Gantelet de feu', 5), $o('nec_ov_void', 'Lame du vide', 10), $o('nec_ov_warscythe', 'Fauchard', 10)]),
            $g('Arcanes techniques', 4, [$o('nec_ov_scarabs', 'Scarabées Esclavagistes', 15), $o('nec_ov_weave', 'Trame Sempiternelle (2+)', 15), $o('nec_ov_orb', 'Orbe de Résurrection', 30), $o('nec_ov_shifter', 'Déphaseur (3+ Inv.)', 45)]),
            $g('Rang & Monture', 2, [$o('nec_ov_phaeron', 'Phaëron', 20), $o('nec_ov_barge', 'Barge de Commandement (Bl. 11/11/11)', 80)]),
        ],
        'rules' => [$protocols],
    ],
    'nec_technomancer' => [
        'name' => 'Cryptek', 'base' => 25, 'profile' => ['4', '4', '4', '4', '1', '2', '1', '10', '4+', ''],
        'equipment' => ['Bâton de lumière'],
        'options' => [$g('Harbinger', 1, [$o('nec_cr_despair', 'du Désespoir', 5), $o('nec_cr_trans', 'de la Transmogrification', 5), $o('nec_cr_destr', 'de la Destruction', 10), $o('nec_cr_etern', "de l'Éternité", 0), $o('nec_cr_storm', 'de la Tempête', 0)])],
        'rules' => [$protocols, $r('Cour Royale', "Dans le codex, il accompagne un Tétrarque et n'occupe pas de choix de QG à lui seul.")],
    ],
    'nec_imotekh' => [
        'name' => 'Imotekh le Seigneur des Tempêtes', 'base' => 225, 'profile' => ['4', '4', '5', '5', '3', '2', '3', '10', '2+', '3+'],
        'equipment' => ['Bâton du Destructeur', 'Gantelet de feu', 'Déphaseur (3+ Inv.)', 'Phylactère', 'Trame Sempiternelle'],
        'rules' => [$protocols, $r('Seigneur de la Tempête', 'Impose le Combat Nocturne et frappe les ennemis de sa foudre tant que la nuit dure.')],
    ],
    'nec_warriors' => [
        'name' => 'Guerriers Nécrons', 'model' => 13, 'size' => [5, 20], 'profile' => ['4', '4', '4', '4', '1', '2', '1', '10', '4+', ''],
        'equipment' => ['Écorcheur à gauss'], 'rules' => [$protocols],
    ],
    'nec_immortals' => [
        'name' => 'Immortels Nécrons', 'model' => 17, 'size' => [5, 10], 'profile' => ['4', '4', '4', '4', '1', '2', '1', '10', '3+', ''],
        'equipment' => ['Éclateur à gauss ou carabine tesla'], 'rules' => [$protocols],
    ],
    'nec_lychguard' => [
        'name' => 'Factionnaires', 'model' => 40, 'size' => [5, 10], 'profile' => ['4', '4', '5', '5', '1', '2', '2', '10', '3+', ''],
        'equipment' => ['Fauchard'],
        'options' => [$g("Arme (toute l'unité)", 1, [$o('nec_lych_shield', 'Épée hyperphase et bouclier de dispersion (4+ Inv.)', 0, 5)])],
        'rules' => [$protocols],
    ],
    'nec_deathmarks' => [
        'name' => 'Deathmarks', 'model' => 19, 'size' => [5, 10], 'profile' => ['4', '4', '4', '4', '1', '2', '1', '10', '3+', ''],
        'equipment' => ['Désintégrateur synaptique'], 'rules' => [$protocols, $deepStrike],
    ],
    'nec_flayed_ones' => [
        'name' => 'Dépeceurs', 'model' => 13, 'size' => [5, 20], 'profile' => ['4', '1', '4', '4', '1', '2', '3', '10', '4+', ''],
        'equipment' => ['Griffes de dépeceur'], 'rules' => [$protocols, $deepStrike],
    ],
    // Le prix des armes de remplacement en V5 n'a pas été retrouvé : elles ne sont pas proposées
    'nec_triarch_stalker' => [
        'name' => 'Rôdeur du Triarcat', 'armour' => '11/11/11', 'move' => '6"', 'base' => 150, 'profile' => ['4', '4', '7', '-', '-', '2', '3', '-', '', ''],
        'equipment' => ['Rayon thermique'],
        'rules' => [$r('Bouclier Quantique', "Blindage 13 à l'avant et sur les flancs jusqu'au premier tir qui le pénètre.")],
    ],
    'nec_wraiths' => [
        'name' => 'Spectres Canopteks', 'move' => '12"', 'model' => 35, 'size' => [1, 6], 'profile' => ['4', '4', '6', '4', '2', '2', '3', '10', '3+', '3+'],
        'equipment' => ['Griffes spectrales', 'Déphaseur (3+ Inv.)'],
        'options' => [$g("Équipement (tout l'escadron)", 1, [$o('nec_wr_caster', 'Projecteurs de particules', 0, 5), $o('nec_wr_coils', 'Fouets', 0, 10), $o('nec_wr_beamer', 'Rayonneurs transdimensionnels', 0, 15)])],
        'rules' => [$r('Attaques Perforantes', 'Un 6 pour blesser ignore les sauvegardes d\'armure. Sans Peur.')],
    ],
    'nec_doomsday_ark' => [
        'name' => 'Arche du Jugement Dernier', 'armour' => '11/11/11', 'base' => 175, 'profile' => ['-', '4', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Canon apocalypse', "2× Batteries d'écorcheurs à gauss"],
        'rules' => [$r('Bouclier Quantique', "Blindage 13 à l'avant et sur les flancs jusqu'au premier tir qui le pénètre."), $antigrav],
    ],
    'nec_monolith' => [
        'name' => 'Monolithe Nécron', 'armour' => '14/14/14', 'move' => '6"', 'base' => 200, 'profile' => ['-', '4', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Matrice de particules', '4× Arcs à flux de gauss', "Portail d'Éternité"],
        'rules' => [$deepStrike, $r('Lourd', 'Ne se déplace jamais de plus de 6 ps par tour.')],
    ],

    // --- Orks (2008) ---
    'ork_warboss' => [
        'name' => 'Big Boss', 'base' => 60, 'profile' => ['5', '2', '5', '5', '3', '4', '4', '9', '6+', ''],
        'equipment' => ['Automatik', 'Kikoup\'', 'Bâtons Bang'],
        'options' => [
            $g('Armes', 1, [$o('ork_wb_shoota', "Fling' jumelé", 5), $o('ork_wb_big', "Gros Kikoup'", 5), $o('ork_wb_klaw', 'Pince énergétique', 25)]),
            $g('Armure & Mobilité', 1, [$o('ork_wb_eavy', "'Armure Lourde (4+)", 5), $o('ork_wb_bike', 'Moto de guerre', 40), $o('ork_mega', "Méga-armure (Svg 2+, pince énergétique et fling' jumelé)", 40)]),
            $g('Matos', 3, [$o('ork_wb_pole', "Perche d'Boss", 5), $o('ork_wb_cybork', 'Korps Kiborg (5+ Inv.)', 10), $o('ork_wb_squig', 'Squig d\'attaque', 15)]),
        ],
        'rules' => [$waaagh],
    ],
    'ork_weirdboy' => [
        'name' => 'Bizarboy', 'base' => 55, 'profile' => ['4', '2', '4', '4', '2', '3', '3', '7', '6+', ''], 'psyker_upgrade' => 30,
        'equipment' => ["Bâton d'Bizarboy"],
        'rules' => [$waaagh, $r('Bizarboy', 'Son pouvoir est tiré au dé à chaque tour. Le niveau 2 représente la Tête d\'Warp, qui peut relancer ce dé.')],
    ],
    'ork_ghazghkull' => [
        'name' => 'Ghazghkull Mag Uruk Thraka', 'base' => 225, 'profile' => ['6', '2', '5', '5', '4', '4', '5', '9', '2+', '5+'],
        'equipment' => ['Méga-armure', 'Pince énergétique', "Gros fling' jumelé", 'Korps Kiborg', "Perche d'Boss"],
        'rules' => [$waaagh, $r('Prophète de la Waaagh!', 'Une fois par partie, ses Orks courent de 6 ps et il gagne une sauvegarde invulnérable de 2+.')],
    ],
    'ork_boyz' => [
        'name' => "Bande d'Boyz", 'model' => 6, 'size' => [10, 30], 'profile' => ['4', '2', '3', '4', '1', '2', '2', '7', '6+', ''],
        'equipment' => ["Automatik et kikoup', ou fling'"],
        'command' => [cmd('ork_nob', 'Nob', 10)],
        'options' => [
            ...$times('Arme lourde (1 par 10 Boyz)', 3, [$o('ork_bigshoota', "Gros fling'", 5), $o('ork_rokkit', 'Lance-rokettes', 10)]),
            $g('Équipement du Nob', 3, [$o('ork_nob_eavy', "'Armure Lourde (4+)", 5), $o('ork_nob_pole', "Perche d'Boss", 5), $o('ork_nob_klaw', 'Pince énergétique', 25)]),
            $g('Grenades', 1, [$o('ork_boyz_stikk', 'Bâtons Bang (toute la bande)', 0, 1)]),
        ],
        'rules' => [$waaagh],
    ],
    'ork_gretchin' => [
        'name' => 'Gretchins', 'base' => 10, 'model' => 3, 'size' => [10, 30], 'profile' => ['2', '3', '2', '2', '1', '2', '1', '5', '-', ''],
        'extra_profiles' => ['Fouettard' => ['4', '2', '3', '4', '1', '2', '2', '7', '6+', '']],
        'equipment' => ["Fling'grots", 'Fouettard (inclus)'],
        'options' => [$g('Fouettards supplémentaires (1 par 10 Gretchins)', 2, [$o('ork_gr_herd2', '2e Fouettard (20 Gretchins)', 10), $o('ork_gr_herd3', '3e Fouettard (30 Gretchins)', 10)])],
    ],
    'ork_meganobz' => [
        'name' => 'Méganobz', 'model' => 40, 'size' => [3, 10], 'profile' => ['4', '2', '4', '4', '2', '3', '3', '7', '2+', ''],
        'equipment' => ['Méga-armure', 'Pince énergétique', "Fling' jumelé"], 'rules' => [$waaagh],
    ],
    'ork_deffkoptas' => [
        'name' => 'Koptas', 'move' => '12"', 'model' => 35, 'size' => [1, 5], 'profile' => ['4', '2', '3', '4(5)', '2', '2', '2', '7', '4+', ''],
        'equipment' => ["Gros fling' jumelé", "Kikoup'"],
        'options' => [
            $g("Armement (tout l'escadron)", 1, [$o('ork_dk_kmb', 'Méga-blasta kustom', 0, 5), $o('ork_dk_rokkit', 'Lance-rokettes jumelés', 0, 10)]),
            $g('Matos', 2, [$o('ork_dk_bomb', 'Grosse bombe (une)', 15), $o('ork_dk_saw', 'Scie circulaire (une)', 25)]),
        ],
        'rules' => [$waaagh, $r('Éclaireurs & Désengagement', "Mouvement avant le premier tour, et retrait possible après un corps à corps.")],
    ],
    'ork_battlewagon' => [
        'name' => 'Chariot de Guerre', 'armour' => '14/12/10', 'base' => 90, 'profile' => ['-', '2', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Transport 20', 'Véhicule découvert'],
        'options' => [
            $g('Canon', 1, [$o('ork_bw_kannon', 'Kanon', 10), $o('ork_bw_lobba', "Lobba", 15), $o('ork_bw_zzap', "Fling'Zzap", 15), $o('ork_bw_kill', 'Kanon Tueur', 60)]),
            $g('Matos', 4, [$o('ork_bw_red', 'Peinture rouge', 5), $o('ork_bw_plates', 'Plaques de blindage', 10), $o('ork_bw_case', 'Karapace blindée', 15), $o('ork_bw_roll', 'Rouleau Compresseur', 20)]),
        ],
    ],
    'ork_trukk' => [
        'name' => 'Truk', 'armour' => '10/10/10', 'base' => 35, 'profile' => ['-', '2', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ["Gros fling'", 'Transport 12', 'Véhicule découvert et rapide'],
        'options' => [
            $g('Arme', 1, [$o('ork_tr_rokkit', 'Lance-rokettes', 5)]),
            $g('Matos', 3, [$o('ork_tr_red', 'Peinture rouge', 5), $o('ork_tr_ram', 'Bélier renforcé', 5), $o('ork_tr_plates', 'Plaques de blindage', 10)]),
        ],
    ],

    // --- Empire Tau (2006) ---
    'tau_commander' => [
        'name' => "Commandeur Shas'o en XV8", 'move' => '6"', 'base' => 75, 'profile' => ['4', '5', '5', '4', '4', '3', '4', '10', '3+', ''],
        'equipment' => ['Exo-armure XV8 Crisis', 'Propulseurs'],
        'options' => [
            $g('Systèmes (3 au total)', 3, [$o('tau_cmd_burst', 'Canon à impulsions', 8), $o('tau_missile', 'Nacelle de missiles', 12), $o('tau_fusion', 'Éclateur à fusion', 12), $o('tau_plasma', 'Fusil à plasma', 20), $o('tau_cmd_mt', 'Multi-traqueur', 5), $o('tau_cmd_ta', 'Système de ciblage', 10), $o('tau_cmd_shield', 'Générateur de bouclier (4+ Inv.)', 20)]),
            $g('Équipement personnel', 2, [$o('tau_cmd_stim', 'Injecteur de stimulants', 10), $o('tau_cmd_iridium', 'Armure en iridium (2+)', 20)]),
        ],
        'rules' => [$deepStrike],
    ],
    'tau_ethereal' => [
        'name' => 'Éthéré', 'base' => 50, 'profile' => ['4', '3', '3', '3', '2', '3', '3', '10', '-', ''],
        'equipment' => ['Arme de corps à corps'],
        'options' => [$g('Arme', 1, [$o('tau_eth_blade', "Lame d'honneur", 10)])],
        'rules' => [$r('Prix de l\'Échec', "S'il est tué, toute l'armée passe un test de moral, puis hait ses assassins.")],
    ],
    'tau_shadowsun' => [
        'name' => "Commandeur Shadowsun (O'Shaserra)", 'base' => 175, 'profile' => ['4', '5', '4', '3', '3', '4', '4', '10', '3+', '4+'],
        'equipment' => ['XV22', '2× Éclateurs à fusion', 'Générateur de bouclier (4+ Inv.)', 'Champ de camouflage', 'Drone de commandement'],
        'options' => [$g('Escorte', 1, [$o('tau_sh_drones', '2× Drones de bouclier', 30)])],
    ],
    'tau_strike' => [
        'name' => 'Guerriers de Feu', 'model' => 10, 'size' => [6, 12], 'profile' => ['2', '3', '3', '3', '1', '2', '1', '7', '4+', ''],
        'equipment' => ['Fusil à impulsions ou carabine à impulsions'],
        'command' => [cmd('tau_fw_shasui', "Shas'ui", 10)],
        'options' => [$g('Équipement', 3, [$o('tau_fw_photon', 'Grenades à photons', 0, 1), $o('tau_fw_emp', 'Grenades EMP', 0, 3), $o('tau_fw_marker', "Désignateur laser du Shas'ui", 10)])],
    ],
    'tau_crisis' => [
        'name' => 'Équipe XV8 Crisis', 'model' => 25, 'size' => [1, 3], 'profile' => ['2', '3', '5', '4', '2', '2', '2', '8', '3+', ''],
        'equipment' => ['Exo-armure XV8 Crisis', 'Propulseurs'],
        'command' => [cmd('tau_cr_leader', "Chef d'équipe", 5)],
        'options' => [$g("Systèmes par exo-armure (toute l'équipe, 3 au total)", 3, [$o('tau_cr_flamer', 'Lance-flammes', 0, 4), $o('tau_cr_mt', 'Multi-traqueur', 0, 5), $o('tau_cr_burst', 'Canon à impulsions', 0, 8), $o('tau_cr_ta', 'Système de ciblage', 0, 10), $o('tau_cr_missile', 'Nacelle de missiles', 0, 12), $o('tau_cr_fusion', 'Éclateur à fusion', 0, 12), $o('tau_cr_plasma', 'Fusil à plasma', 0, 20), $o('tau_cr_shield', 'Générateur de bouclier (4+ Inv.)', 0, 20)])],
        'rules' => [$deepStrike],
    ],
    'tau_pathfinders' => [
        'name' => 'Cibleurs', 'model' => 12, 'size' => [4, 8], 'profile' => ['2', '3', '3', '3', '1', '2', '1', '7', '4+', ''],
        'equipment' => ['Carabine à impulsions', 'Désignateur laser'],
        'command' => [cmd('tau_pf_shasui', "Shas'ui", 10)],
        'rules' => [$r('Éclaireurs', "Mouvement avant le premier tour. L'équipe doit être accompagnée d'un Devilfish, acheté à part.")],
    ],
    'tau_broadside' => [
        'name' => 'Équipe XV88 Broadside', 'model' => 70, 'size' => [1, 3], 'profile' => ['2', '3', '5', '4', '2', '2', '2', '8', '2+', ''],
        'equipment' => ['Canons rail jumelés', 'Système de missiles intelligent'],
        'command' => [cmd('tau_bs_leader', "Chef d'équipe", 5)],
    ],
    'tau_hammerhead' => [
        'name' => 'Hammerhead', 'armour' => '13/12/10', 'base' => 90, 'profile' => ['-', '3', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Une arme principale et une arme secondaire à choisir'],
        'options' => [
            $g('Arme principale (obligatoire)', 1, [$o('tau_hh_ion', 'Canon à ions', 15), $o('tau_hh_rail', 'Canon rail', 50)]),
            $g('Arme secondaire (obligatoire)', 1, [$o('tau_hh_burst', '2× Canons à impulsions', 10), $o('tau_hh_drones', '2× Drones de tir', 20), $o('tau_hh_sms', 'Système de missiles intelligent', 20)]),
            $g('Systèmes', 3, [$o('tau_hh_ta', 'Système de ciblage (CT 4)', 5), $o('tau_hh_pod', 'Nacelle de disruption', 5), $o('tau_hh_mt', 'Multi-traqueur', 10)]),
        ],
        'rules' => [$antigrav],
    ],
    'tau_devilfish' => [
        'name' => 'Devilfish', 'armour' => '12/11/10', 'base' => 80, 'profile' => ['-', '3', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Canon à impulsions', '2× Drones de tir', 'Transport 12'],
        'options' => [$g('Systèmes', 3, [$o('tau_df_ta', 'Système de ciblage', 5), $o('tau_df_pod', 'Nacelle de disruption', 5), $o('tau_df_mt', 'Multi-traqueur', 10), $o('tau_df_sms', 'Système de missiles intelligent (remplace les drones)', 20)])],
        'rules' => [$antigrav],
    ],

    // --- Tyranides (2010) ---
    'tyr_hive_tyrant' => [
        'name' => 'Tyran des Ruches', 'base' => 170, 'profile' => ['8', '3', '6', '6', '4', '5', '4', '10', '3+', ''],
        'equipment' => ['Paire de griffes tranchantes', 'Lame-fouet et épée d\'os'],
        'options' => [
            $g('Mobilité & Carapace', 1, [$o('tyr_wings', 'Ailes', 60), $o('tyr_ht_shell', 'Carapace blindée (2+)', 40)]),
            $g('Armes', 1, [$o('tyr_ht_dev', 'Dévoreurs jumelés à sangsues cérébrales', 15), $o('tyr_ht_strangle', 'Canon étrangleur', 20), $o('tyr_ht_venom', 'Canon venin lourd', 25)]),
            $g('Bio-morphes', 3, [$o('tyr_ht_adrenal', 'Glandes d\'adrénaline', 10), $o('tyr_ht_toxin', 'Sacs à toxines', 10), $o('tyr_ht_regen', 'Régénération', 20), $o('tyr_ht_adversary', 'Vieil Adversaire', 25), $o('tyr_ht_commander', 'Commandant de la Ruche', 25)]),
        ],
        'rules' => [$synapse, $r('Créature Monstrueuse', "Ses attaques ignorent les sauvegardes d'armure.")],
    ],
    'tyr_swarmlord' => [
        'name' => 'Le Maître des Essaims', 'base' => 280, 'profile' => ['9', '3', '6', '6', '5', '6', '4', '10', '3+', ''],
        'equipment' => ["4× Sabres d'os"],
        'rules' => [$synapse, $r('Parade des Sabres', 'Sauvegarde invulnérable de 4+ au corps à corps.')],
    ],
    'tyr_termagants' => [
        'name' => 'Termagants', 'model' => 5, 'size' => [10, 30], 'profile' => ['3', '3', '3', '3', '1', '4', '1', '6', '6+', ''],
        'equipment' => ['Écorcheur'],
        'options' => [
            $g('Armes (tout le groupe)', 1, [$o('tyr_tg_spine', 'Crache-épines', 0, 1), $o('tyr_tg_spike', 'Fusil à pointes', 0, 1), $o('tyr_tg_dev', 'Dévoreur', 0, 5)]),
            $g('Bio-morphes', 2, [$o('tyr_tg_adrenal', "Glandes d'adrénaline", 0, 1), $o('tyr_tg_toxin', 'Sacs à toxines', 0, 1)]),
        ],
    ],
    'tyr_hormagaunts' => [
        'name' => 'Hormagaunts', 'model' => 6, 'size' => [10, 30], 'profile' => ['3', '3', '3', '3', '1', '5', '2', '6', '6+', ''],
        'equipment' => ['Griffes tranchantes'],
        'options' => [$g('Bio-morphes', 2, [$o('tyr_hg_adrenal', "Glandes d'adrénaline", 0, 2), $o('tyr_hg_toxin', 'Sacs à toxines', 0, 2)])],
        'rules' => [$r('Bondissants', 'Lancent trois dés au lieu d\'un pour courir et gardent le meilleur.')],
    ],
    'tyr_warriors' => [
        'name' => 'Guerriers Tyranides', 'slot' => 'troops', 'model' => 30, 'size' => [3, 9], 'profile' => ['5', '3', '4', '4', '3', '4', '3', '10', '4+', ''],
        'equipment' => ['Dévoreur', 'Griffes tranchantes'], 'rules' => [$synapse],
    ],
    'tyr_zoanthropes' => [
        'name' => 'Zoanthropes', 'model' => 60, 'size' => [1, 3], 'profile' => ['3', '4', '4', '4', '2', '3', '1', '10', '5+', '3+'],
        'equipment' => ['Griffes et crocs', 'Champ Warp (3+ Inv.)'], 'rules' => [$synapse],
    ],
    'tyr_gargoyles' => [
        'name' => 'Gargouilles', 'move' => '12"', 'model' => 6, 'size' => [10, 30], 'profile' => ['3', '3', '3', '3', '1', '4', '1', '6', '6+', ''],
        'equipment' => ['Écorcheur', 'Venin aveuglant'],
        'options' => [$g('Bio-morphes', 2, [$o('tyr_ga_adrenal', "Glandes d'adrénaline", 0, 1), $o('tyr_ga_toxin', 'Sacs à toxines', 0, 1)])],
    ],
    'tyr_carnifex' => [
        'name' => 'Carnifex', 'move' => '6"', 'model' => 160, 'size' => [1, 3], 'profile' => ['3', '3', '9', '6', '4', '1', '4', '7', '3+', ''],
        'equipment' => ['Deux paires de griffes tranchantes'],
        'options' => [
            $g('Armes (tout le groupe)', 1, [$o('tyr_cx_dev', 'Dévoreurs jumelés à sangsues cérébrales', 0, 15), $o('tyr_cx_claws', 'Pinces broyeuses', 0, 25)]),
            $g('Bio-morphes (tout le groupe)', 3, [$o('tyr_cx_frag', 'Épines frag', 0, 5), $o('tyr_cx_adrenal', "Glandes d'adrénaline", 0, 10), $o('tyr_cx_toxin', 'Sacs à toxines', 0, 10), $o('tyr_cx_plasma', 'Bio-plasma', 0, 20), $o('tyr_cx_regen', 'Régénération', 0, 25)]),
        ],
        'rules' => [$r('Bélier Vivant', 'En charge : +1 Initiative et +2 attaques au lieu de +1.')],
    ],

    // --- Eldars (2006) ---
    'eld_farseer' => [
        'name' => 'Grand Prophète', 'base' => 55, 'profile' => ['5', '5', '3', '3', '3', '5', '1', '10', '-', '4+'],
        'equipment' => ['Armure runique (4+ Inv.)', 'Lame sorcière', 'Pistolet shuriken', 'Heaume fantôme'],
        'options' => [
            $g('Pouvoirs psychiques', 4, [$o('eld_fs_guide', 'Guide', 20), $o('eld_fs_storm', 'Tempête Surnaturelle', 20), $o('eld_fs_war', "Guerre de l'Esprit", 20), $o('eld_fs_doom', 'Malédiction', 25), $o('eld_fs_fortune', 'Chance', 30)]),
            $g('Équipement', 3, [$o('eld_fs_spear', 'Lance chantante', 3), $o('eld_fs_witness', 'Runes de Clairvoyance', 10), $o('eld_fs_ward', 'Runes de Protection', 15), $o('eld_fs_stones', 'Pierres-esprits', 20)]),
            $g('Monture', 1, [$o('eld_skyrunner', 'Motojet', 30)]),
        ],
    ],
    'eld_autarch' => [
        'name' => 'Autarque', 'base' => 70, 'profile' => ['6', '6', '3', '3', '3', '6', '3', '10', '3+', '4+'],
        'equipment' => ['Pistolet shuriken', 'Champ de force (4+ Inv.)', 'Grenades plasma & paralysantes'],
        'options' => [
            $g('Arme de mêlée', 1, [$o('eld_au_chain', 'Épée tronçonneuse de Scorpion', 5), $o('eld_au_pw', 'Arme énergétique', 10)]),
            $g('Arme de tir', 1, [$o('eld_au_fusion', 'Pistolaser à fusion', 10), $o('eld_au_reaper', 'Lance-missiles Faucheur', 25)]),
            $g('Mobilité', 1, [$o('eld_au_wings', "Ailes d'Aigle Chasseur", 20), $o('eld_au_warp', 'Générateur de saut Warp', 25), $o('eld_au_bike', 'Motojet', 30)]),
            $g('Masque', 1, [$o('eld_au_mask', 'Masque de Banshee', 3), $o('eld_au_mandi', 'Mandiblasters', 10)]),
        ],
        'rules' => [$r('Maître Stratège', "+1 aux jets de réserve de l'armée tant qu'il est en vie.")],
    ],
    'eld_eldrad' => [
        'name' => 'Eldrad Ulthran', 'base' => 210, 'profile' => ['5', '5', '3', '4', '3', '5', '1', '10', '-', '3+'],
        'equipment' => ['Bâton d\'Ulthamar', 'Lame sorcière', 'Armure runique (3+ Inv.)', 'Pierres-esprits', 'Runes de Protection et de Clairvoyance'],
        'rules' => [$r('Divination', "Redéploie quelques unités eldars après le déploiement des deux camps.")],
    ],
    'eld_guardians' => [
        'name' => 'Gardiens', 'model' => 8, 'size' => [10, 20], 'profile' => ['3', '3', '3', '3', '1', '4', '1', '8', '5+', ''],
        'equipment' => ['Catapulte shuriken', "Plateforme d'arme lourde (arme à choisir)"],
        'options' => [
            $g('Arme lourde (obligatoire)', 1, [$o('eld_g_shuri', 'Canon shuriken', 5), $o('eld_g_scatter', 'Laser à dispersion', 15), $o('eld_g_eml', 'Lance-missiles eldar', 20), $o('eld_g_star', 'Canon stellaire', 25), $o('eld_g_lance', 'Lance de lumière', 30)]),
            $g('Archonte', 1, [$o('eld_g_warlock', 'Archonte', 25)]),
        ],
    ],
    'eld_banshees' => [
        'name' => 'Banshees Hurlantes', 'model' => 16, 'size' => [5, 10], 'profile' => ['4', '4', '3', '3', '1', '5', '1', '9', '4+', ''],
        'equipment' => ['Pistolet shuriken', 'Arme énergétique', 'Masque de Banshee'],
        'command' => [cmd('eld_ex', 'Exarque Banshee', 12)],
        'options' => [$g("Équipement de l'Exarque", 3, [$o('eld_ban_tri', 'Triskèle', 5), $o('eld_ban_shout', 'Cri de Guerre', 5), $o('eld_ban_acro', 'Acrobate', 5), $o('eld_ban_exec', 'Exécuteur', 10), $o('eld_ban_mirror', 'Épées miroirs', 10)])],
        'rules' => [$r('Course', "Peuvent charger après avoir couru. Le masque les fait frapper à Initiative 10 au premier round.")],
    ],
    'eld_wraithguard' => [
        'name' => 'Gardes Fantômes', 'model' => 35, 'size' => [3, 10], 'profile' => ['4', '4', '5', '6', '1', '4', '1', '10', '3+', ''],
        'equipment' => ['Canon fantôme'],
        'options' => [$g('Archonte', 1, [$o('eld_wg_warlock', 'Archonte', 25)])],
        'rules' => [$r('Sans Peur', "Réussissent d'office leurs tests de moral et de pilonnage.")],
    ],
    'eld_windriders' => [
        'name' => 'Escadron de Motojets Gardiens', 'slot' => 'troops', 'move' => '12"', 'model' => 22, 'size' => [3, 12], 'profile' => ['3', '3', '3', '3(4)', '1', '4', '1', '8', '3+', ''],
        'equipment' => ['Motojet (catapultes shuriken jumelées)'],
        'options' => [
            $g('Canons shuriken (1 par 3 motojets)', 1, [$o('eld_wr_can1', '1 Canon shuriken', 10), $o('eld_wr_can2', '2 Canons shuriken (6 motojets)', 20), $o('eld_wr_can3', '3 Canons shuriken (9 motojets)', 30), $o('eld_wr_can4', '4 Canons shuriken (12 motojets)', 40)]),
            $g('Archonte', 1, [$o('eld_wr_warlock', 'Archonte sur motojet', 45)]),
        ],
    ],
    'eld_fire_prism' => [
        'name' => 'Prisme de Feu', 'armour' => '12/12/10', 'base' => 115, 'profile' => ['-', '4', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Canon à prisme', 'Catapultes shuriken jumelées'],
        'options' => [$g('Améliorations', 4, [$o('eld_fp_stones', 'Pierres-esprits', 10), $o('eld_fp_shuri', 'Canon shuriken', 10), $o('eld_fp_star', 'Moteurs stellaires', 15), $o('eld_fp_vector', 'Moteurs vectoriels', 20), $o('eld_fp_holo', 'Holo-champs', 35)])],
        'rules' => [$antigrav],
    ],
    'eld_wave_serpent' => [
        'name' => 'Serpent', 'armour' => '12/12/10', 'base' => 90, 'profile' => ['-', '3', '-', '-', '-', '-', '-', '-', '', ''],
        'equipment' => ['Arme de tourelle à choisir', 'Catapultes shuriken jumelées', 'Transport 12'],
        'options' => [
            $g('Arme de tourelle (obligatoire)', 1, [$o('eld_ws_shuri', 'Canons shuriken jumelés', 10), $o('eld_ws_scatter', 'Lasers à dispersion jumelés', 25), $o('eld_ws_eml', 'Lance-missiles eldars jumelés', 30), $o('eld_ws_star', 'Canons stellaires jumelés', 35), $o('eld_ws_lance', 'Lances de lumière jumelées', 45)]),
            $g('Améliorations', 3, [$o('eld_ws_stones', 'Pierres-esprits', 10), $o('eld_ws_can', 'Canon shuriken', 10), $o('eld_ws_engines', 'Moteurs stellaires', 15), $o('eld_ws_vector', 'Moteurs vectoriels', 20)]),
        ],
        'rules' => [$antigrav, $r('Bouclier Énergétique', "Les tirs venant de l'avant ou des flancs ne dépassent jamais Force 8.")],
    ],
];
