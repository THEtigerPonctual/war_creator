<?php
declare(strict_types=1);

namespace WarCreator;

class Analytics
{
    /**
     * Calcule une analyse tactique complète d'une liste évaluée V6.
     */
    public function analyze(array $army, array $eval): array
    {
        $entries = $eval['entries'] ?? [];
        $totalPts = max(0, (int)($eval['total_points'] ?? 0));
        $limitPts = max(1, (int)($eval['limits']['points_limit'] ?? 2000));
        $totalModels = max(0, (int)($eval['total_models'] ?? 0));

        $is40k = (($army['game_system'] ?? ($eval['game_system'] ?? 'wfb')) === 'w40k');
        $catPts = $eval['category_points'] ?? ['lord' => 0, 'hero' => 0, 'core' => 0, 'special' => 0, 'rare' => 0];
        $catBreakdown = [];
        $labels = $is40k ? [
            'hq' => 'QG / Perso.',
            'troops' => 'Troupes / Ligne',
            'elites' => 'Élite',
            'fast_attack' => 'Attaque Rapide',
            'heavy_support' => 'Soutien Lourd',
            'transport' => 'Transports',
        ] : [
            'lord' => 'Seigneurs',
            'hero' => 'Héros',
            'core' => 'Base',
            'special' => 'Spécial',
            'rare' => 'Rare',
        ];
        foreach ($labels as $k => $lbl) {
            $pts = (int)($catPts[$k] ?? 0);
            $catBreakdown[] = [
                'key' => $k,
                'label' => $lbl,
                'points' => $pts,
                'percent' => $totalPts > 0 ? round(($pts / $totalPts) * 100, 1) : 0.0,
            ];
        }

        // Répartition par rôle tactique & calcul de la Puissance d'Unité (PU) totale
        $roles = [
            'characters' => ['label' => 'Personnages', 'points' => 0, 'count' => 0],
            'infantry' => ['label' => 'Infanterie', 'points' => 0, 'count' => 0],
            'cavalry' => ['label' => 'Cavalerie', 'points' => 0, 'count' => 0],
            'chariots_monsters' => ['label' => 'Chars & Monstres', 'points' => 0, 'count' => 0],
            'war_machines' => ['label' => 'Machines de Guerre', 'points' => 0, 'count' => 0],
        ];

        $totalUnitStrength = 0;
        $deploymentDrops = 0;
        $rangedUnits = 0;
        $wizardsCount = 0;
        $magicItemsPts = 0;
        $hasBsb = false;
        $hasGeneral = false;

        foreach ($entries as $e) {
            $pts = (int)($e['costs']['total'] ?? 0);
            $size = max(1, (int)($e['size'] ?? 1));
            $magicItemsPts += (int)($e['costs']['magic_items'] ?? 0);
            if (!empty($e['is_bsb'])) $hasBsb = true;
            if (!empty($e['is_general'])) $hasGeneral = true;
            if (!empty($e['is_wizard'])) $wizardsCount++;

            $slot = $e['slot'] ?? 'core';
            $nameLow = strtolower(($e['name_en'] ?? '') . ' ' . ($e['name'] ?? ''));
            $profiles = $e['profiles'] ?? [];
            $puSingle = $this->estimateModelUnitStrength($e, $profiles);

            if (in_array($slot, ['lord', 'hero', 'hq'], true)) {
                $roles['characters']['points'] += $pts;
                $roles['characters']['count']++;
                $totalUnitStrength += $puSingle;
            } else {
                $deploymentDrops++;
                $isMachine = $this->isWarMachine($nameLow, $profiles);
                $isChariotOrMonster = $this->isChariotOrMonster($nameLow, $profiles, $size);
                $isCav = $this->isCavalry($nameLow, $profiles);

                if ($isMachine) {
                    $roles['war_machines']['points'] += $pts;
                    $roles['war_machines']['count']++;
                    $rangedUnits++;
                    $totalUnitStrength += max(2, $puSingle);
                } elseif ($isChariotOrMonster) {
                    $roles['chariots_monsters']['points'] += $pts;
                    $roles['chariots_monsters']['count']++;
                    $totalUnitStrength += $puSingle * $size;
                } elseif ($isCav) {
                    $roles['cavalry']['points'] += $pts;
                    $roles['cavalry']['count']++;
                    $totalUnitStrength += 2 * $size;
                } else {
                    $roles['infantry']['points'] += $pts;
                    $roles['infantry']['count']++;
                    $totalUnitStrength += $puSingle * $size;
                }

                // Détection unité de tir
                $eqText = strtolower(implode(' ', array_merge(
                    $e['default_equipment'] ?? [],
                    array_map(fn($o) => $o['name'] ?? '', $e['resolved_options'] ?? [])
                )) . ' ' . $nameLow);
                if (!$isMachine && preg_match('/arc|arbal|arqueb|pistolet|fronde|sarbacane|javelot|jezzail|tromblon|crache-plomb|chasseur|ombre|forestier|bow|crossbow|handgun|thunderer|quarreller|archer|skink/i', $eqText)) {
                    $rangedUnits++;
                }
            }
        }

        // Diagnostic tactique (dissipation, Grande Bannière et machines n'existent qu'à Battle)
        $insights = [];
        $ms = $eval['magic_summary'] ?? [];
        $dispel = (int)($ms['total_dispel_dice'] ?? 2);
        $casting = (int)($ms['total_casting_dice'] ?? 0);

        if ($totalPts > 0) {
            $charPct = (($catPts['lord'] ?? 0) + ($catPts['hero'] ?? 0) + ($catPts['hq'] ?? 0)) / $totalPts * 100;
            if ($charPct > 35) {
                $insights[] = ['type' => 'warn', 'text' => "Personnages très coûteux (" . round($charPct) . "% du budget) : veillez à conserver assez " . ($is40k ? "d'unités pour tenir les objectifs." : "de régiments pour tenir les rangs.") . ""];
            } else {
                $insights[] = ['type' => 'ok', 'text' => "Budget Personnages équilibré (" . round($charPct) . "% du total)."];
            }

            if ($is40k) {
                // Rien sur la magie
            } elseif ($limitPts >= 1500 && $dispel < 3) {
                $insights[] = ['type' => 'warn', 'text' => "Défense anti-magie fragile ({$dispel} Dés de Dissipation) : envisagez un Sorcier Niveau 1 avec 2 Parchemins de Dissipation (ou un Prêtre / Maître des Runes)."];
            } else {
                $insights[] = ['type' => 'ok', 'text' => "Bonne défense anti-magie ({$dispel} Dés de Dissipation, {$casting} Dés de Pouvoir)."];
            }

            if (!$is40k && $limitPts >= 2000 && !$hasBsb) {
                $insights[] = ['type' => 'info', 'text' => "Aucun Porteur de la Grande Bannière : la relance des tests de moral dans 12 ps est un atout majeur à 2 000+ pts."];
            } elseif ($hasBsb) {
                $insights[] = ['type' => 'ok', 'text' => "Porteur de la Grande Bannière présent pour fiabiliser vos tests de moral."];
            }

            if (!$is40k && $rangedUnits === 0 && !in_array($army['id'], ['vampire_counts', 'forces_of_chaos'], true)) {
                $insights[] = ['type' => 'info', 'text' => "Aucun tir ni machine de guerre : pensez à une unité légère ou des tireurs pour gérer les écrans adverses."];
            }

            $rem = $limitPts - $totalPts;
            if ($rem >= 25) {
                $insights[] = ['type' => 'info', 'text' => "Il vous reste {$rem} pts disponibles (de quoi ajouter " . ($is40k ? 'des figurines ou une unité' : 'un état-major, des figurines ou un objet magique') . ")."];
            }
        }

        return [
            'category_breakdown' => $catBreakdown,
            'role_breakdown' => array_values($roles),
            'total_unit_strength' => $totalUnitStrength,
            'deployment_drops' => $deploymentDrops,
            'ranged_units' => $rangedUnits,
            'wizards_count' => $wizardsCount,
            'magic_items_points' => $magicItemsPts,
            'avg_points_per_model' => $totalModels > 0 ? round($totalPts / $totalModels, 1) : 0.0,
            'has_bsb' => $hasBsb,
            'has_general' => $hasGeneral,
            'insights' => $insights,
        ];
    }

    private function estimateModelUnitStrength(array $entry, array $profiles): int
    {
        // Table officielle Puissance d'Unité V6 (Livre de Règles p. 71) :
        // Infanterie / Perso à pied = 1 | Cavalerie = 2 | Infanterie 40mm (Ogre/Troll/Minotaure/Kroxigor) = 3 | Char = 4 (+1 perso) | Monstre monté = PV initiaux du monstre + 1
        if (!empty($entry['resolved_mount'])) {
            $m = $entry['resolved_mount'];
            $mn = strtolower(($m['name_en'] ?? '') . ' ' . ($m['name'] ?? ''));
            if (str_contains($mn, 'chariot') || str_contains($mn, 'char')) {
                return 5; // Char (4) + Personnage (1)
            }
            if (str_contains($mn, 'stegadon') || str_contains($mn, 'stégadon')) {
                return 10; // Monstre 5 PV + 5 équipage/perso
            }
            $mProf = $m['profiles'][0] ?? null;
            $mPv = $mProf ? (int)preg_replace('/[^0-9]/', '', (string)($mProf['PV'] ?? '1')) : 1;
            if ($mPv >= 3) {
                return $mPv + 1; // Monstre monté : PV initiaux du monstre + 1 par cavalier (BRB p. 71)
            }
            if (str_contains($mn, 'dragon') || str_contains($mn, 'carnosaur')) return 7;
            if (str_contains($mn, 'wyvern')) return 6;
            if (str_contains($mn, 'griffon') || str_contains($mn, 'griffion') || str_contains($mn, 'manticore') || str_contains($mn, 'hippogryph') || str_contains($mn, 'taurus') || str_contains($mn, 'lammasu')) return 5;
            if (str_contains($mn, 'pegasus') || str_contains($mn, 'eagle') || str_contains($mn, 'aigle')) return 3;
            return 2; // Destrier / Sanglier / Sang-Froid / Loup / Coursier
        }
        $p = $profiles[0] ?? null;
        if ($p && !empty($p['PU']) && is_numeric($p['PU'])) {
            return max(1, (int)$p['PU']);
        }
        $nameLow = strtolower(($entry['name_en'] ?? '') . ' ' . ($entry['name'] ?? ''));
        $pv = (int)preg_replace('/[^0-9]/', '', (string)($p['PV'] ?? '1'));
        // Personnage humanoïde à pied = TOUJOURS PU 1 même avec 2 ou 3 PV (hors Ogres, Minotaures, Démons Majeurs, Hommes-Arbres, Slann)
        if (in_array($entry['slot'] ?? '', ['lord', 'hero'], true)) {
            if (preg_match('/tyrant|bruiser|butcher|slaughtermaster|hunter|doombull|kroxigor|ushabti|bull centaur/i', $nameLow)) {
                return 3;
            }
            if (preg_match('/greater demon|daemon prince|treeman|vermin lord|galrauch|slann|kroak|durthu/i', $nameLow)) {
                return max(3, $pv);
            }
            return 1;
        }
        if ($pv >= 4) return $pv;
        if ($pv === 3) return 3;
        return 1;
    }

    private function isWarMachine(string $nameLow, array $profiles): bool
    {
        return (bool)preg_match('/canon|cannon|mortier|mortar|baliste|bolt thrower|catapult|trébuchet|trebuchet|orgue|organ gun|feu d\'enfer|helblaster|lance-roc|lance-fusée|lance-ferraille|gyrocopt|arche des âmes|casket|chaudron|cauldron|cloche|bell|roue infernale|doomwheel|marmite|hot pot|trembleterre|earthshaker/i', $nameLow);
    }

    private function isChariotOrMonster(string $nameLow, array $profiles, int $size): bool
    {
        if (preg_match('/char |chariot|géant|giant|hydre|hydra|stégadon|stegadon|homme-arbre|treeman|shaggoth|dragon|tank à vapeur|steam tank|carrosse|black coach|scorpion|enfant du chaos|spawn|cannibale|gorger|aigle|eagle|troll|ogre|kroxigor|ushabti|minotaure|lémure|tree kin/i', $nameLow)) {
            return true;
        }
        $p = $profiles[0] ?? null;
        $pv = (int)preg_replace('/[^0-9]/', '', (string)($p['PV'] ?? '1'));
        return $size <= 6 && $pv >= 3;
    }

    private function isCavalry(string $nameLow, array $profiles): bool
    {
        if (preg_match('/chevalier|knight|cavalier|rider|horse|heaume|silver helm|patrouilleur|reaver|lancier ailé|winged lancer|légion du griffon|gryphon legion|pistolier|sanglier|boar|loup|wolf|centigor|pégase|pegasus|sang-froid|cold one|sergent monté|yeoman|veneuse/i', $nameLow)) {
            return true;
        }
        foreach ($profiles as $pr) {
            if (preg_match('/destrier|coursier|cauchemar|loup|sanglier|sang-froid|pégase|horse|steed|nightmare/i', $pr['name'] ?? '')) {
                return true;
            }
        }
        return false;
    }
}
