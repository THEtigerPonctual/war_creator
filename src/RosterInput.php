<?php
declare(strict_types=1);

namespace WarCreator;

/**
 * Remet à plat une liste reçue du navigateur (ou relue en base) : types stricts, longueurs bornées,
 * champs inconnus retirés. Une liste publique est ouverte par d'autres joueurs, son contenu n'est donc pas sûr.
 */
class RosterInput
{
    private const MAX_ENTRIES = 200;
    private const MAX_IDS = 100;

    public static function roster(array $in): array
    {
        $texts = ['id' => 80, 'game_system' => 16, 'edition_id' => 32, 'army_id' => 64, 'name' => 140, 'mode' => 32, 'chaos_general_faction' => 32, 'notes' => 20000, 'author_username' => 40];
        foreach ($texts as $key => $max) {
            if (isset($in[$key])) {
                $in[$key] = self::text($in[$key], $max);
            }
        }
        if (isset($in['points_limit'])) {
            $in['points_limit'] = self::int($in['points_limit'], 0, 50000);
        }
        $in['custom_rules'] = self::customRules($in['custom_rules'] ?? null);
        $in['entries'] = self::entries($in['entries'] ?? null);
        return $in;
    }

    public static function entries(mixed $in): array
    {
        $out = [];
        foreach (array_slice(is_array($in) ? array_values($in) : [], 0, self::MAX_ENTRIES) as $i => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $clean = [
                'uid' => preg_replace('/[^a-zA-Z0-9_-]/', '', self::text($entry['uid'] ?? '', 64)) ?: 'u_' . $i,
                'unit_id' => self::text($entry['unit_id'] ?? '', 160),
                'custom_name' => self::text($entry['custom_name'] ?? '', 120),
            ];
            // Sans effectif, le calcul prend le minimum de l'unité
            if (isset($entry['size'])) {
                $clean['size'] = self::int($entry['size'], 1, 9999);
            }
            // Coût recopié du livre d'armée par le joueur : absent, le calcul du catalogue s'applique
            if (is_numeric($entry['custom_cost'] ?? null)) {
                $clean['custom_cost'] = self::int($entry['custom_cost'], 0, 99999);
            }
            $out[] = $clean + [
                'options' => self::ids($entry['options'] ?? null),
                'command' => self::ids($entry['command'] ?? null),
                'mount' => self::text($entry['mount'] ?? '', 160) ?: null,
                'wizard_level' => self::int($entry['wizard_level'] ?? 0, 0, 10),
                'lore' => self::text($entry['lore'] ?? '', 120),
                'is_general' => !empty($entry['is_general']),
                'is_bsb' => !empty($entry['is_bsb']),
                'magic_items' => self::ids($entry['magic_items'] ?? null),
            ];
        }
        return $out;
    }

    public static function customRules(mixed $in): array
    {
        $out = [];
        foreach (array_slice(is_array($in) ? $in : [], 0, 60, true) as $key => $value) {
            if (preg_match('/^[a-z0-9_]{1,64}$/i', (string)$key) !== 1 || !is_scalar($value)) {
                continue;
            }
            $out[$key] = is_string($value) ? self::text($value, 64) : $value;
        }
        return $out;
    }

    /** @return list<string> */
    private static function ids(mixed $in): array
    {
        $ids = array_filter(is_array($in) ? $in : [], static fn(mixed $v): bool => is_string($v) || is_int($v));
        return array_map(static fn(mixed $v): string => self::text($v, 160), array_slice(array_values($ids), 0, self::MAX_IDS));
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr((string)$value, 0, $max, 'UTF-8') : '';
    }

    private static function int(mixed $value, int $min, int $max): int
    {
        return is_numeric($value) ? max($min, min($max, (int)$value)) : $min;
    }
}
