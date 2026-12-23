<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/**
 * État d'un gang : nettoyage des données reçues, coûts, profils, accès aux compétences,
 * armurerie et contrôle de composition. Tous les coûts sont relus dans le catalogue.
 */
class NecromundaGang
{
    public const STATUSES = ['active', 'recovery', 'critical', 'captured'];

    public function __construct(private NecromundaRepository $repo)
    {
    }

    public static function uid(string $prefix): string
    {
        return $prefix . bin2hex(random_bytes(5));
    }

    public function create(string $gangId, string $name = ''): array
    {
        $catalog = $this->repo->gang($gangId);
        return $this->normalize([
            'gang_id' => $gangId,
            'name' => trim($name) !== '' ? $name : 'Mon gang — ' . $catalog['name'],
            'phase' => 'creation',
        ]);
    }

    // ------------------------------------------------------------------ Nettoyage

    public function normalize(array $in, bool $withCheckpoint = true): array
    {
        $rules = $this->repo->rules();
        if (isset($in['house_id']) && $this->repo->edition() === '2017') {
            $in = Necromunda2017Import::gang($in, $this->repo);
        }
        $catalog = $this->repo->gang((string)($in['gang_id'] ?? ''));
        $phases = ['creation', 'occupation', 'downtime', 'takeover', 'ended'];
        $settings = is_array($in['settings'] ?? null) ? $in['settings'] : [];
        $totals = is_array($in['totals'] ?? null) ? $in['totals'] : [];

        $gang = [
            'id' => preg_replace('/[^a-zA-Z0-9_-]/', '', self::text($in['id'] ?? '', 80)),
            'gang_id' => $catalog['id'],
            'edition_id' => $rules['edition']['id'],
            'name' => self::text($in['name'] ?? '', 140) ?: $catalog['name'],
            'notes' => self::text($in['notes'] ?? '', 10000),
            'is_public' => !empty($in['is_public']),
            'phase' => in_array($in['phase'] ?? '', $phases, true) ? $in['phase'] : 'creation',
            'cycle' => self::int($in['cycle'] ?? 1, 1, 99),
            'credits' => self::int($in['credits'] ?? 0, 0, 1000000),
            'reputation' => self::int($in['reputation'] ?? $rules['creation']['reputation'], $this->minReputation(), 999),
            'settings' => $this->normalizeSettings($settings, $catalog, $rules),
            'fighters' => [],
            'stash' => $this->normalizeItems($in['stash'] ?? []),
            'territories' => [],
            'tactics' => [],
            'market' => null,
            'totals' => [],
            'memorial' => [],
            'chapters' => [],
            'carry' => null,
            'veterans' => [],
            'log' => [],
            'checkpoint' => null,
        ];
        foreach (['battles', 'wins', 'losses', 'draws', 'ooa'] as $key) {
            $gang['totals'][$key] = self::int($totals[$key] ?? 0, 0, 100000);
        }
        foreach (array_slice(self::list($in['fighters'] ?? []), 0, 80) as $raw) {
            $fighter = $this->normalizeFighter($raw, $catalog, $rules);
            if ($fighter !== null) {
                $gang['fighters'][] = $fighter;
            }
        }
        foreach (array_slice(self::list($in['territories'] ?? []), 0, 60) as $raw) {
            $territory = $this->repo->territory((string)($raw['id'] ?? ''));
            if ($territory !== null) {
                $gang['territories'][] = ['uid' => self::key($raw['uid'] ?? '', 't'), 'id' => $territory['id']];
            }
        }
        $tacticNames = array_column($rules['tactics'], 'name');
        foreach (array_slice(self::list($in['tactics'] ?? [], false), 0, 60) as $name) {
            if (in_array($name, $tacticNames, true)) {
                $gang['tactics'][] = $name;
            }
        }
        if ($gang['phase'] !== 'creation' && is_array($in['market'] ?? null)) {
            $gang['market'] = [
                'tp' => self::int($in['market']['tp'] ?? 0, 0, 99),
                'trading' => !empty($in['market']['trading']),
                'grant' => self::int($in['market']['grant'] ?? 0, 0, $rules['campaign']['downtime_grant']),
                'discounts' => [],
            ];
            foreach (array_slice(self::list($in['market']['discounts'] ?? []), 0, 30) as $d) {
                $gang['market']['discounts'][] = [
                    'kind' => ($d['kind'] ?? '') === 'hanger_on' ? 'hanger_on' : 'ganger',
                    'recruit' => self::text($d['recruit'] ?? '', 60),
                    'value' => self::int($d['value'] ?? 0, 0, 100),
                ];
            }
        }
        foreach (array_slice(self::list($in['memorial'] ?? []), -100) as $m) {
            $gang['memorial'][] = [
                'name' => self::text($m['name'] ?? '', 80), 'type' => self::text($m['type'] ?? '', 80),
                'xp' => self::int($m['xp'] ?? 0, 0, 9999), 'kills' => self::int($m['kills'] ?? 0, 0, 9999),
                'cycle' => self::int($m['cycle'] ?? 0, 0, 99), 'cause' => self::text($m['cause'] ?? '', 160),
                'campaign' => self::text($m['campaign'] ?? '', 120),
            ];
        }
        $this->normalizePast($gang, $in, $catalog, $rules);
        foreach (array_slice(self::list($in['log'] ?? []), -200) as $entry) {
            $gang['log'][] = $this->normalizeLog($entry);
        }
        if ($withCheckpoint && is_array($in['checkpoint'] ?? null) && is_array($in['checkpoint']['gang'] ?? null)) {
            $gang['checkpoint'] = [
                'label' => self::text($in['checkpoint']['label'] ?? '', 120),
                'gang' => $this->normalize(['gang_id' => $catalog['id']] + $in['checkpoint']['gang'], false),
            ];
        }
        return $gang;
    }

    public function minReputation(): int
    {
        return $this->repo->rules()['creation']['min_reputation'] ?? 1;
    }

    /** Campagnes passées, bonus de Triomphe en cours et, pendant la refondation, vétérans à reprendre. */
    private function normalizePast(array &$gang, array $in, array $catalog, array $rules): void
    {
        $triumphs = array_column($rules['triumphs'] ?? [], 'id');
        foreach (array_slice(self::list($in['chapters'] ?? []), -30) as $c) {
            $chapter = [
                'name' => self::text($c['name'] ?? '', 120), 'at' => self::text($c['at'] ?? '', 30),
                'triumphs' => array_values(array_unique(array_intersect(self::list($c['triumphs'] ?? [], false), $triumphs))),
            ];
            foreach (['cycles', 'battles', 'wins', 'losses', 'draws', 'ooa', 'territories', 'reputation', 'wealth', 'rating'] as $key) {
                $chapter[$key] = self::int($c[$key] ?? 0, 0, 1000000);
            }
            $gang['chapters'][] = $chapter;
        }
        if (!is_array($in['carry'] ?? null)) {
            return;
        }
        $gang['carry'] = [
            'triumph' => in_array($in['carry']['triumph'] ?? null, $triumphs, true) ? $in['carry']['triumph'] : '',
            'xp' => self::int($in['carry']['xp'] ?? 0, 0, 99),
        ];
        if ($gang['phase'] !== 'creation') {
            return;
        }
        foreach (array_slice(self::list($in['veterans'] ?? []), 0, 80) as $raw) {
            $veteran = $this->normalizeFighter($raw, $catalog, $rules);
            if ($veteran !== null) {
                $gang['veterans'][] = $veteran;
            }
        }
    }

    private function normalizeSettings(array $in, array $catalog, array $rules): array
    {
        $sets = array_column(array_slice($rules['skill_sets'], 0, 6), 'id');
        $ranks = array_values(array_unique(array_intersect(self::list($in['skill_ranks'] ?? [], false), $sets)));
        foreach (['shooting', 'savant', 'cunning', 'combat'] as $default) {
            if (count($ranks) < 4 && !in_array($default, $ranks, true)) {
                $ranks[] = $default;
            }
        }
        $pick = static fn(string $key, array $allowed): string =>
            in_array($in[$key] ?? null, $allowed, true) ? $in[$key] : $allowed[0];
        return [
            'budget' => self::int($in['budget'] ?? $rules['creation']['budget'], 100, 10000),
            'campaign_name' => self::text($in['campaign_name'] ?? '', 120),
            'free_edit' => !empty($in['free_edit']),
            'occupation_cycles' => self::int($in['occupation_cycles'] ?? ($this->repo->manual() ? 7 : 3), 1, 20),
            'takeover_cycles' => self::int($in['takeover_cycles'] ?? 3, 1, 20),
            'path' => $pick('path', ['pious', 'fanatic']),
            'affiliation' => $pick('affiliation', ['clanless', 'clan_house', 'mutant', 'aranthian']),
            'clan_house' => $pick('clan_house', ['house_cawdor', 'house_delaque', 'house_escher', 'house_goliath', 'house_van_saar', 'house_orlock']),
            'skill_ranks' => array_slice($ranks, 0, 4),
        ];
    }

    private function normalizeFighter(array $in, array $catalog, array $rules): ?array
    {
        $custom = null;
        $typeId = (string)($in['type_id'] ?? '');
        if ($typeId === 'custom') {
            $custom = $this->normalizeCustom(is_array($in['custom'] ?? null) ? $in['custom'] : [], $rules);
            $type = $custom;
        } else {
            $type = $this->resolveType($catalog, $typeId);
        }
        if ($type === null) {
            return null;
        }
        $known = array_merge($type['subtypes'], ['Leader', 'Champion', 'Ganger', 'Specialist', 'Prospect', 'Loner']);
        $subtypes = is_array($in['subtypes'] ?? null)
            ? array_values(array_unique(array_intersect(self::list($in['subtypes'], false), $known)))
            : $type['subtypes'];
        $mods = [];
        foreach (array_keys($rules['stats']) as $stat) {
            $delta = self::int($in['mods'][$stat] ?? 0, -10, 10);
            if ($delta !== 0) {
                $mods[$stat] = $delta;
            }
        }
        $xp = self::int($in['xp'] ?? $type['xp'], 0, 9999);
        $specs = array_column($rules['specializations'], 'id');
        $optionIds = array_column($type['options'] ?? [], 'id');
        $mutationIds = array_column($catalog['mutations'] ?? [], 'id');
        $legacies = $type['legacies'] ?? [];
        $allSkills = $this->allSkillNames();
        $injuries = [];
        foreach (array_slice(self::list($in['injuries'] ?? []), 0, 40) as $injury) {
            $stat = (string)($injury['stat'] ?? '');
            $injuries[] = [
                'id' => self::text($injury['id'] ?? '', 40),
                'fr' => self::text($injury['fr'] ?? '', 120),
                'stat' => isset($rules['stats'][$stat]) ? $stat : '',
                'delta' => self::int($injury['delta'] ?? 0, -1, 1),
                'cycle' => self::int($injury['cycle'] ?? 0, 0, 99),
            ];
        }
        return [
            'uid' => self::key($in['uid'] ?? '', 'f'),
            'type_id' => $typeId,
            'custom' => $custom,
            'role_type_id' => $this->repo->fighterType($catalog, (string)($in['role_type_id'] ?? '')) !== null ? $in['role_type_id'] : null,
            'name' => self::text($in['name'] ?? '', 80) ?: $type['name'],
            'notes' => self::text($in['notes'] ?? '', 1000),
            'profile' => self::int($in['profile'] ?? 0, 0, max(0, count($type['profiles'] ?? []) - 1)),
            'legacy' => in_array($in['legacy'] ?? null, $legacies, true) ? $in['legacy'] : ($legacies[0] ?? null),
            'archetype' => isset($rules['archetypes'][$in['archetype'] ?? '']) ? $in['archetype'] : 'brawler',
            'subtypes' => $subtypes,
            'specialization' => in_array('Specialist', $subtypes, true) && in_array($in['specialization'] ?? null, $specs, true) ? $in['specialization'] : null,
            'start_skill' => in_array($in['start_skill'] ?? null, $allSkills, true) ? $in['start_skill'] : null,
            'skills' => array_values(array_unique(array_intersect(self::list($in['skills'] ?? [], false), $allSkills))),
            'skills_text' => self::text($in['skills_text'] ?? '', 400),
            'options' => array_values(array_unique(array_intersect(self::list($in['options'] ?? [], false), $optionIds))),
            'mutations' => array_values(array_unique(array_intersect(self::list($in['mutations'] ?? [], false), $mutationIds))),
            'equipment' => $this->normalizeItems($in['equipment'] ?? []),
            'mods' => $mods,
            'value_add' => self::int($in['value_add'] ?? 0, 0, 5000),
            'xp' => $xp,
            'rank' => self::int($in['rank'] ?? $this->rankFor((int)$type['xp']), 0, count($rules['xp']['ranks'])),
            'injuries' => $injuries,
            'status' => in_array($in['status'] ?? '', self::STATUSES, true) ? $in['status'] : 'active',
            'ransom' => self::int($in['ransom'] ?? 0, 0, 60),
            'glitches' => self::int($in['glitches'] ?? 0, 0, 99),
            'kill_count' => self::int($in['kill_count'] ?? 0, 0, 9999),
            'kills' => self::int($in['kills'] ?? 0, 0, 9999),
            'battles' => self::int($in['battles'] ?? 0, 0, 9999),
            'owner' => isset($in['owner']) && is_string($in['owner']) ? self::key($in['owner'], 'f') : null,
            'melee_only' => !empty($in['melee_only']),
            'veteran' => !empty($in['veteran']),
        ];
    }

    public function normalizeCustom(array $in, ?array $rules = null): array
    {
        $rules ??= $this->repo->rules();
        $allowed = ['Leader', 'Champion', 'Ganger', 'Prospect', 'Brute', 'Hanger-on', 'Pet', 'Beast', 'Wyrd', 'Loner', 'Support'];
        $stats = [];
        foreach ($rules['stats'] as $key => [$min, $max, $mode]) {
            if ($this->repo->manual() && ($in['stats'][$key] ?? '') === '-') {
                $stats[$key] = '-';
                continue;
            }
            $value = self::int(preg_replace('/\D/', '', (string)($in['stats'][$key] ?? '')) ?: 4, $mode === 'target' ? 2 : 0, 12);
            $stats[$key] = $value . ($key === 'M' ? '"' : ($mode === 'target' ? '+' : ''));
        }
        return [
            'id' => 'custom',
            'name' => self::text($in['name'] ?? '', 80) ?: 'Combattant personnalisé',
            'type' => ($in['type'] ?? '') === 'Vehicle' ? 'Vehicle' : 'Fighter',
            'subtypes' => array_values(array_intersect($allowed, self::list($in['subtypes'] ?? [], false))) ?: ['Hanger-on'],
            'cost' => self::int($in['cost'] ?? 0, 0, 2000),
            'xp' => self::int($in['xp'] ?? 1, 0, 500),
            'stats' => $stats,
            'included' => self::text($in['included'] ?? '', 120),
            'skills' => [],
            'buy' => 'list',
            'lists' => [],
        ];
    }

    private function normalizeItems(mixed $in): array
    {
        $out = [];
        foreach (array_slice(self::list($in), 0, 100) as $raw) {
            $item = $this->repo->item((string)($raw['id'] ?? ''), (string)($raw['list'] ?? ''));
            if ($item === null || $item['kind'] === 'pet') {
                continue;
            }
            $upgradeIds = array_column($item['upgrades'] ?? [], 'id');
            $out[] = [
                'uid' => self::key($raw['uid'] ?? '', 'i'),
                'id' => $item['id'],
                'list' => $item['list'],
                'upgrades' => array_values(array_unique(array_intersect(self::list($raw['upgrades'] ?? [], false), $upgradeIds))),
                'fresh' => !empty($raw['fresh']),
            ];
        }
        return $out;
    }

    private function normalizeLog(array $in): array
    {
        $entry = [
            'type' => self::text($in['type'] ?? '', 20),
            'title' => self::text($in['title'] ?? '', 200),
            'at' => self::text($in['at'] ?? '', 30),
            'cycle' => self::int($in['cycle'] ?? 0, 0, 99),
            'result' => self::text($in['result'] ?? '', 10),
            'lines' => [],
            'rating' => self::int($in['rating'] ?? 0, 0, 1000000),
            'wealth' => self::int($in['wealth'] ?? 0, 0, 1000000),
            'reputation' => self::int($in['reputation'] ?? 0, 0, 999),
        ];
        foreach (array_slice(self::list($in['lines'] ?? [], false), 0, 120) as $line) {
            $entry['lines'][] = self::text($line, 300);
        }
        if (!empty($in['ref'])) {
            // Bataille saisie par l'arbitre d'une campagne partagée ; « reported » : XP et blessures notées par le joueur.
            $entry['ref'] = self::int($in['ref'], 1, PHP_INT_MAX);
            $entry['reported'] = !empty($in['reported']);
        }
        return $entry;
    }

    // ------------------------------------------------------------------ Lecture

    public function typeOf(array $gang, array $fighter): array
    {
        return $fighter['custom'] ?? $this->resolveType($this->repo->gang($gang['gang_id']), $fighter['type_id'])
            ?? throw new RuntimeException('Type de combattant inconnu.', 400);
    }

    /** Type du gang, ou animal d'un autre gang (héritage de Venator, affiliation de Paria). */
    public function resolveType(array $catalog, string $typeId): ?array
    {
        $type = $this->repo->fighterType($catalog, $typeId);
        if ($type !== null) {
            return $type;
        }
        foreach ($this->repo->index()['gangs'] as $meta) {
            $type = $this->repo->fighterType($this->repo->gang($meta['id']), $typeId);
            if ($type !== null && in_array('Pet', $type['subtypes'], true)) {
                return $type;
            }
        }
        return null;
    }

    /** Un Champion promu chef prend le rôle (listes, compétences) du chef de son gang. */
    public function roleOf(array $gang, array $fighter): array
    {
        if ($fighter['role_type_id'] !== null) {
            return $this->repo->fighterType($this->repo->gang($gang['gang_id']), $fighter['role_type_id']);
        }
        return $this->typeOf($gang, $fighter);
    }

    public static function is(array $fighter, string ...$subtypes): bool
    {
        return array_intersect($fighter['subtypes'], $subtypes) !== [];
    }

    public function itemCost(array $owned): int
    {
        $item = $this->repo->item($owned['id'], $owned['list']);
        $cost = (int)($item['cost'] ?? 0);
        foreach ($item['upgrades'] ?? [] as $upgrade) {
            if (in_array($upgrade['id'], $owned['upgrades'], true)) {
                $cost += (int)$upgrade['cost'];
            }
        }
        return $cost;
    }

    public function itemTp(array $owned): int
    {
        $item = $this->repo->item($owned['id'], $owned['list']);
        $tp = (int)($item['tp'] ?? 0);
        foreach ($item['upgrades'] ?? [] as $upgrade) {
            if (in_array($upgrade['id'], $owned['upgrades'], true)) {
                $tp += (int)($upgrade['tp'] ?? 0);
            }
        }
        return $tp;
    }

    public function fighterCost(array $gang, array $fighter): int
    {
        $cost = $this->baseCost($gang, $fighter) + $fighter['value_add'];
        foreach ($fighter['equipment'] as $item) {
            $cost += $this->itemCost($item);
        }
        return $cost;
    }

    /** Coût de recrutement : profil, options et mutations, sans l'équipement acheté. */
    public function baseCost(array $gang, array $fighter): int
    {
        $type = $this->typeOf($gang, $fighter);
        $cost = (int)$type['cost'];
        foreach ($type['options'] ?? [] as $option) {
            $cost += in_array($option['id'], $fighter['options'], true) ? (int)$option['cost'] : 0;
        }
        foreach ($this->repo->gang($gang['gang_id'])['mutations'] ?? [] as $mutation) {
            $cost += in_array($mutation['id'], $fighter['mutations'], true) ? (int)$mutation['cost'] : 0;
        }
        return $cost;
    }

    public function rating(array $gang): int
    {
        return array_sum(array_map(fn(array $f): int => $this->fighterCost($gang, $f), $gang['fighters']));
    }

    public function stashValue(array $gang): int
    {
        return array_sum(array_map(fn(array $i): int => $this->itemCost($i), $gang['stash']));
    }

    /** Crédits disponibles : solde du budget pendant la création, réserve ensuite. */
    public function creditsLeft(array $gang): int
    {
        return $gang['phase'] === 'creation'
            ? $gang['settings']['budget'] - $this->rating($gang) - $this->stashValue($gang)
            : $gang['credits'];
    }

    public function reputation(array $gang): int
    {
        $total = $gang['reputation'];
        if ($gang['gang_id'] !== 'spyre_hunting') {
            foreach ($gang['territories'] as $held) {
                $total += (int)($this->repo->territory($held['id'])['reputation'] ?? 0);
            }
        }
        return $total;
    }

    public function rankFor(int $xp): int
    {
        return count(array_filter($this->repo->rules()['xp']['ranks'], static fn(int $t): bool => $xp >= $t));
    }

    /** Valeur d'une caractéristique après avancées et blessures ; une valeur variable (*, 3+D3) reste telle quelle. */
    public function stat(array $gang, array $fighter, string $stat): string
    {
        $type = $this->typeOf($gang, $fighter);
        $base = (string)($type['profiles'][$fighter['profile']][$stat] ?? $type['stats'][$stat]);
        $delta = $fighter['mods'][$stat] ?? 0;
        if ($delta === 0 || preg_match('/^(\d+)(["+]?)$/', $base, $m) !== 1) {
            return $base;
        }
        [$min, $max, $mode] = $this->repo->rules()['stats'][$stat];
        $value = (int)$m[1] + ($mode === 'target' ? -$delta : $delta);
        return max($min, min($max, $value)) . $m[2];
    }

    /** Peut-on améliorer (+1) ou réduire (-1) cette caractéristique sans dépasser les limites ? */
    public function canShift(array $gang, array $fighter, string $stat, int $delta): bool
    {
        if (preg_match('/^(\d+)["+]?$/', $this->stat($gang, $fighter, $stat), $m) !== 1) {
            return false;
        }
        [$min, $max, $mode] = $this->repo->rules()['stats'][$stat];
        $value = (int)$m[1] + ($mode === 'target' ? -$delta : $delta);
        return $value >= $min && $value <= $max;
    }

    public function skillsOf(array $gang, array $fighter): array
    {
        $skills = array_merge($this->typeOf($gang, $fighter)['skills'] ?? [], $fighter['skills']);
        if ($fighter['start_skill'] !== null) {
            $skills[] = $fighter['start_skill'];
        }
        foreach ($this->repo->rules()['specializations'] as $spec) {
            if ($spec['id'] === $fighter['specialization']) {
                $skills[] = $spec['skill'];
            }
        }
        if (self::is($fighter, 'Leader', 'Champion') && $this->repo->rules()['skill_sets'] !== []) {
            $skills[] = 'Inspiring';
        }
        return array_values(array_unique($skills));
    }

    /** @return array{primary: string[], secondary: string[]} identifiants de listes de compétences */
    public function access(array $gang, array $fighter): array
    {
        $role = $this->roleOf($gang, $fighter);
        if (isset($role['access_by_archetype'])) {
            $archetype = self::is($fighter, 'Champion') ? $fighter['archetype'] : $this->leaderArchetype($gang, $fighter);
            $access = $role['access_by_archetype'][$archetype];
        } elseif ($gang['gang_id'] === 'venator' && $fighter['custom'] === null) {
            [$a, $b, $c, $d] = $gang['settings']['skill_ranks'];
            $access = match (true) {
                self::is($fighter, 'Leader') => ['primary' => [$a, $b], 'secondary' => [$c, $d]],
                self::is($fighter, 'Champion') => ['primary' => [$a, $b], 'secondary' => [$c]],
                default => ['primary' => [$a], 'secondary' => [$b, $c]],
            };
        } else {
            $access = $role['access'] ?? ['primary' => [], 'secondary' => []];
        }
        if (self::is($fighter, 'Wyrd')) {
            if (isset($this->repo->rules()['wyrd_powers'][$gang['gang_id']])) {
                $access['primary'][] = 'wyrd_gang';
            }
            $access['secondary'][] = 'wyrd_generic';
        }
        return ['primary' => $access['primary'], 'secondary' => $access['secondary']];
    }

    /** Compétences d'une liste que ce combattant ne possède pas encore et peut utiliser. */
    public function skillsInSet(array $gang, array $fighter, string $setId): array
    {
        $rules = $this->repo->rules();
        $names = match ($setId) {
            'wyrd_gang' => $rules['wyrd_powers'][$gang['gang_id']] ?? [],
            'wyrd_generic' => $rules['wyrd_powers']['generic'],
            default => [],
        };
        foreach ($rules['skill_sets'] as $set) {
            if ($set['id'] === $setId) {
                $names = array_column($set['skills'], 'id');
            }
        }
        if ($this->typeOf($gang, $fighter)['type'] === 'Vehicle') {
            $allowed = $rules['vehicle_skills'];
            if (self::is($fighter, 'Walker')) {
                $allowed = array_merge($allowed, $rules['walker_skills']);
            }
            $names = array_intersect($names, $allowed);
        }
        return array_values(array_diff($names, $this->skillsOf($gang, $fighter)));
    }

    public function weaponSlots(array $gang, array $fighter): array
    {
        $type = $this->typeOf($gang, $fighter);
        $max = (int)($type['weapon_slots'] ?? $this->repo->rules()['creation']['weapon_slots']);
        foreach ($type['options'] ?? [] as $option) {
            if (in_array($option['id'], $fighter['options'], true)) {
                $max = max($max, (int)($option['weapon_slots'] ?? 0));
            }
        }
        if (in_array('extra_appendage', $fighter['mutations'], true)) {
            $max = max($max, 4);
        }
        $used = 0;
        $twoSlot = 0;
        $suspensors = 0;
        foreach ($fighter['equipment'] as $owned) {
            $item = $this->repo->item($owned['id'], $owned['list']);
            $used += $item['kind'] === 'weapon' ? (int)$item['slots'] : 0;
            $twoSlot += $item['kind'] === 'weapon' && $item['slots'] === 2 ? 1 : 0;
            $suspensors += $item['id'] === 'suspensors' ? 1 : 0;
        }
        return ['used' => $used - min($twoSlot, $suspensors), 'max' => $max];
    }

    // ------------------------------------------------------------------ Armurerie

    /** Raison pour laquelle ce combattant ne peut pas porter l'objet, ou null. */
    public function equipProblem(array $gang, array $fighter, array $item): ?string
    {
        $type = $this->typeOf($gang, $fighter);
        $role = $this->roleOf($gang, $fighter);
        if ($type['buy'] === 'none' || ($type['buy'] === 'pets' && $item['kind'] !== 'pet')) {
            return 'Équipement fixe.';
        }
        if ($item['kind'] === 'gang') {
            return "Réservé à la réserve du gang.";
        }
        if (!empty($item['only']) && array_intersect([$type['id'], $role['id']], $item['only']) === []) {
            return "Réservé à un autre type de combattant.";
        }
        if (!empty($item['only_spec']) && $fighter['specialization'] !== $item['only_spec']) {
            return "Réservé à la spécialisation " . ucfirst($item['only_spec']) . '.';
        }
        if (!empty($type['weapons_only']) && $item['kind'] !== 'weapon') {
            return "Ne porte que des armes.";
        }
        if ($item['kind'] === 'weapon') {
            $melee = $fighter['melee_only'] || ($type['weapon_rule'] ?? '') === 'melee_only';
            $profiles = $item['profiles'] ?? [];
            if ($melee && $profiles !== [] && array_filter($profiles, static fn(array $p): bool => $p['sr'] === 'E' || in_array('Melee', $p['t'], true)) === []) {
                return 'Armes de corps à corps uniquement.';
            }
            $fromList = $item['list'] !== 'trading_post' && ($item['list'] !== NecromundaRepository::FREE_LIST || $this->repo->manual());
            if (isset($type['weapon_cats']) && $fromList && !in_array($item['cat'], $type['weapon_cats'], true)) {
                return 'Catégorie d\'arme non autorisée.';
            }
            if ($item['cost'] > ($type['max_weapon_cost'] ?? PHP_INT_MAX)) {
                return "Armes de {$type['max_weapon_cost']} crédits au maximum.";
            }
        }
        return null;
    }

    /** Listes d'équipement ouvertes à ce combattant (ou à la réserve si null). */
    public function openLists(array $gang, ?array $fighter): array
    {
        $creation = $gang['phase'] === 'creation';
        if ($fighter === null) {
            $lists = array_values(array_unique(array_column($this->repo->gang($gang['gang_id'])['equipment'], 'list')));
            $lists = array_values(array_diff($lists, $gang['settings']['affiliation'] === 'aranthian' ? [] : ['aranthian']));
            return $creation ? $lists : array_merge($lists, ['trading_post']);
        }
        $role = $this->roleOf($gang, $fighter);
        $lists = $role['lists'] ?? [];
        if ($fighter['custom'] !== null) {
            $lists = $this->openLists(['phase' => 'creation'] + $gang, null);
        }
        if ($gang['gang_id'] === 'venator' && $creation && $fighter['legacy'] !== null) {
            $lists[] = $fighter['legacy'];
        }
        if ($gang['gang_id'] === 'outcast' && self::is($fighter, 'Leader', 'Champion')) {
            if ($gang['settings']['affiliation'] === 'aranthian') {
                $lists[] = 'aranthian';
            } elseif ($gang['settings']['affiliation'] === 'clan_house') {
                $lists[] = $gang['settings']['clan_house'];
            }
        }
        if (empty($this->typeOf($gang, $fighter)['no_trading_post']) && (!$creation || $this->creationTp($gang, $fighter) > 0)) {
            $lists[] = 'trading_post';
        }
        return $lists;
    }

    /** Points de commerce utilisables au Comptoir pendant la création (Parias, Venators). */
    public function creationTp(array $gang, array $fighter): int
    {
        $tp = (int)($this->typeOf($gang, $fighter)['creation_tp'] ?? 0);
        if ($gang['gang_id'] === 'outcast' && $gang['settings']['affiliation'] === 'clanless' && self::is($fighter, 'Leader', 'Champion')) {
            $tp++;
        }
        return $tp;
    }

    /** Catalogue achetable, chaque objet portant la raison d'un éventuel refus. */
    public function shop(array $gang, ?array $fighter): array
    {
        $items = [];
        foreach ($this->openLists($gang, $fighter) as $listId) {
            $source = $listId === 'trading_post' ? $this->repo->tradingPost() : $this->listItems($listId);
            foreach ($source as $item) {
                if ($item['list'] !== $listId || ($fighter === null && $item['kind'] === 'pet')) {
                    continue;
                }
                $why = $fighter === null ? null : $this->equipProblem($gang, $fighter, $item);
                if ($why === null && $item['kind'] === 'pet' && !$this->petAllowed($gang, $fighter, $listId)) {
                    $why = 'Animal réservé au Chef et aux Champions.';
                }
                $item['why'] = $why;
                $items[] = $item;
            }
        }
        return $items;
    }

    public function petAllowed(array $gang, array $fighter, string $listId): bool
    {
        $native = array_column($this->repo->gang($gang['gang_id'])['equipment'], 'list');
        return in_array($listId, $native, true) || self::is($fighter, 'Leader', 'Champion');
    }

    private function listItems(string $listId): array
    {
        foreach ($this->repo->index()['gangs'] as $meta) {
            $equipment = $this->repo->gang($meta['id'])['equipment'];
            if (in_array($listId, array_column($equipment, 'list'), true)) {
                return $equipment;
            }
        }
        return [];
    }

    private function leaderArchetype(array $gang, array $fallback): string
    {
        foreach ($gang['fighters'] as $fighter) {
            if (self::is($fighter, 'Leader')) {
                return $fighter['archetype'];
            }
        }
        return $fallback['archetype'];
    }

    // ------------------------------------------------------------------ Avancées et chef

    /** Prochaine étape due à l'expérience : promotion de Recrue ou jet d'avancée. */
    public function pending(array $fighter): ?array
    {
        $rules = $this->repo->rules();
        $threshold = $rules['xp']['ranks'][$fighter['rank']] ?? null;
        if ($threshold === null || $fighter['xp'] < $threshold) {
            return null;
        }
        $count = $this->rankFor($fighter['xp']) - $fighter['rank'];
        $promotion = $threshold === $rules['xp']['prospect_promotion'] && self::is($fighter, 'Prospect');
        return ['kind' => $promotion ? 'promotion' : 'advance', 'threshold' => $threshold, 'count' => $count];
    }

    /** Avancées encore possibles : identifiant => compétences par liste (vide pour une caractéristique). */
    public function advanceChoices(array $gang, array $fighter): array
    {
        $rules = $this->repo->rules();
        $sets = $this->access($gang, $fighter) + ['any' => array_column($rules['skill_sets'], 'id')];
        $open = [];
        foreach ($rules['advancements'] as $adv) {
            if (isset($adv['stat'])) {
                if ($this->canShift($gang, $fighter, $adv['stat'], 1)) {
                    $open[$adv['id']] = [];
                }
                continue;
            }
            $choices = [];
            foreach ($sets[$adv['skill']] as $set) {
                $choices[$set] = $this->skillsInSet($gang, $fighter, $set);
            }
            $choices = array_filter($choices);
            if ($choices !== []) {
                $open[$adv['id']] = $choices;
            }
        }
        return $open;
    }

    /** @return string[] actions d'après-cycle permises par le rôle du combattant */
    public function actionsFor(array $gang, array $fighter): array
    {
        $actions = match (true) {
            $this->repo->manual() => ['other'],
            self::is($fighter, 'Spyrer') => ['evolution', 'maintenance', 'terrorise', 'train'],
            self::is($fighter, 'Leader', 'Champion') => ['trading', 'medical', 'bionics', 'tactics', 'work', 'train', 'other'],
            self::is($fighter, 'Ganger', 'Prospect') => ['work', 'train', 'other'],
            default => ['train', 'other'],
        };
        return $this->typeOf($gang, $fighter)['type'] === 'Vehicle' ? [...$actions, 'chop_shop'] : $actions;
    }

    /** @return string[] compétences de départ possibles d'un Chef ou d'un Champion recruté comme tel */
    public function startSkills(array $gang, array $fighter): array
    {
        $recruitedElite = array_intersect($this->typeOf($gang, $fighter)['subtypes'], ['Leader', 'Champion']) !== [];
        if (!$recruitedElite || $fighter['custom'] !== null) {
            return [];
        }
        $probe = ['start_skill' => null] + $fighter;
        $names = [];
        foreach ($this->access($gang, $probe)['primary'] as $set) {
            $names = array_merge($names, $this->skillsInSet($gang, $probe, $set));
        }
        return $names;
    }

    /** @return string[] uid des combattants pouvant succéder au chef, selon l'ordre officiel */
    public function leaderCandidates(array $gang): array
    {
        $path = $gang['gang_id'] === 'house_cawdor' ? ucfirst($gang['settings']['path']) : null;
        $tiers = [[], [], []];
        foreach ($gang['fighters'] as $fighter) {
            if ($this->typeOf($gang, $fighter)['type'] === 'Vehicle' || self::is($fighter, 'Hanger-on')
                || ($path !== null && !self::is($fighter, $path))) {
                continue;
            }
            if (self::is($fighter, 'Champion')) {
                $tiers[self::is($fighter, 'Loner') ? 1 : 0][] = $fighter;
            } elseif (!self::is($fighter, 'Beast', 'Brute', 'Pet', 'Support')) {
                $tiers[2][] = $fighter;
            }
        }
        foreach ($tiers as $tier) {
            if ($tier === []) {
                continue;
            }
            // Un Commandement donné comme un seuil (« 4+ ») est meilleur quand il est bas.
            $sign = $this->repo->rules()['stats']['Ld'][2] === 'target' ? -1 : 1;
            $score = fn(array $f): array => [$sign * (int)$this->stat($gang, $f, 'Ld'), $f['xp']];
            $best = max(array_map($score, $tier));
            return array_values(array_map(
                static fn(array $f): string => $f['uid'],
                array_filter($tier, static fn(array $f): bool => $score($f) === $best)
            ));
        }
        return [];
    }

    // ------------------------------------------------------------------ Gang refondé (Enduring)

    /** Le gang est en cours de refondation à partir de ses anciens combattants. */
    public static function refounding(array $gang): bool
    {
        return $gang['phase'] === 'creation' && $gang['carry'] !== null;
    }

    /** @return string[] uid des vétérans pouvant prendre la tête du gang refondé, vide si le chef est déjà choisi */
    public function heirs(array $gang): array
    {
        $led = array_filter($gang['fighters'], static fn(array $f): bool => self::is($f, 'Leader')) !== [];
        if (!self::refounding($gang) || $led || $this->repo->gang($gang['gang_id'])['composition'] === 'free') {
            return [];
        }
        return $this->leaderCandidates(['fighters' => $gang['veterans']] + $gang);
    }

    /** Vétérans proposés à la reprise ; un animal suit son propriétaire, son coût compris. */
    private function veteranRows(array $gang): array
    {
        $hired = array_column($gang['fighters'], 'uid');
        $heirs = $this->heirs($gang);
        $rows = [];
        foreach ($gang['veterans'] as $veteran) {
            if ($veteran['owner'] !== null) {
                continue;
            }
            $pets = array_values(array_filter($gang['veterans'], static fn(array $f): bool => $f['owner'] === $veteran['uid']));
            $gear = array_map(fn(array $i): string => $this->repo->item($i['id'], $i['list'])['name'], $veteran['equipment']);
            $rows[] = [
                'uid' => $veteran['uid'],
                'name' => $veteran['name'],
                'type_name' => $this->typeOf($gang, $veteran)['name'],
                'cost' => $this->fighterCost($gang, $veteran) + array_sum(array_map(fn(array $f): int => $this->fighterCost($gang, $f), $pets)),
                'xp' => $veteran['xp'],
                'gear' => array_merge($gear, array_column($pets, 'name')),
                'skills' => $this->skillsOf($gang, $veteran),
                'injuries' => array_column($veteran['injuries'], 'fr'),
                'hired' => in_array($veteran['uid'], $hired, true),
                'heir' => in_array($veteran['uid'], $heirs, true),
            ];
        }
        return $rows;
    }

    // ------------------------------------------------------------------ Évaluation

    public function evaluate(array $gang): array
    {
        $catalog = $this->repo->gang($gang['gang_id']);
        $creation = $gang['phase'] === 'creation';
        $errors = [];
        $warnings = [];
        $rows = [];
        foreach ($gang['fighters'] as $fighter) {
            $rows[$fighter['uid']] = $this->evaluateFighter($gang, $fighter, $errors, $warnings);
        }

        $counted = array_filter($gang['fighters'], static fn(array $f): bool => !self::is($f, 'Pet'));
        $leaders = count(array_filter($counted, static fn(array $f): bool => self::is($f, 'Leader')));
        $candidates = [];
        if ($counted === []) {
            $errors[] = 'Le gang est vide : recrutez au moins un chef.';
        } elseif ($catalog['composition'] !== 'free' && $leaders !== 1) {
            if ($leaders === 0 && !$creation) {
                $candidates = $this->leaderCandidates($gang);
                $errors[] = $candidates === []
                    ? 'Plus aucun combattant ne peut devenir chef : le gang est dissous.'
                    : 'Le gang n\'a plus de chef : désignez son successeur.';
            } elseif ($leaders === 0 && $this->heirs($gang) !== []) {
                $errors[] = 'Le chef d\'un gang refondé se choisit parmi ses vétérans.';
            } else {
                $errors[] = "Il faut exactement un Chef (actuellement {$leaders}).";
            }
        }
        if ($catalog['composition'] === 'standard') {
            $elite = count(array_filter($counted, static fn(array $f): bool => self::is($f, 'Champion', 'Brute', 'Hanger-on')));
            $others = count($counted) - $elite;
            if ($elite > $others) {
                $errors[] = "Trop de Champions, Brutes et Suiveurs : {$elite} pour {$others} autres combattants (il en faut au moins autant).";
            }
        }
        if ($catalog['composition'] === 'gang_war') {
            $this->checkGangWar($gang, $counted, $errors);
        }
        if ($gang['gang_id'] === 'outcast') {
            $champions = count(array_filter($counted, static fn(array $f): bool => $f['type_id'] === 'outcast_champion' && !self::is($f, 'Leader')));
            $scum = count(array_filter($counted, static fn(array $f): bool => $f['type_id'] === 'outcast_hive_scum'));
            if ($scum < 3 * $champions) {
                $errors[] = "Il faut 3 Outcast Hive Scum par Outcast Champion ({$scum} pour {$champions}).";
            }
        }
        if ($gang['gang_id'] === 'house_cawdor') {
            $this->checkCawdor($gang, $counted, $errors);
        }
        $left = $this->creditsLeft($gang);
        if ($left < 0) {
            $errors[] = 'Budget dépassé de ' . -$left . ' crédits.';
        }
        $this->checkUniqueItems($gang, $errors);

        $rating = $this->rating($gang);
        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'rating' => $rating,
            'credits' => $left,
            'stash_value' => $this->stashValue($gang),
            'wealth' => $rating + max(0, $left) + $this->stashValue($gang),
            'reputation' => $this->reputation($gang),
            'models' => count($gang['fighters']),
            'available' => count(array_filter($gang['fighters'], static fn(array $f): bool => $f['status'] === 'active')),
            'pending' => count(array_filter($rows, static fn(array $r): bool => $r['pending'] !== null)),
            'leader_candidates' => $candidates,
            'veterans' => $this->veteranRows($gang),
            'fighters' => $rows,
            'total_cycles' => $this->totalCycles($gang),
        ];
    }

    /** Une édition sans Trêve ni Conquête joue tous ses cycles dans une seule phase. */
    public function totalCycles(array $gang): int
    {
        $single = !isset($this->repo->rules()['campaign']['phases']['takeover']);
        return $gang['settings']['occupation_cycles'] + ($single ? 0 : 1 + $gang['settings']['takeover_cycles']);
    }

    /** Composition de Gang War (2017). */
    private function checkGangWar(array $gang, array $counted, array &$errors): void
    {
        $count = static fn(string ...$s): int => count(array_filter($counted, static fn(array $f): bool => self::is($f, ...$s)));
        $max = 2 + intdiv($gang['reputation'], 10);
        if ($count('Champion') > $max) {
            $errors[] = "Trop de Champions : {$count('Champion')} pour un maximum de {$max}.";
        }
        $others = $count('Leader', 'Champion', 'Prospect');
        if ($count('Ganger') < $others) {
            $errors[] = "Il faut au moins autant de Gangers ({$count('Ganger')}) que de Chefs, Champions et Kids réunis ({$others}).";
        }
        if ($gang['phase'] !== 'creation') {
            return;
        }
        $special = 0;
        foreach ($counted as $fighter) {
            $items = array_map(fn(array $i): array => $this->repo->item($i['id'], $i['list']), $fighter['equipment']);
            $special += self::is($fighter, 'Ganger') && in_array('Armes spéciales', array_column($items, 'cat'), true) ? 1 : 0;
            foreach ($items as $item) {
                if (($why = $this->equipProblem($gang, $fighter, $item)) !== null) {
                    $errors[] = "{$fighter['name']}, {$item['name']} : {$why}";
                }
            }
        }
        if ($special > 1) {
            $errors[] = 'À la fondation, un seul Ganger peut porter une arme spéciale.';
        }
    }

    private function evaluateFighter(array $gang, array $fighter, array &$errors, array &$warnings): array
    {
        $rules = $this->repo->rules();
        $type = $this->typeOf($gang, $fighter);
        $creation = $gang['phase'] === 'creation';
        $name = $fighter['name'];
        $slots = $this->weaponSlots($gang, $fighter);
        $access = $this->access($gang, $fighter);

        if ($slots['used'] > $slots['max']) {
            if ($creation && !$fighter['veteran']) {
                $errors[] = "{$name} : {$slots['used']} emplacements d'armes pour {$slots['max']} autorisés.";
            } else {
                $warnings[] = "{$name} possède plus de {$slots['max']} armes : préparez plusieurs cartes d'équipement.";
            }
        }
        if (self::is($fighter, 'Specialist') && $fighter['specialization'] === null) {
            $errors[] = "{$name} : choisissez une spécialisation.";
        }
        if ($creation && !$fighter['veteran'] && self::is($fighter, 'Leader', 'Champion') && $fighter['custom'] === null && $fighter['start_skill'] === null && $access['primary'] !== []) {
            $warnings[] = "{$name} : compétence de départ à choisir.";
        }
        if ($fighter['mutations'] !== []) {
            $max = self::is($fighter, 'Leader', 'Champion') ? 2 : 1;
            if ($gang['settings']['affiliation'] !== 'mutant' || count($fighter['mutations']) > $max) {
                $errors[] = "{$name} : mutations réservées aux Parias mutants ({$max} au maximum).";
            }
        }
        if (self::is($fighter, 'Pet') && !in_array($fighter['owner'], array_column($gang['fighters'], 'uid'), true)) {
            $warnings[] = "{$name} n'a plus de propriétaire.";
        }
        $armour = 0;
        $weapons = 0;
        $accessories = 0;
        foreach ($fighter['equipment'] as $owned) {
            $item = $this->repo->item($owned['id'], $owned['list']);
            $armour += $item['kind'] === 'armour' && $item['id'] !== 'refractor_field' ? 1 : 0;
            $weapons += $item['kind'] === 'weapon' ? 1 : 0;
            $accessories += $item['kind'] === 'accessory' ? 1 : 0;
        }
        if ($armour > 1) {
            $errors[] = "{$name} : une seule armure par combattant (hors refractor field).";
        }
        if ($accessories > $weapons + count($type['weapons'] ?? [])) {
            $errors[] = "{$name} : un seul accessoire par arme.";
        }
        if ($creation && ($limit = $this->creationTp($gang, $fighter)) > 0) {
            $tp = 0;
            foreach ($fighter['equipment'] as $owned) {
                // L'équipement qu'un vétéran possédait déjà ne compte pas dans les achats de la création.
                $bought = $owned['fresh'] || !$fighter['veteran'];
                $tp += $owned['list'] === 'trading_post' && $bought ? $this->itemTp($owned) : 0;
            }
            if ($tp > $limit) {
                $errors[] = "{$name} : {$tp} TP dépensés au Comptoir pour {$limit} autorisés à la création.";
            }
        }

        $pending = $this->pending($fighter);
        $stats = [];
        foreach (array_keys($rules['stats']) as $stat) {
            $stats[$stat] = $this->stat($gang, $fighter, $stat);
        }
        $title = '';
        foreach ($rules['xp']['titles'] as [$from, $label]) {
            $title = $fighter['xp'] >= $from ? $label : $title;
        }
        return [
            'type_name' => $type['name'],
            'type' => $type['type'],
            'cost' => $this->fighterCost($gang, $fighter),
            'stats' => $stats,
            'skills' => $this->skillsOf($gang, $fighter),
            'access' => $access,
            'slots' => $slots,
            'start_skills' => $creation || $fighter['start_skill'] === null ? $this->startSkills($gang, $fighter) : [],
            'actions' => $creation ? [] : $this->actionsFor($gang, $fighter),
            'pending' => $pending,
            'advances' => $pending !== null ? $this->advanceChoices($gang, $fighter) : null,
            'next_xp' => $rules['xp']['ranks'][$this->rankFor($fighter['xp'])] ?? null,
            'title' => $title,
        ];
    }

    private function checkCawdor(array $gang, array $counted, array &$errors): void
    {
        $main = $gang['settings']['path'] === 'fanatic' ? 'Fanatic' : 'Pious';
        $other = $main === 'Pious' ? 'Fanatic' : 'Pious';
        $count = static fn(string $s): int => count(array_filter($counted, static fn(array $f): bool => self::is($f, $s)));
        foreach ($counted as $fighter) {
            if (self::is($fighter, 'Leader') && !self::is($fighter, $main)) {
                $errors[] = "La voie choisie impose un chef {$main}.";
            }
        }
        if ($count($other) > $count($main)) {
            $errors[] = "Les combattants {$other} ne peuvent pas être plus nombreux que les {$main}.";
        }
    }

    private function checkUniqueItems(array $gang, array &$errors): void
    {
        $counts = [];
        $limits = [];
        foreach (array_merge($gang['stash'], ...array_column($gang['fighters'], 'equipment')) as $owned) {
            $item = $this->repo->item($owned['id'], $owned['list']);
            if (isset($item['max_gang'])) {
                $counts[$item['name']] = ($counts[$item['name']] ?? 0) + 1;
                $limits[$item['name']] = $item['max_gang'];
            }
        }
        foreach ($counts as $name => $count) {
            if ($count > $limits[$name]) {
                $errors[] = "{$name} : {$limits[$name]} maximum par gang.";
            }
        }
    }

    private function allSkillNames(): array
    {
        $rules = $this->repo->rules();
        $names = array_merge(...array_values($rules['wyrd_powers']));
        foreach ($rules['skill_sets'] as $set) {
            $names = array_merge($names, array_column($set['skills'], 'id'));
        }
        return $names;
    }

    // ------------------------------------------------------------------ Conversions sûres

    public static function int(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, is_numeric($value) ? (int)$value : 0));
    }

    public static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? trim(mb_substr((string)$value, 0, $max, 'UTF-8')) : '';
    }

    public static function list(mixed $value, bool $ofArrays = true): array
    {
        return is_array($value)
            ? array_values(array_filter($value, $ofArrays ? is_array(...) : is_string(...)))
            : [];
    }

    private static function key(mixed $value, string $prefix): string
    {
        $clean = is_string($value) ? substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $value) ?? '', 0, 40) : '';
        return $clean !== '' ? $clean : self::uid($prefix);
    }
}
