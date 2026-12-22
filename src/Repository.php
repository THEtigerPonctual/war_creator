<?php
declare(strict_types=1);

namespace WarCreator;

use PDO;
use RuntimeException;

class Repository
{
    /** Colonnes de l'index : sans data_json, qui contient l'armée complète (plusieurs Mo au total). */
    private const INDEX_COLUMNS = 'id, game_system, name, name_en, book, year, era_2003, is_special_army, accent, emblem, description, unit_count, magic_item_count, counts_json';

    private string $dataDir;
    private ?Database $db;
    private bool $dbSynced = false;
    /** @var array<string, array> */
    private array $rulesCache = [];
    private ?array $editionsCache = null;
    /** @var array<string, array> */
    private array $indexCache = [];
    /** @var array<string, array> */
    private array $armyCache = [];
    /** @var array<string, array<string, array>> */
    private array $unitEditionsCache = [];

    public function __construct(?string $dataDir = null, ?Database $db = null)
    {
        $this->dataDir = $dataDir ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data';
        $this->db = $db;
    }

    public function setDatabase(Database $db): void
    {
        $this->db = $db;
        $this->dbSynced = false;
    }

    public function getRules(string $gameSystem = 'wfb'): array
    {
        $sys = ($gameSystem === 'w40k') ? 'w40k' : 'wfb';
        if (!isset($this->rulesCache[$sys])) {
            $file = ($sys === 'w40k') ? 'rules_40k.json' : 'rules_v6.json';
            $path = $this->dataDir . DIRECTORY_SEPARATOR . $file;
            $this->rulesCache[$sys] = $this->readJson($path);
        }
        return $this->rulesCache[$sys];
    }

    public function getEditionsConfig(): array
    {
        if ($this->editionsCache === null) {
            $path = $this->dataDir . DIRECTORY_SEPARATOR . 'editions.json';
            $this->editionsCache = $this->readJson($path);
        }
        return $this->editionsCache;
    }

    public function getGameSystems(): array
    {
        return $this->getEditionsConfig()['game_systems'] ?? [];
    }

    public function getEditions(?string $gameSystem = null): array
    {
        $all = $this->getEditionsConfig()['editions'] ?? [];
        if ($gameSystem === null || $gameSystem === 'all') {
            return $all;
        }
        return array_values(array_filter($all, fn($e) => ($e['game_system'] ?? 'wfb') === $gameSystem));
    }

    public function getEdition(string $editionId): array
    {
        foreach ($this->getEditions() as $ed) {
            if (($ed['id'] ?? '') === $editionId) {
                return $ed;
            }
        }
        // Fallback sécurisé sur V6
        return $editionId === 'wfb_v6' ? $this->getEditions()[0] : $this->getEdition('wfb_v6');
    }

    /** Édition dont on emprunte les points et profils quand le site n'a pas ceux de l'édition jouée. */
    public function catalogEditionId(string $editionId): string
    {
        foreach ($this->getEditions() as $ed) {
            if ($ed['id'] === $editionId) {
                return (string)($ed['catalog'] ?? $editionId);
            }
        }
        return $editionId;
    }

    /**
     * Retourne l'index des armées pour un système ('wfb', 'w40k' ou 'all').
     * Par défaut 'wfb' pour rétrocompatibilité stricte.
     */
    public function getArmiesIndex(string $gameSystem = 'wfb'): array
    {
        $key = in_array($gameSystem, ['wfb', 'w40k', 'all'], true) ? $gameSystem : 'wfb';
        if (isset($this->indexCache[$key])) {
            return $this->indexCache[$key];
        }

        if ($this->db !== null) {
            try {
                $this->ensureCatalogSynced();
                $pdo = $this->db->pdo();
                if ($key === 'all') {
                    $stmt = $pdo->query('SELECT ' . self::INDEX_COLUMNS . ' FROM armies ORDER BY game_system ASC, is_special_army ASC, sort_order ASC');
                } else {
                    $stmt = $pdo->prepare('SELECT ' . self::INDEX_COLUMNS . ' FROM armies WHERE game_system = ? ORDER BY is_special_army ASC, sort_order ASC');
                    $stmt->execute([$key]);
                }
                $rows = $stmt->fetchAll();
                if (!empty($rows)) {
                    $list = [];
                    foreach ($rows as $r) {
                        $counts = json_decode((string)$r['counts_json'], true);
                        $list[] = [
                            'id' => (string)$r['id'],
                            'game_system' => (string)$r['game_system'],
                            'name' => (string)$r['name'],
                            'name_en' => (string)$r['name_en'],
                            'book' => (string)$r['book'],
                            'year' => (int)$r['year'],
                            'era_2003' => (bool)$r['era_2003'],
                            'is_special_army' => (bool)$r['is_special_army'],
                            'accent' => (string)$r['accent'],
                            'emblem' => (string)$r['emblem'],
                            'description' => (string)$r['description'],
                            'unit_count' => (int)$r['unit_count'],
                            'magic_item_count' => (int)$r['magic_item_count'],
                            'counts' => is_array($counts) ? $counts : [],
                        ];
                    }
                    $this->indexCache[$key] = $list;
                    return $list;
                }
            } catch (\Throwable) {
                // Fallback JSON silencieux si SQL non prêt
            }
        }

        $wfb = $this->readIndexFile('armies_index.json', 'wfb');
        $w40k = $this->readIndexFile('armies_40k_index.json', 'w40k');
        $this->indexCache['wfb'] = $wfb;
        $this->indexCache['w40k'] = $w40k;
        $this->indexCache['all'] = array_merge($wfb, $w40k);

        return $this->indexCache[$key];
    }

    public function getArmy(string $armyId): array
    {
        $safeId = preg_replace('/[^a-z0-9_]/', '', strtolower($armyId));
        if ($safeId === '' || $safeId !== $armyId) {
            throw new RuntimeException("Identifiant d'armée invalide : {$armyId}");
        }
        if (isset($this->armyCache[$safeId])) {
            return $this->armyCache[$safeId];
        }

        if ($this->db !== null) {
            try {
                $this->ensureCatalogSynced();
                $pdo = $this->db->pdo();
                $stmt = $pdo->prepare('SELECT data_json, game_system FROM armies WHERE id = ? LIMIT 1');
                $stmt->execute([$safeId]);
                $row = $stmt->fetch();
                if ($row && !empty($row['data_json'])) {
                    $decoded = json_decode((string)$row['data_json'], true);
                    if (is_array($decoded)) {
                        if (empty($decoded['game_system'])) {
                            $decoded['game_system'] = (string)$row['game_system'];
                        }
                        $this->armyCache[$safeId] = $decoded;
                        return $decoded;
                    }
                }
            } catch (\Throwable) {
                // Fallback JSON
            }
        }

        $wfbPath = $this->dataDir . DIRECTORY_SEPARATOR . 'armies' . DIRECTORY_SEPARATOR . "{$safeId}.json";
        $w40kPath = $this->dataDir . DIRECTORY_SEPARATOR . 'armies_40k' . DIRECTORY_SEPARATOR . "{$safeId}.json";
        if (is_file($wfbPath)) {
            $army = $this->readJson($wfbPath);
            $army['game_system'] = $army['game_system'] ?? 'wfb';
            $army = $this->withEditionData($army);
            $this->armyCache[$safeId] = $army;
            return $army;
        }
        if (is_file($w40kPath)) {
            $army = $this->readJson($w40kPath);
            $army['game_system'] = $army['game_system'] ?? 'w40k';
            $army = $this->withEditionData($army);
            $this->armyCache[$safeId] = $army;
            return $army;
        }

        throw new RuntimeException("Armée introuvable : {$safeId}");
    }

    /**
     * Ajoute à une armée les points et profils propres à chaque édition (data/unit_editions/<édition>.json).
     */
    private function withEditionData(array $army): array
    {
        $prefix = ($army['game_system'] === 'w40k') ? 'w40k' : 'wfb';
        if (!isset($this->unitEditionsCache[$prefix])) {
            $this->unitEditionsCache[$prefix] = [];
            foreach (glob($this->dataDir . "/unit_editions/{$prefix}_*.json") ?: [] as $path) {
                $this->unitEditionsCache[$prefix][basename($path, '.json')] = $this->readJson($path);
            }
        }
        foreach ($this->unitEditionsCache[$prefix] as $editionId => $data) {
            foreach ($army['units'] as $i => $u) {
                if (isset($data['units'][$u['id']])) {
                    $army['units'][$i]['by_edition'][$editionId] = $data['units'][$u['id']];
                }
                if (in_array($u['id'], $data['absent'] ?? [], true)) {
                    $army['units'][$i]['absent_editions'][] = $editionId;
                }
            }
            foreach ($army['magic_items'] ?? [] as $i => $it) {
                if (isset($data['magic_items'][$it['id']])) {
                    $army['magic_items'][$i]['cost_by_edition'][$editionId] = (int)$data['magic_items'][$it['id']];
                }
                if (in_array($it['id'], $data['absent_magic_items'] ?? [], true)) {
                    $army['magic_items'][$i]['absent_editions'][] = $editionId;
                }
            }
        }
        return $army;
    }

    /**
     * Synchronise les éditions et toutes les armées (WFB + 40k), leurs unités
     * et leurs objets magiques / reliques dans les tables SQL (MySQL ou SQLite).
     */
    public function syncCatalogToDatabase(bool $force = false): array
    {
        if ($this->db === null) {
            throw new RuntimeException("Aucune base de données associée au Repository.");
        }

        $pdo = $this->db->pdo();
        $this->db->ensureSchema();

        // Les JSON de data/ font foi : on ne resynchronise que s'ils ont changé
        $fingerprint = $this->catalogFingerprint();
        if (!$force && $this->db->getMeta('catalog_fingerprint') === $fingerprint) {
            $this->dbSynced = true;
            return ['synced' => false];
        }

        $editions = $this->getEditions();
        $wfbIndex = $this->readIndexFile('armies_index.json', 'wfb');
        $w40kIndex = $this->readIndexFile('armies_40k_index.json', 'w40k');
        $allIndex = array_merge($wfbIndex, $w40kIndex);

        $now = gmdate('Y-m-d H:i:s');
        $isMysql = ($this->db->driver() === 'mysql');
        $edInserted = 0;
        $armiesInserted = 0;
        $unitsInserted = 0;
        $itemsInserted = 0;

        $pdo->beginTransaction();
        try {
            $edSql = $isMysql
                ? 'REPLACE INTO game_editions (id, game_system, name, short_label, years, schema_type, profile_format, default_points, summary, rules_json, sort_order, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                : 'INSERT OR REPLACE INTO game_editions (id, game_system, name, short_label, years, schema_type, profile_format, default_points, summary, rules_json, sort_order, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $edStmt = $pdo->prepare($edSql);

            foreach ($editions as $i => $ed) {
                $edStmt->execute([
                    (string)$ed['id'],
                    (string)($ed['game_system'] ?? 'wfb'),
                    (string)$ed['name'],
                    (string)($ed['short_label'] ?? $ed['name']),
                    (string)($ed['years'] ?? ''),
                    (string)($ed['schema_type'] ?? 'slots'),
                    (string)($ed['profile_format'] ?? 'wfb'),
                    (int)($ed['default_points'] ?? 2000),
                    (string)($ed['summary'] ?? ''),
                    json_encode($ed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $i + 1,
                    $now,
                ]);
                $edInserted++;
            }

            $armySql = $isMysql
                ? 'REPLACE INTO armies (id, game_system, name, name_en, book, year, era_2003, is_special_army, accent, emblem, description, unit_count, magic_item_count, counts_json, data_json, sort_order, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                : 'INSERT OR REPLACE INTO armies (id, game_system, name, name_en, book, year, era_2003, is_special_army, accent, emblem, description, unit_count, magic_item_count, counts_json, data_json, sort_order, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $armyStmt = $pdo->prepare($armySql);

            $delUnitsStmt = $pdo->prepare('DELETE FROM army_units WHERE army_id = ?');
            $delItemsStmt = $pdo->prepare('DELETE FROM army_magic_items WHERE army_id = ?');

            $unitSql = $isMysql
                ? 'REPLACE INTO army_units (id, army_id, game_system, name, name_en, slot, is_special_character, base_cost, model_cost, min_size, max_size, variable_size, profiles_json, rules_json, data_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                : 'INSERT OR REPLACE INTO army_units (id, army_id, game_system, name, name_en, slot, is_special_character, base_cost, model_cost, min_size, max_size, variable_size, profiles_json, rules_json, data_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $unitStmt = $pdo->prepare($unitSql);

            $itemSql = $isMysql
                ? 'REPLACE INTO army_magic_items (id, army_id, name, name_en, category, category_fr, cost, multiple_allowed, description, data_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                : 'INSERT OR REPLACE INTO army_magic_items (id, army_id, name, name_en, category, category_fr, cost, multiple_allowed, description, data_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $itemStmt = $pdo->prepare($itemSql);

            foreach ($allIndex as $sortIdx => $meta) {
                $aid = (string)$meta['id'];
                $sys = (string)($meta['game_system'] ?? 'wfb');
                $dir = ($sys === 'w40k') ? 'armies_40k' : 'armies';
                $path = $this->dataDir . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . "{$aid}.json";
                if (!is_file($path)) {
                    continue;
                }
                $armyData = $this->readJson($path);
                $armyData['game_system'] = $sys;
                $armyData = $this->withEditionData($armyData);

                $armyStmt->execute([
                    $aid,
                    $sys,
                    (string)($meta['name'] ?? $armyData['name']),
                    (string)($meta['name_en'] ?? $armyData['name_en'] ?? ''),
                    (string)($meta['book'] ?? $armyData['book'] ?? ''),
                    (int)($meta['year'] ?? $armyData['year'] ?? 2000),
                    !empty($meta['era_2003']) ? 1 : 0,
                    !empty($meta['is_special_army']) ? 1 : 0,
                    (string)($meta['accent'] ?? $armyData['accent'] ?? '#d4a84f'),
                    (string)($meta['emblem'] ?? $armyData['emblem'] ?? ''),
                    (string)($meta['description'] ?? $armyData['description'] ?? ''),
                    count($armyData['units'] ?? []),
                    count($armyData['magic_items'] ?? []),
                    json_encode($meta['counts'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    json_encode($armyData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $sortIdx + 1,
                    $now,
                ]);
                $armiesInserted++;

                $delUnitsStmt->execute([$aid]);
                foreach ($armyData['units'] ?? [] as $u) {
                    $unitStmt->execute([
                        (string)$u['id'],
                        $aid,
                        $sys,
                        (string)$u['name'],
                        (string)($u['name_en'] ?? $u['name']),
                        (string)$u['slot'],
                        !empty($u['is_special_character']) ? 1 : 0,
                        (int)($u['base_cost'] ?? 0),
                        (int)($u['model_cost'] ?? 0),
                        (int)($u['min_size'] ?? 1),
                        (int)($u['max_size'] ?? 1),
                        !empty($u['variable_size']) ? 1 : 0,
                        json_encode($u['profiles'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        json_encode($u['rules'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        json_encode($u, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                    $unitsInserted++;
                }

                $delItemsStmt->execute([$aid]);
                foreach ($armyData['magic_items'] ?? [] as $it) {
                    $itemStmt->execute([
                        (string)$it['id'],
                        $aid,
                        (string)$it['name'],
                        (string)($it['name_en'] ?? $it['name']),
                        (string)($it['category'] ?? 'enchanted'),
                        (string)($it['category_fr'] ?? ''),
                        (int)($it['cost'] ?? 0),
                        !empty($it['multiple_allowed']) ? 1 : 0,
                        (string)($it['description'] ?? ''),
                        json_encode($it, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                    $itemsInserted++;
                }
            }

            $this->db->setMeta('catalog_fingerprint', $fingerprint);
            $pdo->commit();
            $this->dbSynced = true;
            $this->indexCache = [];
            $this->armyCache = [];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'synced' => true,
            'editions' => $edInserted,
            'armies' => $armiesInserted,
            'units' => $unitsInserted,
            'magic_items' => $itemsInserted,
        ];
    }

    /**
     * Empreinte du catalogue (nom, taille et date de chaque JSON, plus le code de synchronisation).
     */
    public function catalogFingerprint(): string
    {
        $files = array_merge(
            glob($this->dataDir . '/*.json') ?: [],
            glob($this->dataDir . '/*/*.json') ?: [],
            [__FILE__]
        );
        $parts = [];
        foreach ($files as $file) {
            $parts[] = basename($file) . '|' . filesize($file) . '|' . filemtime($file);
        }
        return md5(implode("\n", $parts));
    }

    private function ensureCatalogSynced(): void
    {
        if ($this->dbSynced || $this->db === null) {
            return;
        }
        $this->syncCatalogToDatabase(false);
    }

    public function getBestiary(?string $gameSystem = null): array
    {
        $sys = ($gameSystem === 'w40k' || $gameSystem === 'wfb') ? $gameSystem : null;

        if ($this->db !== null) {
            try {
                $this->ensureCatalogSynced();
                $pdo = $this->db->pdo();
                $sql = "
                    SELECT u.id, u.army_id, u.game_system, a.name AS army_name, a.emblem AS army_emblem,
                           u.name, u.slot, u.is_special_character, u.base_cost, u.model_cost,
                           u.min_size, u.variable_size, u.profiles_json, u.rules_json,
                           u.data_json
                    FROM army_units u
                    JOIN armies a ON a.id = u.army_id
                ";
                if ($sys !== null) {
                    $stmt = $pdo->prepare($sql . ' WHERE u.game_system = ? ORDER BY a.sort_order ASC, u.name ASC');
                    $stmt->execute([$sys]);
                } else {
                    $stmt = $pdo->query($sql . ' ORDER BY a.game_system ASC, a.sort_order ASC, u.name ASC');
                }
                $rows = $stmt->fetchAll();
                if (!empty($rows)) {
                    $all = [];
                    foreach ($rows as $r) {
                        $profiles = json_decode((string)$r['profiles_json'], true) ?: [];
                        $rules = json_decode((string)$r['rules_json'], true) ?: [];
                        $all[] = [
                            'id' => (string)$r['id'],
                            'army_id' => (string)$r['army_id'],
                            'game_system' => (string)$r['game_system'],
                            'army_name' => (string)$r['army_name'],
                            'army_emblem' => (string)$r['army_emblem'],
                            'name' => (string)$r['name'],
                            'slot' => (string)$r['slot'],
                            'is_special_character' => (bool)$r['is_special_character'],
                            'base_cost' => (int)$r['base_cost'],
                            'model_cost' => (int)$r['model_cost'],
                            'min_size' => (int)$r['min_size'],
                            'variable_size' => (bool)$r['variable_size'],
                            'profile' => $profiles[0] ?? null,
                            'rules' => array_map(fn($x) => $x['name'] ?? '', array_slice($rules, 0, 5)),
                        ] + self::editionFields(json_decode((string)$r['data_json'], true) ?: []);
                    }
                    return $all;
                }
            } catch (\Throwable) {
                // Fallback JSON
            }
        }

        $all = [];
        foreach ($this->getArmiesIndex($sys ?? 'all') as $meta) {
            $a = $this->getArmy($meta['id']);
            foreach ($a['units'] as $u) {
                $all[] = [
                    'id' => $u['id'],
                    'army_id' => $a['id'],
                    'game_system' => $a['game_system'] ?? 'wfb',
                    'army_name' => $a['name'],
                    'army_emblem' => $a['emblem'],
                    'name' => $u['name'],
                    'slot' => $u['slot'],
                    'is_special_character' => (bool)$u['is_special_character'],
                    'base_cost' => (int)$u['base_cost'],
                    'model_cost' => (int)$u['model_cost'],
                    'min_size' => (int)$u['min_size'],
                    'variable_size' => (bool)$u['variable_size'],
                    'profile' => $u['profiles'][0] ?? null,
                    'rules' => array_map(fn($r) => $r['name'], array_slice($u['rules'] ?? [], 0, 5)),
                ] + self::editionFields($u);
            }
        }
        return $all;
    }

    /** Ce qui change d'une édition à l'autre : le bestiaire l'applique avec unitForEdition() côté navigateur. */
    private static function editionFields(array $unit): array
    {
        $out = array_intersect_key($unit, array_flip(['editions', 'absent_editions', 'points_v10', 'max_size']));
        $light = array_flip(['name', 'slot', 'base_cost', 'model_cost', 'min_size', 'max_size', 'variable_size', 'cost_tiers', 'sources']);
        if (!empty($unit['classic'])) {
            $out['classic'] = array_intersect_key($unit['classic'], $light);
            $out['classic']['profile'] = $unit['classic']['profiles'][0] ?? $unit['profiles'][0] ?? null;
        }
        foreach ($unit['by_edition'] ?? [] as $editionId => $own) {
            $out['by_edition'][$editionId] = array_intersect_key($own, $light);
            if (!empty($own['profiles'])) {
                $out['by_edition'][$editionId]['profile'] = $own['profiles'][0];
            }
        }
        return $out;
    }

    public function getUnitsById(array $army): array
    {
        $map = [];
        foreach ($army['units'] ?? [] as $u) {
            $map[$u['id']] = $u;
        }
        foreach ($this->getMercenaryUnitsForArmy($army) as $mu) {
            $map[$mu['id']] = $mu;
        }
        return $map;
    }

    /**
     * Retourne les unités Mercenaires (Chiens de Guerre & Régiments de Renom) recrutables en choix Rare
     * par une armée Warhammer Battle selon les règles officielles.
     */
    public function getMercenaryUnitsForArmy(array $army): array
    {
        if (($army['game_system'] ?? 'wfb') === 'w40k') {
            return [];
        }
        $armyId = (string)($army['id'] ?? '');
        if ($armyId === '' || $armyId === 'dogs_of_war') {
            return [];
        }
        if (isset($army['allows_mercenaries']) && !$army['allows_mercenaries']) {
            return [];
        }
        if (in_array($armyId, ['bretonnia', 'slayer_army'], true)) {
            return [];
        }

        $dow = $this->getArmy('dogs_of_war');
        $goodOrder = ['empire', 'army_of_middenland', 'dwarfs_2001', 'dwarfs_2006', 'high_elves', 'high_elf_sea_patrol', 'wood_elves', 'lizardmen', 'lizardmen_southlands', 'cult_of_sotek', 'kislev'];
        $evilFactions = ['forces_of_chaos', 'chaos_dwarfs', 'skaven', 'clan_pestilens', 'dark_elves', 'cult_of_slaanesh', 'vampire_counts', 'army_of_sylvania'];
        $undeadFactions = ['vampire_counts', 'army_of_sylvania', 'tomb_kings'];
        $lizardFactions = ['lizardmen', 'lizardmen_southlands', 'cult_of_sotek'];
        $dwarfFactions = ['dwarfs_2001', 'dwarfs_2006', 'slayer_army'];
        $elfFactions = ['high_elves', 'high_elf_sea_patrol', 'wood_elves'];

        $excludedDowOnly = [
            'mercenary general', 'wizard lord', 'mercenary captain', 'hireling wizard',
            'paymaster', '0-1 paymasters bodyguard', 'paymasters bodyguard',
            'borgio', 'ghazak khan', 'lorenzo lupo', 'lucrezzia belladonna',
            'marco colombo', 'amazon serpent priestess', 'giants of albion',
        ];

        $genericMultiAllowed = [
            'pikemen', 'crossbowmen', 'duellists', 'heavy cavalry', 'light cavalry',
            'dwarfs', 'ogres', 'norse marauders', '0-1 halflings', 'halfling hot pot',
            'cannon', 'giant', 'ogre bulls', 'ironguts', 'leadbelchers', 'maneaters',
            'rhinox riders', 'fenbeasts',
        ];

        $result = [];
        foreach ($dow['units'] ?? [] as $u) {
            $en = strtolower((string)($u['name_en'] ?? ''));

            $skip = false;
            foreach ($excludedDowOnly as $kw) {
                if (str_contains($en, $kw)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }

            if ($armyId === 'ogre_kingdoms' && in_array($en, ['ogre bulls', 'ironguts', 'leadbelchers', 'maneaters', 'rhinox riders'], true)) {
                continue;
            }

            if (str_contains($en, 'long drong')) {
                if (!in_array($armyId, array_merge(['empire', 'army_of_middenland', 'kislev'], $dwarfFactions, $lizardFactions, $elfFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'ruglud')) {
                if (in_array($armyId, array_merge($dwarfFactions, $elfFactions, $lizardFactions, ['army_of_middenland']), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'oglah khan')) {
                if (in_array($armyId, array_merge($dwarfFactions, $elfFactions, $lizardFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'cursed company')) {
                if (in_array($armyId, $undeadFactions, true)) {
                    continue;
                }
            } elseif (str_contains($en, 'tichi')) {
                if (in_array($armyId, array_merge($evilFactions, $undeadFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'asarnil')) {
                if (in_array($armyId, array_merge(['high_elves', 'high_elf_sea_patrol'], $evilFactions, $undeadFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'truthsayer')) {
                if (in_array($armyId, $evilFactions, true)) {
                    continue;
                }
            } elseif (str_contains($en, 'dark emissary')) {
                if (in_array($armyId, $goodOrder, true)) {
                    continue;
                }
            } elseif (str_contains($en, 'gotrek')) {
                if (!in_array($armyId, ['empire', 'army_of_middenland', 'dwarfs_2001', 'dwarfs_2006', 'kislev'], true)) {
                    continue;
                }
            } elseif (str_contains($en, 'lumpin croop') || str_contains($en, 'halfling')) {
                if (in_array($armyId, array_merge($evilFactions, $undeadFactions, ['orcs_and_goblins']), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'mengil')) {
                if (in_array($armyId, array_merge($dwarfFactions, $elfFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'anakonda')) {
                if (in_array($armyId, array_merge($evilFactions, $undeadFactions, ['orcs_and_goblins']), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'goblin hewer') || str_contains($en, 'malakai')) {
                if (!in_array($armyId, ['empire', 'army_of_middenland', 'kislev'], true)) {
                    continue;
                }
            }

            $slot = 'rare';
            $weights = ['rare' => 1];
            $isGeneric = in_array($en, $genericMultiAllowed, true);
            $maxPerArmy = $isGeneric ? ($u['max_per_army'] ?? null) : 1;

            if (str_contains($en, 'tichi') && in_array($armyId, $lizardFactions, true)) {
                $slot = 'special';
                $weights = ['special' => 1];
            } elseif (str_contains($en, 'asarnil')) {
                $slot = 'rare';
                $weights = ['rare' => 2];
            } elseif (str_contains($en, 'truthsayer') || str_contains($en, 'dark emissary') || str_contains($en, 'gotrek')) {
                $slot = 'rare';
                $weights = ['rare' => 1, 'hero' => 1];
            }

            $copy = $u;
            $copy['id'] = 'merc__' . $u['id'];
            $copy['slot'] = $slot;
            $copy['slot_weights'] = $weights;
            $copy['is_mercenary'] = true;
            $copy['is_regiment_of_renown'] = !$isGeneric;
            $copy['counts_toward_core'] = false;
            $copy['can_be_general'] = false;
            $copy['can_be_bsb'] = false;
            $copy['max_per_army'] = $maxPerArmy;
            $result[] = $copy;
        }

        return $result;
    }

    public function getMagicItemsForArmy(array $army): array
    {
        $sys = (string)($army['game_system'] ?? 'wfb');
        $rules = $this->getRules($sys);
        $isDwarf = in_array($army['id'], ['dwarfs_2001', 'dwarfs_2006', 'slayer_army'], true);
        $items = [];
        if (!$isDwarf) {
            foreach ($rules['common_magic_items'] ?? [] as $it) {
                $items[$it['id']] = $it;
            }
        }
        foreach ($army['magic_items'] ?? [] as $it) {
            $items[$it['id']] = $it;
        }
        return $items;
    }

    public function getLoresForArmy(array $army): array
    {
        $sys = (string)($army['game_system'] ?? 'wfb');
        $rules = $this->getRules($sys);
        $allowed = $army['lore_access'] ?? [];
        $result = [];
        foreach ($rules['lores_of_magic'] ?? [] as $lore) {
            if (in_array($lore['id'], $allowed, true)) {
                $result[] = $lore;
            }
        }
        return $result;
    }

    private function readIndexFile(string $filename, string $gameSystem): array
    {
        $path = $this->dataDir . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path)) {
            return [];
        }
        $rows = $this->readJson($path);
        foreach ($rows as &$r) {
            $r['game_system'] = $r['game_system'] ?? $gameSystem;
        }
        return $rows;
    }

    private function readJson(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("Fichier de données manquant : " . basename($path));
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Impossible de lire le fichier : " . basename($path));
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException("JSON invalide dans : " . basename($path));
        }
        return $decoded;
    }
}
