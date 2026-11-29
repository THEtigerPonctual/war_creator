<?php
declare(strict_types=1);

namespace WarCreator;

class V6Validator
{
    private Repository $repo;
    private CostCalculator $calculator;

    public function __construct(Repository $repo, CostCalculator $calculator)
    {
        $this->repo = $repo;
        $this->calculator = $calculator;
    }

    /**
     * Calcule les limites officielles du schéma d'armée Warhammer Battle 6e édition (Livre de Règles p. 240).
     */
    public function getLimits(int $pointsLimit, string $armyId, string $mode = 'standard'): array
    {
        if ($mode === 'border_patrol') {
            return [
                'mode' => 'border_patrol',
                'label' => 'Patrouille Frontalière (500 pts — Recueil 2003/2004)',
                'points_limit' => min(500, max(100, $pointsLimit)),
                'max_characters' => 1,
                'max_lords' => 0,
                'max_heroes' => 1,
                'min_core' => 1,
                'max_special' => 1,
                'max_rare' => 1,
                'max_special_plus_rare' => 1,
                'min_units' => 2,
                'max_units' => 4,
                'max_models_per_unit' => 25,
                'max_single_model_cost' => ($armyId === 'ogre_kingdoms') ? 150 : 125,
            ];
        }

        if ($pointsLimit < 2000) {
            $maxChars = 3;
            $maxLords = 0;
            $maxHeroes = 3;
            $minCore = 2;
            $maxSpecial = 3;
            $maxRare = 1;
            $tierLabel = 'Moins de 2 000 pts';
        } elseif ($pointsLimit < 3000) {
            $maxChars = 4;
            $maxLords = 1;
            $maxHeroes = 4;
            $minCore = 3;
            $maxSpecial = 4;
            $maxRare = 2;
            $tierLabel = '2 000 à 2 999 pts (Format standard)';
        } else {
            $thousandsOver2000 = intdiv($pointsLimit - 2000, 1000);
            $maxChars = 4 + (2 * $thousandsOver2000);
            $maxLords = 1 + $thousandsOver2000;
            $maxHeroes = $maxChars;
            $minCore = 3 + $thousandsOver2000;
            $maxSpecial = 4 + $thousandsOver2000;
            $maxRare = 2 + $thousandsOver2000;
            $tierLabel = number_format($pointsLimit, 0, ',', ' ') . ' pts (Grande Bataille)';
        }

        // Règle officielle V6 Hauts Elfes (et Patrouille Maritime) : +1 choix Spécial et +1 choix Rare
        $highElfBonus = in_array($armyId, ['high_elves', 'high_elf_sea_patrol'], true);
        if ($highElfBonus) {
            $maxSpecial += 1;
            $maxRare += 1;
        }

        return [
            'mode' => 'standard',
            'label' => $tierLabel . ($highElfBonus ? ' (+1 Spécial / +1 Rare Hauts Elfes)' : ''),
            'points_limit' => $pointsLimit,
            'max_characters' => $maxChars,
            'max_lords' => $maxLords,
            'max_heroes' => $maxHeroes,
            'min_core' => $minCore,
            'max_special' => $maxSpecial,
            'max_rare' => $maxRare,
            'high_elf_bonus' => $highElfBonus,
        ];
    }

    /**
     * Validation stricte complète de toutes les règles officielles Warhammer Battle V6.
     */
    public function validate(array $army, array $roster): array
    {
        $armyId = $army['id'];
        $mode = (($roster['mode'] ?? 'standard') === 'border_patrol') ? 'border_patrol' : 'standard';
        $pointsLimit = max(100, (int)($roster['points_limit'] ?? ($mode === 'border_patrol' ? 500 : 2000)));
        $allowSpecialChars = !empty($roster['allow_special_characters']);

        $eval = $this->calculator->evaluate($army, $roster);
        $limits = $this->getLimits($pointsLimit, $armyId, $mode);

        $errors = [];
        $warnings = [];

        $entries = $eval['entries'];
        $slots = $eval['slots'];
        $totalPoints = $eval['total_points'];

        // 1. Limite de points
        if ($totalPoints > $limits['points_limit']) {
            $diff = $totalPoints - $limits['points_limit'];
            $errors[] = "Limite de points dépassée : {$totalPoints} / {$limits['points_limit']} pts (+{$diff} pts en trop).";
        }

        if (count($entries) === 0) {
            $warnings[] = "L'armée est vide. Ajoutez un Général et des unités de Base depuis le Livre d'Armée à gauche.";
            return $this->buildResult(false, $errors, $warnings, $limits, $eval);
        }

        // 2. Schéma d'armée officiel V6 (Standard vs Patrouille Frontalière 500 pts)
        if ($mode === 'standard') {
            if ($slots['characters_total'] < 1) {
                $errors[] = "Personnages : l'armée doit inclure au moins 1 Personnage pour être le Général.";
            }
            if ($slots['characters_total'] > $limits['max_characters']) {
                $errors[] = "Trop de Personnages : {$slots['characters_total']} / {$limits['max_characters']} maximum (en V6, un Seigneur standard compte pour 1 personnage ; certains profils/montures occupent un choix Héros supplémentaire : Dragons, Carnosaure, Slann 2e/3e Gén., Démons Majeurs, Prince Démon, Démon Exalté, Seigneur Vampire, Orques Noirs).";
            }
            if ($slots['lords'] > $limits['max_lords']) {
                if ($limits['max_lords'] === 0) {
                    $errors[] = "Seigneurs interdits en dessous de 2 000 pts ({$slots['lords']} sélectionné).";
                } else {
                    $errors[] = "Trop de Seigneurs : {$slots['lords']} / {$limits['max_lords']} maximum.";
                }
            }
            if ($slots['core_counted'] < $limits['min_core']) {
                $errors[] = "Unités de Base insuffisantes : {$slots['core_counted']} / {$limits['min_core']} minimum requis (les nuées, loups, chiens, esclaves, gnoblars et éclaireurs ne comptent pas pour le minimum).";
            }
            if ($slots['special'] > $limits['max_special']) {
                $errors[] = "Trop d'unités Spéciales : {$slots['special']} / {$limits['max_special']} maximum.";
            }
            if ($slots['rare'] > $limits['max_rare']) {
                $errors[] = "Trop d'unités Rares : {$slots['rare']} / {$limits['max_rare']} maximum.";
            }
        } else {
            // Patrouille Frontalière 500 pts (Recueil 2003 / Chroniques 2004 p. 97)
            if ($slots['lords'] > 0) {
                $errors[] = "Patrouille Frontalière : aucun Seigneur n'est autorisé.";
            }
            if ($slots['heroes'] !== 1) {
                $errors[] = "Patrouille Frontalière : vous devez inclure exactement 1 Héros ({$slots['heroes']} actuellement).";
            }
            $nonCharUnits = array_filter($entries, fn($e) => !in_array($e['slot'], ['lord', 'hero'], true));
            $nonCharCount = count($nonCharUnits);
            if ($nonCharCount < 2 || $nonCharCount > 4) {
                $errors[] = "Patrouille Frontalière : l'armée doit compter entre 2 et 4 unités hors Héros ({$nonCharCount} actuellement).";
            }
            if ($slots['core_counted'] < 1) {
                $errors[] = "Patrouille Frontalière : au moins 1 choix d'unité de Base est requis.";
            }
            if (($slots['special'] + $slots['rare']) > 1) {
                $errors[] = "Patrouille Frontalière : maximum 1 choix Spécial OU 1 choix Rare (pas les deux).";
            }
            $hasInfantry10 = false;
            $chariotOrMachineCount = 0;
            foreach ($entries as $e) {
                $def = $e['definition'];
                if (!in_array($e['slot'], ['lord', 'hero'], true) && $e['size'] >= 10 && !$def['is_chariot'] && !$def['is_war_machine']) {
                    $hasInfantry10 = true;
                }
                if ($e['size'] > 25) {
                    $errors[] = "Patrouille Frontalière : « {$e['name']} » dépasse 25 figurines ({$e['size']}).";
                }
                if ($e['size'] === 1 && $e['costs']['total'] > $limits['max_single_model_cost']) {
                    $errors[] = "Patrouille Frontalière : « {$e['name']} » coûte {$e['costs']['total']} pts (maximum {$limits['max_single_model_cost']} pts pour une figurine individuelle).";
                }
                if ($def['is_chariot'] || $def['is_war_machine']) {
                    $chariotOrMachineCount++;
                }
                if ($e['is_special_character']) {
                    $errors[] = "Patrouille Frontalière : les Personnages Spéciaux nommés sont interdits (« {$e['name']} »).";
                }
                if ($e['is_bsb']) {
                    $errors[] = "Patrouille Frontalière : le Porteur de la Grande Bannière est interdit.";
                }
                foreach ($e['resolved_magic_items'] as $mi) {
                    if ($mi['category'] === 'banners') {
                        $errors[] = "Patrouille Frontalière : les bannières magiques sont interdites (« {$mi['name']} »).";
                    }
                }
            }
            if (!$hasInfantry10) {
                $errors[] = "Patrouille Frontalière : au moins 1 unité d'infanterie de 10 figurines ou plus est requise.";
            }
            if ($chariotOrMachineCount > 1 && $armyId !== 'tomb_kings') {
                $errors[] = "Patrouille Frontalière : maximum 1 char ou machine de guerre ({$chariotOrMachineCount} actuellement).";
            }
        }

        // 3. Règles universelles par unité : effectifs, Général (Cd max), BSB, 0-1, Objets Magiques, Runes, Sorciers
        $unitCounts = [];
        $magicItemCounts = [];
        $generals = [];
        $bsbs = [];
        $highestEligibleLd = -1;
        $highestLdName = '';
        $dwarfRuneSignatures = [];
        $isDwarfArmy = in_array($armyId, ['dwarfs_2001', 'dwarfs_2006', 'slayer_army'], true);

        foreach ($entries as $e) {
            $def = $e['definition'];
            $uid = $e['unit_id'];
            $rnLow = strtolower($def['name_en']);
            $unitCounts[$uid] = ($unitCounts[$uid] ?? 0) + 1;

            // Personnages Spéciaux
            if ($e['is_special_character'] && !$allowSpecialChars) {
                $errors[] = "Personnage Spécial « {$e['name']} » : cochez « Perso. Spéciaux » pour l'autoriser dans la liste.";
            }

            // Tailles min/max d'unités
            if ($e['variable_size']) {
                if ($e['size'] < $e['min_size']) {
                    $errors[] = "« {$e['name']} » : effectif insuffisant ({$e['size']} / minimum {$e['min_size']} figurines).";
                }
                if ($e['size'] > $e['max_size']) {
                    $errors[] = "« {$e['name']} » : effectif maximal dépassé ({$e['size']} / maximum {$e['max_size']} figurines).";
                }
            }

            // Règle du Général : recherche du plus haut Commandement parmi les personnages éligibles
            // Exception officielle V6 Hommes-Lézards (LA 2003 / Terres du Sud) : un Prêtre-Mage Slann peut être à la fois Général et Grande Bannière !
            $isSlann = (in_array($armyId, ['lizardmen', 'lizardmen_southlands'], true) && (str_contains($rnLow, 'slann') || str_contains($rnLow, 'kroak') || str_contains($rnLow, 'xltep')));
            $ld = $this->extractHighestLd($def['profiles'] ?? []);
            $eligibleGeneral = !empty($def['can_be_general']) && (!$e['is_bsb'] || $isSlann) && in_array($e['slot'], ['lord', 'hero'], true);
            // En Patrouille Frontalière Rois des Tombes, un Prêtre Liche peut (et doit) être Général
            if ($mode === 'border_patrol' && $armyId === 'tomb_kings' && str_contains($rnLow, 'liche priest')) {
                $eligibleGeneral = true;
            }
            if ($eligibleGeneral && $ld > $highestEligibleLd) {
                $highestEligibleLd = $ld;
                $highestLdName = $e['name'];
            }

            if ($e['is_general']) {
                $generals[] = $e;
                if (!$eligibleGeneral && !$e['is_special_character']) {
                    $errors[] = "« {$e['name']} » ne peut pas être le Général de l'armée selon les règles officielles V6.";
                }
                if ($e['is_bsb'] && !$isSlann) {
                    $errors[] = "« {$e['name']} » ne peut pas être à la fois Général et Porteur de la Grande Bannière.";
                }
            }

            if ($e['is_bsb']) {
                $bsbs[] = $e;
            }

            // Vérification Domaine de Magie autorisé pour cette armée + rappel si vide
            if ($e['is_wizard'] && !empty($army['lore_access'])) {
                if ($e['lore'] === '') {
                    $warnings[] = "« {$e['name']} » (Sorcier Niv. {$e['wizard_level']}) : aucun Domaine de Magie sélectionné.";
                } else {
                    $allowedLoreNames = array_map(fn($l) => $l['name'], $this->repo->getLoresForArmy($army));
                    if (!in_array($e['lore'], $allowedLoreNames, true)) {
                        $errors[] = "Règle V6 : le Domaine « {$e['lore']} » choisi pour « {$e['name']} » n'est pas autorisé dans ce Livre d'Armée.";
                    }
                }
            }

            // Vérification des limites de groupes d'options (max 1, max 2, max 3 dans les groupes limités, ex: Marques Sacrées)
            $optCountByGroup = [];
            foreach ($e['resolved_options'] as $ro) {
                $gName = (string)($ro['group'] ?? '');
                $optCountByGroup[$gName] = ($optCountByGroup[$gName] ?? 0) + 1;
            }
            foreach ($def['option_groups'] ?? [] as $og) {
                $maxSel = (int)($og['max'] ?? 99);
                $gName = (string)$og['name'];
                $picked = $optCountByGroup[$gName] ?? 0;
                if ($maxSel < 99 && $picked > $maxSel) {
                    if ($maxSel === 1) {
                        $errors[] = "« {$e['name']} » : vous ne pouvez choisir qu'une seule option dans « {$gName} » ({$picked} sélectionnées).";
                    } else {
                        $errors[] = "« {$e['name']} » : maximum {$maxSel} options autorisées dans « {$gName} » ({$picked} sélectionnées).";
                    }
                }
            }

            // Validation stricte des Objets Magiques / Runes / Bannières
            $isChar = in_array($e['slot'], ['lord', 'hero'], true);
            $charAllowance = (int)($def['magic_allowance'] ?? 0);
            $unitBannerAllowance = (int)($def['unit_banner_allowance'] ?? 0);

            $bannersOnEntry = [];
            $nonBannerOnEntry = [];
            $catCountsOnEntry = [];
            $runesByCatOnEntry = [];

            foreach ($e['resolved_magic_items'] as $mi) {
                $magicItemCounts[$mi['id']] = ($magicItemCounts[$mi['id']] ?? 0) + 1;
                $cat = $mi['category'];
                $catCountsOnEntry[$cat] = ($catCountsOnEntry[$cat] ?? 0) + 1;
                if ($cat === 'banners' || $cat === 'runes_banners') {
                    $bannersOnEntry[] = $mi;
                } else {
                    $nonBannerOnEntry[] = $mi;
                }
                if (str_starts_with($cat, 'runes_')) {
                    $runesByCatOnEntry[$cat][] = $mi;
                }

                // Règle V6 : Armures Magiques interdites aux Sorciers (sauf exceptions officielles : Chaos, Vampire avec armure, Armure de Tarnus)
                if ($isChar && $cat === 'armour' && $e['is_wizard']) {
                    $itemNameLow = strtolower(($mi['name_en'] ?? '') . ' ' . $mi['name']);
                    $allowedWizardArmour = ($armyId === 'forces_of_chaos')
                        || ($armyId === 'vampire_counts' && str_contains($rnLow, 'vampire'))
                        || str_contains($itemNameLow, 'tarnus');
                    if (!$allowedWizardArmour) {
                        $errors[] = "Règle V6 : le sorcier « {$e['name']} » ne peut pas porter d'armure magique (« {$mi['name']} »).";
                    }
                }

                // Règle V6 : Objets Cabalistiques réservés aux Sorciers (exception : Technomage Skaven)
                if ($isChar && $cat === 'arcane' && !$e['is_wizard']) {
                    $isWarlock = ($armyId === 'skaven' && str_contains($rnLow, 'warlock'));
                    if (!$isWarlock) {
                        $errors[] = "Règle V6 : « {$e['name']} » n'est pas un sorcier et ne peut donc pas porter l'Objet Cabalistique « {$mi['name']} ».";
                    }
                }

                // Règle V6 Hommes-Lézards : Plaques Sacrées réservées exclusivement aux Prêtres-Mages Slann
                if ($isChar && $cat === 'plaques' && !str_contains($rnLow, 'slann')) {
                    $errors[] = "Hommes-Lézards (LA V6) : la Plaque Sacrée « {$mi['name']} » est réservée exclusivement aux Prêtres-Mages Slann.";
                }

                // Règle V6 Hommes-Lézards (LA 2003 p. 49 — Contemplation) : un Prêtre-Mage Slann ne peut jamais choisir d'Arme Magique ni d'Armure Magique
                if ($isChar && in_array($armyId, ['lizardmen', 'lizardmen_southlands'], true) && str_contains($rnLow, 'slann') && in_array($cat, ['weapons', 'armour'], true)) {
                    $errors[] = "Hommes-Lézards (LA V6 — Contemplation) : un Prêtre-Mage Slann ne peut jamais porter d'Arme Magique ni d'Armure Magique (« {$mi['name']} »).";
                }

                // Règle V6 Hordes du Chaos : les Démons ne peuvent porter que des Dons Démoniaques
                if ($isChar && $armyId === 'forces_of_chaos' && (str_contains($rnLow, 'daemon') || str_contains($rnLow, 'demon')) && $cat !== 'gifts') {
                    $errors[] = "Hordes du Chaos (LA V6) : « {$e['name']} » (Démon) ne peut recevoir que des Dons Démoniaques, jamais « {$mi['name']} ».";
                }

                // Règle V6 Elfes Noirs : l'Assassin ne peut porter que des Dons & Poisons du Temple de Khaine
                if ($isChar && $armyId === 'dark_elves' && str_contains($rnLow, 'assassin') && $cat !== 'gifts') {
                    $errors[] = "Elfes Noirs (LA V6) : « {$e['name']} » ne peut choisir que des Dons & Poisons du Temple de Khaine, jamais « {$mi['name']} ».";
                }
            }

            if ($isChar) {
                // Un même personnage ne peut jamais prendre 2 fois le même Honneur Elfique (LA Hauts Elfes 2002)
                if ($armyId === 'high_elves') {
                    $seenHonoursOnSelf = [];
                    foreach ($e['resolved_magic_items'] as $mi) {
                        if ($mi['category'] === 'honours') {
                            if (isset($seenHonoursOnSelf[$mi['id']])) {
                                $errors[] = "Hauts Elfes (LA V6) : « {$e['name']} » ne peut pas choisir deux fois le même Honneur (« {$mi['name']} »).";
                            }
                            $seenHonoursOnSelf[$mi['id']] = true;
                        }
                    }
                }
                // Règle BSB V6 : si bannière magique, aucun autre objet magique (exception : Plaques Sacrées du Slann ne sont pas des objets magiques ordinaires)
                $nonBannerBlocking = array_filter($nonBannerOnEntry, fn($mi) => $mi['category'] !== 'plaques');
                if ($e['is_bsb'] && count($bannersOnEntry) > 0) {
                    if (!$isDwarfArmy && count($bannersOnEntry) > 1) {
                        $errors[] = "« {$e['name']} » (Grande Bannière) ne peut porter qu'une seule bannière magique.";
                    }
                    if (count($nonBannerBlocking) > 0) {
                        $errors[] = "Règle V6 : « {$e['name']} » (Grande Bannière) porte un étendard magique/runique et ne peut donc porter aucun autre objet magique ou runique.";
                    }
                } else {
                    if (count($bannersOnEntry) > 0 && !$e['is_bsb']) {
                        $errors[] = "« {$e['name']} » ne peut porter une bannière magique ou une rune d'étendard que s'il est Porteur de la Grande Bannière.";
                    }
                    if ($e['costs']['magic_items'] > $charAllowance && !$e['is_special_character']) {
                        $errors[] = "« {$e['name']} » dépasse son budget d'objets magiques ({$e['costs']['magic_items']} / {$charAllowance} pts).";
                    }
                }

                // Limite de 1 objet par catégorie (Arme, Armure, Talisman, Objet Enchanté, Vertu, Grand Nom)
                $singleCategories = [
                    'weapons' => 'Arme Magique',
                    'armour' => 'Armure Magique',
                    'talismans' => 'Talisman',
                    'enchanted' => 'Objet Enchanté',
                    'virtues' => 'Vertu Chevaleresque',
                    'big_names' => 'Grand Nom',
                ];
                foreach ($singleCategories as $ck => $clabel) {
                    if (($catCountsOnEntry[$ck] ?? 0) > 1) {
                        $errors[] = "Règle V6 : « {$e['name']} » ne peut porter qu'un seul objet de catégorie {$clabel}.";
                    }
                }
                // Objets Cabalistiques : max 1 objet cabalistique permanent (Parchemins de Dissipation et Pierres de Pouvoir cumulables)
                $nonMultipleArcane = array_filter($e['resolved_magic_items'], fn($mi) => $mi['category'] === 'arcane' && empty($mi['multiple_allowed']));
                if (count($nonMultipleArcane) > 1) {
                    $errors[] = "Règle V6 : « {$e['name']} » ne peut porter qu'un seul Objet Cabalistique permanent (hors Parchemins de Dissipation et Pierres de Pouvoir).";
                }

                // Règles officielles des Runes Naines (max 3 runes par objet, max 1 Rune Majeure par objet, Règle de l'Orgueil par objet !)
                if ($isDwarfArmy && count($runesByCatOnEntry) > 0) {
                    $this->validateDwarfRunesOnEntry($e['name'], $runesByCatOnEntry, $dwarfRuneSignatures, $errors);
                }

                // Règle BSB V6 sur l'équipement non-magique
                if ($e['is_bsb'] && !in_array($armyId, ['dwarfs_2001', 'dwarfs_2006', 'lizardmen', 'forces_of_chaos', 'orcs_and_goblins'], true)) {
                    foreach ($e['resolved_options'] as $opt) {
                        $on = strtolower(($opt['name_en'] ?? '') . ' ' . $opt['name']);
                        if (str_contains($on, 'great weapon') || str_contains($on, 'arme lourde') || str_contains($on, 'halberd') || str_contains($on, 'hallebarde') || str_contains($on, 'two hand') || str_contains($on, 'additional hand')) {
                            $warnings[] = "Règle Grande Bannière V6 : vérifiez que « {$e['name']} » est autorisé dans son Livre d'Armée à porter « {$opt['name']} » en tant que Porteur de la Grande Bannière.";
                        }
                    }
                }
            } else {
                // Machine de guerre Naine avec Runes d'Ingénierie (max 3 runes, max 1 Rune Majeure, Règle de l'Orgueil !)
                $isRunicMachine = $isDwarfArmy && in_array('runes_engineering', $def['allowed_magic_categories'] ?? [], true);
                if ($isRunicMachine) {
                    $illegalOnMachine = array_filter($e['resolved_magic_items'], fn($mi) => $mi['category'] !== 'runes_engineering');
                    if (count($illegalOnMachine) > 0) {
                        $errors[] = "« {$e['name']} » ne peut recevoir que des Runes d'Ingénierie.";
                    }
                    if ($e['costs']['magic_items'] > $charAllowance) {
                        $errors[] = "« {$e['name']} » dépasse son budget de Runes d'Ingénierie ({$e['costs']['magic_items']} / {$charAllowance} pts).";
                    }
                    if (!empty($runesByCatOnEntry)) {
                        $this->validateDwarfRunesOnEntry($e['name'], $runesByCatOnEntry, $dwarfRuneSignatures, $errors);
                    }
                } else {
                    // Unité régimentaire : seule une bannière magique (ou runes d'étendard Naines) est autorisée avec Porte-Étendard
                    if (count($nonBannerOnEntry) > 0) {
                        $errors[] = "« {$e['name']} » ne peut pas recevoir d'objets magiques de personnage.";
                    }
                    if (count($bannersOnEntry) > 0) {
                        if (!$e['has_standard_bearer']) {
                            $errors[] = "« {$e['name']} » doit posséder un Porte-Étendard dans son état-major pour porter une bannière magique ou runique.";
                        }
                        if ($unitBannerAllowance <= 0) {
                            $errors[] = "« {$e['name']} » n'a pas accès aux bannières magiques dans ce Livre d'Armée.";
                        } elseif ($e['costs']['magic_items'] > $unitBannerAllowance) {
                            $errors[] = "« {$e['name']} » dépasse son budget de bannière ({$e['costs']['magic_items']} / {$unitBannerAllowance} pts).";
                        }
                        if (!$isDwarfArmy && count($bannersOnEntry) > 1) {
                            $errors[] = "« {$e['name']} » ne peut porter qu'une seule bannière magique.";
                        }
                        if ($isDwarfArmy && !empty($runesByCatOnEntry)) {
                            $this->validateDwarfRunesOnEntry($e['name'], $runesByCatOnEntry, $dwarfRuneSignatures, $errors);
                        }
                    }
                }
            }
        }

        // Vérification globale des limites 0-1 (max_per_army)
        $unitsById = $this->repo->getUnitsById($army);
        foreach ($unitCounts as $uid => $count) {
            $maxArmy = $unitsById[$uid]['max_per_army'] ?? null;
            // Exception Orques & Gobelins : Grimgor Boît'en Fer lève la limite 0-1 des Orques Noirs
            if ($armyId === 'orcs_and_goblins' && str_contains(strtolower($unitsById[$uid]['name_en'] ?? ''), 'black orc') && !$unitsById[$uid]['is_special_character']) {
                $hasGrimgor = $this->hasUnitMatching($entries, fn($e) => str_contains(strtolower($e['name_en']), 'grimgor'));
                if ($hasGrimgor) {
                    continue;
                }
            }
            if ($maxArmy !== null && $count > (int)$maxArmy) {
                $uname = $unitsById[$uid]['name'];
                $errors[] = "Limite d'armée dépassée pour « {$uname} » : {$count} sélectionnées (maximum 0–{$maxArmy} par armée).";
            }
        }

        // Vérification globale de l'unicité des Objets Magiques (Livre de Règles V6 p. 152)
        // Exception officielle V6 Hauts Elfes (LA 2002) : plusieurs personnages différents PEUVENT porter le même Honneur (sauf Cœur Pur, strictement 0-1 !)
        $allItems = $this->repo->getMagicItemsForArmy($army);
        foreach ($magicItemCounts as $itemId => $count) {
            if ($count > 1 && isset($allItems[$itemId]) && empty($allItems[$itemId]['multiple_allowed'])) {
                if ($armyId === 'high_elves' && $allItems[$itemId]['category'] === 'honours' && $itemId !== 'high_elves_honours_pure_of_heart') {
                    continue;
                }
                $iname = $allItems[$itemId]['name'];
                $errors[] = "Objet magique en doublon : « {$iname} » ({$count}×). En V6, chaque objet magique (ou Rune Majeure / Vertu / Grand Nom) est unique dans l'armée (hors Parchemins de Dissipation, Pierres de Pouvoir et Runes simples).";
            }
        }

        // Vérification STRICTE du Général (Règle officielle V6 : obligatoire + plus haut Commandement)
        if (count($generals) === 0 && $slots['characters_total'] >= 1) {
            $errors[] = "Aucun Général n'est désigné : sélectionnez votre personnage au plus haut Commandement comme Général dans l'éditeur d'unité.";
        } elseif (count($generals) > 1) {
            $errors[] = "Une armée ne peut avoir qu'un seul Général (" . count($generals) . " désignés).";
        } elseif (count($generals) === 1) {
            $gen = $generals[0];
            $genLd = $this->extractHighestLd($gen['definition']['profiles'] ?? []);
            if ($highestEligibleLd > $genLd && $genLd > 0) {
                $errors[] = "Règle officielle V6 du Général : « {$highestLdName} » (Cd {$highestEligibleLd}) a un Commandement supérieur à votre Général actuel « {$gen['name']} » (Cd {$genLd}) et doit commander l'armée.";
            }
        }

        // Max 1 Porteur de la Grande Bannière
        if (count($bsbs) > 1) {
            $errors[] = "Une armée ne peut inclure qu'un seul Porteur de la Grande Bannière (" . count($bsbs) . " sélectionnés).";
        }

        // 4. Règles spécifiques officielles de TOUTES les 17 armées V6
        $this->validateArmySpecificRules($armyId, $mode, $entries, $generals, $bsbs, $errors, $warnings);

        return $this->buildResult(count($errors) === 0, $errors, $warnings, $limits, $eval);
    }

    private function validateDwarfRunesOnEntry(string $entryName, array $runesByCat, array &$dwarfRuneSignatures, array &$errors): void
    {
        $catLabels = [
            'runes_weapons' => 'Arme Runique',
            'runes_armour' => 'Armure Runique',
            'runes_talismans' => 'Talisman Runique',
            'runes_banners' => 'Étendard Runique',
            'runes_engineering' => 'Machine Runique',
        ];
        foreach ($runesByCat as $cat => $list) {
            $label = $catLabels[$cat] ?? 'Objet Runique';
            if (count($list) > 3) {
                $errors[] = "Règle des 3 (Nains V6) : « {$entryName} » dépasse 3 runes sur son {$label} (" . count($list) . " runes).";
            }
            $masters = array_filter($list, fn($r) => str_contains(strtolower($r['name_en'] . ' ' . $r['name']), 'master rune') || str_contains(strtolower($r['name']), 'rune majeure'));
            if (count($masters) > 1) {
                $errors[] = "Runes Majeures (Nains V6) : « {$entryName} » ne peut graver qu'une seule Rune Majeure par {$label} (" . count($masters) . ").";
            }
            // Règle de l'Orgueil : aucune combinaison d'objet runique identique dans l'armée (exception officielle V6 : Rune de Pierre seule autorisée en plusieurs exemplaires !)
            $ids = array_map(fn($r) => $r['id'], $list);
            sort($ids);
            $isOnlyRuneOfStone = (count($list) === 1 && str_contains(strtolower($list[0]['name_en'] ?? ''), 'rune of stone'));
            if (!$isOnlyRuneOfStone) {
                $sig = $cat . ':' . implode('+', $ids);
                if (isset($dwarfRuneSignatures[$sig])) {
                    $errors[] = "Règle de l'Orgueil (Nains V6) : le {$label} de « {$entryName} » possède exactement la même combinaison de runes que celui de « {$dwarfRuneSignatures[$sig]} ».";
                } else {
                    $dwarfRuneSignatures[$sig] = $entryName;
                }
            }
        }
    }

    private function hasUnitMatching(array $entries, callable $pred): bool
    {
        foreach ($entries as $e) {
            if ($pred($e)) {
                return true;
            }
        }
        return false;
    }

    private function validateArmySpecificRules(string $armyId, string $mode, array $entries, array $generals, array $bsbs, array &$errors, array &$warnings): void
    {
        $countMatching = function (callable $pred) use ($entries): int {
            $n = 0;
            foreach ($entries as $e) {
                if ($pred($e)) {
                    $n++;
                }
            }
            return $n;
        };

        // 1. L'EMPIRE (LA 2000)
        if ($armyId === 'empire') {
            $electors = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'elector count') || str_contains(strtolower($e['name_en']), 'karl franz'));
            $greatswords = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'greatsword'));
            if ($greatswords > 0 && $electors === 0) {
                $errors[] = "L'Empire (LA V6) : l'unité de Joueurs d'Épée (0-1) nécessite obligatoirement la présence d'un Comte Électeur dans l'armée.";
            }
            // Chevaliers du Cercle Intérieur : 0-1 unité par armée (les Chevaliers des Ordres de Chevalerie de base sont illimités !)
            $innerCircle = $countMatching(fn($e) => count(array_filter($e['resolved_options'], fn($o) => str_contains(strtolower($o['name_en'] ?? ''), 'inner circle') || ($o['id'] ?? '') === 'knights_of_the_inner_circle')) > 0);
            if ($innerCircle > 1) {
                $errors[] = "L'Empire (LA V6) : au plus une seule unité de Chevaliers peut être promue Cercle Intérieur (0-1 par armée, {$innerCircle} sélectionnées).";
            }
            // Au plus UNE troupe régulière (Épéistes / Lanciers / Hallebardiers) avec bannière magique, et uniquement si Comte Électeur présent
            $stateBannerUnits = $countMatching(function ($e) {
                $rn = strtolower($e['name_en']);
                $isState = in_array($rn, ['swordsmen', 'spearmen', 'halberdiers'], true);
                $hasBanner = count(array_filter($e['resolved_magic_items'], fn($mi) => $mi['category'] === 'banners')) > 0;
                return $isState && $hasBanner;
            });
            if ($stateBannerUnits > 1) {
                $errors[] = "L'Empire (LA V6) : une seule unité de troupes régulières (Épéistes, Lanciers ou Hallebardiers) peut porter une bannière magique ({$stateBannerUnits} actuellement).";
            }
            if ($stateBannerUnits >= 1 && $electors === 0) {
                $errors[] = "L'Empire (LA V6) : une unité de troupes régulières ne peut porter une bannière magique que si l'armée inclut un Comte Électeur.";
            }
        }

        // 2. ORQUES & GOBELINS (LA 2000)
        if ($armyId === 'orcs_and_goblins') {
            $bigUns = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), "big 'un") || str_contains(strtolower($e['name_en']), "big'un"));
            if ($bigUns > 1) {
                $errors[] = "Orques & Gobelins (LA V6) : une seule unité d'Orques peut être promue Kostos ({$bigUns} actuellement).";
            }
            // Chaque unité de Kostos exige au moins 1 unité normale du même type (LA 2000)
            $orcBigUns = $countMatching(fn($e) => strtolower($e['name_en']) === "orc big 'uns");
            $orcBoyz = $countMatching(fn($e) => strtolower($e['name_en']) === 'orc boyz');
            if ($orcBigUns > $orcBoyz) {
                $errors[] = "Orques & Gobelins (LA V6) : les Kostos Orques nécessitent au moins autant d'unités de Guerriers Orques normaux ({$orcBoyz}).";
            }
            $savageBigUns = $countMatching(fn($e) => strtolower($e['name_en']) === "savage orc big 'uns");
            $savageBoyz = $countMatching(fn($e) => strtolower($e['name_en']) === 'savage orc boyz');
            if ($savageBigUns > $savageBoyz) {
                $errors[] = "Orques & Gobelins (LA V6) : les Kostos Orques Sauvages nécessitent au moins autant d'unités d'Orques Sauvages normaux ({$savageBoyz}).";
            }
            $boarBigUns = $countMatching(fn($e) => strtolower($e['name_en']) === "orc big 'uns boar boyz");
            $boarBoyz = $countMatching(fn($e) => strtolower($e['name_en']) === 'orc boar boyz');
            if ($boarBigUns > $boarBoyz) {
                $errors[] = "Orques & Gobelins (LA V6) : les Kostos Orques sur Sangliers nécessitent au moins autant d'unités d'Orques sur Sangliers normaux ({$boarBoyz}).";
            }
            $savageBoarBigUns = $countMatching(fn($e) => strtolower($e['name_en']) === "savage orc boar big 'uns");
            $savageBoarBoyz = $countMatching(fn($e) => strtolower($e['name_en']) === 'savage orc boar boyz');
            if ($savageBoarBigUns > $savageBoarBoyz) {
                $errors[] = "Orques & Gobelins (LA V6) : les Kostos Orques Sauvages sur Sangliers nécessitent au moins autant d'unités d'Orques Sauvages sur Sangliers ({$savageBoarBoyz}).";
            }
            $blackOrcs = $countMatching(fn($e) => strtolower($e['name_en']) === 'black orcs');
            $hasGrimgor = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'grimgor')) > 0;
            if ($blackOrcs > 1 && !$hasGrimgor) {
                $errors[] = "Orques & Gobelins (LA V6) : les Orques Noirs sont limités à 0–1 unité par armée (sauf si Grimgor Boît'en Fer est présent).";
            }
        }

        // 3. NAINS (LA 2001 & LA 2006)
        if (in_array($armyId, ['dwarfs_2001', 'dwarfs_2006'], true)) {
            $warriors = $countMatching(fn($e) => in_array(strtolower($e['name_en']), ['warriors', 'dwarf warriors'], true));
            $longbeards = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'longbeard'));
            if ($longbeards > $warriors) {
                $errors[] = "Nains (LA V6) : vous ne pouvez pas inclure plus d'unités de Longues-Barbes ({$longbeards}) que de Guerriers Nains ({$warriors}).";
            }
            if ($armyId === 'dwarfs_2006') {
                $rangersUpgrades = $countMatching(fn($e) => count(array_filter($e['resolved_options'], fn($o) => ($o['id'] ?? '') === 'rangers' || strtolower($o['name_en'] ?? '') === 'rangers')) > 0);
                if ($rangersUpgrades > 1) {
                    $errors[] = "Nains (LA révisé 2006) : une seule unité par armée peut être promue Rangers (0-1, {$rangersUpgrades} actuellement).";
                }
            }
        }

        // 4. COMTES VAMPIRES (LA 2001)
        if ($armyId === 'vampire_counts') {
            if (count($generals) === 1) {
                $gn = strtolower($generals[0]['name_en']);
                if (!str_contains($gn, 'vampire') && !str_contains($gn, 'necromancer') && !$generals[0]['is_special_character']) {
                    $errors[] = "Comtes Vampires (LA V6) : le Général doit obligatoirement être un Vampire ou un Nécromancien.";
                }
            }
            // Tous les Vampires doivent appartenir à la même Lignée (incluant Anneau des Carstein = Von Carstein et Arc Aspic = Lahmiane)
            $bloodlines = [];
            foreach ($entries as $e) {
                $entryBl = [];
                $rnV = strtolower($e['name_en'] ?? '');
                if (str_contains($rnV, 'carstein')) $entryBl['Von Carstein'] = true;
                foreach ($e['resolved_magic_items'] as $mi) {
                    $ml = strtolower(($mi['name_en'] ?? '') . ' ' . ($mi['name'] ?? ''));
                    if (str_contains($ml, 'carstein')) $entryBl['Von Carstein'] = true;
                    if (str_contains($ml, 'blood dragon') || str_contains($ml, 'dragon de sang')) $entryBl['Dragon de Sang'] = true;
                    if (str_contains($ml, 'lahmia') || str_contains($ml, 'asp bow') || str_contains($ml, 'arc aspic')) $entryBl['Lahmiane'] = true;
                    if (str_contains($ml, 'necrarch') || str_contains($ml, 'nécrarque')) $entryBl['Nécrarque'] = true;
                    if (str_contains($ml, 'strigoi') || str_contains($ml, 'strigoï')) $entryBl['Strigoï'] = true;
                }
                if (count($entryBl) > 1) {
                    $errors[] = "Comtes Vampires (LA V6) : « {$e['name']} » mélange deux lignées vampiriques incompatibles (" . implode(', ', array_keys($entryBl)) . ").";
                }
                foreach (array_keys($entryBl) as $blName) {
                    $bloodlines[$blName] = true;
                }
            }
            if (count($bloodlines) > 1) {
                $errors[] = "Comtes Vampires (LA V6) : tous les Vampires de l'armée doivent appartenir à la même lignée (lignées détectées : " . implode(', ', array_keys($bloodlines)) . ").";
            }
        }

        // 5. HORDES & BÊTES DU CHAOS (LA 2002 / 2003) : Marques compatibles + Montures démoniaques + Bestigors ≤ Hardes + Élus 0-1
        if ($armyId === 'forces_of_chaos') {
            if (count($generals) === 1) {
                $genMark = $generals[0]['chaos_mark'] ?? null;
                if ($genMark !== null) {
                    foreach ($entries as $e) {
                        $eMark = $e['chaos_mark'] ?? null;
                        if ($eMark !== null && $eMark !== $genMark) {
                            $errors[] = "Marques du Chaos (LA V6) : votre Général porte la Marque de {$genMark} ; « {$e['name']} » (Marque de {$eMark}) ne peut donc pas être inclus dans cette armée.";
                        }
                    }
                }
            }
            foreach ($entries as $e) {
                if (!empty($e['resolved_mount'])) {
                    $mn = strtolower(($e['resolved_mount']['name_en'] ?? '') . ' ' . ($e['resolved_mount']['name'] ?? ''));
                    $cMark = $e['chaos_mark'] ?? null;
                    $reqGod = null;
                    if (str_contains($mn, 'juggernaut')) $reqGod = 'Khorne';
                    elseif (str_contains($mn, 'disc of tzeentch') || str_contains($mn, 'disque de tzeentch')) $reqGod = 'Tzeentch';
                    elseif (str_contains($mn, 'steed of slaanesh') || str_contains($mn, 'monture de slaanesh')) $reqGod = 'Slaanesh';
                    elseif (str_contains($mn, 'daemon-beast') || str_contains($mn, 'bête démoniaque')) $reqGod = 'Nurgle';
                    if ($reqGod !== null && $cMark !== $reqGod) {
                        $errors[] = "Hordes du Chaos (LA V6) : « {$e['name']} » doit porter la Marque de {$reqGod} pour chevaucher « {$e['resolved_mount']['name']} ».";
                    }
                }
            }
            // Bêtes du Chaos (LA 2003) : pas plus d'unités de Bestigors que de Hardes d'Hommes-Bêtes
            $beastHerds = $countMatching(fn($e) => strtolower($e['name_en']) === 'beast herd');
            $bestigors = $countMatching(fn($e) => strtolower($e['name_en']) === 'bestigor herd');
            if ($bestigors > $beastHerds) {
                $errors[] = "Bêtes du Chaos (LA 2003) : vous ne pouvez pas inclure plus de Hardes de Bestigors ({$bestigors}) que de Hardes d'Hommes-Bêtes ({$beastHerds}).";
            }
            // Hordes du Chaos (LA 2002) : 0-1 Guerriers Élus et 0-1 Chevaliers Élus par armée
            $chosenWarriors = $countMatching(fn($e) => strtolower($e['name_en']) === 'warriors of chaos' && count(array_filter($e['resolved_options'], fn($o) => ($o['id'] ?? '') === 'chosen' || strtolower($o['name_en'] ?? '') === 'chosen')) > 0);
            if ($chosenWarriors > 1) {
                $errors[] = "Hordes du Chaos (LA 2002) : au plus une seule unité de Guerriers du Chaos peut être promue Élus du Chaos (0-1, {$chosenWarriors} sélectionnées).";
            }
            $chosenKnights = $countMatching(fn($e) => strtolower($e['name_en']) === 'knights of chaos' && count(array_filter($e['resolved_options'], fn($o) => ($o['id'] ?? '') === 'chosen' || strtolower($o['name_en'] ?? '') === 'chosen')) > 0);
            if ($chosenKnights > 1) {
                $errors[] = "Hordes du Chaos (LA 2002) : au plus une seule unité de Chevaliers du Chaos peut être promue Élus du Chaos (0-1, {$chosenKnights} sélectionnées).";
            }
        }

        // 5b. HOMMES-LÉZARDS (LA 2003) : Marque Sacrée des Anciens (0-1 armée) + Gardes du Temple (0-1 par Slann obligatoire)
        if ($armyId === 'lizardmen') {
            $oldOnesMarks = $countMatching(fn($e) => count(array_filter($e['resolved_options'], fn($o) => str_contains(strtolower($o['name_en'] ?? ''), 'blessed mark of the old ones'))) > 0);
            if ($oldOnesMarks > 1) {
                $errors[] = "Hommes-Lézards (LA V6) : la Marque Sacrée des Anciens est limitée à 0–1 personnage par armée ({$oldOnesMarks} actuellement).";
            }
            $templeGuard = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'temple guard'));
            $slanns = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'slann') || str_contains(strtolower($e['name_en']), 'venerable lord kroak') || str_contains(strtolower($e['name_en']), 'xltep'));
            if ($templeGuard > $slanns) {
                $errors[] = "Hommes-Lézards (LA V6) : les Gardes du Temple sont limités à 0–1 unité par Prêtre-Mage Slann ({$templeGuard} unité(s) pour {$slanns} Slann).";
            }
            // LA Hommes-Lézards 2003 p. 56 : un personnage Saurus doit porter la Marque Sacrée d'Itzl pour chevaucher un Sang-Froid ou un Carnosaure
            foreach ($entries as $e) {
                if (!empty($e['resolved_mount'])) {
                    $mid = strtolower((string)($e['resolved_mount']['id'] ?? ''));
                    if (in_array($mid, ['cold_one', 'carnosaur'], true)) {
                        $hasItzl = count(array_filter($e['resolved_options'], fn($o) => str_contains(strtolower(($o['id'] ?? '') . ' ' . ($o['name_en'] ?? '')), 'itzl'))) > 0;
                        if (!$hasItzl) {
                            $errors[] = "Hommes-Lézards (LA V6 p. 56) : « {$e['name']} » doit posséder la Marque Sacrée d'Itzl (+5 pts) pour chevaucher « {$e['resolved_mount']['name']} ».";
                        }
                    }
                }
            }
        }

        // 5c. ELFES NOIRS (LA 2001) : Garde Noire 0-1 (sauf Malekith) & incompatibilité Morathi / Hellebron
        if ($armyId === 'dark_elves') {
            $blackGuard = $countMatching(fn($e) => strtolower($e['name_en']) === 'black guard');
            $hasMalekith = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'malekith')) > 0;
            if ($blackGuard > 1 && !$hasMalekith) {
                $errors[] = "Elfes Noirs (LA V6) : la Garde Noire de Naggarond est limitée à 0–1 unité par armée (sauf si Malekith est présent).";
            }
            $hasMorathi = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'morathi')) > 0;
            $hasHellebron = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'hellebron')) > 0;
            if ($hasMorathi && $hasHellebron) {
                $errors[] = "Elfes Noirs (LA V6) : Morathi et Hellebron ne peuvent pas figurer dans la même armée.";
            }
        }

        // 6. ROIS DES TOMBES (LA 2003)
        if ($armyId === 'tomb_kings') {
            $hasPriests = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'liche'));
            $hasRoyalty = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'tomb king') || str_contains(strtolower($e['name_en']), 'tomb prince') || str_contains(strtolower($e['name_en']), 'settra') || str_contains(strtolower($e['name_en']), 'khalida'));
            if ($hasPriests < 1) {
                $errors[] = "Rois des Tombes (LA V6) : un Prêtre Liche ou Grand Prêtre Liche (Hiérophante) est OBLIGATOIRE dans toute armée.";
            }
            if ($mode === 'standard' && $hasRoyalty < 1) {
                $errors[] = "Rois des Tombes (LA V6) : un Roi des Tombes ou un Prince des Tombes est OBLIGATOIRE pour être le Général.";
            }
        }

        // 7. BRETONNIE (LA 2004)
        if ($armyId === 'bretonnia') {
            if ($mode === 'standard') {
                $hasPaladinBsb = count($bsbs) >= 1 || $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'battle standard')) >= 1;
                if (!$hasPaladinBsb) {
                    $errors[] = "Bretonnie (LA V6) : un Paladin Porteur de la Grande Bannière est OBLIGATOIRE (il ne compte pas dans la limite de personnages).";
                }
            }
            $hasKotr = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'knights of the realm'));
            if ($hasKotr < 1) {
                $errors[] = "Bretonnie (LA V6) : au moins 1 unité de Chevaliers du Royaume est OBLIGATOIRE.";
            }
            $pegasusUnits = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'pegasus knight'));
            $hasGeneralOnRoyalPegasus = count($generals) === 1 && !empty($generals[0]['resolved_mount']) && str_contains(strtolower($generals[0]['resolved_mount']['name_en'] ?? ''), 'pegasus');
            if ($pegasusUnits > 1 && !$hasGeneralOnRoyalPegasus) {
                $errors[] = "Bretonnie (LA V6) : les Chevaliers Pégases sont limités à 0–1 unité (sauf si le Général chevauche un Pégase Royal).";
            }
            // Reliquaire du Graal (LA 2004 p. 71) : exige au moins une figurine/unité portant le Serment du Graal
            $hasReliquae = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'grail reliquae')) > 0;
            if ($hasReliquae) {
                $hasGrailVow = $countMatching(function ($e) {
                    $rn = strtolower($e['name_en']);
                    if (str_contains($rn, 'grail knight') || str_contains($rn, 'louen') || str_contains($rn, 'fay enchantress') || str_contains($rn, 'green knight')) {
                        return true;
                    }
                    foreach ($e['resolved_options'] as $o) {
                        if (($o['id'] ?? '') === 'grail_vow' || strtolower($o['name_en'] ?? '') === 'grail vow') {
                            return true;
                        }
                    }
                    return false;
                }) > 0;
                if (!$hasGrailVow) {
                    $errors[] = "Bretonnie (LA V6) : le Reliquaire du Graal ne peut être inclus que si l'armée contient au moins un personnage ou une unité dotée du Serment du Graal.";
                }
            }
        }

        // 8. SKAVENS (LA 2002 — Règle Unité Principale / Mainstay) : aucune unité subordonnée ne peut dépasser le nombre de Guerriers des Clans + Disciples
        if ($armyId === 'skaven') {
            $clanrats = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'clanrat') && !str_contains(strtolower($e['name_en']), 'slave'));
            $subordinateRules = [
                'Esclaves Skavens' => fn($rn) => str_contains($rn, 'slave'),
                'Rats Géants' => fn($rn) => str_contains($rn, 'giant rat'),
                'Coureurs Nocturnes' => fn($rn) => str_contains($rn, 'night runner'),
                'Globadiers' => fn($rn) => str_contains($rn, 'globadier'),
                'Coureurs d\'Égouts' => fn($rn) => str_contains($rn, 'gutter runner'),
                'Jezzails' => fn($rn) => str_contains($rn, 'jezzail'),
                'Rats-Ogres' => fn($rn) => str_contains($rn, 'rat ogre'),
                'Moines de la Peste' => fn($rn) => str_contains($rn, 'plague monk'),
            ];
            foreach ($subordinateRules as $label => $matcher) {
                $cnt = $countMatching(fn($e) => $matcher(strtolower($e['name_en'])));
                if ($cnt > $clanrats) {
                    $errors[] = "Skavens (LA V6 — Unité Principale) : vous ne pouvez pas inclure plus d'unités de {$label} ({$cnt}) que de Guerriers des Clans ({$clanrats}).";
                }
            }
            $plagueMonks = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'plague monk'));
            $censerBearers = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'plague censer'));
            if ($censerBearers > $plagueMonks) {
                $errors[] = "Skavens (LA V6 — Disciples) : vous ne pouvez pas inclure plus d'unités d'Encenseurs à Peste ({$censerBearers}) que de Moines de la Peste ({$plagueMonks}).";
            }
        }

        // 9. ROYAUMES OGRES (LA 2005) : 1+ Buffles, Désosseur exige Tyran, Gnoblars ≤ Buffles, Trappeurs ≤ 1+Chasseurs, Lance-Ferraille ≤ unités Gnoblars
        if ($armyId === 'ogre_kingdoms') {
            $bulls = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'ogre bull'));
            $gnoblars = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'gnoblar fighter'));
            $trappers = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'gnoblar trapper'));
            $scraplaunchers = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'scraplauncher'));
            $hunters = $countMatching(fn($e) => strtolower($e['name_en']) === 'hunter');
            $tyrants = $countMatching(fn($e) => strtolower($e['name_en']) === 'tyrant' || str_contains(strtolower($e['name_en']), 'greasus'));
            $slaughtermasters = $countMatching(fn($e) => strtolower($e['name_en']) === 'slaughtermaster');

            if ($bulls < 1) {
                $errors[] = "Royaumes Ogres (LA V6) : au moins 1 unité de Buffles Ogres (1+) est OBLIGATOIRE.";
            }
            if ($slaughtermasters > 0 && $tyrants === 0) {
                $errors[] = "Royaumes Ogres (LA V6) : un Désosseur ne peut être inclus que si l'armée comprend un Tyran (ou Greasus Dent d'Or).";
            }
            if ($gnoblars > $bulls) {
                $errors[] = "Royaumes Ogres (LA V6) : pas plus d'unités de Guerriers Gnoblars ({$gnoblars}) que de Buffles Ogres ({$bulls}).";
            }
            $maxTrappers = 1 + $hunters;
            if ($trappers > $maxTrappers) {
                $errors[] = "Royaumes Ogres (LA V6) : les Trappeurs Gnoblars sont limités à 0–1 unité + 1 par Chasseur présent (maximum {$maxTrappers} avec {$hunters} Chasseur(s)).";
            }
            $totalGnoblarUnits = $gnoblars + $trappers;
            if ($scraplaunchers > $totalGnoblarUnits) {
                $errors[] = "Royaumes Ogres (LA V6) : pas plus de Lance-Ferrailles Gnoblars ({$scraplaunchers}) que d'unités de Gnoblars (Guerriers ou Trappeurs : {$totalGnoblarUnits}).";
            }
        }

        // 10. ELFES SYLVAINS (LA 2005) : 1+ Gardes Sylvains, Éclaireurs ≤ Gardes Sylvains, Orion interdit Forestiers, Esprits = Farfadets uniquement
        if ($armyId === 'wood_elves') {
            $gladeGuard = $countMatching(fn($e) => strtolower($e['name_en']) === 'glade guard');
            $scouts = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'glade guard scouts'));
            if ($gladeGuard < 1) {
                $errors[] = "Elfes Sylvains (LA V6) : au moins 1 unité de Gardes Sylvains (1+) est OBLIGATOIRE.";
            }
            if ($scouts > $gladeGuard) {
                $errors[] = "Elfes Sylvains (LA V6) : pas plus d'unités d'Éclaireurs Sylvains ({$scouts}) que de Gardes Sylvains ({$gladeGuard}).";
            }
            $hasOrion = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'orion')) > 0;
            $hasWaywatchers = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'waywatcher')) > 0;
            if ($hasOrion && $hasWaywatchers) {
                $errors[] = "Elfes Sylvains (LA V6) : une armée menée par Orion ne peut pas inclure de Forestiers.";
            }
            foreach ($entries as $e) {
                $rn = strtolower($e['name_en']);
                if (str_contains($rn, 'branchwraith') || str_contains($rn, 'treeman ancient')) {
                    $nonSpites = array_filter($e['resolved_magic_items'], fn($mi) => $mi['category'] !== 'spites');
                    if (count($nonSpites) > 0) {
                        $errors[] = "Elfes Sylvains (LA V6) : « {$e['name']} » (Esprit de la Forêt) ne peut choisir que des Farfadets, jamais d'objets magiques classiques.";
                    }
                }
            }
        }

        // 11. MERCENAIRES / CHIENS DE GUERRE (Recueil 2002) : Trésorier-Payeur obligatoire + Albion (Oracle / Émissaire Noir exclusifs, Géants des Marais)
        if ($armyId === 'dogs_of_war') {
            if ($mode === 'standard') {
                $hasPaymaster = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'paymaster') && in_array($e['slot'], ['lord', 'hero'], true));
                if ($hasPaymaster < 1) {
                    $errors[] = "Mercenaires (Recueil V6) : un Trésorier-Payeur (choix Héros) est OBLIGATOIRE.";
                }
            }
            $hasTruthsayer = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'truthsayer')) > 0;
            $hasEmissary = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'dark emissary')) > 0;
            $hasFenbeasts = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'fenbeast')) > 0;
            if ($hasTruthsayer && $hasEmissary) {
                $errors[] = "Mercenaires (Ombres sur Albion V6) : un Oracle et un Émissaire Noir ne peuvent pas être inclus dans la même armée.";
            }
            if ($hasFenbeasts && !$hasTruthsayer && !$hasEmissary) {
                $errors[] = "Mercenaires (Ombres sur Albion V6) : les Géants des Marais ne peuvent être inclus que si l'armée contient un Oracle ou un Émissaire Noir.";
            }
        }

        // 12. NAINS DU CHAOS (Hordes Sauvages 2000)
        if ($armyId === 'chaos_dwarfs') {
            $cdWarriors = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'chaos dwarf warrior'));
            $hobgobs = $countMatching(fn($e) => strtolower($e['name_en']) === 'hobgoblins');
            if ($hobgobs > $cdWarriors) {
                $errors[] = "Nains du Chaos (Hordes Sauvages V6) : pas plus d'unités d'Hobgobelins ({$hobgobs}) que de Guerriers Nains du Chaos ({$cdWarriors}).";
            }
        }

        // 13. HAUTS ELFES (LA 2002) : Demoiselles d'Honneur exigent Alarielle + rappel Honneur Cœur Pur (obligatoire sur 1 personnage)
        if ($armyId === 'high_elves') {
            $hasHandmaidens = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'handmaidens')) > 0;
            $hasAlarielle = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'alarielle')) > 0;
            if ($hasHandmaidens && !$hasAlarielle) {
                $errors[] = "Hauts Elfes (LA V6) : les Demoiselles d'Honneur de la Reine Éternelle (0-1) ne peuvent être incluses que si Alarielle est dans l'armée.";
            }
            if ($mode === 'standard') {
                $hasPureOfHeart = $countMatching(fn($e) => count(array_filter($e['resolved_magic_items'], fn($mi) => $mi['id'] === 'high_elves_honours_pure_of_heart')) > 0) > 0;
                if (!$hasPureOfHeart) {
                    $warnings[] = "Hauts Elfes (LA V6) : pensez à attribuer l'Honneur « Cœur Pur » (0 pt, obligatoire) à l'un de vos personnages.";
                }
            }
        }

        // 14. KISLEV (WD 2003) : Tzarine Katarin et Boris Ursus mutuellement exclusifs
        if ($armyId === 'kislev') {
            $hasKatarin = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'katarin')) > 0;
            $hasBoris = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'boris')) > 0;
            if ($hasKatarin && $hasBoris) {
                $errors[] = "Kislev (WD 2003) : la Tzarine Katarin et Boris Ursus ne peuvent pas figurer dans la même armée.";
            }
        }

        // 15. MERCENAIRES RECRUTÉS EN ALLIÉS (Ombres sur Albion V6 applicable dans toute armée)
        if ($armyId !== 'dogs_of_war') {
            $hasMercTruthsayer = $countMatching(fn($e) => !empty($e['is_mercenary']) && str_contains(strtolower($e['name_en']), 'truthsayer')) > 0;
            $hasMercEmissary = $countMatching(fn($e) => !empty($e['is_mercenary']) && str_contains(strtolower($e['name_en']), 'dark emissary')) > 0;
            $hasMercFenbeasts = $countMatching(fn($e) => !empty($e['is_mercenary']) && str_contains(strtolower($e['name_en']), 'fenbeast')) > 0;
            if ($hasMercTruthsayer && $hasMercEmissary) {
                $errors[] = "Mercenaires alliés (Albion V6) : un Oracle et un Émissaire Noir ne peuvent pas être recrutés ensemble.";
            }
            if ($hasMercFenbeasts && !$hasMercTruthsayer && !$hasMercEmissary) {
                $errors[] = "Mercenaires alliés (Albion V6) : les Géants des Marais exigent un Oracle ou un Émissaire Noir dans l'armée.";
            }
        }

        // 16. ARMÉES SPÉCIALES & CAMPAGNES OFFICIELLES V6
        // 16a. Hommes-Lézards des Terres du Sud (LA V6 p. 74–75)
        if ($armyId === 'lizardmen_southlands') {
            $saurusWarriors = $countMatching(fn($e) => strtolower($e['name_en']) === 'saurus warriors');
            $scarVets = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'saurus scar-veteran'));
            if ($saurusWarriors > $scarVets) {
                $errors[] = "Hommes-Lézards des Terres du Sud (LA p. 74) : les Guerriers Saurus sont limités à 0–1 unité par Kuraq Saurus ({$saurusWarriors} unité(s) pour {$scarVets} Kuraq).";
            }
            $templeGuard = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'temple guard'));
            $slanns = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'slann'));
            if ($templeGuard > $slanns) {
                $errors[] = "Hommes-Lézards des Terres du Sud (LA p. 74) : les Gardes du Temple sont limités à 0–1 unité par Slann ({$templeGuard} pour {$slanns} Slann).";
            }
            foreach ($entries as $e) {
                if (!empty($e['resolved_mount']) && ($e['resolved_mount']['id'] ?? '') === 'horned_one') {
                    $hasItzl = count(array_filter($e['resolved_options'], fn($o) => str_contains(strtolower(($o['id'] ?? '') . ' ' . ($o['name_en'] ?? '')), 'itzl'))) > 0;
                    if (!$hasItzl) {
                        $errors[] = "Hommes-Lézards des Terres du Sud : « {$e['name']} » doit porter la Marque Sacrée d'Itzl pour chevaucher un Sang-Froid Cornu.";
                    }
                }
            }
        }

        // 16b. Clan Pestilens — Cour Bubonique de Nurglitch (Lustrie 2005)
        if ($armyId === 'clan_pestilens') {
            $monks = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'plague monks'));
            if ($monks < 1) {
                $errors[] = "Clan Pestilens (Lustrie 2005) : au moins 1 unité de Moines de la Peste (1+) est OBLIGATOIRE.";
            }
        }

        // 16c. Armée Tueuse de Karak Kadrin (Tempête du Chaos 2004)
        if ($armyId === 'slayer_army') {
            $doomseekers = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'doomseeker'));
            $otherCore = $countMatching(fn($e) => $e['slot'] === 'core' && !str_contains(strtolower($e['name_en']), 'doomseeker'));
            if ($doomseekers > $otherCore) {
                $errors[] = "Armée Tueuse de Karak Kadrin (Tempête du Chaos) : au maximum la moitié de vos choix de Base peuvent être des Chercheurs de Mort ({$doomseekers} Chercheurs pour {$otherCore} autre(s) unité(s) de Base).";
            }
        }

        // 16d. Culte de Slaanesh (Tempête du Chaos 2004)
        if ($armyId === 'cult_of_slaanesh') {
            if (count($generals) === 1) {
                $gn = strtolower($generals[0]['name_en']);
                if (!str_contains($gn, 'sorceress') && !str_contains($gn, 'soceress') && !str_contains($gn, 'morathi')) {
                    $errors[] = "Culte de Slaanesh (Tempête du Chaos) : le Général doit obligatoirement être une Sorcière, Grande Sorcière ou Morathi.";
                }
            }
            $deWarriors = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'dark elf warriors'));
            if ($deWarriors < 1) {
                $errors[] = "Culte de Slaanesh (Tempête du Chaos) : au moins 1 unité de Guerriers Elfes Noirs (1+) est OBLIGATOIRE.";
            }
        }

        // 16e. Armée de Sylvanie (Tempête du Chaos 2004)
        if ($armyId === 'army_of_sylvania') {
            if (count($generals) === 1) {
                $gn = strtolower($generals[0]['name_en']);
                if (!str_contains($gn, 'vampire') && !str_contains($gn, 'necromancer') && !$generals[0]['is_special_character']) {
                    $errors[] = "Armée de Sylvanie (Tempête du Chaos) : le Général doit obligatoirement être un Vampire Von Carstein ou un Nécromancien.";
                }
            }
            $drakenhofCount = $countMatching(fn($e) => count(array_filter($e['resolved_options'], fn($o) => ($o['id'] ?? '') === 'drakenhof_guard')) > 0);
            if ($drakenhofCount > 1) {
                $errors[] = "Armée de Sylvanie (Tempête du Chaos) : au plus une seule unité de Gardes des Cryptes peut être promue Garde de Drakenhof (0–1, {$drakenhofCount} sélectionnées).";
            }
        }

        // 16f. Patrouille Maritime des Hauts Elfes (Tempête du Chaos 2004)
        if ($armyId === 'high_elf_sea_patrol') {
            $rangers = $countMatching(fn($e) => str_contains(strtolower($e['name_en']), 'lothern sea rangers'));
            if ($mode === 'standard' && $rangers < 2) {
                $errors[] = "Patrouille Maritime des Hauts Elfes (Tempête du Chaos) : au moins 2 unités de Rangers Maritimes de Lothern (2+) sont OBLIGATOIRES ({$rangers} actuellement).";
            }
        }
    }

    private function extractHighestLd(array $profiles): int
    {
        $max = 0;
        foreach ($profiles as $p) {
            $ld = (int)preg_replace('/[^0-9]/', '', (string)($p['Cd'] ?? '0'));
            if ($ld > $max) {
                $max = $ld;
            }
        }
        return $max;
    }

    private function buildResult(bool $valid, array $errors, array $warnings, array $limits, array $eval): array
    {
        $cleanEntries = array_map(function ($e) {
            unset($e['definition']);
            return $e;
        }, $eval['entries']);

        return [
            'valid' => $valid,
            'errors' => $errors,
            'warnings' => $warnings,
            'limits' => $limits,
            'total_points' => $eval['total_points'],
            'points_remaining' => $limits['points_limit'] - $eval['total_points'],
            'total_models' => $eval['total_models'],
            'entry_count' => $eval['entry_count'],
            'character_count' => $eval['character_count'],
            'unit_count' => $eval['unit_count'],
            'chaos_general_faction' => $eval['chaos_general_faction'],
            'category_points' => $eval['category_points'],
            'slots' => $eval['slots'],
            'magic_summary' => $eval['magic_summary'],
            'entries' => $cleanEntries,
        ];
    }
}
