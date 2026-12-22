<?php
declare(strict_types=1);

namespace WarCreator;

class RulesEngine
{
    private Repository $repo;
    private CostCalculator $calculator;
    private V6Validator $v6Validator;

    public function __construct(Repository $repo, CostCalculator $calculator, V6Validator $v6Validator)
    {
        $this->repo = $repo;
        $this->calculator = $calculator;
        $this->v6Validator = $v6Validator;
    }

    public function resolveEditionId(array $army, array $roster): string
    {
        $armySys = (string)($army['game_system'] ?? 'wfb');
        $requested = (string)($roster['edition_id'] ?? '');
        if ($requested !== '') {
            $ed = $this->repo->getEdition($requested);
            if (($ed['game_system'] ?? 'wfb') === $armySys) {
                return (string)$ed['id'];
            }
        }
        return ($armySys === 'w40k') ? 'w40k_v10' : 'wfb_v6';
    }

    public function mergeRules(array $edition, array $roster): array
    {
        $defaults = is_array($edition['default_rules'] ?? null) ? $edition['default_rules'] : [];
        $defaults = array_merge($defaults, $edition['mode_rules'][(string)($roster['mode'] ?? 'standard')] ?? []);
        $custom = is_array($roster['custom_rules'] ?? null) ? $roster['custom_rules'] : [];
        $merged = $defaults;
        foreach ($custom as $k => $v) {
            if (!array_key_exists($k, $defaults)) {
                continue;
            }
            if (is_bool($defaults[$k])) {
                $merged[$k] = (bool)$v;
            } elseif (is_int($defaults[$k])) {
                $merged[$k] = max(0, min(100, (int)$v));
            } elseif (is_string($defaults[$k])) {
                $merged[$k] = (string)$v;
            }
        }
        return $merged;
    }

    public function validate(array $army, array $roster): array
    {
        $res = $this->validateEdition($army, $roster);
        $edition = $this->repo->getEdition($res['edition_id']);
        $res['catalog_notice'] = $this->catalogNotice($edition, $res['entries'] ?? []);
        if (in_array($army['id'], $edition['absent_armies'] ?? [], true)) {
            $res['catalog_notice'] .= " Cette armée n'avait pas encore de livre dans cette édition.";
        }
        return $res;
    }

    /** Dit d'où viennent les points de la liste quand le site n'a pas tout le livre de l'édition jouée. */
    private function catalogNotice(array $edition, array $entries): string
    {
        $notice = (string)($edition['catalog_notice'] ?? '');
        $namesFrom = fn(string $source): array => array_values(array_unique(array_column(
            array_filter($entries, fn($e) => ($e['points_source'] ?? '') === $source && empty($e['costs']['is_custom'])),
            'name'
        )));
        $borrowed = $namesFrom('borrowed');
        // Avis général si tout est emprunté, ou si le catalogue du site est justement celui de cette édition
        if ($notice === '' || $entries === [] || ($borrowed !== [] && (empty($edition['has_own_points']) || empty($edition['catalog'])))) {
            return $notice;
        }
        $listed = fn(array $names): string => implode(', ', array_slice($names, 0, 6))
            . (count($names) > 6 ? ' et ' . (count($names) - 6) . ' autres' : '');
        $parts = [];
        if ($borrowed !== []) {
            $catalog = $this->repo->getEdition((string)($edition['catalog'] ?? $edition['id']))['name'];
            $parts[] = "Points et profils empruntés à {$catalog} pour : {$listed($borrowed)}. Vérifiez-les dans votre livre.";
        }
        if (($single = $namesFrom('single')) !== []) {
            $parts[] = "Points trouvés dans une seule source pour : {$listed($single)}.";
        }
        $hasItems = array_filter($entries, fn($e) => ($e['costs']['magic_items'] ?? 0) > 0 && empty($e['costs']['is_custom']));
        if (($edition['game_system'] ?? '') === 'wfb' && ($edition['catalog'] ?? $edition['id']) !== $edition['id'] && $hasItems !== []) {
            $parts[] = 'Objets magiques : prix de la V6.';
        }
        return implode(' ', $parts);
    }

    private function validateEdition(array $army, array $roster): array
    {
        $gameSystem = (string)($army['game_system'] ?? 'wfb');
        $editionId = $this->resolveEditionId($army, $roster);
        $edition = $this->repo->getEdition($editionId);
        $rules = $this->mergeRules($edition, $roster);
        $mode = (string)($roster['mode'] ?? 'standard');
        $customOverrides = is_array($roster['custom_rules'] ?? null) ? $roster['custom_rules'] : [];
        $hasOverrides = !empty($customOverrides);

        // Cas 1 : Warhammer Battle V6 officiel (sans dérogation de schéma ni mode narratif)
        if ($gameSystem === 'wfb' && $editionId === 'wfb_v6' && $mode !== 'narrative' && !$hasOverrides) {
            $res = $this->v6Validator->validate($army, $roster);
            return $this->enrichResult($res, $gameSystem, $edition, $rules, $hasOverrides);
        }

        // Cas 2 : Warhammer Battle V6/V7 en schéma par choix avec règles adaptées / personnalisées
        if ($gameSystem === 'wfb' && ($rules['schema_type'] ?? 'slots') === 'slots' && $mode !== 'narrative') {
            return $this->validateWfbSlotsEdition($army, $roster, $edition, $rules, $hasOverrides);
        }

        // Cas 3 : Warhammer Battle V1 à V5 (catégories), V8 / The Old World (pourcentages) ou mode narratif WFB
        if ($gameSystem === 'wfb') {
            return $this->validateWfbPercentages($army, $roster, $edition, $rules, $hasOverrides);
        }

        // Cas 4 : Warhammer 40,000 (catégories, FOC, V10/V11 ou Narratif)
        return $this->validate40k($army, $roster, $edition, $rules, $hasOverrides);
    }

    private function validateWfbSlotsEdition(array $army, array $roster, array $edition, array $rules, bool $hasOverrides): array
    {
        $res = $this->v6Validator->validate($army, $roster);
        $errors = $res['errors'] ?? [];
        $warnings = $res['warnings'] ?? [];
        $limits = $res['limits'] ?? [];
        $editionId = (string)$edition['id'];

        // Ajustements de règles personnalisables / V7
        if (!empty($rules['allow_lords_under_2000']) && ($limits['max_lords'] ?? 0) === 0 && ($roster['mode'] ?? 'standard') === 'standard') {
            $limits['max_lords'] = 1;
            $errors = array_values(array_filter($errors, fn($e) => !str_contains($e, 'Seigneurs interdits en dessous de 2 000 pts')));
            if (($res['slots']['lords'] ?? 0) > 1) {
                $errors[] = "Trop de Seigneurs : {$res['slots']['lords']} / 1 maximum.";
            }
        }
        if (empty($rules['strict_general_ld'])) {
            $errors = array_values(array_filter($errors, fn($e) => !str_contains($e, 'Commandement supérieur')));
        }
        if (!empty($rules['allow_bsb_magic_items_with_banner'])) {
            $errors = array_values(array_filter($errors, fn($e) => !str_contains($e, 'ne peut donc porter aucun autre objet magique')));
        }
        if (empty($rules['enforce_unique_magic_items'])) {
            $errors = array_values(array_filter($errors, fn($e) => !str_contains($e, 'Objet magique unique')));
        }
        if (empty($rules['enforce_0_1_limits'])) {
            $errors = array_values(array_filter($errors, fn($e) => !str_contains($e, 'limite 0–') && !str_contains($e, 'limite 0-')));
        }

        if ($editionId === 'wfb_v7') {
            $limits['label'] = str_replace('V6', 'V7', (string)($limits['label'] ?? 'Format Standard V7')) . ' • Rangs de ' . (int)($rules['rank_width'] ?? 5);
            if (($res['entry_count'] ?? 0) > 0) {
                $warnings[] = "Règle V7 active : bonus de rang par " . (int)($rules['rank_width'] ?? 5) . " figurines de front ; chaque sorcier utilise ses propres Dés de Pouvoir (+2 dés de réserve).";
            }
        }

        $res['errors'] = array_values(array_unique($errors));
        $res['warnings'] = array_values(array_unique($warnings));
        $res['limits'] = $limits;
        $res['valid'] = (($res['entry_count'] ?? 0) > 0) && count($res['errors']) === 0;

        return $this->enrichResult($res, 'wfb', $edition, $rules, $hasOverrides);
    }

    private function validateWfbPercentages(array $army, array $roster, array $edition, array $rules, bool $hasOverrides): array
    {
        $eval = $this->calculator->evaluate($army, $roster);
        $mode = (string)($roster['mode'] ?? 'standard');
        $pointsLimit = max(100, (int)($roster['points_limit'] ?? ($edition['default_points'] ?? 2000)));
        $allowSpecialChars = !empty($roster['allow_special_characters']);

        $entries = $eval['entries'];
        $catPts = $eval['category_points'];
        $totalPoints = $eval['total_points'];
        $errors = [];
        $warnings = [];

        $lordMaxPct = (int)($rules['lord_max_pct'] ?? 25);
        $heroMaxPct = (int)($rules['hero_max_pct'] ?? 25);
        $charsMaxPct = (int)($rules['chars_max_pct'] ?? 50);
        $coreMinPct = (int)($rules['core_min_pct'] ?? 25);
        $specialMaxPct = (int)($rules['special_max_pct'] ?? 50);
        $rareMaxPct = (int)($rules['rare_max_pct'] ?? 25);
        $mercMaxPct = (int)($rules['mercenaries_max_pct'] ?? 20);
        $isBands = ($rules['schema_type'] ?? '') === 'bands';
        $separateLordHero = !empty($rules['separate_lord_hero_pct']);

        $lordPts = (int)($catPts['lord'] ?? 0);
        $heroPts = (int)($catPts['hero'] ?? 0);
        $charsPts = $lordPts + $heroPts;
        $corePts = (int)($catPts['core'] ?? 0);
        $specialPts = (int)($catPts['special'] ?? 0);
        $rarePts = (int)($catPts['rare'] ?? 0);
        $mercPts = (int)($catPts['mercenaries'] ?? 0);

        $pct = fn(int $p): float => round(($p / max(1, $pointsLimit)) * 100, 1);
        $maxPts = fn(int $percent): int => (int)floor($pointsLimit * ($percent / 100));
        $minPts = fn(int $percent): int => (int)ceil($pointsLimit * ($percent / 100));

        $limits = [
            'mode' => $mode,
            'schema_type' => ($mode === 'narrative') ? 'narrative' : ($isBands ? 'bands' : 'percentages'),
            'label' => ($mode === 'narrative')
                ? ($edition['name'] . ' — Jeu Libre / Narratif')
                : ($edition['name'] . ($isBands && empty($edition['bands']) ? ' — Limite de points (' : ' — Schéma en pourcentages (') . number_format($pointsLimit, 0, ',', ' ') . ' pts)'),
            'points_limit' => $pointsLimit,
            'separate_lord_hero_pct' => $separateLordHero,
            'lord_max_pct' => $lordMaxPct,
            'hero_max_pct' => $heroMaxPct,
            'chars_max_pct' => $charsMaxPct,
            'core_min_pct' => $coreMinPct,
            'special_max_pct' => $specialMaxPct,
            'rare_max_pct' => $rareMaxPct,
            'mercenaries_max_pct' => $mercMaxPct,
            'bands' => $isBands ? $this->evaluateBands($edition, $entries, $pointsLimit) : [],
            // Compatibilité champs classiques
            'max_characters' => 99,
            'max_lords' => 99,
            'min_core' => 1,
            'max_special' => 99,
            'max_rare' => 99,
        ];

        if ($totalPoints > $pointsLimit) {
            $diff = $totalPoints - $pointsLimit;
            $errors[] = "Limite de points dépassée : {$totalPoints} / {$pointsLimit} pts (+{$diff} pts en trop).";
        }

        if (count($entries) === 0) {
            $warnings[] = "L'armée est vide. Ajoutez un Général et des unités depuis le catalogue à gauche.";
            return $this->finalizeCustomResult(false, $errors, $warnings, $limits, $eval, 'wfb', $edition, $rules, $hasOverrides);
        }

        if ($mode !== 'narrative' && $isBands) {
            $errors = array_merge($errors, $this->bandErrors($limits['bands'], $edition));
        } elseif ($mode !== 'narrative') {
            if ($separateLordHero) {
                if ($lordPts > $maxPts($lordMaxPct)) {
                    $errors[] = "Seigneurs ({$edition['name']}) : {$lordPts} pts ({$pct($lordPts)} %) dépassent le maximum de {$lordMaxPct} % ({$maxPts($lordMaxPct)} pts).";
                }
                if ($heroPts > $maxPts($heroMaxPct)) {
                    $errors[] = "Héros ({$edition['name']}) : {$heroPts} pts ({$pct($heroPts)} %) dépassent le maximum de {$heroMaxPct} % ({$maxPts($heroMaxPct)} pts).";
                }
            } else {
                if ($charsPts > $maxPts($charsMaxPct)) {
                    $errors[] = "Personnages ({$edition['name']}) : {$charsPts} pts ({$pct($charsPts)} %) dépassent le maximum de {$charsMaxPct} % ({$maxPts($charsMaxPct)} pts).";
                }
            }

            if ($corePts < $minPts($coreMinPct)) {
                $errors[] = "Unités de Base ({$edition['name']}) : {$corePts} pts ({$pct($corePts)} %) sous le minimum requis de {$coreMinPct} % ({$minPts($coreMinPct)} pts).";
            }
            if ($specialPts > $maxPts($specialMaxPct)) {
                $errors[] = "Unités Spéciales ({$edition['name']}) : {$specialPts} pts ({$pct($specialPts)} %) dépassent le maximum de {$specialMaxPct} % ({$maxPts($specialMaxPct)} pts).";
            }
            if ($rarePts > $maxPts($rareMaxPct)) {
                $errors[] = "Unités Rares ({$edition['name']}) : {$rarePts} pts ({$pct($rarePts)} %) dépassent le maximum de {$rareMaxPct} % ({$maxPts($rareMaxPct)} pts).";
            }
            if ($mercPts > 0 && $mercPts > $maxPts($mercMaxPct)) {
                $errors[] = "Mercenaires / Alliés : {$mercPts} pts ({$pct($mercPts)} %) dépassent le maximum de {$mercMaxPct} % ({$maxPts($mercMaxPct)} pts).";
            }

            $minUnits = (int)($rules['min_units_non_char'] ?? 3);
            if ($eval['unit_count'] < $minUnits) {
                $errors[] = "Composition ({$edition['name']}) : au moins {$minUnits} unités hors personnages sont requises ({$eval['unit_count']} actuellement).";
            }
        }

        // Règles communes : Général, tailles d'unités, doublons V8, objets magiques uniques
        $generals = [];
        $bsbs = [];
        $unitCounts = [];
        $magicItemCounts = [];
        $highestLd = -1;
        $highestLdName = '';

        foreach ($entries as $e) {
            $def = $e['definition'];
            $uid = $e['unit_id'];
            $unitCounts[$uid] = ($unitCounts[$uid] ?? 0) + 1;

            if ($e['is_special_character'] && !$allowSpecialChars) {
                $errors[] = "Personnage Spécial « {$e['name']} » : activez « Perso. Spéciaux » pour l'autoriser.";
            }
            if ($e['variable_size']) {
                if ($e['size'] < $e['min_size']) {
                    $errors[] = "« {$e['name']} » : effectif insuffisant ({$e['size']} / min {$e['min_size']}).";
                }
                if ($e['size'] > $e['max_size']) {
                    $errors[] = "« {$e['name']} » : effectif maximal dépassé ({$e['size']} / max {$e['max_size']}).";
                }
            }

            $isChar = in_array($e['slot'], ['lord', 'hero'], true);
            $ld = $this->extractHighestLd($def['profiles'] ?? []);
            if ($isChar && !empty($def['can_be_general']) && (!$e['is_bsb'] || !empty($rules['allow_bsb_magic_items_with_banner']))) {
                if ($ld > $highestLd) {
                    $highestLd = $ld;
                    $highestLdName = $e['name'];
                }
            }
            if ($e['is_general']) {
                $generals[] = $e;
            }
            if ($e['is_bsb']) {
                $bsbs[] = $e;
            }

            // Le budget d'objets magiques du catalogue est celui de la V6 : sans valeur pour les éditions V1 à V5
            if ($isChar && !$isBands && !$e['is_special_character']) {
                $allowance = (int)($def['magic_allowance'] ?? 0);
                if ($e['costs']['magic_items'] > $allowance && !($e['is_bsb'] && empty($rules['allow_bsb_magic_items_with_banner']))) {
                    $errors[] = "« {$e['name']} » dépasse son budget d'objets magiques ({$e['costs']['magic_items']} / {$allowance} pts).";
                }
            }

            foreach ($e['resolved_magic_items'] as $mi) {
                $magicItemCounts[$mi['id']] = ($magicItemCounts[$mi['id']] ?? 0) + 1;
            }
        }

        if ($mode !== 'narrative') {
            if (count($generals) === 0 && ($rules['require_general'] ?? true)) {
                $errors[] = "Aucun Général désigné : sélectionnez un Personnage comme Général de l'armée.";
            } elseif (count($generals) > 1) {
                $errors[] = "Un seul Général est autorisé dans l'armée.";
            } elseif (count($generals) === 1 && !empty($rules['strict_general_ld'])) {
                $genLd = $this->extractHighestLd($generals[0]['definition']['profiles'] ?? []);
                if ($highestLd > $genLd) {
                    $errors[] = "Général ({$edition['name']}) : « {$highestLdName} » (Cd {$highestLd}) a un Commandement supérieur à « {$generals[0]['name']} » (Cd {$genLd}) et doit être le Général.";
                }
            }

            if (count($bsbs) > 1) {
                $errors[] = "Une seule Grande Bannière est autorisée par armée.";
            }

            // Limites de doublons V8 (max 3 Spéciales / max 2 Rares)
            $maxDupSpec = (int)($rules['max_duplicate_special'] ?? 0);
            $maxDupRare = (int)($rules['max_duplicate_rare'] ?? 0);
            $seenDup = [];
            foreach ($entries as $e) {
                $uid = $e['unit_id'];
                if (isset($seenDup[$uid])) {
                    continue;
                }
                $seenDup[$uid] = true;
                $cnt = $unitCounts[$uid] ?? 0;
                if ($e['slot'] === 'special' && $maxDupSpec > 0 && $cnt > $maxDupSpec) {
                    $errors[] = "Doublons {$edition['name']} : « {$e['name']} » prise {$cnt} fois (maximum {$maxDupSpec} exemplaires en Spécial).";
                }
                if ($e['slot'] === 'rare' && $maxDupRare > 0 && $cnt > $maxDupRare) {
                    $errors[] = "Doublons {$edition['name']} : « {$e['name']} » prise {$cnt} fois (maximum {$maxDupRare} exemplaires en Rare).";
                }
                if (!empty($rules['enforce_0_1_limits']) && !empty($e['definition']['max_per_army']) && $cnt > (int)$e['definition']['max_per_army']) {
                    $errors[] = "« {$e['name']} » : limite 0–{$e['definition']['max_per_army']} dépassée ({$cnt} sélectionnées).";
                }
            }
        }

        if (!empty($rules['enforce_unique_magic_items'])) {
            $itemsMap = $this->repo->getMagicItemsForArmy($army);
            foreach ($magicItemCounts as $iid => $cnt) {
                if ($cnt > 1 && empty($itemsMap[$iid]['multiple_allowed'])) {
                    $name = $itemsMap[$iid]['name'] ?? $iid;
                    $errors[] = "Objet magique unique : « {$name} » présent {$cnt} fois dans l'armée.";
                }
            }
        }

        $valid = count($errors) === 0;
        return $this->finalizeCustomResult($valid, $errors, $warnings, $limits, $eval, 'wfb', $edition, $rules, $hasOverrides);
    }

    private function validate40k(array $army, array $roster, array $edition, array $rules, bool $hasOverrides): array
    {
        $editionId = (string)$edition['id'];
        $tag = explode(' • ', (string)($edition['short_label'] ?? $edition['name']))[0];
        $eval = $this->calculator->evaluate($army, array_merge($roster, ['edition_id' => $editionId]));
        $mode = (string)($roster['mode'] ?? 'standard');
        $pointsLimit = max(100, (int)($roster['points_limit'] ?? ($edition['default_points'] ?? 2000)));
        $allowSpecialChars = !empty($roster['allow_special_characters']);

        $entries = $eval['entries'];
        $slots = $eval['slots'];
        $totalPoints = $eval['total_points'];
        $errors = [];
        $warnings = [];

        $schemaType = ($mode === 'narrative') ? 'narrative' : (string)($rules['schema_type'] ?? ($edition['schema_type'] ?? 'v10_40k'));
        $isPatrol = ($mode === 'patrol_40k');

        $limits = [
            'mode' => $mode,
            'schema_type' => $schemaType,
            'label' => ($mode === 'narrative')
                ? ($edition['name'] . ' — Croisade / Jeu Libre')
                : ($isPatrol
                    ? ($edition['name'] . ' — Patrouille (' . number_format($pointsLimit, 0, ',', ' ') . ' pts)')
                    : ($edition['name'] . ' — ' . number_format($pointsLimit, 0, ',', ' ') . ' pts')),
            'points_limit' => $pointsLimit,
            'min_hq' => $isPatrol ? 0 : (int)($rules['min_hq'] ?? 1),
            'max_hq' => $isPatrol ? 1 : (int)($rules['max_hq'] ?? 2),
            'min_troops' => $isPatrol ? 1 : (int)($rules['min_troops'] ?? 2),
            'max_troops' => (int)($rules['max_troops'] ?? 6),
            'min_elites' => (int)($rules['min_elites'] ?? 0),
            'min_fast_attack' => (int)($rules['min_fast_attack'] ?? 0),
            'min_heavy_support' => (int)($rules['min_heavy_support'] ?? 0),
            'bands' => $schemaType === 'bands' ? $this->evaluateBands($edition, $entries, $pointsLimit) : [],
            'max_elites' => $isPatrol ? 1 : (int)($rules['max_elites'] ?? 3),
            'max_fast_attack' => $isPatrol ? 1 : (int)($rules['max_fast_attack'] ?? 3),
            'max_heavy_support' => $isPatrol ? 1 : (int)($rules['max_heavy_support'] ?? 3),
            'min_characters' => (int)($rules['min_characters'] ?? 1),
            'max_datasheet_copies' => (int)($rules['max_datasheet_copies'] ?? 3),
            'max_battleline_copies' => (int)($rules['max_battleline_copies'] ?? 6),
            'max_enhancements' => (int)($rules['max_enhancements'] ?? 3),
            'max_enhancements_per_char' => (int)($rules['max_enhancements_per_char'] ?? 1),
        ];

        if ($totalPoints > $pointsLimit) {
            $diff = $totalPoints - $pointsLimit;
            $errors[] = "Limite de points dépassée : {$totalPoints} / {$pointsLimit} pts (+{$diff} pts en trop).";
        }

        if (count($entries) === 0) {
            $warnings[] = "Votre force 40K est vide. Ajoutez un QG / Seigneur de Guerre et des unités depuis le Codex à gauche.";
            return $this->finalizeCustomResult(false, $errors, $warnings, $limits, $eval, 'w40k', $edition, $rules, $hasOverrides);
        }

        $unitCounts = [];
        $enhancementTotal = 0;
        $enhancementIds = [];
        $warlords = [];

        foreach ($entries as $e) {
            $def = $e['definition'];
            $uid = $e['unit_id'];
            $unitCounts[$uid] = ($unitCounts[$uid] ?? 0) + 1;

            if (!CostCalculator::unitInEdition($def, $this->repo->catalogEditionId($editionId), $editionId)) {
                $errors[] = "« {$e['name']} » n'existe pas en {$edition['name']} : retirez cette unité ou changez de version.";
            }
            if ($e['is_special_character'] && !$allowSpecialChars) {
                $errors[] = "Héros Épique « {$e['name']} » : cochez « Héros Épiques » pour l'autoriser dans la force.";
            }
            if ($isPatrol && $e['is_special_character']) {
                $errors[] = "Patrouille 40K : les Héros Épiques nommés sont interdits (« {$e['name']} »).";
            }
            if ($e['variable_size']) {
                if ($e['size'] < $e['min_size']) {
                    $errors[] = "« {$e['name']} » : effectif insuffisant ({$e['size']} / min {$e['min_size']} figurines).";
                }
                if ($e['size'] > $e['max_size']) {
                    $errors[] = "« {$e['name']} » : effectif maximal dépassé ({$e['size']} / max {$e['max_size']} figurines).";
                }
            }
            if ($e['is_general']) {
                $warlords[] = $e;
            }

            $enhOnChar = count($e['resolved_magic_items']);
            $enhancementTotal += $enhOnChar;
            foreach ($e['resolved_magic_items'] as $mi) {
                $enhancementIds[$mi['id']] = ($enhancementIds[$mi['id']] ?? 0) + 1;
                if (in_array($editionId, $mi['absent_editions'] ?? [], true)) {
                    $errors[] = "Amélioration « {$mi['name']} » : elle n'existe pas en {$edition['name']}.";
                }
            }
            if ($schemaType === 'v10_40k' && $enhOnChar > $limits['max_enhancements_per_char']) {
                $errors[] = "{$tag} : « {$e['name']} » ne peut recevoir qu'au plus {$limits['max_enhancements_per_char']} Amélioration ({$enhOnChar} sélectionnées).";
            }
            if ($e['is_special_character'] && $enhOnChar > 0) {
                $errors[] = "40K : un Héros Épique (« {$e['name']} ») ne peut pas recevoir d'Améliorations ou Reliques supplémentaires.";
            }
        }

        if ($mode !== 'narrative') {
            if ($schemaType === 'bands') {
                $errors = array_merge($errors, $this->bandErrors($limits['bands'], $edition));
            } elseif ($schemaType === 'foc_40k') {
                // Schéma d'Armée Classique 40K (V3 à V9)
                if ($slots['hq'] < $limits['min_hq']) {
                    $errors[] = "Schéma {$tag} : minimum {$limits['min_hq']} choix QG requis ({$slots['hq']} actuellement).";
                }
                if ($slots['hq'] > $limits['max_hq']) {
                    $errors[] = "Schéma {$tag} : maximum {$limits['max_hq']} choix QG ({$slots['hq']} actuellement).";
                }
                if ($slots['troops'] < $limits['min_troops']) {
                    $errors[] = "Schéma {$tag} : minimum {$limits['min_troops']} choix de Troupes requis ({$slots['troops']} actuellement).";
                }
                if ($slots['troops'] > $limits['max_troops']) {
                    $errors[] = "Schéma {$tag} : maximum {$limits['max_troops']} choix de Troupes ({$slots['troops']} actuellement).";
                }
                foreach (['elites' => "d'Élite", 'fast_attack' => "d'Attaque Rapide", 'heavy_support' => 'de Soutien'] as $slot => $label) {
                    if ($slots[$slot] < $limits["min_{$slot}"]) {
                        $errors[] = "Schéma {$tag} : minimum {$limits["min_{$slot}"]} choix {$label} requis ({$slots[$slot]} actuellement).";
                    }
                }
                if ($slots['elites'] > $limits['max_elites']) {
                    $errors[] = "Schéma {$tag} : maximum {$limits['max_elites']} choix d'Élite ({$slots['elites']} actuellement).";
                }
                if ($slots['fast_attack'] > $limits['max_fast_attack']) {
                    $errors[] = "Schéma {$tag} : maximum {$limits['max_fast_attack']} choix d'Attaque Rapide ({$slots['fast_attack']} actuellement).";
                }
                if ($slots['heavy_support'] > $limits['max_heavy_support']) {
                    $errors[] = "Schéma {$tag} : maximum {$limits['max_heavy_support']} choix de Soutien ({$slots['heavy_support']} actuellement).";
                }
                if ($isPatrol && ($slots['elites'] + $slots['fast_attack'] + $slots['heavy_support']) > 1) {
                    $errors[] = "Patrouille 40K : maximum 1 seul choix parmi Élite, Attaque Rapide ou Soutien.";
                }
            } else {
                // Schéma moderne 40K (V10 et V11)
                if ($slots['hq'] < $limits['min_characters']) {
                    $errors[] = "{$tag} : l'armée doit inclure au moins {$limits['min_characters']} Personnage (QG) pour être Seigneur de Guerre.";
                }
                if (count($warlords) === 0 && $slots['hq'] > 0) {
                    $errors[] = "{$tag} : désignez un Personnage comme Seigneur de Guerre (👑).";
                } elseif (count($warlords) > 1) {
                    $errors[] = "{$tag} : un seul Seigneur de Guerre est autorisé.";
                }
                if ($enhancementTotal > $limits['max_enhancements']) {
                    $errors[] = "{$tag} : maximum {$limits['max_enhancements']} Améliorations dans toute l'armée ({$enhancementTotal} actuellement).";
                }

                // Règle des 3 / Ligne 6 / Héros Épique 1
                $checked = [];
                foreach ($entries as $e) {
                    $uid = $e['unit_id'];
                    if (isset($checked[$uid])) {
                        continue;
                    }
                    $checked[$uid] = true;
                    $cnt = $unitCounts[$uid];
                    $def = $e['definition'];
                    if (!empty($def['is_special_character']) || !empty($def['is_epic_hero'])) {
                        if ($cnt > 1) {
                            $errors[] = "{$tag} : le Héros Épique « {$e['name']} » est unique (1 exemplaire max, {$cnt} sélectionnés).";
                        }
                    } elseif (!empty($def['is_battleline']) || !empty($def['is_dedicated_transport']) || in_array($e['slot'], ['troops', 'transport'], true)) {
                        if ($cnt > $limits['max_battleline_copies']) {
                            $errors[] = "{$tag} (Ligne/Transport) : « {$e['name']} » limitée à {$limits['max_battleline_copies']} exemplaires ({$cnt} sélectionnés).";
                        }
                    } else {
                        if ($cnt > $limits['max_datasheet_copies']) {
                            $errors[] = "{$tag} (Règle des {$limits['max_datasheet_copies']}) : « {$e['name']} » prise {$cnt} fois (maximum {$limits['max_datasheet_copies']} exemplaires).";
                        }
                    }
                }
            }

            if ($schemaType === 'foc_40k' && count($warlords) === 0 && $slots['hq'] > 0) {
                $warnings[] = "Pensez à désigner un de vos QG comme Seigneur de Guerre / Commandant.";
            }
        }

        if (!empty($rules['enforce_unique_magic_items'])) {
            $itemsMap = $this->repo->getMagicItemsForArmy($army);
            foreach ($enhancementIds as $iid => $cnt) {
                if ($cnt > 1) {
                    $name = $itemsMap[$iid]['name'] ?? $iid;
                    $errors[] = "Relique / Amélioration unique : « {$name} » présente {$cnt} fois dans l'armée.";
                }
            }
        }

        $eval['enhancements_used'] = $enhancementTotal;
        $valid = count($errors) === 0;
        return $this->finalizeCustomResult($valid, $errors, $warnings, $limits, $eval, 'w40k', $edition, $rules, $hasOverrides);
    }

    /**
     * Points par catégorie des éditions à pourcentages d'avant la V6 (Battle) et la V3 (40K).
     * Une catégorie « flag » (machines, alliés) passe avant celles définies par emplacement.
     */
    private function evaluateBands(array $edition, array $entries, int $pointsLimit): array
    {
        $bands = $edition['bands'] ?? [];
        $points = array_fill(0, count($bands), 0);
        foreach ($entries as $e) {
            $match = null;
            foreach ($bands as $i => $band) {
                if (isset($band['flag'])) {
                    if (!empty($e['definition'][$band['flag']]) && !in_array($e['slot'], ['lord', 'hero', 'hq'], true)) {
                        $match = $i;
                        break;
                    }
                } elseif ($match === null && in_array($e['slot'], $band['slots'], true)) {
                    $match = $i;
                }
            }
            if ($match !== null) {
                $points[$match] += (int)$e['costs']['total'];
            }
        }
        $out = [];
        foreach ($bands as $i => $band) {
            $min = isset($band['min_pct']) ? (int)ceil($pointsLimit * $band['min_pct'] / 100) : null;
            $max = isset($band['max_pct']) ? (int)floor($pointsLimit * $band['max_pct'] / 100) : null;
            $out[] = [
                'label' => $band['label'],
                'points' => $points[$i],
                'min' => $min,
                'max' => $max,
                'min_pct' => $band['min_pct'] ?? null,
                'max_pct' => $band['max_pct'] ?? null,
                'ok' => ($min === null || $points[$i] >= $min) && ($max === null || $points[$i] <= $max),
            ];
        }
        return $out;
    }

    /** @return list<string> */
    private function bandErrors(array $bands, array $edition): array
    {
        $errors = [];
        foreach ($bands as $b) {
            if (!$b['ok']) {
                $errors[] = "{$b['label']} ({$edition['name']}) : {$b['points']} pts, "
                    . ($b['min'] !== null && $b['points'] < $b['min'] ? "sous le minimum de {$b['min_pct']} % ({$b['min']} pts)." : "au-dessus du maximum de {$b['max_pct']} % ({$b['max']} pts).");
            }
        }
        return $errors;
    }

    private function finalizeCustomResult(
        bool $valid,
        array $errors,
        array $warnings,
        array $limits,
        array $eval,
        string $gameSystem,
        array $edition,
        array $rules,
        bool $hasOverrides
    ): array {
        $cleanEntries = [];
        foreach ($eval['entries'] as $e) {
            unset($e['definition']);
            $cleanEntries[] = $e;
        }
        $res = [
            'valid' => $valid,
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'limits' => $limits,
            'total_points' => $eval['total_points'],
            'points_remaining' => $limits['points_limit'] - $eval['total_points'],
            'total_models' => $eval['total_models'],
            'entry_count' => $eval['entry_count'] ?? count($cleanEntries),
            'character_count' => $eval['character_count'] ?? 0,
            'unit_count' => $eval['unit_count'] ?? 0,
            'chaos_general_faction' => $eval['chaos_general_faction'] ?? null,
            'category_points' => $eval['category_points'],
            'slots' => $eval['slots'],
            'magic_summary' => $eval['magic_summary'],
            'enhancements_used' => $eval['enhancements_used'] ?? 0,
            'entries' => $cleanEntries,
        ];
        return $this->enrichResult($res, $gameSystem, $edition, $rules, $hasOverrides);
    }

    private function enrichResult(array $res, string $gameSystem, array $edition, array $rules, bool $hasOverrides): array
    {
        $res['game_system'] = $gameSystem;
        $res['edition_id'] = (string)$edition['id'];
        $res['edition_name'] = (string)$edition['name'];
        $res['edition_short'] = (string)($edition['short_label'] ?? $edition['name']);
        $res['profile_format'] = (string)($edition['profile_format'] ?? ($gameSystem === 'w40k' ? '40k_v10' : 'wfb'));
        $res['schema_type'] = (string)($res['limits']['schema_type'] ?? ($rules['schema_type'] ?? ($edition['schema_type'] ?? 'slots')));
        $res['active_rules'] = $rules;
        $res['has_custom_rules'] = $hasOverrides;
        $res['ribbon_slots'] = $this->buildRibbonSlots($res, $gameSystem, $rules);
        return $res;
    }

    private function buildRibbonSlots(array $res, string $gameSystem, array $rules): array
    {
        $hasEntries = ($res['entry_count'] ?? count($res['entries'] ?? [])) > 0;
        $lim = $res['limits'] ?? [];
        $slots = $res['slots'] ?? [];
        $catPts = $res['category_points'] ?? [];
        $ptsLimit = max(1, (int)($lim['points_limit'] ?? 2000));
        $schemaType = (string)($res['schema_type'] ?? 'slots');

        if ($schemaType === 'narrative') {
            return [
                ['label' => 'Mode', 'value' => 'Jeu Libre', 'status' => $hasEntries ? 'ok' : '', 'title' => 'Aucune restriction de schéma d\'armée'],
                ['label' => 'Perso./QG', 'value' => (string)($res['character_count'] ?? 0), 'status' => $hasEntries ? 'ok' : '', 'title' => 'Nombre de Personnages / QG'],
                ['label' => 'Unités', 'value' => (string)($res['unit_count'] ?? 0), 'status' => $hasEntries ? 'ok' : '', 'title' => 'Nombre d\'unités'],
            ];
        }

        if ($schemaType === 'bands') {
            $out = array_map(static fn(array $b): array => [
                'label' => $b['label'],
                'value' => round($b['points'] / $ptsLimit * 100) . '% / ' . ($b['min'] !== null ? "≥{$b['min_pct']}%" : "≤{$b['max_pct']}%"),
                'status' => !$hasEntries ? '' : ($b['ok'] ? 'ok' : 'err'),
                'title' => "{$b['points']} / " . ($b['min'] !== null ? "{$b['min']} pts min" : "{$b['max']} pts max"),
            ], $lim['bands'] ?? []);
            return $out ?: [
                ['label' => 'Perso.', 'value' => (string)($res['character_count'] ?? 0), 'status' => $hasEntries ? 'ok' : '', 'title' => 'Nombre de personnages'],
                ['label' => 'Unités', 'value' => (string)($res['unit_count'] ?? 0), 'status' => $hasEntries ? 'ok' : '', 'title' => "Nombre d'unités"],
            ];
        }

        if ($gameSystem === 'wfb' && $schemaType === 'percentages') {
            $pct = fn(int $p): string => round(($p / $ptsLimit) * 100) . '%';
            $maxPts = fn(int $p): int => (int)floor($ptsLimit * ($p / 100));
            $minPts = fn(int $p): int => (int)ceil($ptsLimit * ($p / 100));

            $out = [];
            if (!empty($lim['separate_lord_hero_pct'])) {
                $lp = (int)($catPts['lord'] ?? 0);
                $hp = (int)($catPts['hero'] ?? 0);
                $out[] = ['label' => 'Seigneurs', 'value' => "{$pct($lp)} / ≤{$lim['lord_max_pct']}%", 'status' => !$hasEntries ? '' : ($lp <= $maxPts((int)$lim['lord_max_pct']) ? 'ok' : 'err'), 'title' => "{$lp} / {$maxPts((int)$lim['lord_max_pct'])} pts max"];
                $out[] = ['label' => 'Héros', 'value' => "{$pct($hp)} / ≤{$lim['hero_max_pct']}%", 'status' => !$hasEntries ? '' : ($hp <= $maxPts((int)$lim['hero_max_pct']) ? 'ok' : 'err'), 'title' => "{$hp} / {$maxPts((int)$lim['hero_max_pct'])} pts max"];
            } else {
                $cp = (int)($catPts['lord'] ?? 0) + (int)($catPts['hero'] ?? 0);
                $out[] = ['label' => 'Perso.', 'value' => "{$pct($cp)} / ≤{$lim['chars_max_pct']}%", 'status' => !$hasEntries ? '' : ($cp <= $maxPts((int)$lim['chars_max_pct']) ? 'ok' : 'err'), 'title' => "{$cp} / {$maxPts((int)$lim['chars_max_pct'])} pts max"];
            }
            $coreP = (int)($catPts['core'] ?? 0);
            $specP = (int)($catPts['special'] ?? 0);
            $rareP = (int)($catPts['rare'] ?? 0);
            $out[] = ['label' => 'Base', 'value' => "{$pct($coreP)} / ≥{$lim['core_min_pct']}%", 'status' => !$hasEntries ? '' : ($coreP >= $minPts((int)$lim['core_min_pct']) ? 'ok' : 'err'), 'title' => "{$coreP} / {$minPts((int)$lim['core_min_pct'])} pts min"];
            $out[] = ['label' => 'Spécial', 'value' => "{$pct($specP)} / ≤{$lim['special_max_pct']}%", 'status' => !$hasEntries ? '' : ($specP <= $maxPts((int)$lim['special_max_pct']) ? 'ok' : 'err'), 'title' => "{$specP} / {$maxPts((int)$lim['special_max_pct'])} pts max"];
            $out[] = ['label' => 'Rare', 'value' => "{$pct($rareP)} / ≤{$lim['rare_max_pct']}%", 'status' => !$hasEntries ? '' : ($rareP <= $maxPts((int)$lim['rare_max_pct']) ? 'ok' : 'err'), 'title' => "{$rareP} / {$maxPts((int)$lim['rare_max_pct'])} pts max"];
            return $out;
        }

        if ($gameSystem === 'w40k' && $schemaType === 'foc_40k') {
            $hq = (int)($slots['hq'] ?? 0);
            $tr = (int)($slots['troops'] ?? 0);
            $el = (int)($slots['elites'] ?? 0);
            $fa = (int)($slots['fast_attack'] ?? 0);
            $hs = (int)($slots['heavy_support'] ?? 0);
            $range = static fn(string $s): string => ($lim["min_{$s}"] > 0 ? $lim["min_{$s}"] . '–' : '') . $lim["max_{$s}"];
            return [
                ['label' => 'QG', 'value' => "{$hq} / {$lim['min_hq']}–{$lim['max_hq']}", 'status' => !$hasEntries ? '' : ($hq >= $lim['min_hq'] && $hq <= $lim['max_hq'] ? 'ok' : 'err'), 'title' => 'Quartier Général'],
                ['label' => 'Troupes', 'value' => "{$tr} / {$lim['min_troops']}–{$lim['max_troops']}", 'status' => !$hasEntries ? '' : ($tr >= $lim['min_troops'] && $tr <= $lim['max_troops'] ? 'ok' : 'err'), 'title' => 'Troupes obligatoires'],
                ['label' => 'Élite', 'value' => "{$el} / " . $range('elites'), 'status' => !$hasEntries ? '' : ($el >= $lim['min_elites'] && $el <= $lim['max_elites'] ? 'ok' : 'err'), 'title' => 'Unités d\'Élite'],
                ['label' => 'Att. Rapide', 'value' => "{$fa} / " . $range('fast_attack'), 'status' => !$hasEntries ? '' : ($fa >= $lim['min_fast_attack'] && $fa <= $lim['max_fast_attack'] ? 'ok' : 'err'), 'title' => 'Attaque Rapide'],
                ['label' => 'Soutien', 'value' => "{$hs} / " . $range('heavy_support'), 'status' => !$hasEntries ? '' : ($hs >= $lim['min_heavy_support'] && $hs <= $lim['max_heavy_support'] ? 'ok' : 'err'), 'title' => 'Soutien Lourd'],
            ];
        }

        if ($gameSystem === 'w40k') {
            // V10 et V11
            $hq = (int)($slots['hq'] ?? 0);
            $tr = (int)($slots['troops'] ?? 0);
            $oth = (int)($slots['elites'] ?? 0) + (int)($slots['fast_attack'] ?? 0) + (int)($slots['heavy_support'] ?? 0);
            $trans = (int)($slots['transport'] ?? 0);
            $enh = (int)($res['enhancements_used'] ?? 0);
            return [
                ['label' => 'Perso./QG', 'value' => "{$hq} / {$lim['min_characters']}+", 'status' => !$hasEntries ? '' : ($hq >= $lim['min_characters'] ? 'ok' : 'err'), 'title' => 'Personnages (au moins 1 Seigneur de Guerre)'],
                ['label' => 'Ligne', 'value' => "{$tr} (×{$lim['max_battleline_copies']})", 'status' => $hasEntries ? 'ok' : '', 'title' => "Unités Ligne (max {$lim['max_battleline_copies']}× chacune)"],
                ['label' => 'Unités', 'value' => "{$oth} (×{$lim['max_datasheet_copies']})", 'status' => $hasEntries ? 'ok' : '', 'title' => "Autres fiches techniques (Règle des {$lim['max_datasheet_copies']})"],
                ['label' => 'Transports', 'value' => (string)$trans, 'status' => $hasEntries ? 'ok' : '', 'title' => 'Transports Assignés'],
                ['label' => 'Amélior.', 'value' => "{$enh} / {$lim['max_enhancements']}", 'status' => !$hasEntries ? '' : ($enh <= $lim['max_enhancements'] ? 'ok' : 'err'), 'title' => "Améliorations d'armée (max {$lim['max_enhancements']})"],
            ];
        }

        // Défaut : WFB Slots (V6 / V7)
        $chars = (int)($slots['characters_total'] ?? 0);
        $lords = (int)($slots['lords'] ?? 0);
        $core = (int)($slots['core_counted'] ?? 0);
        $spec = (int)($slots['special'] ?? 0);
        $rare = (int)($slots['rare'] ?? 0);
        return [
            ['label' => 'Perso. total', 'value' => "{$chars} / {$lim['max_characters']}", 'status' => !$hasEntries ? '' : ($chars >= 1 && $chars <= $lim['max_characters'] ? 'ok' : 'err'), 'title' => 'Total Personnages (Seigneurs + Héros)'],
            ['label' => 'dont Seign.', 'value' => "{$lords} / {$lim['max_lords']}", 'status' => !$hasEntries ? '' : ($lords <= $lim['max_lords'] ? 'ok' : 'err'), 'title' => 'Nombre de Seigneurs'],
            ['label' => 'Base', 'value' => "{$core} / {$lim['min_core']}+", 'status' => !$hasEntries ? '' : ($core >= $lim['min_core'] ? 'ok' : 'err'), 'title' => 'Unités de Base (minimum requis)'],
            ['label' => 'Spécial', 'value' => "{$spec} / {$lim['max_special']}", 'status' => !$hasEntries ? '' : ($spec <= $lim['max_special'] ? 'ok' : 'err'), 'title' => 'Unités Spéciales'],
            ['label' => 'Rare', 'value' => "{$rare} / {$lim['max_rare']}", 'status' => !$hasEntries ? '' : ($rare <= $lim['max_rare'] ? 'ok' : 'err'), 'title' => 'Unités Rares'],
        ];
    }

    private function extractHighestLd(array $profiles): int
    {
        $best = 0;
        foreach ($profiles as $p) {
            if (isset($p['Cd']) && preg_match('/(\d+)/', (string)$p['Cd'], $m)) {
                $best = max($best, (int)$m[1]);
            }
        }
        return $best;
    }
}
