<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/** Figurines possédées par un joueur et leur avancement (table collection_items) : à monter, à peindre, peintes. */
class Collection
{
    private const STATES = ['to_build', 'to_paint', 'painted'];
    private const MAX_COUNT = 999;
    private const MAX_ITEMS_PER_REQUEST = 200;

    /** Livres d'armée qui se jouent avec les mêmes figurines. Une armée absente forme sa propre gamme. */
    private const RANGES = [
        'army_of_middenland' => 'empire',
        'army_of_sylvania' => 'vampire_counts',
        'dwarfs_2001' => 'dwarfs',
        'dwarfs_2006' => 'dwarfs',
        'slayer_army' => 'dwarfs',
        'high_elf_sea_patrol' => 'high_elves',
        'lizardmen_southlands' => 'lizardmen',
        'cult_of_sotek' => 'lizardmen',
        'clan_pestilens' => 'skaven',
        // Le Culte de Slaanesh réunit des Elfes Noirs et des guerriers du Chaos
        'dark_elves' => 'dark_elves_and_chaos',
        'forces_of_chaos' => 'dark_elves_and_chaos',
        'cult_of_slaanesh' => 'dark_elves_and_chaos',
        // Les Nains du Chaos recrutent des Orques et des Gobelins
        'chaos_dwarfs' => 'orcs_and_goblins',
    ];

    /** Unités mercenaires dont les figurines viennent d'une autre gamme. */
    private const DOGS_OF_WAR_RANGES = [
        'ogre bulls' => 'ogre_kingdoms',
        'leadbelchers' => 'ogre_kingdoms',
        'maneaters' => 'ogre_kingdoms',
        'ironguts' => 'ogre_kingdoms',
        'giant' => 'orcs_and_goblins',
        'gotrek and felix' => 'dwarfs',
        "long drong's slayer pirates" => 'dwarfs',
    ];

    /** Même figurine sous deux noms anglais selon le livre, dans une même gamme. */
    private const SAME_MODEL = [
        'dwarfs' => [
            'rune lord' => 'runelord',
            'rune smith' => 'runesmith',
            'engineer' => 'master engineer',
            'crossbowmen' => 'quarrellers',
            'warriors' => 'dwarf warriors',
            'bolt throwers' => 'bolt thrower',
            'stone thrower' => 'grudge thrower',
            'troll slayers' => 'slayers',
            'high king thorgrim grudgebearer' => 'thorgrim grudgebearer',
        ],
        'vampire_counts' => ['sylvanian dire wolves' => 'dire wolves'],
    ];

    /** @var list<string>|null */
    private ?array $armyIds = null;

    /** @var array<string, array<string, string>> */
    private array $unitNames = [];

    public function __construct(private Database $db, private Auth $auth, private Repository $repo, private CostCalculator $calculator)
    {
    }

    /**
     * Actions « collection_* » de public/api.php.
     *
     * @param callable(): array $body corps JSON de la requête
     * @param callable(): void $requirePost vérifie la méthode POST et le jeton CSRF
     */
    public function handle(string $action, callable $body, callable $requirePost): array
    {
        switch ($action) {
            case 'collection_list':
                return ['items' => $this->listForUser($this->auth->requireUser()['id'])];

            case 'collection_save':
                $requirePost();
                $user = $this->auth->requireUser();
                $this->save($user['id'], $body()['items'] ?? null);
                return [];

            case 'collection_check':
                $requirePost();
                $user = $this->auth->requireUser();
                return ['check' => $this->check($user['id'], RosterInput::roster($body()))];

            default:
                throw new RuntimeException("Action API inconnue : {$action}", 400);
        }
    }

    /** @return list<array{unit_id: string, army_id: string, to_build: int, to_paint: int, painted: int}> */
    public function listForUser(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare('
            SELECT unit_id, army_id, to_build, to_paint, painted FROM collection_items WHERE user_id = ? ORDER BY army_id, unit_id
        ');
        $stmt->execute([$userId]);
        return array_map(static function (array $row): array {
            foreach (self::STATES as $state) {
                $row[$state] = (int)$row[$state];
            }
            return $row;
        }, $stmt->fetchAll());
    }

    /** Remplace les quantités des unités reçues. Une unité à zéro partout quitte la collection. */
    public function save(int $userId, mixed $items): void
    {
        if (!is_array($items) || $items === [] || count($items) > self::MAX_ITEMS_PER_REQUEST) {
            throw new RuntimeException('Aucune figurine à enregistrer, ou trop à la fois.', 400);
        }
        $rows = [];
        foreach ($items as $item) {
            $unitId = is_string($item['unit_id'] ?? null) ? $item['unit_id'] : '';
            $armyId = is_string($item['army_id'] ?? null) ? $item['army_id'] : '';
            $counts = array_map(
                static fn(string $state): int => is_numeric($item[$state] ?? null) ? max(0, min(self::MAX_COUNT, (int)$item[$state])) : 0,
                self::STATES
            );
            // Le catalogue borne la collection : une ligne par unité existante
            if (array_sum($counts) > 0 && !isset($this->unitNames($armyId)[$unitId])) {
                throw new RuntimeException('Cette unité n\'existe pas dans le catalogue.', 400);
            }
            $rows[] = [$unitId, $armyId, $counts];
        }

        $pdo = $this->db->pdo();
        $delete = $pdo->prepare('DELETE FROM collection_items WHERE user_id = ? AND unit_id = ?');
        // REPLACE INTO est accepté par MySQL et par SQLite
        $replace = $pdo->prepare('
            REPLACE INTO collection_items (user_id, unit_id, army_id, to_build, to_paint, painted, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $pdo->beginTransaction();
        try {
            foreach ($rows as [$unitId, $armyId, $counts]) {
                if (array_sum($counts) === 0) {
                    $delete->execute([$userId, $unitId]);
                } else {
                    $replace->execute([$userId, $unitId, $armyId, ...$counts, gmdate('Y-m-d H:i:s')]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Compare une liste à la collection. Les unités identiques d'un livre à l'autre (Tueurs des Nains 2001 et 2006)
     * partagent leurs figurines, et deux régiments de la même unité s'additionnent.
     *
     * @return array{needed: int, missing: int, painted: int, units: list<array<string, mixed>>}
     */
    public function check(int $userId, array $roster): array
    {
        $army = $this->repo->getArmy((string)($roster['army_id'] ?? ''));
        $units = [];
        foreach ($this->calculator->evaluate($army, $roster)['entries'] as $entry) {
            // « merc__ » : unité des Mercenaires recrutée par une autre armée
            $isMercenary = str_starts_with($entry['unit_id'], 'merc__');
            $armyId = $isMercenary ? 'dogs_of_war' : (string)$army['id'];
            $unitId = $isMercenary ? substr($entry['unit_id'], strlen('merc__')) : $entry['unit_id'];
            // Nom du catalogue, et non $entry['name_en'] : certaines éditions renomment l'unité
            $key = self::modelKey($armyId, $this->unitNames($armyId)[$unitId]);
            $units[$key] ??= [
                'unit_id' => $unitId,
                'army_id' => $armyId,
                'name' => $entry['name'],
                'needed' => 0,
                'owned' => 0,
                'painted' => 0,
            ];
            $units[$key]['needed'] += $entry['size'];
        }
        foreach ($this->listForUser($userId) as $item) {
            $nameEn = $this->unitNames($item['army_id'])[$item['unit_id']] ?? null;
            $key = $nameEn === null ? '' : self::modelKey($item['army_id'], $nameEn);
            if (isset($units[$key])) {
                $units[$key]['owned'] += $item['to_build'] + $item['to_paint'] + $item['painted'];
                $units[$key]['painted'] += $item['painted'];
            }
        }
        $total = ['needed' => 0, 'missing' => 0, 'painted' => 0];
        foreach ($units as &$unit) {
            $unit['missing'] = max(0, $unit['needed'] - $unit['owned']);
            $unit['painted'] = min($unit['needed'], $unit['painted']);
            foreach (array_keys($total) as $key) {
                $total[$key] += $unit[$key];
            }
        }
        unset($unit);
        return $total + ['units' => array_values($units)];
    }

    /** Deux unités de même clé se jouent avec les mêmes figurines. */
    public static function modelKey(string $armyId, string $nameEn): string
    {
        $name = mb_strtolower($nameEn, 'UTF-8');
        // « 0-1 Miners » et « Thorek Ironbrow (DW2-AB) » : la limite et la source ne changent pas la figurine
        $name = trim((string)preg_replace(['/^0-1\s+/', '/\s*\([^)]*\)/'], '', $name));
        $range = self::RANGES[$armyId] ?? $armyId;
        if ($armyId === 'dogs_of_war') {
            $range = self::DOGS_OF_WAR_RANGES[$name] ?? $range;
        }
        return $range . '|' . (self::SAME_MODEL[$range][$name] ?? $name);
    }

    /** @return array<string, string> nom anglais de chaque unité d'une armée, vide si l'armée n'existe pas */
    private function unitNames(string $armyId): array
    {
        $this->armyIds ??= array_column($this->repo->getArmiesIndex('all'), 'id');
        return $this->unitNames[$armyId] ??= in_array($armyId, $this->armyIds, true)
            ? array_column($this->repo->getArmy($armyId)['units'], 'name_en', 'id')
            : [];
    }
}
