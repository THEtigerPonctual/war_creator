<?php
declare(strict_types=1);

namespace WarCreator;

class Exporter
{
    private const WFB_SLOT_LABELS = [
        'lord' => 'SEIGNEURS',
        'hero' => 'HÉROS',
        'core' => 'UNITÉS DE BASE',
        'special' => 'UNITÉS SPÉCIALES',
        'rare' => 'UNITÉS RARES',
    ];

    private const W40K_SLOT_LABELS = [
        'hq' => 'QG / PERSONNAGES',
        'troops' => 'TROUPES / LIGNE',
        'elites' => 'ÉLITE',
        'fast_attack' => 'ATTAQUE RAPIDE',
        'heavy_support' => 'SOUTIEN LOURD',
        'transport' => 'TRANSPORTS ASSIGNÉS',
    ];

    public function toPlainText(array $army, array $roster, array $eval): string
    {
        $is40k = (($army['game_system'] ?? ($eval['game_system'] ?? 'wfb')) === 'w40k');
        $slotLabels = $is40k ? self::W40K_SLOT_LABELS : self::WFB_SLOT_LABELS;
        $edName = (string)($eval['edition_name'] ?? ($is40k ? 'Warhammer 40,000' : 'Warhammer Battle 6e édition (V6)'));

        $lines = [];
        $title = trim((string)($roster['name'] ?? '')) ?: ("Armée " . $army['name']);
        $modeLabel = $eval['limits']['label'] ?? $edName;
        $status = $eval['valid'] ? "VALIDE ({$edName})" : 'NON VALIDE (' . count($eval['errors']) . ' erreur(s))';

        $lines[] = str_repeat('=', 64);
        $lines[] = mb_strtoupper($title) . " — " . $army['name'];
        $lines[] = "Édition : {$edName} | {$army['book']}";
        $lines[] = "Format  : {$modeLabel} | Points : {$eval['total_points']} / {$eval['limits']['points_limit']} pts";
        $lines[] = "Statut  : {$status} | Figurines : {$eval['total_models']}";
        $lines[] = str_repeat('=', 64);
        $lines[] = "";

        $bySlot = [];
        foreach (array_keys($slotLabels) as $k) {
            $bySlot[$k] = [];
        }
        foreach ($eval['entries'] as $e) {
            $bySlot[$e['slot']][] = $e;
        }

        foreach ($slotLabels as $slotKey => $slotTitle) {
            if (empty($bySlot[$slotKey])) {
                continue;
            }
            $slotPts = $eval['category_points'][$slotKey] ?? 0;
            $lines[] = "--- {$slotTitle} ({$slotPts} pts) ---";
            foreach ($bySlot[$slotKey] as $e) {
                $qty = $e['variable_size'] ? "{$e['size']}× " : "";
                $tags = [];
                if ($e['costs']['is_custom']) $tags[] = 'coût saisi';
                if ($e['is_general']) $tags[] = $is40k ? 'SEIGNEUR DE GUERRE' : 'GÉNÉRAL';
                if ($e['is_bsb']) $tags[] = 'GRANDE BANNIÈRE';
                if ($e['wizard_level'] > 0) {
                    $loreTxt = $e['lore'] !== '' ? " — {$e['lore']}" : '';
                    $tags[] = ($is40k ? 'Psyker' : "Sorcier Niv.{$e['wizard_level']}") . $loreTxt;
                }
                $tagStr = $tags ? ' [' . implode(', ', $tags) . ']' : '';
                $displayName = $e['custom_name'] !== '' ? "{$e['custom_name']} ({$e['name']})" : $e['name'];
                $lines[] = "• {$qty}{$displayName}{$tagStr} ..... {$e['costs']['total']} pts";

                $details = [];
                if (!empty($e['default_equipment'])) {
                    $details[] = "Équipement de base : " . implode(', ', $e['default_equipment']);
                }
                if (!empty($e['resolved_options'])) {
                    $opts = array_map(fn($o) => sprintf('%s (%+d pts)', $o['name'], $o['cost']), $e['resolved_options']);
                    $details[] = "Options : " . implode(', ', $opts);
                }
                if (!empty($e['resolved_command'])) {
                    $cmds = array_map(fn($c) => "{$c['name']} (+{$c['cost']} pts)", $e['resolved_command']);
                    $details[] = ($is40k ? 'Chef / Équipement : ' : 'État-major : ') . implode(', ', $cmds);
                }
                if (!empty($e['resolved_mount'])) {
                    $m = $e['resolved_mount'];
                    $details[] = "Monture : {$m['name']} (+{$m['cost']} pts)";
                }
                if (!empty($e['resolved_magic_items'])) {
                    $mis = array_map(fn($mi) => "{$mi['name']} ({$mi['cost']} pts)", $e['resolved_magic_items']);
                    $details[] = ($is40k ? 'Améliorations / Reliques : ' : 'Objets magiques : ') . implode(', ', $mis);
                }
                foreach ($details as $d) {
                    $lines[] = "    {$d}";
                }
            }
            $lines[] = "";
        }

        $ms = $eval['magic_summary'];
        $s = $eval['slots'];
        $lines[] = "--- RÉSUMÉ TACTIQUE ---";
        $charCnt = (int)($eval['character_count'] ?? 0);
        $unitCnt = (int)($eval['unit_count'] ?? 0);
        $lines[] = "Total : {$eval['total_points']} / {$eval['limits']['points_limit']} pts | Figurines : {$eval['total_models']} | Personnages : {$charCnt} | Unités : {$unitCnt}";
        if (!empty($eval['ribbon_slots'])) {
            $rb = array_map(fn($r) => "{$r['label']} {$r['value']}", $eval['ribbon_slots']);
            $lines[] = "Schéma : " . implode(' | ', $rb);
        } elseif (!$is40k) {
            $lines[] = "Schéma : Personnages {$s['characters_total']}/{$eval['limits']['max_characters']} (Seigneurs {$s['lords']}/{$eval['limits']['max_lords']}) | Base {$s['core_counted']}/{$eval['limits']['min_core']}+ | Spécial {$s['special']}/{$eval['limits']['max_special']} | Rare {$s['rare']}/{$eval['limits']['max_rare']}";
        }
        if (!$is40k) {
            if (!empty($ms['is_khemri_incantations'])) {
                $lines[] = "Magie  : Incantations de Nehekhara (auto) | Dés de Dissipation : {$ms['total_dispel_dice']}";
            } else {
                $lines[] = "Magie  : Dés de Pouvoir : {$ms['total_casting_dice']} | Dés de Dissipation : {$ms['total_dispel_dice']}";
            }
        }

        if (!empty($eval['errors'])) {
            $lines[] = "";
            $lines[] = "ERREURS DE VALIDATION :";
            foreach ($eval['errors'] as $err) {
                $lines[] = "  [!] {$err}";
            }
        }

        return implode("\n", $lines);
    }

    public function toBBCode(array $army, array $roster, array $eval): string
    {
        $is40k = (($army['game_system'] ?? ($eval['game_system'] ?? 'wfb')) === 'w40k');
        $slotLabels = $is40k ? self::W40K_SLOT_LABELS : self::WFB_SLOT_LABELS;
        $edName = (string)($eval['edition_name'] ?? ($is40k ? 'Warhammer 40,000' : 'Warhammer Battle V6'));

        $title = trim((string)($roster['name'] ?? '')) ?: ("Armée " . $army['name']);
        $out = [];
        $out[] = "[b][size=150]{$title} — {$army['name']}[/size][/b]";
        $out[] = "[i]{$edName} ({$army['book']}) — {$eval['total_points']} / {$eval['limits']['points_limit']} pts[/i]\n";

        $bySlot = [];
        foreach (array_keys($slotLabels) as $k) {
            $bySlot[$k] = [];
        }
        foreach ($eval['entries'] as $e) {
            $bySlot[$e['slot']][] = $e;
        }

        foreach ($slotLabels as $slotKey => $slotTitle) {
            if (empty($bySlot[$slotKey])) continue;
            $slotPts = $eval['category_points'][$slotKey] ?? 0;
            $out[] = "[b][u]{$slotTitle} ({$slotPts} pts)[/u][/b]";
            foreach ($bySlot[$slotKey] as $e) {
                $qty = $e['variable_size'] ? "{$e['size']}× " : "";
                $tags = [];
                if ($e['costs']['is_custom']) $tags[] = 'coût saisi';
                if ($e['is_general']) $tags[] = $is40k ? "Seigneur de Guerre" : "Général";
                if ($e['is_bsb']) $tags[] = "Grande Bannière";
                if ($e['wizard_level'] > 0) $tags[] = ($is40k ? "Psyker" : "Niv.{$e['wizard_level']}") . ($e['lore'] ? " ({$e['lore']})" : "");
                $t = $tags ? " [i](" . implode(', ', $tags) . ")[/i]" : "";
                $out[] = "[*] [b]{$qty}{$e['name']}[/b]{$t} — [b]{$e['costs']['total']} pts[/b]";
                $parts = [];
                foreach ($e['resolved_options'] as $o) $parts[] = $o['name'];
                foreach ($e['resolved_command'] as $c) $parts[] = $c['name'];
                if ($e['resolved_mount']) $parts[] = "Monture : " . $e['resolved_mount']['name'];
                foreach ($e['resolved_magic_items'] as $mi) $parts[] = "[i]{$mi['name']}[/i] ({$mi['cost']} pts)";
                if ($parts) {
                    $out[] = "    " . implode(' ; ', $parts);
                }
            }
            $out[] = "";
        }

        $ms = $eval['magic_summary'];
        $charCnt = (int)($eval['character_count'] ?? 0);
        $unitCnt = (int)($eval['unit_count'] ?? 0);
        if ($is40k) {
            $out[] = "[b]Total : {$eval['total_points']} pts[/b] | Figurines : {$eval['total_models']} | QG/Perso. : {$charCnt} | Unités : {$unitCnt}";
        } else {
            $out[] = "[b]Total : {$eval['total_points']} pts[/b] | Figurines : {$eval['total_models']} | Personnages : {$charCnt} | Unités : {$unitCnt} | Pouvoir : {$ms['total_casting_dice']}D | Dissipation : {$ms['total_dispel_dice']}D";
        }
        return implode("\n", $out);
    }
}
