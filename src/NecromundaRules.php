<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/**
 * Règles Necromunda : catalogue, normalisation des gangs, coûts, profils et composition.
 */
class NecromundaRules
{
    private const MAX_FIGHTERS = 60;
    private const MAX_LIST = 40;
    private const MAX_AMOUNT = 100000;
    private const STATUSES = ['active', 'recovery', 'captured', 'dead', 'retired'];
    private const STATS = ['M', 'WS', 'BS', 'S', 'T', 'W', 'I', 'A', 'Ld', 'Cl', 'Wil', 'Int'];

    private array $catalog;

    public function __construct(?string $path = null)
    {
        $file = $path ?? dirname(__DIR__) . '/data/necromunda.json';
        $decoded = json_decode((string)file_get_contents($file), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Catalogue Necromunda illisible.', 500);
        }
        $this->catalog = $decoded;
    }

    public function catalog(): array
    {
        return $this->catalog;
    }

    public function house(string $id): array
    {
        foreach ($this->catalog['houses'] as $house) {
            if ($house['id'] === $id) {
                return $house;
            }
        }
        throw new RuntimeException("Maison Necromunda inconnue : {$id}", 400);
    }

    /**
     * Nettoie un gang reçu du navigateur. Les coûts et profils du catalogue font toujours foi.
     */
    public function normalize(array $in): array
    {
        $house = $this->house($this->text($in['house_id'] ?? '', 40));
        $founded = !empty($in['founded']);
        $budget = $house['ruleset'] === 'libre'
            ? $this->int($in['budget'] ?? $this->catalog['starting_credits'], 0, self::MAX_AMOUNT)
            : (int)$this->catalog['starting_credits'];

        $fighters = [];
        $seen = [];
        foreach (array_slice($this->rows($in['fighters'] ?? null), 0, self::MAX_FIGHTERS) as $i => $row) {
            $fighter = $this->normalizeFighter($row, $house, $founded);
            if ($fighter['uid'] === '' || isset($seen[$fighter['uid']])) {
                $fighter['uid'] = 'f' . $i . '_' . bin2hex(random_bytes(3));
            }
            $seen[$fighter['uid']] = true;
            $fighters[] = $fighter;
        }

        $stash = [];
        foreach (array_slice($this->rows($in['stash'] ?? null), 0, 200) as $item) {
            $stash[] = $this->normalizeItem($item, $house, true);
        }
        $log = [];
        foreach (array_slice($this->rows($in['log'] ?? null), -200) as $line) {
            $log[] = ['at' => $this->text($line['at'] ?? '', 30), 'text' => $this->text($line['text'] ?? '', 240)];
        }

        $gang = [
            'name' => $this->text($in['name'] ?? '', 120) ?: 'Gang ' . $house['name'],
            'house_id' => $house['id'],
            'founded' => $founded,
            'budget' => $budget,
            'reputation' => $this->int($in['reputation'] ?? $this->catalog['starting_reputation'], 0, 1000),
            'credits' => 0,
            'notes' => mb_substr((string)(is_scalar($in['notes'] ?? '') ? $in['notes'] ?? '' : ''), 0, 10000, 'UTF-8'),
            'fighters' => $fighters,
            'stash' => $founded ? $stash : [],
            'log' => $log,
        ];
        // Avant la fondation, le magot est ce qui reste du budget ; ensuite, il vit avec la campagne.
        $gang['credits'] = $founded
            ? $this->int($in['credits'] ?? 0, 0, self::MAX_AMOUNT)
            : $budget - $this->rating($gang);
        return $gang;
    }

    public function evaluate(array $gang): array
    {
        $house = $this->house($gang['house_id']);
        $errors = [];
        $warnings = [];
        $counts = array_fill_keys(array_column($this->catalog['categories'], 'id'), 0);
        $details = [];
        $gangersWithSpecial = 0;

        foreach ($gang['fighters'] as $fighter) {
            $slots = $this->weaponSlots($fighter);
            $details[$fighter['uid']] = [
                'cost' => $this->fighterCost($fighter),
                'stats' => $this->effectiveStats($fighter),
                'weapon_slots' => $slots,
            ];
            if (!$this->isOnRoster($fighter)) {
                continue;
            }
            $counts[$fighter['category']]++;
            if ($slots > (int)$this->catalog['max_weapon_slots']) {
                $errors[] = "{$fighter['name']} porte trop d'armes ({$slots} emplacements sur 3, une arme encombrante en prend 2).";
            }
            if ($house['ruleset'] !== 'gang_war') {
                continue;
            }
            $cats = array_column($fighter['equipment'], 'category');
            if ($fighter['category'] === 'ganger') {
                $gangersWithSpecial += in_array('special', $cats, true) ? 1 : 0;
                if (in_array('heavy', $cats, true)) {
                    $errors[] = "{$fighter['name']} : un Ganger ne peut pas porter d'arme lourde.";
                }
            }
            if ($fighter['category'] === 'juve') {
                foreach ($fighter['equipment'] as $item) {
                    if ($item['category'] === 'wargear') {
                        continue;
                    }
                    if (!in_array($item['category'], ['pistol', 'melee'], true) || $item['cost'] > 20) {
                        $errors[] = "{$fighter['name']} : un Kid n'a droit qu'aux pistolets et armes de corps à corps de 20 crédits maximum.";
                        break;
                    }
                }
            }
        }

        if ($counts['leader'] !== 1) {
            $errors[] = $counts['leader'] === 0 ? 'Le gang doit avoir un Chef.' : 'Le gang ne peut avoir qu\'un seul Chef.';
        }
        $support = $counts['brute'] + $counts['hanger_on'];
        if ($house['ruleset'] === 'gang_war') {
            $maxChampions = 2 + intdiv($gang['reputation'], 10);
            if ($counts['champion'] > $maxChampions) {
                $errors[] = "Trop de Champions : {$counts['champion']} pour un maximum de {$maxChampions}.";
            }
            $others = $counts['leader'] + $counts['champion'] + $counts['juve'];
            if ($counts['ganger'] < $others) {
                $errors[] = "Il faut au moins autant de Gangers ({$counts['ganger']}) que de Chefs, Champions et Kids réunis ({$others}).";
            }
            if (!$gang['founded'] && $gangersWithSpecial > 1) {
                $errors[] = 'À la fondation, un seul Ganger peut porter une arme spéciale.';
            }
        } elseif ($support > array_sum($counts) - $support) {
            $warnings[] = 'Édition 2026 : les Brutes et Acolytes ne peuvent pas être plus nombreux que le reste du gang.';
        }
        if (!$gang['founded'] && $gang['credits'] < 0) {
            $errors[] = 'Budget de départ dépassé de ' . abs($gang['credits']) . ' crédits.';
        }

        $rating = $this->rating($gang);
        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'rating' => $rating,
            'wealth' => $rating + ($gang['founded'] ? $gang['credits'] + array_sum(array_column($gang['stash'], 'cost')) : 0),
            'credits' => $gang['credits'],
            'fighter_count' => array_sum($counts),
            'counts' => $counts,
            'fighters' => (object)$details,
        ];
    }

    public function rating(array $gang): int
    {
        $total = 0;
        foreach ($gang['fighters'] as $fighter) {
            if ($this->isOnRoster($fighter)) {
                $total += $this->fighterCost($fighter);
            }
        }
        return $total;
    }

    public function fighterCost(array $fighter): int
    {
        return $fighter['cost']
            + array_sum(array_column($fighter['equipment'], 'cost'))
            + array_sum(array_column($fighter['advances'], 'credits'));
    }

    /** Une amélioration (+1) fait passer « 4+ » à « 3+ » et « 3 » à « 4 ». */
    public function effectiveStats(array $fighter): array
    {
        $stats = $fighter['stats'];
        $mods = array_fill_keys(self::STATS, 0);
        foreach ($fighter['advances'] as $advance) {
            if ($advance['stat'] !== '') {
                $mods[$advance['stat']]++;
            }
        }
        foreach ($fighter['injuries'] as $injury) {
            foreach ($this->injury($injury['id'])['mods'] ?? [] as $stat => $mod) {
                $mods[$stat] += $mod;
            }
        }
        foreach ($mods as $stat => $mod) {
            $value = $stats[$stat];
            if ($mod === 0 || !preg_match('/^(\d+)(\+?)$/', $value, $m)) {
                continue;
            }
            $stats[$stat] = $m[2] === '+'
                ? max(2, (int)$m[1] - $mod) . '+'
                : (string)max($stat === 'M' ? 0 : 1, (int)$m[1] + $mod);
        }
        return $stats;
    }

    private function normalizeFighter(array $row, array $house, bool $founded): array
    {
        $typeId = $this->text($row['type'] ?? 'custom', 40);
        $type = null;
        foreach ($house['fighters'] as $candidate) {
            if ($candidate['id'] === $typeId) {
                $type = $candidate;
            }
        }

        if ($type !== null) {
            $category = $type['category'];
            $cost = (int)$type['cost'];
            $stats = $type['stats'];
            $defaultName = $type['name'];
        } else {
            $category = $this->text($row['category'] ?? '', 20);
            if (!in_array($category, array_column($this->catalog['categories'], 'id'), true)) {
                $category = 'ganger';
            }
            $cost = $this->int($row['cost'] ?? 0, 0, 5000);
            $stats = [];
            foreach (self::STATS as $stat) {
                $value = $this->text(((array)($row['stats'] ?? []))[$stat] ?? '', 4);
                $stats[$stat] = preg_match('/^\d{1,2}\+?$/', $value) ? $value : '-';
            }
            $defaultName = 'Combattant';
        }

        $advances = [];
        foreach (array_slice($this->rows($row['advances'] ?? null), 0, self::MAX_LIST) as $advance) {
            $stat = $this->text($advance['stat'] ?? '', 4);
            $advances[] = [
                'label' => $this->text($advance['label'] ?? '', 80) ?: 'Progression',
                'stat' => in_array($stat, self::STATS, true) ? $stat : '',
                'xp' => $this->int($advance['xp'] ?? 0, 0, 500),
                'credits' => $this->int($advance['credits'] ?? 0, 0, 1000),
            ];
        }
        $injuries = [];
        foreach (array_slice($this->rows($row['injuries'] ?? null), 0, self::MAX_LIST) as $injury) {
            $known = $this->injury($this->text($injury['id'] ?? '', 20));
            if ($known !== null) {
                $injuries[] = ['id' => $known['id'], 'name' => $known['name']];
            }
        }
        $equipment = [];
        foreach (array_slice($this->rows($row['equipment'] ?? null), 0, self::MAX_LIST) as $item) {
            $equipment[] = $this->normalizeItem($item, $house, $founded);
        }
        $status = (string)$this->text($row['status'] ?? 'active', 12);

        return [
            'uid' => preg_replace('/[^a-zA-Z0-9_-]/', '', $this->text($row['uid'] ?? '', 40)) ?? '',
            'type' => $type !== null ? $type['id'] : 'custom',
            'category' => $category,
            'name' => $this->text($row['name'] ?? '', 80) ?: $defaultName,
            'cost' => $cost,
            'stats' => $stats,
            'armour' => $type !== null ? $type['armour'] : $this->text($row['armour'] ?? '', 60),
            'equipment' => $equipment,
            'skills' => $this->text($row['skills'] ?? '', 400),
            'advances' => $advances,
            'injuries' => $injuries,
            'xp' => $this->int($row['xp'] ?? 0, 0, 10000),
            'status' => $founded && in_array($status, self::STATUSES, true) ? $status : 'active',
        ];
    }

    /**
     * À la fondation le prix vient du catalogue ; ensuite on garde le prix réellement payé.
     */
    private function normalizeItem(array $row, array $house, bool $keepPrice): array
    {
        $id = $this->text($row['id'] ?? '', 40);
        foreach ($house['equipment'] as $known) {
            if ($known['id'] === $id) {
                return [
                    'id' => $id,
                    'name' => $known['name'],
                    'category' => $known['category'],
                    'cost' => $keepPrice ? $this->int($row['cost'] ?? $known['cost'], 0, 5000) : (int)$known['cost'],
                    'unwieldy' => !empty($known['unwieldy']),
                ];
            }
        }
        $category = $this->text($row['category'] ?? '', 20);
        return [
            'id' => '',
            'name' => $this->text($row['name'] ?? '', 80) ?: 'Objet',
            'category' => in_array($category, array_column($this->catalog['item_categories'], 'id'), true) ? $category : 'wargear',
            'cost' => $this->int($row['cost'] ?? 0, 0, 5000),
            'unwieldy' => !empty($row['unwieldy']),
        ];
    }

    private function weaponSlots(array $fighter): int
    {
        $weapons = array_column(array_filter($this->catalog['item_categories'], static fn($c) => $c['weapon']), 'id');
        $slots = 0;
        foreach ($fighter['equipment'] as $item) {
            if (in_array($item['category'], $weapons, true)) {
                $slots += $item['unwieldy'] ? 2 : 1;
            }
        }
        return $slots;
    }

    private function isOnRoster(array $fighter): bool
    {
        return !in_array($fighter['status'], ['dead', 'retired'], true);
    }

    private function injury(string $id): ?array
    {
        foreach ($this->catalog['injuries'] as $injury) {
            if ($injury['id'] === $id) {
                return $injury;
            }
        }
        return null;
    }

    /** @return list<array> */
    private function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string)$value), 0, $max, 'UTF-8') : '';
    }

    private function int(mixed $value, int $min, int $max): int
    {
        return is_numeric($value) ? (int)max($min, min($max, (float)$value)) : $min;
    }
}
