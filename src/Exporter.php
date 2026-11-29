<?php
declare(strict_types=1);

namespace WarCreator;

class Exporter
{
    private const SLOT_LABELS = [
        'lord' => 'SEIGNEURS',
        'hero' => 'HÉROS',
        'core' => 'UNITÉS DE BASE',
        'special' => 'UNITÉS SPÉCIALES',
        'rare' => 'UNITÉS RARES',
    ];

    public function toPlainText(array $army, array $roster, array $eval): string
    {
        $lines = [];
        $title = trim((string)($roster['name'] ?? '')) ?: ("Armée " . $army['name']);
        $modeLabel = $eval['limits']['label'] ?? 'Format Standard V6';
        $status = $eval['valid'] ? 'VALIDE (V6)' : 'NON VALIDE (' . count($eval['errors']) . ' erreur(s))';

        $lines[] = str_repeat('=', 64);
        $lines[] = mb_strtoupper($title) . " — " . $army['name'];
        $lines[] = "Édition : Warhammer Battle 6e édition (V6) | {$army['book']}";
        $lines[] = "Format  : {$modeLabel} | Points : {$eval['total_points']} / {$eval['limits']['points_limit']} pts";
        $lines[] = "Statut  : {$status} | Figurines : {$eval['total_models']}";
        $lines[] = str_repeat('=', 64);
        $lines[] = "";

        $bySlot = ['lord' => [], 'hero' => [], 'core' => [], 'special' => [], 'rare' => []];
        foreach ($eval['entries'] as $e) {
            $bySlot[$e['slot']][] = $e;
        }

        foreach (self::SLOT_LABELS as $slotKey => $slotTitle) {
            if (empty($bySlot[$slotKey])) {
                continue;
            }
            $slotPts = $eval['category_points'][$slotKey] ?? 0;
            $lines[] = "--- {$slotTitle} ({$slotPts} pts) ---";
            foreach ($bySlot[$slotKey] as $e) {
                $qty = $e['variable_size'] ? "{$e['size']}× " : "";
                $tags = [];
                if ($e['is_general']) $tags[] = 'GÉNÉRAL';
                if ($e['is_bsb']) $tags[] = 'GRANDE BANNIÈRE';
                if ($e['wizard_level'] > 0) {
                    $loreTxt = $e['lore'] !== '' ? " — {$e['lore']}" : '';
                    $tags[] = "Sorcier Niv.{$e['wizard_level']}{$loreTxt}";
                }
                $tagStr = $tags ? ' [' . implode(', ', $tags) . ']' : '';
                $displayName = $e['custom_name'] !== '' ? "{$e['custom_name']} ({$e['name']})" : $e['name'];
                $lines[] = "• {$qty}{$displayName}{$tagStr} ..... {$e['costs']['total']} pts";

                $details = [];
                if (!empty($e['default_equipment'])) {
                    $details[] = "Équipement de base : " . implode(', ', $e['default_equipment']);
                }
                if (!empty($e['resolved_options'])) {
                    $opts = array_map(fn($o) => "{$o['name']} (+{$o['cost']} pts)", $e['resolved_options']);
                    $details[] = "Options : " . implode(', ', $opts);
                }
                if (!empty($e['resolved_command'])) {
                    $cmds = array_map(fn($c) => "{$c['name']} (+{$c['cost']} pts)", $e['resolved_command']);
                    $details[] = "État-major : " . implode(', ', $cmds);
                }
                if (!empty($e['resolved_mount'])) {
                    $m = $e['resolved_mount'];
                    $details[] = "Monture : {$m['name']} (+{$m['cost']} pts)";
                }
                if (!empty($e['resolved_magic_items'])) {
                    $mis = array_map(fn($mi) => "{$mi['name']} ({$mi['cost']} pts)", $e['resolved_magic_items']);
                    $details[] = "Objets magiques : " . implode(', ', $mis);
                }
                foreach ($details as $d) {
                    $lines[] = "    {$d}";
                }
            }
            $lines[] = "";
        }

        $ms = $eval['magic_summary'];
        $s = $eval['slots'];
        $lines[] = "--- RÉSUMÉ TACTIQUE V6 ---";
        $charCnt = (int)($eval['character_count'] ?? 0);
        $unitCnt = (int)($eval['unit_count'] ?? 0);
        $lines[] = "Total : {$eval['total_points']} / {$eval['limits']['points_limit']} pts | Figurines : {$eval['total_models']} | Personnages : {$charCnt} | Unités : {$unitCnt}";
        $lines[] = "Schéma : Personnages {$s['characters_total']}/{$eval['limits']['max_characters']} (Seigneurs {$s['lords']}/{$eval['limits']['max_lords']}) | Base {$s['core_counted']}/{$eval['limits']['min_core']}+ | Spécial {$s['special']}/{$eval['limits']['max_special']} | Rare {$s['rare']}/{$eval['limits']['max_rare']}";
        if (!empty($ms['is_khemri_incantations'])) {
            $lines[] = "Magie  : Incantations de Nehekhara (auto) | Dés de Dissipation : {$ms['total_dispel_dice']}";
        } else {
            $lines[] = "Magie  : Dés de Pouvoir : {$ms['total_casting_dice']} | Dés de Dissipation : {$ms['total_dispel_dice']}";
        }

        if (!empty($eval['errors'])) {
            $lines[] = "";
            $lines[] = "ERREURS DE VALIDATION V6 :";
            foreach ($eval['errors'] as $err) {
                $lines[] = "  [!] {$err}";
            }
        }

        return implode("\n", $lines);
    }

    public function toBBCode(array $army, array $roster, array $eval): string
    {
        $title = trim((string)($roster['name'] ?? '')) ?: ("Armée " . $army['name']);
        $out = [];
        $out[] = "[b][size=150]{$title} — {$army['name']}[/size][/b]";
        $out[] = "[i]Warhammer Battle V6 ({$army['book']}) — {$eval['total_points']} / {$eval['limits']['points_limit']} pts[/i]\n";

        $bySlot = ['lord' => [], 'hero' => [], 'core' => [], 'special' => [], 'rare' => []];
        foreach ($eval['entries'] as $e) {
            $bySlot[$e['slot']][] = $e;
        }

        foreach (self::SLOT_LABELS as $slotKey => $slotTitle) {
            if (empty($bySlot[$slotKey])) continue;
            $slotPts = $eval['category_points'][$slotKey] ?? 0;
            $out[] = "[b][u]{$slotTitle} ({$slotPts} pts)[/u][/b]";
            foreach ($bySlot[$slotKey] as $e) {
                $qty = $e['variable_size'] ? "{$e['size']}× " : "";
                $tags = [];
                if ($e['is_general']) $tags[] = "Général";
                if ($e['is_bsb']) $tags[] = "Grande Bannière";
                if ($e['wizard_level'] > 0) $tags[] = "Niv.{$e['wizard_level']}" . ($e['lore'] ? " ({$e['lore']})" : "");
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
        $out[] = "[b]Total : {$eval['total_points']} pts[/b] | Figurines : {$eval['total_models']} | Personnages : {$charCnt} | Unités : {$unitCnt} | Pouvoir : {$ms['total_casting_dice']}D | Dissipation : {$ms['total_dispel_dice']}D";
        return implode("\n", $out);
    }
}
