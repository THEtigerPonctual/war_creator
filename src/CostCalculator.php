<?php
declare(strict_types=1);

namespace WarCreator;

class CostCalculator
{
    private Repository $repo;

    public function __construct(Repository $repo)
    {
        $this->repo = $repo;
    }

    /**
     * Une unité sans clé « editions » existe dans toutes les éditions de son jeu.
     * Doit rester identique à unitInEdition() dans public/assets/js/unit_editor.js.
     */
    public static function unitInEdition(array $unit, string $catalogId, string $editionId = ''): bool
    {
        return (empty($unit['editions']) || $catalogId === '' || in_array($catalogId, $unit['editions'], true))
            && !in_array($editionId, $unit['absent_editions'] ?? [], true);
    }

    /**
     * Adapte une unité à l'édition jouée : fiche du catalogue emprunté ($catalogId), puis points
     * et profil propres à cette édition quand data/unit_editions/ les donne.
     * Doit rester identique à unitForEdition() dans public/assets/js/unit_editor.js.
     */
    public static function unitForEdition(array $unit, string $catalogId, string $editionId = ''): array
    {
        $def = self::unitForCatalog($unit, $catalogId);
        $own = $unit['by_edition'][$editionId] ?? null;
        if ($own === null) {
            return $def;
        }
        $def = array_merge($def, ['cost_tiers' => null, 'repeat' => null], $own);
        if (isset($own['option_costs'])) {
            // Options et état-major dont le prix n'est pas connu dans cette édition : retirés
            $groups = [];
            foreach ($def['option_groups'] ?? [] as $group) {
                $options = [];
                foreach ($group['options'] ?? [] as $option) {
                    if (array_key_exists($option['id'], $own['option_costs'])) {
                        [$cost, $perModel] = array_pad((array)$own['option_costs'][$option['id']], 2, 0);
                        $options[] = array_merge($option, ['cost' => (int)$cost, 'cost_per_model' => (int)$perModel]);
                    }
                }
                if ($options !== []) {
                    $groups[] = array_merge($group, ['options' => $options]);
                }
            }
            $def['option_groups'] = $groups;
            $def['command_group'] = array_values(array_map(
                fn($c) => array_merge($c, ['cost' => 0]),
                array_filter($def['command_group'] ?? [], fn($c) => !empty($c['included']))
            ));
        }
        return $def;
    }

    /**
     * D'où viennent les points d'une unité dans l'édition jouée : « native » (livre de l'édition),
     * « confirmed » (au moins deux sources), « single » (une seule source) ou « borrowed » (autre édition).
     * Doit rester identique à pointsSource() dans public/assets/js/unit_editor.js.
     */
    public static function pointsSource(array $unit, array $edition, string $armyId): string
    {
        $own = $unit['by_edition'][$edition['id'] ?? ''] ?? null;
        if ($own !== null) {
            return ($own['sources'] ?? 1) >= 2 ? 'confirmed' : 'single';
        }
        $bookOwner = !empty($unit['is_mercenary']) ? 'dogs_of_war' : $armyId;
        $isNative = empty($edition['catalog_notice']) || in_array($bookOwner, $edition['native_armies'] ?? [], true);
        return $isNative ? 'native' : 'borrowed';
    }

    /**
     * En V4/V5 : fiche du codex de l'époque. En V10 : coût par palier d'effectif, équipement
     * gratuit (sauf écart officiel) et taille bornée par la fiche technique.
     */
    private static function unitForCatalog(array $unit, string $editionId): array
    {
        if ($editionId === 'w40k_v4' && !empty($unit['classic'])) {
            return array_merge($unit, $unit['classic']);
        }
        $tiers = $unit['points_v10'] ?? [];
        if ($editionId !== 'w40k_v10' || $tiers === []) {
            return $unit;
        }
        $unit['base_cost'] = (int)$tiers[0]['cost'];
        $unit['model_cost'] = 0;
        $unit['cost_tiers'] = $tiers;
        if (!empty($unit['variable_size'])) {
            $unit['min_size'] = (int)$tiers[0]['models'];
            $unit['max_size'] = (int)$tiers[count($tiers) - 1]['models'];
        }
        foreach ($unit['option_groups'] ?? [] as $g => $group) {
            foreach ($group['options'] ?? [] as $o => $option) {
                $unit['option_groups'][$g]['options'][$o]['cost'] = (int)($option['cost_v10'] ?? 0);
                $unit['option_groups'][$g]['options'][$o]['cost_per_model'] = 0;
            }
        }
        foreach (array_keys($unit['command_group'] ?? []) as $c) {
            $unit['command_group'][$c]['cost'] = 0;
        }
        $unit['magic']['level_upgrade_cost'] = 0;
        return $unit;
    }

    private static function unitBaseCost(array $def, int $size): int
    {
        if (empty($def['cost_tiers'])) {
            return (int)$def['base_cost'] + ((int)$def['model_cost'] * $size);
        }
        // V10 : une escouade incomplète paie le palier supérieur
        foreach ($def['cost_tiers'] as $tier) {
            if ($size <= (int)$tier['models']) {
                return (int)$tier['cost'];
            }
        }
        // Effectif au-delà du maximum : signalé en erreur par RulesEngine, coût extrapolé
        $last = $def['cost_tiers'][count($def['cost_tiers']) - 1];
        return (int)ceil((int)$last['cost'] * $size / (int)$last['models']);
    }

    /**
     * Calcule les coûts, dés de magie, choix d'armée effectifs et détails complets V6.
     */
    public function evaluate(array $army, array $roster): array
    {
        $unitsById = $this->repo->getUnitsById($army);
        $magicItemsById = $this->repo->getMagicItemsForArmy($army);
        $armyId = $army['id'];

        $entriesIn = $roster['entries'] ?? [];
        $chaosGeneralFaction = $this->detectChaosGeneralFaction($armyId, $entriesIn, $unitsById, $roster['chaos_general_faction'] ?? null);
        $hasChaosDoombullGeneral = $this->detectChaosDoombullGeneral($armyId, $entriesIn, $unitsById);
        $hasWoodElfHighbornGeneral = $this->detectWoodElfHighbornGeneral($armyId, $entriesIn, $unitsById);
        $hasTombKingInArmy = $this->detectTombKingInArmy($armyId, $entriesIn, $unitsById);
        $hasHighElfLionGuard = $this->detectHighElfLionGuard($armyId, $entriesIn);

        $editionId = (string)($roster['edition_id'] ?? '');
        $catalogId = $this->repo->catalogEditionId($editionId);
        $edition = $this->repo->getEdition($editionId);
        $copies = [];
        $evaluatedEntries = [];
        $totalPoints = 0;
        $totalModels = 0;

        // Réserve de magie de base (WFB vs 40k)
        $is40k = (($army['game_system'] ?? 'wfb') === 'w40k');
        $isDwarf = in_array($armyId, ['dwarfs_2001', 'dwarfs_2006', 'slayer_army'], true);
        $isTombKings = ($armyId === 'tomb_kings');
        $baseCastingDice = ($is40k || $isDwarf || $isTombKings) ? 0 : 2;
        $baseDispelDice = $is40k ? 0 : ($isDwarf ? 4 : 2);
        $bonusCastingDice = 0;
        $bonusDispelDice = 0;

        $slotSums = [
            'lord' => 0.0,
            'hero' => 0.0,
            'core' => 0.0,
            'core_counted' => 0.0,
            'special' => 0.0,
            'rare' => 0.0,
            // Slots Warhammer 40,000
            'hq' => 0.0,
            'troops' => 0.0,
            'elites' => 0.0,
            'fast_attack' => 0.0,
            'heavy_support' => 0.0,
            'transport' => 0.0,
        ];

        $categoryPoints = [
            'lord' => 0,
            'hero' => 0,
            'core' => 0,
            'special' => 0,
            'rare' => 0,
            'hq' => 0,
            'troops' => 0,
            'elites' => 0,
            'fast_attack' => 0,
            'heavy_support' => 0,
            'transport' => 0,
            'mercenaries' => 0,
        ];

        foreach ($entriesIn as $idx => $entry) {
            $unitId = (string)($entry['unit_id'] ?? '');
            if (!isset($unitsById[$unitId])) {
                continue;
            }
            $def = self::unitForEdition($unitsById[$unitId], $catalogId, $editionId);
            $copies[$unitId] = ($copies[$unitId] ?? 0) + 1;
            $pointsSource = self::pointsSource($def, $edition, $armyId);
            unset($def['by_edition']);

            $size = (int)($entry['size'] ?? $def['min_size'] ?? 1);
            if (!$def['variable_size']) {
                $size = max(1, (int)($def['min_size'] ?? 1));
            } else {
                $size = max(1, $size);
            }

            // Coût de base + par figurine
            $unitBasePts = self::unitBaseCost($def, $size);
            // V11 : les exemplaires suivants d'une même fiche coûtent plus cher
            if (!empty($def['repeat']) && $copies[$unitId] >= (int)$def['repeat']['from']) {
                $unitBasePts += (int)$def['repeat']['add'];
            }

            // Options d'équipement sélectionnées
            $selectedOptIds = array_values(array_unique(array_map('strval', $entry['options'] ?? [])));
            $optionsCost = 0;
            $resolvedOptions = [];
            foreach ($def['option_groups'] ?? [] as $grp) {
                foreach ($grp['options'] ?? [] as $opt) {
                    if (in_array($opt['id'], $selectedOptIds, true)) {
                        $c = (int)$opt['cost'] + ((int)$opt['cost_per_model'] * $size);
                        $optionsCost += $c;
                        $resolvedOptions[] = [
                            'id' => $opt['id'],
                            'name' => $opt['name'],
                            'name_en' => $opt['name_en'] ?? $opt['name'],
                            'group' => $grp['name'],
                            'cost' => $c,
                        ];
                    }
                }
            }

            // État-major
            $selectedCmdIds = array_values(array_unique(array_map('strval', $entry['command'] ?? [])));
            $commandCost = 0;
            $resolvedCommand = [];
            $hasStandardBearer = false;
            foreach ($def['command_group'] ?? [] as $cmd) {
                if (in_array($cmd['id'], $selectedCmdIds, true)) {
                    $c = (int)$cmd['cost'];
                    $commandCost += $c;
                    $resolvedCommand[] = [
                        'id' => $cmd['id'],
                        'name' => $cmd['name'],
                        'cost' => $c,
                        'profiles' => $cmd['profiles'] ?? [],
                    ];
                    $nmLow = mb_strtolower(($cmd['name_en'] ?? '') . ' ' . ($cmd['name'] ?? ''), 'UTF-8');
                    if (str_contains($nmLow, 'standard') || str_contains($nmLow, 'étendard') || str_contains($nmLow, 'banner') || str_contains($nmLow, 'porte-enseigne')) {
                        $hasStandardBearer = true;
                    }
                }
            }

            // Monture
            $mountId = isset($entry['mount']) && $entry['mount'] !== '' ? (string)$entry['mount'] : null;
            $mountCost = 0;
            $resolvedMount = null;
            if ($mountId !== null) {
                foreach ($def['mounts'] ?? [] as $m) {
                    if ($m['id'] === $mountId) {
                        $mountCost = (int)$m['cost'];
                        $resolvedMount = $m;
                        break;
                    }
                }
            }

            // Niveau de magie & dés (incluant améliorations dynamiques V6 : Hamadryade Niv. 1, Technomage Lames de Malepierre, Chaos Marque de Tzeentch & Démons)
            $magicDef = $def['magic'] ?? ['is_wizard' => false, 'base_level' => 0, 'max_level' => 0, 'level_upgrade_cost' => 35, 'base_casting_dice' => 0, 'base_dispel_dice' => 0];
            $isWizard = !empty($magicDef['is_wizard']);
            $wizardLevel = (int)($entry['wizard_level'] ?? $magicDef['base_level']);
            $wizardCost = 0;
            $entryCast = (int)($magicDef['base_casting_dice'] ?? 0);
            $entryDisp = (int)($magicDef['base_dispel_dice'] ?? 0);
            if ($isWizard) {
                $wizardLevel = max((int)$magicDef['base_level'], min((int)$magicDef['max_level'], $wizardLevel));
                $extraLevels = max(0, $wizardLevel - (int)$magicDef['base_level']);
                $wizardCost = $extraLevels * (int)($magicDef['level_upgrade_cost'] ?? 35);
                if (!$isTombKings) {
                    $entryCast = max($wizardLevel, (int)($magicDef['base_casting_dice'] ?? 0));
                }
                $entryDisp = max(($wizardLevel >= 3) ? 2 : 1, (int)($magicDef['base_dispel_dice'] ?? 0));
            } else {
                $rnDefLow = strtolower($def['name_en'] ?? '');
                // Elfes Sylvains (LA 2005) : Hamadryade avec option Sorcier Niveau 1 (+50 pts)
                if ($armyId === 'wood_elves' && str_contains($rnDefLow, 'branchwraith') && in_array('level_1_wizard', $selectedOptIds, true)) {
                    $isWizard = true;
                    $wizardLevel = 1;
                    $entryCast = 1;
                    $entryDisp = 1;
                }
                // Skavens (LA 2002) : Technomage avec Lames de Malepierre (+15 pts) = Sorcier Niv. 1 (Malefoudre) ; Accumulateur (+15) = +1 Dé de Pouvoir
                if ($armyId === 'skaven' && str_contains($rnDefLow, 'warlock engineer')) {
                    $hasWarpBlades = false;
                    $hasAccumulator = false;
                    foreach ($resolvedOptions as $ro) {
                        $ol = strtolower(($ro['name_en'] ?? '') . ' ' . $ro['name']);
                        if (str_contains($ol, 'warp-blade') || str_contains($ol, 'lames de malepierre')) $hasWarpBlades = true;
                        if (str_contains($ol, 'accumulator') || str_contains($ol, 'accumulateur')) $hasAccumulator = true;
                    }
                    if ($hasWarpBlades) {
                        $isWizard = true;
                        $wizardLevel = 1;
                        $entryCast = 1 + ($hasAccumulator ? 1 : 0);
                        $entryDisp = 1;
                    }
                }
                // Hordes & Bêtes du Chaos (LA 2002/2003) : Prince Démon / Démon Exalté (Niveaux 1..4) & Marque de Tzeentch (Seigneurs = Niv. 4, Héros = Niv. 2)
                if ($armyId === 'forces_of_chaos' && in_array($def['slot'], ['lord', 'hero'], true)) {
                    $dynLvl = 0;
                    foreach ($resolvedOptions as $ro) {
                        $ol = strtolower(($ro['name_en'] ?? '') . ' ' . $ro['name']);
                        if (str_contains($ol, 'tzeentch')) {
                            $dynLvl = max($dynLvl, $def['slot'] === 'lord' ? 4 : 2);
                        } elseif (preg_match('/(?:magic\s*level|niveau\s*(?:de\s*magie\s*)?|level\s*)(\d)/i', $ol, $m)) {
                            $dynLvl = max($dynLvl, (int)$m[1]);
                        }
                    }
                    if ($dynLvl > 0) {
                        $isWizard = true;
                        $wizardLevel = $dynLvl;
                        $entryCast = $dynLvl;
                        $entryDisp = ($dynLvl >= 3) ? 2 : 1;
                    }
                }
            }
            $bonusCastingDice += $entryCast;
            $bonusDispelDice += $entryDisp;

            // Porteur de la Grande Bannière
            $isBsb = !empty($entry['is_bsb']) && !empty($def['can_be_bsb']);
            $bsbCost = $isBsb ? (int)($def['bsb_cost'] ?? 25) : 0;

            // Objets magiques / Runes / Vertus / Honneurs / Farfadets / Grands Noms / Plaques Sacrées
            $selectedItemIds = array_values(array_map('strval', $entry['magic_items'] ?? []));
            $magicItemsCost = 0;
            $resolvedMagicItems = [];
            foreach ($selectedItemIds as $itemId) {
                if (isset($magicItemsById[$itemId])) {
                    $it = $magicItemsById[$itemId];
                    $it['cost'] = (int)($it['cost_by_edition'][$editionId] ?? $it['cost']);
                    $magicItemsCost += (int)$it['cost'];
                    $resolvedMagicItems[] = $it;
                    // Plaque de Domination (Hommes-Lézards V6) : +1 Dé de Pouvoir & +1 Dé de Dissipation
                    if ($itemId === 'lizardmen_plaques_plaque_of_dominion') {
                        $entryCast += 1;
                        $entryDisp += 1;
                        $bonusCastingDice += 1;
                        $bonusDispelDice += 1;
                    }
                    // Nécrarque V6 : Acolyte Noir (+1 Niv. / +1D Pouvoir) & Maître des Arts Noirs (+1D Pouvoir)
                    if ($itemId === 'vampire_counts_bloodlines_dark_acolyte') {
                        $wizardLevel += 1;
                        $entryCast += 1;
                        $bonusCastingDice += 1;
                    }
                    if ($itemId === 'vampire_counts_bloodlines_master_of_the_black_arts') {
                        $entryCast += 1;
                        $bonusCastingDice += 1;
                    }
                }
            }

            // Détection Marque du Chaos / Lignée Vampirique pour règles de dés & validation stricte V6
            $chaosMark = $this->detectChaosMark($armyId, $def, $resolvedOptions);
            $bloodline = $this->detectVampireBloodline($armyId, $def, $resolvedOptions, $resolvedMagicItems);

            // Règle officielle V6 Comtes Vampires (LA 2001) : Dragon de Sang génère 1 Dé de Pouvoir en moins (Dissipation inchangée)
            if ($armyId === 'vampire_counts' && $bloodline === 'Dragon de Sang' && $entryCast > 0) {
                $entryCast -= 1;
                $bonusCastingDice -= 1;
            }

            $entryTotal = $unitBasePts + $optionsCost + $commandCost + $mountCost + $wizardCost + $bsbCost + $magicItemsCost;
            $catalogTotal = $entryTotal;
            $hasCustomCost = isset($entry['custom_cost']);
            if ($hasCustomCost) {
                $entryTotal = max(0, (int)$entry['custom_cost']);
            }

            // Choix effectif & pondération multi-slots (incluant Générations Slann, Marques Sacrées unités, Doombull, Roi des Tombes, Garde du Lion & montures V6)
            $effectiveSlot = $this->resolveEffectiveSlot($armyId, $def, $chaosGeneralFaction, $hasChaosDoombullGeneral, $hasWoodElfHighbornGeneral, $hasTombKingInArmy, $hasHighElfLionGuard, $resolvedOptions);
            $countsTowardCore = $this->resolveCountsTowardCore($armyId, $def, $effectiveSlot);
            $weights = $this->resolveSlotWeights($armyId, $def, $effectiveSlot, $resolvedMount, $resolvedOptions);

            foreach ($weights as $wSlot => $wVal) {
                if (isset($slotSums[$wSlot])) {
                    $slotSums[$wSlot] += (float)$wVal;
                }
            }
            if ($effectiveSlot === 'core' && $countsTowardCore) {
                $slotSums['core_counted'] += (float)($weights['core'] ?? 1.0);
            }

            if (isset($categoryPoints[$effectiveSlot])) {
                $categoryPoints[$effectiveSlot] += $entryTotal;
            }
            if (!empty($def['is_mercenary'])) {
                $categoryPoints['mercenaries'] += $entryTotal;
            }

            $totalPoints += $entryTotal;
            $totalModels += $size;

            $evaluatedEntries[] = [
                'uid' => (string)($entry['uid'] ?? ('u_' . $idx)),
                'unit_id' => $unitId,
                'name' => $def['name'],
                'name_en' => $def['name_en'],
                'custom_name' => trim((string)($entry['custom_name'] ?? '')),
                'slot' => $effectiveSlot,
                'original_slot' => $def['slot'],
                'slot_weights' => $weights,
                'is_special_character' => (bool)$def['is_special_character'],
                'is_mercenary' => !empty($def['is_mercenary']),
                'counts_toward_core' => $countsTowardCore,
                'size' => $size,
                'min_size' => (int)$def['min_size'],
                'max_size' => (int)$def['max_size'],
                'variable_size' => (bool)$def['variable_size'],
                'points_source' => $pointsSource,
                'is_general' => !empty($entry['is_general']),
                'is_bsb' => $isBsb,
                'is_wizard' => $isWizard,
                'has_standard_bearer' => $hasStandardBearer,
                'wizard_level' => $wizardLevel,
                'lore' => (string)($entry['lore'] ?? ''),
                'casting_dice' => $entryCast,
                'dispel_dice' => $entryDisp,
                'chaos_mark' => $chaosMark,
                'vampire_bloodline' => $bloodline,
                'default_equipment' => $def['default_equipment'] ?? [],
                'resolved_options' => $resolvedOptions,
                'resolved_command' => $resolvedCommand,
                'resolved_mount' => $resolvedMount,
                'resolved_magic_items' => $resolvedMagicItems,
                'profiles' => $def['profiles'] ?? [],
                'rules' => $def['rules'] ?? [],
                'costs' => [
                    'base' => $unitBasePts,
                    'options' => $optionsCost,
                    'command' => $commandCost,
                    'mount' => $mountCost,
                    'wizard' => $wizardCost,
                    'bsb' => $bsbCost,
                    'magic_items' => $magicItemsCost,
                    'total' => $entryTotal,
                    'catalog_total' => $catalogTotal,
                    'is_custom' => $hasCustomCost,
                ],
                'definition' => $def,
            ];
        }

        $lordsUsed = (int)ceil($slotSums['lord']);
        $heroesUsed = (int)ceil($slotSums['hero']);
        $specialUsed = (int)ceil($slotSums['special']);
        $rareUsed = (int)ceil($slotSums['rare']);
        $coreUsed = (int)ceil($slotSums['core_counted']);
        $coreTotal = (int)ceil($slotSums['core']);
        $hqUsed = (int)ceil($slotSums['hq']);
        $troopsUsed = (int)ceil($slotSums['troops']);
        $elitesUsed = (int)ceil($slotSums['elites']);
        $fastAttackUsed = (int)ceil($slotSums['fast_attack']);
        $heavySupportUsed = (int)ceil($slotSums['heavy_support']);
        $transportUsed = (int)ceil($slotSums['transport']);

        $characterCount = 0;
        $troopUnitCount = 0;
        foreach ($evaluatedEntries as $ee) {
            if (in_array($ee['slot'], ['lord', 'hero', 'hq'], true)) {
                $characterCount++;
            } else {
                $troopUnitCount++;
            }
        }

        return [
            'entries' => $evaluatedEntries,
            'total_points' => $totalPoints,
            'total_models' => $totalModels,
            'entry_count' => count($evaluatedEntries),
            'character_count' => $characterCount,
            'unit_count' => $troopUnitCount,
            'chaos_general_faction' => $chaosGeneralFaction,
            'category_points' => $categoryPoints,
            'slots' => [
                'lords' => $lordsUsed,
                'heroes' => $heroesUsed,
                'characters_total' => $is40k ? $hqUsed : ($lordsUsed + $heroesUsed),
                'core_counted' => $coreUsed,
                'core_total' => $coreTotal,
                'special' => $specialUsed,
                'special_raw' => $slotSums['special'],
                'rare' => $rareUsed,
                'rare_raw' => $slotSums['rare'],
                'hq' => $hqUsed,
                'troops' => $troopsUsed,
                'elites' => $elitesUsed,
                'fast_attack' => $fastAttackUsed,
                'heavy_support' => $heavySupportUsed,
                'transport' => $transportUsed,
            ],
            'magic_summary' => [
                'base_casting_dice' => $baseCastingDice,
                'bonus_casting_dice' => $bonusCastingDice,
                'total_casting_dice' => $baseCastingDice + $bonusCastingDice,
                'base_dispel_dice' => $baseDispelDice,
                'bonus_dispel_dice' => $bonusDispelDice,
                'total_dispel_dice' => $baseDispelDice + $bonusDispelDice,
                'is_khemri_incantations' => $isTombKings,
                'is_dwarf_antimagic' => $isDwarf,
            ],
        ];
    }

    private function detectChaosGeneralFaction(string $armyId, array $entries, array $unitsById, ?string $explicit): ?string
    {
        if ($armyId !== 'forces_of_chaos') {
            return null;
        }
        foreach ($entries as $e) {
            if (!empty($e['is_general']) && isset($unitsById[$e['unit_id'] ?? ''])) {
                $cf = $unitsById[$e['unit_id']]['chaos_faction'] ?? null;
                if ($cf) {
                    return $cf;
                }
            }
        }
        if (in_array($explicit, ['mortal', 'beast', 'daemon'], true)) {
            return $explicit;
        }
        foreach ($entries as $e) {
            $u = $unitsById[$e['unit_id'] ?? ''] ?? null;
            if ($u && in_array($u['slot'], ['lord', 'hero'], true) && !empty($u['chaos_faction'])) {
                return $u['chaos_faction'];
            }
        }
        return 'mortal';
    }

    private function detectChaosDoombullGeneral(string $armyId, array $entries, array $unitsById): bool
    {
        if ($armyId !== 'forces_of_chaos') {
            return false;
        }
        foreach ($entries as $e) {
            if (!empty($e['is_general']) && isset($unitsById[$e['unit_id'] ?? ''])) {
                $rn = strtolower($unitsById[$e['unit_id']]['name_en'] ?? '');
                if (str_contains($rn, 'doombull')) {
                    return true;
                }
            }
        }
        return false;
    }

    private function detectWoodElfHighbornGeneral(string $armyId, array $entries, array $unitsById): bool
    {
        if ($armyId !== 'wood_elves') {
            return false;
        }
        foreach ($entries as $e) {
            if (!empty($e['is_general']) && isset($unitsById[$e['unit_id'] ?? ''])) {
                $rn = strtolower($unitsById[$e['unit_id']]['name_en'] ?? '');
                if (str_contains($rn, 'highborn')) {
                    return true;
                }
            }
        }
        return false;
    }

    private function detectTombKingInArmy(string $armyId, array $entries, array $unitsById): bool
    {
        if ($armyId !== 'tomb_kings') {
            return false;
        }
        foreach ($entries as $e) {
            if (isset($unitsById[$e['unit_id'] ?? ''])) {
                $rn = strtolower($unitsById[$e['unit_id']]['name_en'] ?? '');
                // LA Rois des Tombes 2003 : seul un Roi des Tombes (Seigneur) ou Settra passe les Chars Squelettes de Spécial en Base (pas un Prince des Tombes !)
                if (str_contains($rn, 'tomb king') || str_contains($rn, 'settra')) {
                    return true;
                }
            }
        }
        return false;
    }

    private function detectHighElfLionGuard(string $armyId, array $entries): bool
    {
        if ($armyId !== 'high_elves') {
            return false;
        }
        foreach ($entries as $e) {
            if (str_contains(strtolower((string)($e['unit_id'] ?? '')), 'korhil')) {
                return true;
            }
            foreach ($e['magic_items'] ?? [] as $mi) {
                if ((string)$mi === 'high_elves_honours_lion_guard') {
                    return true;
                }
            }
        }
        return false;
    }

    private function resolveEffectiveSlot(string $armyId, array $def, ?string $chaosGeneralFaction, bool $hasChaosDoombullGeneral, bool $hasWoodElfHighbornGeneral, bool $hasTombKingInArmy, bool $hasHighElfLionGuard, array $resolvedOptions = []): string
    {
        if (!empty($def['is_mercenary'])) {
            return $def['slot'];
        }
        // L'Empire & Middenland V6 : les Chevaliers promus Cercle Intérieur passent de Base en Spécial
        if (in_array($armyId, ['empire', 'army_of_middenland'], true) && str_contains(strtolower($def['name_en']), 'knightly orders')) {
            foreach ($resolvedOptions as $ro) {
                if (($ro['id'] ?? '') === 'knights_of_the_inner_circle' || str_contains(strtolower($ro['name_en'] ?? ''), 'inner circle')) {
                    return 'special';
                }
            }
        }
        // Elfes Sylvains V6 (LA 2005) : les Gardes Éternels passent en Base si le Général est un Seigneur Sylvain
        if ($armyId === 'wood_elves' && $hasWoodElfHighbornGeneral && str_contains(strtolower($def['name_en']), 'eternal guard')) {
            return 'core';
        }
        // Rois des Tombes V6 (LA 2003) : les Chars Squelettes sont Spécial par défaut, et passent en Base si un Roi des Tombes (ou Settra) est dans l'armée
        if ($armyId === 'tomb_kings' && strtolower($def['name_en']) === 'chariots') {
            return $hasTombKingInArmy ? 'core' : 'special';
        }
        // Hauts Elfes V6 (LA 2002) : si un personnage porte l'Honneur Garde du Lion (ou Korhil), les Lions Blancs (0-1) passent de Rare en Spécial
        if ($armyId === 'high_elves' && $hasHighElfLionGuard && str_contains(strtolower($def['name_en']), 'white lions')) {
            return 'special';
        }
        // Hommes-Lézards V6 (LA 2003 p. 65) : Marques Sacrées sur unités (1 Marque décale Base->Spécial ou Spécial->Rare ; 2 Marques décalent Base->Rare)
        if (in_array($armyId, ['lizardmen', 'lizardmen_southlands', 'cult_of_sotek'], true) && in_array($def['slot'], ['core', 'special'], true)) {
            $spawningCount = 0;
            foreach ($resolvedOptions as $ro) {
                $ol = strtolower(($ro['name_en'] ?? '') . ' ' . ($ro['id'] ?? ''));
                if (str_contains($ol, 'blessed spawning') || str_contains($ol, 'blessed_spawning')) {
                    $spawningCount++;
                }
            }
            if ($def['slot'] === 'core') {
                if ($spawningCount >= 2) return 'rare';
                if ($spawningCount === 1) return 'special';
            } elseif ($def['slot'] === 'special' && $spawningCount >= 1) {
                return 'rare';
            }
        }

        if ($armyId !== 'forces_of_chaos' || $chaosGeneralFaction === null) {
            return $def['slot'];
        }
        if (in_array($def['slot'], ['lord', 'hero', 'rare'], true)) {
            return $def['slot'];
        }
        $rn = strtolower($def['name_en']);
        $mortalCore = ['warriors of chaos', 'marauders of chaos', 'marauder horsemen', 'knights of chaos', 'chariot of chaos', 'warhounds of chaos'];
        // Bêtes du Chaos V6 (LA 2003) : avec un Général Homme-Bête, Hardes, Bestigors, Chiens et Chars à Sangleboucs comptent en Base (+ Minotaures si Général Doombull)
        $beastCore = ['beast herd', 'bestigor herd', 'warhounds of chaos', 'tuskgor chariot'];
        if ($hasChaosDoombullGeneral) {
            $beastCore[] = 'minotaurs';
        }
        $daemonCore = ['bloodletters', 'plaguebearers', 'daemonettes', 'horrors', 'nurglings', 'flesh hounds', 'flamers', 'screamers', 'mounted daemonettes'];

        if ($chaosGeneralFaction === 'mortal') {
            return in_array($rn, $mortalCore, true) ? 'core' : 'special';
        }
        if ($chaosGeneralFaction === 'beast') {
            return in_array($rn, $beastCore, true) ? 'core' : 'special';
        }
        if ($chaosGeneralFaction === 'daemon') {
            return in_array($rn, $daemonCore, true) ? 'core' : 'special';
        }
        return $def['slot'];
    }

    private function resolveCountsTowardCore(string $armyId, array $def, string $effectiveSlot): bool
    {
        if ($effectiveSlot !== 'core') {
            return false;
        }
        $rn = strtolower($def['name_en']);
        // Armée de Sylvanie (Tempête du Chaos 2004) : les Loups Funestes comptent pour le minimum de Base
        if ($armyId === 'army_of_sylvania' && str_contains($rn, 'dire wolves')) {
            return true;
        }
        // Unités de Base ne comptant JAMAIS dans le minimum de Base en V6 :
        $neverCounts = [
            'dire wolves', 'bat swarm', 'warhounds of chaos', 'chaos furies',
            'rat swarm', 'giant rat', 'skavenslaves', 'clanrat slaves', 'night runners',
            'poisoned wind globadiers', 'snotling', 'tomb swarm', 'jungle swarm',
            'gnoblar', 'glade guard scouts', 'nurglings', 'hobgoblin'
        ];
        foreach ($neverCounts as $kw) {
            if (str_contains($rn, $kw)) {
                return false;
            }
        }
        return (bool)($def['counts_toward_core'] ?? true);
    }

    private function resolveSlotWeights(string $armyId, array $def, string $effectiveSlot, ?array $mount, array $resolvedOptions = []): array
    {
        $weights = $def['slot_weights'] ?? [$effectiveSlot => 1];
        if ($effectiveSlot !== $def['slot'] && in_array($def['slot'], ['core', 'special', 'rare'], true)) {
            $weights = [$effectiveSlot => 1];
        }

        // Hommes-Lézards V6 (LA 2003 p. 49) : Générations du Prêtre-Mage Slann
        // 5e et 4e Génération = 1 Seigneur uniquement ; 3e Gén. = +1 Héros ; 2e Gén. = +1 Héros et +1 Rare
        if ($armyId === 'lizardmen' && strtolower($def['name_en'] ?? '') === 'slann mage priest') {
            foreach ($resolvedOptions as $opt) {
                $oid = (string)($opt['id'] ?? '');
                if ($oid === 'third_generation') {
                    $weights['hero'] = ($weights['hero'] ?? 0) + 1;
                } elseif ($oid === 'second_generation') {
                    $weights['hero'] = ($weights['hero'] ?? 0) + 1;
                    $weights['rare'] = ($weights['rare'] ?? 0) + 1;
                }
            }
        }

        // Règles officielles V6 des montures occupant un choix supplémentaire
        if ($mount !== null) {
            $mn = strtolower(($mount['name_en'] ?? '') . ' ' . ($mount['name'] ?? ''));
            // Dragons (Haut Elfe, Noir, du Chaos, Zombie, des Forêts, Impérial) & Carnosaure : +1 choix Héros
            // (NB : en Hordes Sauvages 2000 Nains du Chaos, Grand Taurus et Lammasu ne coûtent PAS de choix Héros supplémentaire)
            if (
                (str_contains($mn, 'dragon') && !str_contains($mn, 'dragon ogre') && !str_contains($mn, 'sea dragon')) ||
                str_contains($mn, 'carnosaur') ||
                str_contains($mn, 'carnosaure')
            ) {
                $weights['hero'] = ($weights['hero'] ?? 0) + 1;
            }
            // Enclume du Destin (Nains) : +1 choix Rare en LA 2001, +1 choix Héros en LA révisé 2006
            if (str_contains($mn, 'anvil of doom') || str_contains($mn, 'enclume du destin')) {
                if ($armyId === 'dwarfs_2006') {
                    $weights['hero'] = ($weights['hero'] ?? 0) + 1;
                } else {
                    $weights['rare'] = ($weights['rare'] ?? 0) + 1;
                }
            }
            // Orques & Gobelins (LA 2000) : un Char pris comme monture de personnage occupe +1 choix Spécial
            if ($armyId === 'orcs_and_goblins' && (str_contains($mn, 'chariot') || str_contains($mn, 'char'))) {
                $weights['special'] = ($weights['special'] ?? 0) + 1;
            }
            // Hommes-Lézards (LA 2003 / Terres du Sud / Culte de Sotek) : un Stégadon pris comme monture occupe +1 choix Rare
            if (in_array($armyId, ['lizardmen', 'lizardmen_southlands', 'cult_of_sotek'], true) && (str_contains($mn, 'stegadon') || str_contains($mn, 'stégadon'))) {
                $weights['rare'] = ($weights['rare'] ?? 0) + 1;
            }
        }
        return $weights;
    }

    private function detectChaosMark(string $armyId, array $def, array $resolvedOptions): ?string
    {
        if ($armyId !== 'forces_of_chaos') {
            return null;
        }
        $haystack = strtolower($def['name_en'] . ' ' . implode(' ', array_map(fn($o) => ($o['name_en'] ?? '') . ' ' . $o['name'], $resolvedOptions)));
        if (str_contains($haystack, 'khorne') || str_contains($haystack, 'bloodthirster') || str_contains($haystack, 'bloodletter') || str_contains($haystack, 'flesh hound')) {
            return 'Khorne';
        }
        if (str_contains($haystack, 'nurgle') || str_contains($haystack, 'great unclean') || str_contains($haystack, 'plaguebearer') || str_contains($haystack, 'nurgling')) {
            return 'Nurgle';
        }
        if (str_contains($haystack, 'slaanesh') || str_contains($haystack, 'keeper of secrets') || str_contains($haystack, 'daemonette')) {
            return 'Slaanesh';
        }
        if (str_contains($haystack, 'tzeentch') || str_contains($haystack, 'lord of change') || str_contains($haystack, 'horror') || str_contains($haystack, 'flamer') || str_contains($haystack, 'screamer')) {
            return 'Tzeentch';
        }
        return null; // Chaos Universel
    }

    private function detectVampireBloodline(string $armyId, array $def, array $resolvedOptions, array $resolvedMagicItems): ?string
    {
        if ($armyId !== 'vampire_counts') {
            return null;
        }
        if (!str_contains(strtolower($def['name_en']), 'vampire')) {
            return null;
        }
        $parts = [strtolower($def['name_en'])];
        foreach ($resolvedOptions as $o) {
            $parts[] = strtolower(($o['name_en'] ?? '') . ' ' . $o['name']);
        }
        foreach ($resolvedMagicItems as $mi) {
            $parts[] = strtolower(($mi['name_en'] ?? '') . ' ' . $mi['name']);
        }
        $hay = implode(' ', $parts);
        if (str_contains($hay, 'carstein')) return 'Von Carstein';
        if (str_contains($hay, 'blood dragon') || str_contains($hay, 'dragon de sang')) return 'Dragon de Sang';
        if (str_contains($hay, 'lahmia') || str_contains($hay, 'asp bow') || str_contains($hay, 'arc aspic')) return 'Lahmiane';
        if (str_contains($hay, 'necrarch') || str_contains($hay, 'nécrarque')) return 'Nécrarque';
        if (str_contains($hay, 'strigoi') || str_contains($hay, 'strigoï')) return 'Strigoï';
        return null;
    }
}
