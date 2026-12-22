<?php
declare(strict_types=1);

namespace WarCreator;

class ArmyGenerator
{
    private Repository $repo;
    private V6Validator $validator;
    private ?RulesEngine $rulesEngine;

    public function __construct(Repository $repo, V6Validator $validator, ?RulesEngine $rulesEngine = null)
    {
        $this->repo = $repo;
        $this->validator = $validator;
        $this->rulesEngine = $rulesEngine;
    }

    /**
     * Génère automatiquement une liste d'armée valide (toutes les éditions de Warhammer Battle et de Warhammer 40,000).
     * Styles : equilibree | assaut | tir | magie
     */
    public function generate(array $army, int $pointsLimit = 2000, string $style = 'equilibree', string $mode = 'standard', string $editionId = ''): array
    {
        if (($army['game_system'] ?? 'wfb') === 'w40k') {
            return $this->generate40k($army, $pointsLimit, $style, $mode, $editionId);
        }
        $armyId = $army['id'];
        if ($mode === 'border_patrol') {
            $pointsLimit = min(500, max(300, $pointsLimit));
        } else {
            $pointsLimit = max(500, min(6000, $pointsLimit));
        }

        $limits = $this->validator->getLimits($pointsLimit, $armyId, $mode);
        $catalogId = $this->repo->catalogEditionId($editionId);
        $units = array_values(array_filter($army['units'], fn($u) => empty($u['is_special_character']) && CostCalculator::unitInEdition($u, $catalogId, $editionId)));
        $units = array_map(fn($u) => CostCalculator::unitForEdition($u, $catalogId, $editionId), $units);
        $magicItems = $this->repo->getMagicItemsForArmy($army);
        $lores = $this->repo->getLoresForArmy($army);
        $defaultLore = $lores[0]['name'] ?? '';

        $bySlot = ['lord' => [], 'hero' => [], 'core' => [], 'special' => [], 'rare' => []];
        foreach ($units as $u) {
            if (isset($bySlot[$u['slot']])) {
                $bySlot[$u['slot']][] = $u;
            }
        }

        // Trier chaque catégorie par pertinence selon le style
        $entries = [];
        $seq = 1;
        $usedUniqueItems = [];
        $used01 = [];

        $makeEntry = function (array $u, int $size = null, bool $isGen = false, bool $isBsb = false) use (&$seq, $defaultLore, $used01): array {
            $sz = $size ?? max(1, (int)$u['min_size']);
            $e = [
                'uid' => 'gen_' . ($seq++),
                'unit_id' => $u['id'],
                'custom_name' => '',
                'size' => $u['variable_size'] ? max($u['min_size'], min($u['max_size'], $sz)) : 1,
                'options' => [],
                'command' => [],
                'mount' => null,
                'wizard_level' => !empty($u['magic']['is_wizard']) ? (int)$u['magic']['base_level'] : 0,
                'lore' => !empty($u['magic']['is_wizard']) ? $defaultLore : '',
                'is_general' => $isGen,
                'is_bsb' => $isBsb,
                'magic_items' => [],
            ];
            return $e;
        };

        $budgetLeft = function (array $currentEntries) use ($army, $pointsLimit, $mode, $editionId): int {
            $ev = $this->validator->validate($army, [
                'army_id' => $army['id'],
                'edition_id' => $editionId,
                'mode' => $mode,
                'points_limit' => $pointsLimit,
                'entries' => $currentEntries,
            ]);
            return $pointsLimit - (int)$ev['total_points'];
        };

        // 1. PERSONNAGES OBLIGATOIRES + GÉNÉRAL
        $eligibleGenerals = [];
        if ($mode === 'standard' && $limits['max_lords'] >= 1) {
            $eligibleGenerals = array_values(array_filter($bySlot['lord'], fn($u) => !empty($u['can_be_general'])));
        }
        if (empty($eligibleGenerals)) {
            $eligibleGenerals = array_values(array_filter($bySlot['hero'], fn($u) => !empty($u['can_be_general'])));
        }
        if ($mode === 'border_patrol' && $armyId === 'tomb_kings') {
            $eligibleGenerals = array_values(array_filter($bySlot['hero'], fn($u) => str_contains(strtolower($u['name_en']), 'liche priest')));
        }
        // Préférence pour style & règles spécifiques (ex: Comte Électeur, Roi des Tombes, Vampire/Nécromancien, Seigneur Mortel Chaos)
        usort($eligibleGenerals, function ($a, $b) use ($style, $armyId, $mode) {
            $score = function ($u) use ($style, $armyId, $mode): int {
                $s = 0;
                $rn = strtolower($u['name_en']);
                if ($mode === 'border_patrol' && $u['base_cost'] <= 115) $s += 50;
                if ($armyId === 'empire' && str_contains($rn, 'elector count')) $s += 40;
                if ($armyId === 'ogre_kingdoms' && strtolower($u['name_en']) === 'tyrant') $s += 60;
                if ($armyId === 'ogre_kingdoms' && strtolower($u['name_en']) === 'slaughtermaster') $s -= 80;
                if ($armyId === 'tomb_kings' && (str_contains($rn, 'tomb king') || str_contains($rn, 'tomb prince'))) $s += 50;
                if ($armyId === 'vampire_counts' && (str_contains($rn, 'vampire') || str_contains($rn, 'necromancer'))) $s += 50;
                if ($armyId === 'forces_of_chaos' && ($u['chaos_faction'] ?? '') === 'mortal' && !str_contains($rn, 'demon') && !str_contains($rn, 'daemon')) $s += 40;
                if ($style === 'magie' && !empty($u['magic']['is_wizard'])) $s += 30;
                if ($style !== 'magie' && empty($u['magic']['is_wizard'])) $s += 15;
                // Éviter Démons Majeurs hors gros formats
                if (str_contains($rn, 'greater demon')) $s -= 60;
                return $s;
            };
            return $score($b) <=> $score($a);
        });

        if (!empty($eligibleGenerals)) {
            $genDef = $eligibleGenerals[0];
            $genEntry = $makeEntry($genDef, 1, true, false);
            // En Patrouille Frontalière, garder le Héros <= 125 pts (150 Ogres)
            if ($mode === 'standard') {
                // Équiper le Général sobrement (armure lourde/plates + arme lourde + talisman)
                $this->equipCharacter($genEntry, $genDef, $magicItems, $usedUniqueItems, $style === 'magie', $pointsLimit);
            }
            $entries[] = $genEntry;
            if (!empty($genDef['max_per_army'])) $used01[$genDef['id']] = 1;
        }

        // Personnages obligatoires d'armées spécifiques en format standard
        if ($mode === 'standard') {
            // Rois des Tombes : Prêtre Liche Hiérophante obligatoire
            if ($armyId === 'tomb_kings') {
                $priest = $this->findFirst($bySlot['hero'], fn($u) => str_contains(strtolower($u['name_en']), 'liche priest'));
                if ($priest) {
                    $pe = $makeEntry($priest, 1, false, false);
                    $this->addScrolls($pe, $priest, $magicItems, 1);
                    $entries[] = $pe;
                }
            }
            // Bretonnie : Paladin Porteur de la Grande Bannière obligatoire (hors quota)
            if ($armyId === 'bretonnia') {
                $bsbDef = $this->findFirst($bySlot['hero'], fn($u) => str_contains(strtolower($u['name_en']), 'battle standard'));
                if ($bsbDef) {
                    $entries[] = $makeEntry($bsbDef, 1, false, true);
                }
            }
            // Mercenaires : Trésorier-Payeur obligatoire
            if ($armyId === 'dogs_of_war') {
                $pm = $this->findFirst($bySlot['hero'], fn($u) => str_contains(strtolower($u['name_en']), 'paymaster'));
                if ($pm) {
                    $entries[] = $makeEntry($pm, 1, false, true);
                }
            }
            // Patrouille Maritime des Hauts Elfes (Tempête du Chaos) : 2+ Rangers Maritimes de Lothern obligatoires en Spécial
            if ($armyId === 'high_elf_sea_patrol') {
                $rangersDef = $this->findFirst($bySlot['special'], fn($u) => str_contains(strtolower($u['name_en']), 'lothern sea rangers'));
                if ($rangersDef) {
                    $entries[] = $makeEntry($rangersDef, max(5, (int)$rangersDef['min_size']), false, false);
                    $entries[] = $makeEntry($rangersDef, max(5, (int)$rangersDef['min_size']), false, false);
                }
            }

            // Ajouter un Sorcier porte-parchemins (ou Maître des Runes Nain) si budget >= 1000 pts et qu'on a encore des slots Perso
            if ($pointsLimit >= 1000 && count($entries) < $limits['max_characters']) {
                $genLd = $this->getMaxLd($entries[0] ?? null, $units);
                $supportCandidates = array_values(array_filter($bySlot['hero'], function ($u) use ($genLd, $armyId) {
                    $rn = strtolower($u['name_en']);
                    if (str_contains($rn, 'battle standard') || str_contains($rn, 'paymaster') || str_contains($rn, 'assassin')) return false;
                    // Ne jamais dépasser le Cd du Général
                    $uLd = $this->extractUnitLd($u);
                    if (!empty($u['can_be_general']) && $uLd > $genLd) return false;
                    if (in_array($armyId, ['dwarfs_2001', 'dwarfs_2006'], true)) {
                        return str_contains($rn, 'rune');
                    }
                    return !empty($u['magic']['is_wizard']);
                }));
                if (!empty($supportCandidates)) {
                    $wizDef = $supportCandidates[0];
                    $wizEntry = $makeEntry($wizDef, 1, false, false);
                    if ($style === 'magie' && !empty($wizDef['magic']['is_wizard']) && $wizDef['magic']['max_level'] > $wizDef['magic']['base_level']) {
                        $wizEntry['wizard_level'] = $wizDef['magic']['max_level'];
                    }
                    $this->addScrolls($wizEntry, $wizDef, $magicItems, $pointsLimit >= 1500 ? 2 : 1);
                    if ($budgetLeft(array_merge($entries, [$wizEntry])) >= 400) {
                        $entries[] = $wizEntry;
                    }
                }
            }
        }

        // 2. UNITÉS DE BASE OBLIGATOIRES (comptant pour le minimum V6 !)
        $corePool = array_values(array_filter($bySlot['core'], function ($u) use ($armyId, $entries) {
            if (empty($u['counts_toward_core']) || !empty($u['max_per_army'])) return false;
            $rn = strtolower($u['name_en']);
            // Exclure les unités conditionnelles (Gardes du Temple sans Slann, Longues-Barbes 2006 avant Guerriers, Kostos)
            if ($armyId === 'lizardmen' && str_contains($rn, 'temple guard')) return false;
            if ($armyId === 'dwarfs_2006' && str_contains($rn, 'longbeard')) return false;
            if ($armyId === 'orcs_and_goblins' && (str_contains($rn, "big 'un") || str_contains($rn, "big'un"))) return false;
            return true;
        }));
        if (empty($corePool)) {
            $corePool = array_values(array_filter($bySlot['core'], fn($u) => !empty($u['counts_toward_core'])));
        }
        // Trier les unités de Base selon le style
        usort($corePool, function ($a, $b) use ($style, $armyId) {
            $score = function ($u) use ($style, $armyId): int {
                $rn = strtolower($u['name_en']);
                $s = 0;
                if ($armyId === 'bretonnia' && str_contains($rn, 'knights of the realm')) $s += 80;
                if ($armyId === 'skaven' && str_contains($rn, 'clanrat') && !str_contains($rn, 'slave')) $s += 90;
                if ($armyId === 'ogre_kingdoms' && str_contains($rn, 'ogre bull')) $s += 80;
                if ($armyId === 'wood_elves' && strtolower($u['name_en']) === 'glade guard') $s += 80;
                if ($armyId === 'lizardmen' && str_contains($rn, 'temple guard')) $s -= 100;
                if ($armyId === 'dwarfs_2006' && str_contains($rn, 'warrior')) $s += 60;
                if ($armyId === 'clan_pestilens' && str_contains($rn, 'plague monks')) $s += 90;
                if ($armyId === 'cult_of_slaanesh' && str_contains($rn, 'dark elf warriors')) $s += 90;
                if ($armyId === 'slayer_army' && str_contains($rn, 'troll slayers')) $s += 90;
                if ($armyId === 'slayer_army' && str_contains($rn, 'doomseeker')) $s -= 60;
                if ($style === 'tir' && preg_match('/bow|crossbow|handgun|thunderer|quarreller|archer|skink|glade guard/i', $rn)) $s += 30;
                if ($style === 'assaut' && preg_match('/knight|silver helm|warrior|saurus|swordsmen|orc boyz|bull|dryad|chariot|winged lancer/i', $rn)) $s += 25;
                return $s;
            };
            return $score($b) <=> $score($a);
        });

        $coreNeeded = $limits['min_core'];
        if ($mode === 'border_patrol') {
            // Au moins 1 infanterie de 10+ figs (max 25) + 1 autre unité Base
            $isCheapInfantry = fn($u) => $u['variable_size'] && $u['max_size'] >= 10 && $u['model_cost'] <= 16 && !$u['is_chariot'] && !$u['is_war_machine'];
            // Ogres : seuls les Gnoblars, qui ne comptent pas comme choix de Base, fournissent les 10 figurines exigées
            $infPool = array_values(array_filter($corePool, $isCheapInfantry) ?: array_filter($bySlot['core'], $isCheapInfantry));
            $firstCore = $infPool[0] ?? $corePool[0] ?? null;
            if ($firstCore) {
                $sz = max(10, min(15, (int)$firstCore['min_size'] >= 10 ? (int)$firstCore['min_size'] : 12), (int)$firstCore['min_size']);
                $ce = $makeEntry($firstCore, $sz);
                $this->addBasicCommand($ce, $firstCore, false);
                $entries[] = $ce;
            }
            $secondCore = in_array($firstCore, $corePool, true) ? ($corePool[1] ?? $corePool[0] ?? null) : ($corePool[0] ?? null);
            if ($secondCore) {
                $sz = $secondCore['variable_size'] ? max((int)$secondCore['min_size'], min(12, (int)$secondCore['min_size'] + 2)) : 1;
                $ce2 = $makeEntry($secondCore, $sz);
                if ($budgetLeft(array_merge($entries, [$ce2])) >= 0) {
                    $entries[] = $ce2;
                }
            }
        } else {
            for ($i = 0; $i < $coreNeeded; $i++) {
                if (empty($corePool)) break;
                $u = $corePool[$i % count($corePool)];
                // Bretonnie : première unité obligatoirement Chevaliers du Royaume
                if ($armyId === 'bretonnia' && $i === 0) {
                    $kotr = $this->findFirst($corePool, fn($x) => str_contains(strtolower($x['name_en']), 'knights of the realm'));
                    if ($kotr) $u = $kotr;
                }
                $targetSize = $this->idealRegimentSize($u, $pointsLimit);
                $ce = $makeEntry($u, $targetSize);
                $isPureShooter = (bool)preg_match('/bow|archer|crossbow|handgun|thunderer|quarreller|skink|glade guard/i', strtolower($u['name_en'] ?? ''));
                $this->addBasicCommand($ce, $u, !$isPureShooter);
                $entries[] = $ce;
            }
        }

        // V8 et The Old World : grossir les unités de Base jusqu'au pourcentage minimum avant le reste
        $edition = $this->repo->getEdition($editionId);
        if ($mode === 'standard' && $this->rulesEngine !== null && $edition['schema_type'] === 'percentages') {
            $coreMinPct = (int)$edition['default_rules']['core_min_pct'];
            $coreIds = array_column($corePool, null, 'id');
            $corePoints = fn(array $entries): int => (int)$this->rulesEngine->validate($army, [
                'edition_id' => $editionId, 'mode' => $mode, 'points_limit' => $pointsLimit, 'entries' => $entries,
            ])['category_points']['core'];
            for ($step = 0; $step < 100 && $corePoints($entries) < $pointsLimit * $coreMinPct / 100; $step++) {
                foreach ($entries as $i => $e) {
                    $def = $coreIds[$e['unit_id']] ?? null;
                    if ($def && $def['variable_size'] && $e['size'] < (int)$def['max_size']) {
                        $entries[$i]['size']++;
                    }
                }
            }
        }

        // 3. UNITÉS SPÉCIALES ET RARES POUR COMPLÉTER LE BUDGET
        $specialPool = array_values(array_filter($bySlot['special'], function ($u) use ($armyId, $entries) {
            $rn = strtolower($u['name_en']);
            if ($armyId === 'empire' && str_contains($rn, 'greatsword')) {
                $hasElector = count(array_filter($entries, fn($e) => str_contains($e['unit_id'], 'elector_count'))) > 0;
                if (!$hasElector) return false;
            }
            return true;
        }));
        $rarePool = $bySlot['rare'];

        $sortByStyle = function (array &$pool) use ($style): void {
            usort($pool, function ($a, $b) use ($style): int {
                $score = function ($u) use ($style): int {
                    $rn = strtolower($u['name_en']);
                    $s = 0;
                    if ($style === 'tir' && ($u['is_war_machine'] || preg_match('/cannon|bolt|catapult|mortar|organ|jezzail|leadbelch|waywatch|trebuchet|shade/i', $rn))) $s += 50;
                    if ($style === 'assaut' && ($u['is_chariot'] || preg_match('/knight|swordmaster|black orc|ironbreaker|hammerer|grave guard|tomb guard|temple guard|kroxigor|minotaur|dragon prince|cold one|irongut|wardancer|wild rider|hydra|giant|stegadon|treeman/i', $rn))) $s += 45;
                    if ($style === 'equilibree' && !$u['max_per_army']) $s += 10;
                    return $s;
                };
                return $score($b) <=> $score($a);
            });
        };
        $sortByStyle($specialPool);
        $sortByStyle($rarePool);

        // Règles de l'édition jouée : ses pourcentages peuvent être plus stricts que le schéma V6
        $validate = fn(array $entries): array => ($this->rulesEngine ?? $this->validator)->validate($army, [
            'army_id' => $army['id'],
            'edition_id' => $editionId,
            'mode' => $mode,
            'points_limit' => $pointsLimit,
            'entries' => $entries,
        ]);

        $tryAddPool = function (array $pool, int $maxAdditions) use (&$entries, &$used01, $makeEntry, $validate, $pointsLimit, $mode, $army, $editionId): void {
            $added = 0;
            foreach ($pool as $u) {
                if ($added >= $maxAdditions) break;
                if (!empty($u['max_per_army']) && ($used01[$u['id']] ?? 0) >= (int)$u['max_per_army']) continue;
                $sz = $mode === 'border_patrol' ? (int)$u['min_size'] : $this->idealRegimentSize($u, $pointsLimit);
                $cand = $makeEntry($u, $sz);
                if ($mode === 'standard') {
                    $this->addBasicCommand($cand, $u, true);
                }
                $testEntries = array_merge($entries, [$cand]);
                $evTest = $this->validator->validate($army, [
                    'army_id' => $army['id'],
                    'edition_id' => $editionId,
                    'mode' => $mode,
                    'points_limit' => $pointsLimit,
                    'entries' => $testEntries,
                ]);
                if ($evTest['total_points'] <= $pointsLimit && count($evTest['errors']) === 0
                    && count($validate($testEntries)['errors']) <= count($validate($entries)['errors'])) {
                    $entries = $testEntries;
                    $added++;
                    if (!empty($u['max_per_army'])) {
                        $used01[$u['id']] = ($used01[$u['id']] ?? 0) + 1;
                    }
                }
            }
        };

        if ($mode === 'border_patrol') {
            $tryAddPool($specialPool, 1);
            if ($budgetLeft($entries) > 60) {
                $tryAddPool($corePool, 1);
            }
        } else {
            $tryAddPool($specialPool, min(3, (int)$limits['max_special']));
            $tryAddPool($rarePool, min(2, (int)$limits['max_rare']));
        }
        $entries = $this->fillBudget(
            $entries,
            array_column($units, null, 'id'),
            [...$corePool, ...$specialPool, ...$rarePool],
            fn(array $u): array => $makeEntry($u, $mode === 'border_patrol' ? (int)$u['min_size'] : $this->idealRegimentSize($u, $pointsLimit)),
            $validate,
            $pointsLimit,
            fn(array $u, int $size): int => min(30, 2 * $size, (int)$u['max_size'])
        );

        $styleNames = [
            'equilibree' => 'Ost Équilibré',
            'assaut' => "Force d'Assaut",
            'tir' => 'Ligne de Tir',
            'magie' => 'Cercle de Magie',
        ];
        $rosterName = ($mode === 'border_patrol' ? 'Patrouille Frontalière' : ($styleNames[$style] ?? 'Ost')) . ' — ' . $army['name'];

        $edId = $editionId !== '' ? $editionId : 'wfb_v6';
        $roster = [
            'id' => null,
            'game_system' => 'wfb',
            'edition_id' => $edId,
            'army_id' => $armyId,
            'name' => $rosterName,
            'mode' => $mode,
            'points_limit' => $pointsLimit,
            'allow_special_characters' => false,
            'chaos_general_faction' => 'mortal',
            'custom_rules' => [],
            'notes' => "Liste générée automatiquement ({$edId} — {$pointsLimit} pts).",
            'entries' => $entries,
        ];

        $eval = ($this->rulesEngine !== null)
            ? $this->rulesEngine->validate($army, $roster)
            : $this->validator->validate($army, $roster);
        return ['roster' => $roster, 'evaluation' => $eval];
    }

    /**
     * Modèles prédéfinis iconiques Warhammer Battle V6 (100 % valides).
     */
    public function getTemplates(): array
    {
        return [
            [
                'id' => 'tpl_empire_2000',
                'title' => "Ost Impérial du Reikland (2 000 pts)",
                'subtitle' => "Comte Électeur, 2 Sorciers, 3 régiments réguliers, Joueurs d'Épée, Chevaliers & 2 Grands Canons",
                'army_id' => 'empire',
                'points_limit' => 2000,
                'mode' => 'standard',
                'roster' => [
                    'army_id' => 'empire',
                    'name' => 'Ost Impérial du Reikland',
                    'mode' => 'standard',
                    'points_limit' => 2000,
                    'allow_special_characters' => false,
                    'notes' => "Formation classique Empire V6 : deux blocs d'infanterie soutenus par l'artillerie et les Chevaliers sur les flancs.",
                    'entries' => [
                        ['uid' => 't1', 'unit_id' => 'empire_elector_count', 'size' => 1, 'is_general' => true, 'options' => ['full_plate_armour', 'great_weapon'], 'mount' => 'empire_warhorse_barded', 'magic_items' => ['common_talisman_of_protection']],
                        ['uid' => 't2', 'unit_id' => 'empire_battle_wizard', 'size' => 1, 'wizard_level' => 2, 'lore' => 'Domaine du Feu', 'magic_items' => ['common_dispel_scroll_one_use_only', 'common_dispel_scroll_one_use_only']],
                        ['uid' => 't3', 'unit_id' => 'empire_captain', 'size' => 1, 'is_bsb' => true, 'options' => ['full_plate_armour'], 'mount' => 'empire_warhorse_barded'],
                        ['uid' => 't4', 'unit_id' => 'empire_swordsmen', 'size' => 24, 'command' => ['standard_bearer', 'musician', 'duelist'], 'magic_items' => ['common_war_banner']],
                        ['uid' => 't5', 'unit_id' => 'empire_spearmen', 'size' => 24, 'options' => ['shield'], 'command' => ['standard_bearer', 'musician', 'sergeant']],
                        ['uid' => 't6', 'unit_id' => 'empire_handgunners', 'size' => 12, 'command' => ['musician']],
                        ['uid' => 't7', 'unit_id' => 'empire_knights_of_the_knightly_orders', 'size' => 6, 'command' => ['standard_bearer', 'musician', 'first_knight']],
                        ['uid' => 't8', 'unit_id' => 'empire_0_1_greatswords', 'size' => 18, 'command' => ['standard_bearer', 'musician', 'count_s_champion']],
                        ['uid' => 't9', 'unit_id' => 'empire_great_cannon', 'size' => 1],
                        ['uid' => 't10', 'unit_id' => 'empire_great_cannon', 'size' => 1],
                        ['uid' => 't11', 'unit_id' => 'empire_flagellants', 'size' => 14],
                    ]
                ]
            ],
            [
                'id' => 'tpl_dwarfs_2001_2000',
                'title' => "Forteresse de Karaz-a-Karak — LA 2001 (2 000 pts)",
                'subtitle' => "Seigneur Nain, Maître des Runes, Guerriers, Arbalétriers, Brise-Fer, Marteliers, Canons & Canon Orgue",
                'army_id' => 'dwarfs_2001',
                'points_limit' => 2000,
                'mode' => 'standard',
                'roster' => [
                    'army_id' => 'dwarfs_2001',
                    'name' => 'Forteresse de Karaz-a-Karak',
                    'mode' => 'standard',
                    'points_limit' => 2000,
                    'allow_special_characters' => false,
                    'notes' => "Ligne de bataille naine 2001 (époque 2003) : 5 Dés de Dissipation, infanterie lourde et artillerie.",
                    'entries' => [
                        ['uid' => 'd1', 'unit_id' => 'dwarfs_2001_dwarf_lord', 'size' => 1, 'is_general' => true, 'options' => ['gromril_armour', 'great_weapon', 'shield']],
                        ['uid' => 'd2', 'unit_id' => 'dwarfs_2001_rune_smith', 'size' => 1, 'options' => ['gromril_armour', 'great_weapon', 'shield']],
                        ['uid' => 'd3', 'unit_id' => 'dwarfs_2001_warriors', 'size' => 20, 'options' => ['heavy_armour', 'shield'], 'command' => ['musician', 'standard_bearer', 'veteran']],
                        ['uid' => 'd4', 'unit_id' => 'dwarfs_2001_warriors', 'size' => 20, 'options' => ['heavy_armour', 'great_weapon'], 'command' => ['musician', 'standard_bearer', 'veteran']],
                        ['uid' => 'd5', 'unit_id' => 'dwarfs_2001_thunderers', 'size' => 12, 'command' => ['musician']],
                        ['uid' => 'd6', 'unit_id' => 'dwarfs_2001_ironbreakers', 'size' => 18, 'command' => ['musician', 'standard_bearer', 'ironbeard']],
                        ['uid' => 'd7', 'unit_id' => 'dwarfs_2001_0_1_hammerers', 'size' => 18, 'command' => ['musician', 'standard_bearer', 'gate_keeper']],
                        ['uid' => 'd8', 'unit_id' => 'dwarfs_2001_cannon', 'size' => 1],
                        ['uid' => 'd9', 'unit_id' => 'dwarfs_2001_stone_thrower', 'size' => 1],
                        ['uid' => 'd10', 'unit_id' => 'dwarfs_2001_organ_gun', 'size' => 1],
                    ]
                ]
            ],
            [
                'id' => 'tpl_high_elves_2000',
                'title' => "Ost d'Ulthuan — Hauts Elfes (2 000 pts)",
                'subtitle' => "Prince, 2 Mages, Heaumes d'Argent, Lanciers, Maîtres des Épées, Princes Dragons, 2 Balistes & 2 Aigles",
                'army_id' => 'high_elves',
                'points_limit' => 2000,
                'mode' => 'standard',
                'roster' => [
                    'army_id' => 'high_elves',
                    'name' => "Ost d'Ulthuan",
                    'mode' => 'standard',
                    'points_limit' => 2000,
                    'allow_special_characters' => false,
                    'notes' => "Profite de la règle V6 Hauts Elfes (+1 Spécial / +1 Rare) et des choix 2 pour 1 sur les Balistes et Grands Aigles.",
                    'entries' => [
                        ['uid' => 'h1', 'unit_id' => 'high_elves_prince', 'size' => 1, 'is_general' => true, 'options' => ['dragon_armour', 'lance', 'shield'], 'mount' => 'ithilmar_barded_elven_steed', 'magic_items' => ['common_talisman_of_protection']],
                        ['uid' => 'h2', 'unit_id' => 'high_elves_mage', 'size' => 1, 'wizard_level' => 2, 'lore' => 'Haute Magie', 'magic_items' => ['common_dispel_scroll_one_use_only', 'common_dispel_scroll_one_use_only']],
                        ['uid' => 'h3', 'unit_id' => 'high_elves_silver_helms', 'size' => 8, 'options' => ['heavy_armour', 'shield'], 'command' => ['musician', 'standard_bearer', 'champion']],
                        ['uid' => 'h4', 'unit_id' => 'high_elves_silver_helms', 'size' => 6, 'options' => ['heavy_armour', 'shield'], 'command' => ['musician']],
                        ['uid' => 'h5', 'unit_id' => 'high_elves_spearmen', 'size' => 20, 'command' => ['musician', 'standard_bearer', 'sentinel']],
                        ['uid' => 'h6', 'unit_id' => 'high_elves_0_1_swordmasters_of_hoeth', 'size' => 16, 'command' => ['musician', 'standard_bearer', 'bladelord'], 'magic_items' => ['common_war_banner']],
                        ['uid' => 'h7', 'unit_id' => 'high_elves_dragon_princes_of_caledor', 'size' => 6, 'command' => ['musician', 'standard_bearer', 'drakemaster']],
                        ['uid' => 'h8', 'unit_id' => 'high_elves_tiranoc_chariot', 'size' => 1],
                        ['uid' => 'h9', 'unit_id' => 'high_elves_repeater_bolt_thrower', 'size' => 1],
                        ['uid' => 'h10', 'unit_id' => 'high_elves_repeater_bolt_thrower', 'size' => 1],
                        ['uid' => 'h11', 'unit_id' => 'high_elves_great_eagles', 'size' => 1],
                        ['uid' => 'h12', 'unit_id' => 'high_elves_great_eagles', 'size' => 1],
                    ]
                ]
            ],
            [
                'id' => 'tpl_bretonnia_2000',
                'title' => "Croisade Bretonnienne (2 000 pts)",
                'subtitle' => "Seigneur Bretonnien, Paladin GB gratuit, Damoiselle, Fers de Lance de Chevaliers, Pégases, Graal & Trébuchet",
                'army_id' => 'bretonnia',
                'points_limit' => 2000,
                'mode' => 'standard',
                'roster' => [
                    'army_id' => 'bretonnia',
                    'name' => 'Croisade de Couronne',
                    'mode' => 'standard',
                    'points_limit' => 2000,
                    'allow_special_characters' => false,
                    'notes' => "Fers de Lance de 6 à 9 chevaliers soutenus par les Chevaliers Pégases et le Trébuchet.",
                    'entries' => [
                        ['uid' => 'b1', 'unit_id' => 'bretonnia_bretonnian_lord', 'size' => 1, 'is_general' => true, 'options' => ['shield', 'lance_with_knight_vow_or_grail_vow'], 'mount' => 'bretonnian_warhorse', 'magic_items' => ['common_sword_of_might']],
                        ['uid' => 'b2', 'unit_id' => 'bretonnia_paladin_battle_standard_bearer', 'size' => 1, 'is_bsb' => true, 'mount' => 'bretonnian_warhorse', 'magic_items' => ['common_war_banner']],
                        ['uid' => 'b3', 'unit_id' => 'bretonnia_damsel_of_the_lady', 'size' => 1, 'wizard_level' => 2, 'lore' => 'Domaine de la Vie', 'mount' => 'bretonnian_warhorse', 'magic_items' => ['common_dispel_scroll_one_use_only', 'common_dispel_scroll_one_use_only']],
                        ['uid' => 'b4', 'unit_id' => 'bretonnia_knights_of_the_realm', 'size' => 9, 'command' => ['musician', 'standard_bearer', 'gallant']],
                        ['uid' => 'b5', 'unit_id' => 'bretonnia_knights_of_the_realm', 'size' => 6, 'command' => ['musician', 'standard_bearer', 'gallant']],
                        ['uid' => 'b6', 'unit_id' => 'bretonnia_knight_errant', 'size' => 6, 'command' => ['musician', 'standard_bearer', 'cavalier']],
                        ['uid' => 'b7', 'unit_id' => 'bretonnia_peasant_bowmen', 'size' => 12, 'command' => ['musician']],
                        ['uid' => 'b8', 'unit_id' => 'bretonnia_pegasus_knights', 'size' => 3, 'command' => ['musician', 'gallant']],
                        ['uid' => 'b9', 'unit_id' => 'bretonnia_questing_knights', 'size' => 6, 'command' => ['musician', 'standard_bearer', 'paragon']],
                        ['uid' => 'b10', 'unit_id' => 'bretonnia_grail_knights', 'size' => 6, 'command' => ['musician', 'standard_bearer']],
                        ['uid' => 'b11', 'unit_id' => 'bretonnia_field_trebuchet', 'size' => 1],
                    ]
                ]
            ],
            [
                'id' => 'tpl_tomb_kings_2000',
                'title' => "Légion de Khemri — Rois des Tombes (2 000 pts)",
                'subtitle' => "Roi des Tombes, 2 Prêtres Liches, Squelettes, Chars, Gardiens des Tombes, Ushabtis, Scorpion & Catapulte",
                'army_id' => 'tomb_kings',
                'points_limit' => 2000,
                'mode' => 'standard',
                'roster' => [
                    'army_id' => 'tomb_kings',
                    'name' => 'Légion Royale de Khemri',
                    'mode' => 'standard',
                    'points_limit' => 2000,
                    'allow_special_characters' => false,
                    'notes' => "Respecte les règles Khemri V6 (Roi Général + Prêtres Liches Hiérophante, Incantations automatiques).",
                    'entries' => [
                        ['uid' => 'k1', 'unit_id' => 'tomb_kings_tomb_king', 'size' => 1, 'is_general' => true, 'options' => ['light_armour', 'great_weapon'], 'mount' => 'chariot'],
                        ['uid' => 'k2', 'unit_id' => 'tomb_kings_liche_priest', 'size' => 1, 'wizard_level' => 1, 'lore' => 'Incantations de Nehekhara', 'magic_items' => ['common_dispel_scroll_one_use_only']],
                        ['uid' => 'k3', 'unit_id' => 'tomb_kings_liche_priest', 'size' => 1, 'wizard_level' => 1, 'lore' => 'Incantations de Nehekhara'],
                        ['uid' => 'k4', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 20, 'command' => ['musician', 'standard_bearer']],
                        ['uid' => 'k5', 'unit_id' => 'tomb_kings_skeleton_warriors', 'size' => 16],
                        ['uid' => 'k6', 'unit_id' => 'tomb_kings_chariots', 'size' => 4, 'command' => ['musician', 'standard_bearer']],
                        ['uid' => 'k7', 'unit_id' => 'tomb_kings_tomb_guard', 'size' => 18, 'command' => ['musician', 'standard_bearer', 'tomb_captain'], 'magic_items' => ['common_war_banner']],
                        ['uid' => 'k8', 'unit_id' => 'tomb_kings_ushabti', 'size' => 4],
                        ['uid' => 'k9', 'unit_id' => 'tomb_kings_tomb_scorpion', 'size' => 1],
                        ['uid' => 'k10', 'unit_id' => 'tomb_kings_screaming_skull_catapult', 'size' => 1],
                        ['uid' => 'k11', 'unit_id' => 'tomb_kings_bone_giant', 'size' => 1],
                    ]
                ]
            ],
            [
                'id' => 'tpl_border_patrol_500',
                'title' => "Patrouille Frontalière Impériale (500 pts)",
                'subtitle' => "Format officiel Recueil 2003/2004 : 1 Capitaine, Épéistes, Arquebusiers & Grand Canon",
                'army_id' => 'empire',
                'points_limit' => 500,
                'mode' => 'border_patrol',
                'roster' => [
                    'army_id' => 'empire',
                    'name' => 'Patrouille de la Reik',
                    'mode' => 'border_patrol',
                    'points_limit' => 500,
                    'allow_special_characters' => false,
                    'notes' => "Conforme à 100 % aux restrictions de Patrouille Frontalière (1 Héros ≤ 125 pts, 10+ infanterie, max 1 machine).",
                    'entries' => [
                        ['uid' => 'p1', 'unit_id' => 'empire_captain', 'size' => 1, 'is_general' => true, 'options' => ['full_plate_armour', 'great_weapon']],
                        ['uid' => 'p2', 'unit_id' => 'empire_swordsmen', 'size' => 20, 'command' => ['musician', 'standard_bearer', 'duelist']],
                        ['uid' => 'p3', 'unit_id' => 'empire_handgunners', 'size' => 10, 'command' => ['musician']],
                        ['uid' => 'p4', 'unit_id' => 'empire_great_cannon', 'size' => 1],
                    ]
                ]
            ],
        ];
    }

    private function idealRegimentSize(array $u, int $pointsLimit): int
    {
        if (!$u['variable_size']) return 1;
        $min = max(1, (int)$u['min_size']);
        $max = max($min, (int)$u['max_size']);
        $mc = (int)$u['model_cost'];
        if ($mc <= 8) return min($max, max($min, $pointsLimit >= 1500 ? 20 : 15));
        if ($mc <= 14) return min($max, max($min, $pointsLimit >= 1500 ? 15 : 12));
        if ($mc <= 28) return min($max, max($min, 6));
        return min($max, max($min, 3));
    }

    private function addBasicCommand(array &$entry, array $def, bool $includeStandard): void
    {
        foreach ($def['command_group'] ?? [] as $cmd) {
            $nl = mb_strtolower(($cmd['name_en'] ?? '') . ' ' . $cmd['name'], 'UTF-8');
            if (!empty($cmd['included'])) {
                $entry['command'][] = $cmd['id'];
            } elseif (str_contains($nl, 'musician') || str_contains($nl, 'musicien')) {
                $entry['command'][] = $cmd['id'];
            } elseif ($includeStandard && (str_contains($nl, 'standard') || str_contains($nl, 'étendard'))) {
                $entry['command'][] = $cmd['id'];
            }
        }
        $entry['command'] = array_values(array_unique($entry['command']));
    }

    private function equipCharacter(array &$entry, array $def, array $magicItems, array &$usedUniqueItems, bool $preferMagic, int $pointsLimit): void
    {
        // Option armure + arme de base pour les combattants
        if (empty($def['magic']['is_wizard'])) {
            foreach ($def['option_groups'] ?? [] as $grp) {
                $gn = strtolower($grp['name']);
                if (str_contains($gn, 'armure')) {
                    // Prendre la meilleure armure abordable
                    $sorted = $grp['options'];
                    usort($sorted, fn($a, $b) => $b['cost'] <=> $a['cost']);
                    foreach ($sorted as $o) {
                        if ($o['cost'] <= 15 && !str_contains(strtolower($o['name_en']), 'shield')) {
                            $entry['options'][] = $o['id'];
                            break;
                        }
                    }
                } elseif (str_contains($gn, 'arme') && !str_contains($gn, 'tir')) {
                    foreach ($grp['options'] as $o) {
                        if (str_contains(strtolower($o['name_en']), 'great weapon') || str_contains(strtolower($o['name_en']), 'great axe')) {
                            $entry['options'][] = $o['id'];
                            break;
                        }
                    }
                }
            }
            if (in_array('talismans', $def['allowed_magic_categories'] ?? [], true) && isset($magicItems['common_talisman_of_protection']) && empty($usedUniqueItems['common_talisman_of_protection'])) {
                $entry['magic_items'][] = 'common_talisman_of_protection';
                $usedUniqueItems['common_talisman_of_protection'] = true;
            }
        } else {
            if ($preferMagic && $def['magic']['max_level'] > $def['magic']['base_level']) {
                $entry['wizard_level'] = $def['magic']['max_level'];
            }
            $this->addScrolls($entry, $def, $magicItems, 1);
        }
    }

    private function addScrolls(array &$entry, array $def, array $magicItems, int $count): void
    {
        if (!in_array('arcane', $def['allowed_magic_categories'] ?? [], true)) return;
        $scrollId = 'common_dispel_scroll_one_use_only';
        if (!isset($magicItems[$scrollId])) return;
        $allowance = (int)($def['magic_allowance'] ?? 50);
        $spent = 0;
        for ($i = 0; $i < $count; $i++) {
            if ($spent + 25 <= $allowance) {
                $entry['magic_items'][] = $scrollId;
                $spent += 25;
            }
        }
    }

    private function findFirst(array $list, callable $pred): ?array
    {
        foreach ($list as $item) {
            if ($pred($item)) return $item;
        }
        return null;
    }

    private function extractUnitLd(array $u): int
    {
        $max = 0;
        foreach ($u['profiles'] ?? [] as $p) {
            $v = (int)preg_replace('/[^0-9]/', '', (string)($p['Cd'] ?? '0'));
            if ($v > $max) $max = $v;
        }
        return $max;
    }

    private function generate40k(array $army, int $pointsLimit, string $style, string $mode, string $editionId): array
    {
        $edId = $editionId !== '' ? $editionId : 'w40k_v10';
        $isPatrol = ($mode === 'patrol_40k');
        $pointsLimit = $isPatrol ? max(300, min(1000, $pointsLimit)) : max(500, min(6000, $pointsLimit));

        $catalogId = $this->repo->catalogEditionId($edId);
        $units = array_values(array_filter($army['units'] ?? [], fn($u) => empty($u['is_special_character']) && CostCalculator::unitInEdition($u, $catalogId, $edId)));
        $units = array_map(fn($u) => CostCalculator::unitForEdition($u, $catalogId, $edId), $units);
        $bySlot = ['hq' => [], 'troops' => [], 'elites' => [], 'fast_attack' => [], 'heavy_support' => [], 'transport' => []];
        foreach ($units as $u) {
            if (isset($bySlot[$u['slot']])) {
                $bySlot[$u['slot']][] = $u;
            }
        }
        $lores = $this->repo->getLoresForArmy($army);
        $defaultLore = $lores[0]['name'] ?? '';
        $magicItems = array_values(array_filter(
            $this->repo->getMagicItemsForArmy($army),
            fn($it) => !in_array($edId, $it['absent_editions'] ?? [], true)
        ));

        $entries = [];
        $seq = 1;
        $unitCounts = [];

        $makeEntry = function (array $u, bool $isWarlord = false) use (&$seq, $defaultLore): array {
            $includedCmds = array_values(array_map(
                fn($c) => $c['id'],
                array_filter($u['command_group'] ?? [], fn($c) => !empty($c['included']))
            ));
            return [
                'uid' => 'gen40k_' . ($seq++),
                'unit_id' => $u['id'],
                'custom_name' => '',
                'size' => $u['variable_size'] ? max(1, (int)$u['min_size']) : max(1, (int)($u['min_size'] ?? 1)),
                'options' => [],
                'command' => $includedCmds,
                'mount' => null,
                'wizard_level' => !empty($u['magic']['is_wizard']) ? (int)$u['magic']['base_level'] : 0,
                'lore' => !empty($u['magic']['is_wizard']) ? $defaultLore : '',
                'is_general' => $isWarlord,
                'is_bsb' => false,
                'magic_items' => [],
            ];
        };

        $validate = function (array $cur) use ($army, $pointsLimit, $mode, $edId): array {
            $payload = [
                'game_system' => 'w40k',
                'edition_id' => $edId,
                'army_id' => $army['id'],
                'name' => "Force {$army['name']}",
                'mode' => $mode,
                'points_limit' => $pointsLimit,
                'allow_special_characters' => false,
                'entries' => $cur,
            ];
            if ($this->rulesEngine !== null) {
                return $this->rulesEngine->validate($army, $payload);
            }
            return $this->validator->validate($army, $payload);
        };

        // Les minimums et maximums viennent de l'édition et du mode (détachement, incursion...)
        $limits = $validate([])['limits'];
        $isFoc = $limits['schema_type'] === 'foc_40k';
        $battlelineCopies = $isFoc ? $limits['max_troops'] : $limits['max_battleline_copies'];
        $minOf = fn(string $slot): int => $isFoc ? (int)($limits["min_{$slot}"] ?? 0) : 0;

        $tryAdd = function (array $u, bool $isWarlord = false) use (&$entries, &$unitCounts, $makeEntry, $validate, $pointsLimit, $limits, $battlelineCopies): bool {
            $maxCopies = in_array($u['slot'], ['troops', 'transport'], true) ? $battlelineCopies : $limits['max_datasheet_copies'];
            if (($unitCounts[$u['id']] ?? 0) >= $maxCopies) {
                return false;
            }
            $candidate = $entries;
            $candidate[] = $makeEntry($u, $isWarlord);
            $ev = $validate($candidate);
            if ($ev['total_points'] <= $pointsLimit) {
                $entries = $candidate;
                $unitCounts[$u['id']] = ($unitCounts[$u['id']] ?? 0) + 1;
                return true;
            }
            return false;
        };

        // 1. 1 QG Seigneur de Guerre
        if (!empty($bySlot['hq'])) {
            $hqList = $bySlot['hq'];
            usort($hqList, fn($a, $b) => ($a['base_cost'] <=> $b['base_cost']));
            $pick = ($style === 'magie')
                ? ($this->findFirst($hqList, fn($u) => !empty($u['magic']['is_wizard'])) ?? $hqList[0])
                : $hqList[0];
            $tryAdd($pick, true);
            // Ajouter 1 Amélioration si budget dispo
            if (!empty($entries) && !empty($magicItems) && $limits['schema_type'] === 'v10_40k') {
                $test = $entries;
                $test[0]['magic_items'][] = $magicItems[0]['id'];
                if ($validate($test)['total_points'] <= $pointsLimit) {
                    $entries = $test;
                }
            }
        }

        // 2. Choix obligatoires du schéma, puis Troupes (2 en standard, 1 en patrouille)
        $slotAdded = ['hq' => 1, 'troops' => 0, 'elites' => 0, 'fast_attack' => 0, 'heavy_support' => 0, 'transport' => 0];
        foreach (['hq', 'elites', 'fast_attack', 'heavy_support'] as $sk) {
            $cheapest = $bySlot[$sk];
            $minCost = fn(array $u): int => $u['base_cost'] + $u['model_cost'] * $u['min_size'];
            usort($cheapest, fn($a, $b) => $minCost($a) <=> $minCost($b));
            // Rien de deux fois plus cher que le minimum : une Brigade n'aurait plus de quoi payer ses autres choix
            $cheapest = array_values(array_filter($cheapest, fn($u) => $minCost($u) <= 2 * $minCost($cheapest[0])));
            for ($i = $slotAdded[$sk]; $i < $minOf($sk) && $cheapest !== []; $i++) {
                $slotAdded[$sk] += $tryAdd($cheapest[$i % count($cheapest)]) ? 1 : 0;
            }
        }
        $minTroops = $isPatrol ? 1 : ($isFoc ? $minOf('troops') : 2);
        if (!empty($bySlot['troops'])) {
            for ($i = 0; $i < $minTroops; $i++) {
                $t = $bySlot['troops'][$i % count($bySlot['troops'])];
                $slotAdded['troops'] += $tryAdd($t, false) ? 1 : 0;
            }
        }

        // 3. Remplir selon le style jusqu'au budget
        $orderByStyle = match ($style) {
            'assaut' => ['elites', 'fast_attack', 'troops', 'transport', 'heavy_support', 'hq'],
            'tir' => ['heavy_support', 'elites', 'troops', 'fast_attack', 'transport', 'hq'],
            'magie' => ['hq', 'elites', 'troops', 'heavy_support', 'fast_attack'],
            default => ['elites', 'heavy_support', 'fast_attack', 'troops', 'transport', 'hq'],
        };

        $maxPerSlot = $isPatrol
            ? ['hq' => 1, 'troops' => 3, 'elites' => 1, 'fast_attack' => 0, 'heavy_support' => 0, 'transport' => 1]
            : ['hq' => 2, 'troops' => 5, 'elites' => 3, 'fast_attack' => 3, 'heavy_support' => 3, 'transport' => 2];

        if ($isFoc && !$isPatrol) {
            foreach (['hq', 'troops', 'elites', 'fast_attack', 'heavy_support'] as $sk) {
                $maxPerSlot[$sk] = max($minOf($sk), min($maxPerSlot[$sk], $limits["max_{$sk}"]));
            }
        }

        for ($round = 0; $round < 8; $round++) {
            $progress = false;
            foreach ($orderByStyle as $sk) {
                if (empty($bySlot[$sk]) || ($slotAdded[$sk] ?? 0) >= ($maxPerSlot[$sk] ?? 3)) {
                    continue;
                }
                if ($isPatrol && in_array($sk, ['elites', 'fast_attack', 'heavy_support'], true) && ($slotAdded['elites'] + $slotAdded['fast_attack'] + $slotAdded['heavy_support']) >= 1) {
                    continue;
                }
                $u = $bySlot[$sk][$round % count($bySlot[$sk])];
                if ($tryAdd($u, false)) {
                    $slotAdded[$sk] = ($slotAdded[$sk] ?? 0) + 1;
                    $progress = true;
                }
            }
            if (!$progress) {
                break;
            }
        }

        $entries = $this->fillBudget(
            $entries,
            array_column($units, null, 'id'),
            [...$bySlot['troops'], ...$bySlot['heavy_support'], ...$bySlot['elites'], ...$bySlot['fast_attack'], ...$bySlot['transport']],
            fn(array $u): array => $makeEntry($u),
            $validate,
            $pointsLimit,
            fn(array $u, int $size): int => (int)$u['max_size']
        );

        // Éditions à pourcentages (V2) : grossir les escouades tant que le minimum n'est pas atteint
        $unitsById = array_column($units, null, 'id');
        for ($step = 0; $limits['schema_type'] === 'bands' && $step < 30 && !$validate($entries)['valid']; $step++) {
            foreach ($entries as $i => $e) {
                $u = $unitsById[$e['unit_id']];
                if (in_array($u['slot'], ['troops', 'elites', 'fast_attack'], true) && $u['variable_size'] && $e['size'] < (int)$u['max_size']) {
                    $test = $entries;
                    $test[$i]['size']++;
                    if ($validate($test)['total_points'] <= $pointsLimit) {
                        $entries = $test;
                    }
                }
            }
        }

        $styleLabels = ['equilibree' => 'Équilibrée', 'assaut' => 'Assaut', 'tir' => 'Appui-Feu', 'magie' => 'Psychique'];
        $roster = [
            'id' => null,
            'game_system' => 'w40k',
            'edition_id' => $edId,
            'army_id' => $army['id'],
            'name' => "Force {$army['name']} (" . ($styleLabels[$style] ?? 'Auto') . ")",
            'mode' => $mode,
            'points_limit' => $pointsLimit,
            'allow_special_characters' => false,
            'custom_rules' => [],
            'notes' => "Liste générée automatiquement ({$edId}).",
            'entries' => $entries,
        ];
        $evaluation = $validate($entries);
        return ['roster' => $roster, 'evaluation' => $evaluation];
    }

    /**
     * Dépense les points restants : grossit les unités, puis en ajoute, sans jamais créer d'erreur de règles.
     *
     * @param array $pool unités qu'on peut ajouter, dans l'ordre de préférence
     * @param callable(array): array $newEntry
     * @param callable(array): array $validate
     * @param callable(array, int): int $maxSize effectif à ne pas dépasser, selon l'unité et son effectif de départ
     */
    private function fillBudget(array $entries, array $unitsById, array $pool, callable $newEntry, callable $validate, int $pointsLimit, callable $maxSize): array
    {
        $current = $validate($entries);
        $try = function (array $candidate) use (&$entries, &$current, $validate, $pointsLimit): bool {
            $ev = $validate($candidate);
            if ($ev['total_points'] > $pointsLimit || $ev['total_points'] <= $current['total_points'] || count($ev['errors']) > count($current['errors'])) {
                return false;
            }
            [$entries, $current] = [$candidate, $ev];
            return true;
        };
        $done = function () use (&$current, $pointsLimit): bool {
            return $current['errors'] === [] && $current['total_points'] >= $pointsLimit * 0.97;
        };
        $caps = [];
        $next = 0;
        for ($added = true; $added && !$done();) {
            for ($grown = true; $grown && !$done();) {
                $grown = false;
                foreach (array_keys($entries) as $i) {
                    $u = $unitsById[$entries[$i]['unit_id']] ?? null;
                    if ($u === null || empty($u['variable_size'])) {
                        continue;
                    }
                    $caps[$i] ??= $maxSize($u, (int)$entries[$i]['size']);
                    if ($entries[$i]['size'] >= $caps[$i]) {
                        continue;
                    }
                    $candidate = $entries;
                    // Coût par palier (40K V10) : une escouade incomplète paierait déjà l'effectif complet
                    $candidate[$i]['size'] = empty($u['cost_tiers']) ? $entries[$i]['size'] + 1 : $caps[$i];
                    if ($try($candidate)) {
                        $grown = true;
                    } else {
                        $caps[$i] = $entries[$i]['size'];
                    }
                }
            }
            $added = false;
            for ($k = 0; $k < count($pool) && !$added && !$done(); $k++) {
                $added = $try([...$entries, $newEntry($pool[$next++ % count($pool)])]);
            }
        }
        return $entries;
    }

    private function getMaxLd(?array $entry, array $units): int
    {
        if (!$entry) return 0;
        foreach ($units as $u) {
            if ($u['id'] === $entry['unit_id']) {
                return $this->extractUnitLd($u);
            }
        }
        return 0;
    }
}
