<?php
declare(strict_types=1);

namespace WarCreator;

use PDO;

/**
 * Reprend les gangs et campagnes de 2017 enregistrés avant que les deux éditions ne partagent le même code.
 * Les lignes sont recopiées des tables necro17_* vers necro_*, avec les mêmes identifiants et codes d'invitation.
 * Les anciennes tables restent en place, et la colonne « moved » évite de recopier deux fois.
 */
class Necromunda2017Import
{
    private const ROLES = ['leader' => 'Leader', 'champion' => 'Champion', 'ganger' => 'Ganger', 'juve' => 'Prospect', 'brute' => 'Brute', 'hanger_on' => 'Hanger-on'];
    private const CATEGORIES = ['basic', 'melee', 'pistol', 'special', 'heavy', 'grenade', 'wargear'];
    private const UNREADABLE = 'illisible';

    public function __construct(private Database $db)
    {
    }

    /** @return array{gangs: int, campaigns: int} nombre de lignes reprises */
    public function run(): array
    {
        $pdo = $this->db->pdo();
        $left = $pdo->query('SELECT (SELECT COUNT(*) FROM necro17_gangs WHERE moved IS NULL) + (SELECT COUNT(*) FROM necro17_campaigns WHERE moved IS NULL)');
        $count = (int)$left->fetchColumn();
        // Lecture close avant d'écrire : SQLite refuse sinon la transaction pendant une visite simultanée.
        $left->closeCursor();
        if ($count === 0) {
            return ['gangs' => 0, 'campaigns' => 0];
        }
        $repo = new NecromundaRepository('2017');
        $rules = new NecromundaGang($repo);
        $store = new NecromundaStore($this->db, $rules, '2017');
        $token = gmdate('YmdHis') . '_' . bin2hex(random_bytes(6));

        $pdo->beginTransaction();
        try {
            // Réservation : deux visites simultanées ne reprennent pas les mêmes lignes.
            foreach (['necro17_campaigns', 'necro17_gangs'] as $table) {
                $pdo->prepare("UPDATE {$table} SET moved = ? WHERE moved IS NULL")->execute([$token]);
            }
            $campaigns = $this->rows('SELECT * FROM necro17_campaigns WHERE moved = ?', [$token]);
            $held = [];
            $cycles = [];
            foreach ($campaigns as $c) {
                $free = [];
                foreach (self::decode((string)$c['territories_json']) as $t) {
                    $id = self::territoryId($repo, $t);
                    if (($t['holder'] ?? '') === '') {
                        $free[] = $id;
                    } else {
                        $held[$t['holder']][] = ['uid' => self::territoryUid($t), 'id' => $id];
                    }
                }
                $cycles[$c['id']] = (int)$c['cycle'];
                $pdo->prepare('
                    INSERT INTO necro_campaigns (id, owner_id, edition, name, notes, join_code, status, territories_json, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ')->execute([
                    $c['id'], $c['owner_id'], '2017', mb_substr((string)$c['name'], 0, 120, 'UTF-8'), $c['notes'], $c['join_code'],
                    $c['status'] === 'finished' ? 'ended' : 'open', json_encode($free, JSON_THROW_ON_ERROR), $c['created_at'], $c['updated_at'],
                ]);
            }

            $battles = $this->rows('SELECT b.* FROM necro17_battles b JOIN necro17_campaigns c ON c.id = b.campaign_id WHERE c.moved = ? ORDER BY b.created_at, b.id', [$token]);
            $totals = [];
            foreach ($battles as &$battle) {
                $battle['data'] = self::decode((string)$battle['data_json']);
                foreach (['a', 'b'] as $side) {
                    $result = $battle['data']['result'];
                    $key = $result === 'draw' ? 'draws' : ($result === $side ? 'wins' : 'losses');
                    $gangId = $battle['data'][$side]['gang_id'];
                    foreach (['battles', $key] as $k) {
                        $totals[$gangId][$k] = ($totals[$gangId][$k] ?? 0) + 1;
                    }
                }
            }
            unset($battle);

            $moved = [];
            foreach ($this->rows('SELECT * FROM necro17_gangs WHERE moved = ?', [$token]) as $row) {
                $data = self::decode((string)$row['data_json']);
                try {
                    $gang = $rules->normalize([
                        'id' => $row['id'], 'name' => $row['name'], 'house_id' => $row['house_id'], 'founded' => (bool)$row['founded'],
                        'credits' => $row['credits'], 'reputation' => $row['reputation'],
                        'cycle' => $cycles[$row['campaign_id'] ?? ''] ?? 1,
                        'territories' => $held[$row['id']] ?? [], 'totals' => $totals[$row['id']] ?? [],
                    ] + $data);
                } catch (\RuntimeException $e) {
                    error_log("Gang Necromunda 2017 {$row['id']} non repris : {$e->getMessage()}");
                    $pdo->prepare('UPDATE necro17_gangs SET moved = ? WHERE id = ?')->execute([self::UNREADABLE, $row['id']]);
                    continue;
                }
                $pdo->prepare('
                    INSERT INTO necro_gangs (name, gang_id, phase, cycle, rating, wealth, reputation, battles, is_public, data_json,
                                             updated_at, id, user_id, edition, revision, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ')->execute([...$store->columns($gang), $row['updated_at'], $row['id'], $row['user_id'], '2017', (int)$row['version'], $row['created_at']]);
                $moved[$row['id']] = true;
                if ($row['campaign_id'] !== null) {
                    // En 2017, rejoindre une campagne valait accord pour les batailles saisies par l'arbitre.
                    $pdo->prepare('INSERT INTO necro_campaign_gangs (gang_id, campaign_id, joined_at, arbiter_writes) VALUES (?, ?, ?, 1)')
                        ->execute([$row['id'], $row['campaign_id'], $row['updated_at']]);
                }
            }
            foreach ($battles as $battle) {
                $this->addMatch($pdo, $repo, $battle, $moved);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['gangs' => count($moved), 'campaigns' => count($campaigns)];
    }

    /** Une ancienne bataille devient une rencontre jouée, que l'arbitre peut toujours annuler. */
    private function addMatch(PDO $pdo, NecromundaRepository $repo, array $battle, array $moved): void
    {
        $data = $battle['data'];
        $result = $data['result'];
        $loser = ['a' => 'b', 'b' => 'a', 'draw' => ''][$result];
        $prize = $result !== 'draw' && !empty($data['territory']) ? $data['territory'] : null;
        $change = [];
        if ($prize !== null) {
            // La bataille ne gardait que le nom : le revenu se lit dans la campagne.
            $row = $this->rows('SELECT territories_json FROM necro17_campaigns WHERE id = ?', [$battle['campaign_id']])[0];
            foreach (self::decode((string)$row['territories_json']) as $t) {
                if (($t['id'] ?? '') === $prize['id']) {
                    $change = [self::territoryUid($t) => self::territoryId($repo, $t)];
                }
            }
        }
        $fromLoser = $prize !== null && ($prize['previous'] ?? '') === $data[$loser]['gang_id'];
        $applied = ['active' => true, 'free' => $fromLoser ? '' : (string)(array_values($change)[0] ?? ''), 'reported' => ['a', 'b'], 'sides' => []];
        foreach (['a', 'b'] as $side) {
            $applied['sides'][$side] = [
                'credits' => (int)$data[$side]['credits'], 'reputation' => (int)$data[$side]['reputation'],
                'result' => $result === 'draw' ? 'draw' : ($result === $side ? 'win' : 'loss'), 'ooa' => 0,
                'gained' => $result === $side ? $change : [], 'lost' => $side === $loser && $fromLoser ? $change : [],
            ];
        }
        $id = static fn(string $gang): ?string => isset($moved[$gang]) ? $gang : null;
        $pdo->prepare('
            INSERT INTO necro_campaign_matches (campaign_id, cycle, gang_a, gang_b, name_a, name_b, scenario, result, applied_json, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $battle['campaign_id'], $battle['cycle'], $id($data['a']['gang_id']), $id($data['b']['gang_id']), $data['a']['name'], $data['b']['name'],
            mb_substr((string)$data['scenario'], 0, 90, 'UTF-8'), $result, json_encode($applied, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $battle['created_at'],
        ]);
    }

    /** Convertit un gang à l'ancien format (compte ou brouillon du navigateur) vers le format commun. */
    public static function gang(array $in, NecromundaRepository $repo): array
    {
        $catalog = $repo->gang(NecromundaGang::text($in['house_id'], 40));
        $founded = !empty($in['founded']);
        $cycle = NecromundaGang::int($in['cycle'] ?? 1, 1, 99);
        $gang = [
            'gang_id' => $catalog['id'], 'phase' => $founded ? 'occupation' : 'creation', 'cycle' => $cycle,
            'settings' => [
                'budget' => $in['budget'] ?? 1000,
                'occupation_cycles' => $founded ? 20 : 7,
                // Ces gangs pouvaient acheter et progresser à tout moment : ils le gardent.
                'free_edit' => $founded,
            ],
            'fighters' => [], 'stash' => [], 'memorial' => [], 'log' => [],
        ] + array_intersect_key($in, array_flip(['id', 'name', 'notes', 'credits', 'reputation', 'territories', 'totals']));
        foreach (NecromundaGang::list($in['stash'] ?? []) as $item) {
            $gang['stash'][] = self::item($item, $catalog, $founded);
        }
        foreach (NecromundaGang::list($in['fighters'] ?? []) as $f) {
            $fighter = self::fighter($f, $catalog, $repo, $founded);
            if (!in_array($f['status'] ?? '', ['dead', 'retired'], true)) {
                $gang['fighters'][] = $fighter;
                continue;
            }
            $gang['stash'] = [...$gang['stash'], ...$fighter['equipment']];
            $gang['memorial'][] = [
                'name' => $fighter['name'], 'type' => $fighter['custom']['name'] ?? ($repo->fighterType($catalog, $fighter['type_id'])['name'] ?? ''),
                'xp' => $fighter['xp'], 'kills' => 0, 'cycle' => $cycle, 'cause' => $f['status'] === 'dead' ? 'Mort' : 'Parti du gang',
            ];
        }
        foreach (NecromundaGang::list($in['log'] ?? []) as $line) {
            $gang['log'][] = ['type' => 'note', 'title' => $line['text'] ?? '', 'at' => $line['at'] ?? '', 'cycle' => $cycle];
        }
        return $gang;
    }

    private static function fighter(array $f, array $catalog, NecromundaRepository $repo, bool $founded): array
    {
        $type = $repo->fighterType($catalog, NecromundaGang::text($f['type'] ?? '', 40));
        $mods = [];
        $value = 0;
        $skills = array_filter([NecromundaGang::text($f['skills'] ?? '', 400)]);
        foreach (NecromundaGang::list($f['advances'] ?? []) as $advance) {
            $value += NecromundaGang::int($advance['credits'] ?? 0, 0, 1000);
            $stat = NecromundaGang::text($advance['stat'] ?? '', 4);
            $label = NecromundaGang::text($advance['label'] ?? '', 80);
            if ($stat !== '') {
                $mods[$stat] = ($mods[$stat] ?? 0) + 1;
            }
            if ($label !== '' && !str_starts_with($label, 'Progression')) {
                $skills[] = $label;
            }
        }
        $injuries = [];
        foreach (NecromundaGang::list($f['injuries'] ?? []) as $injury) {
            $known = array_values(array_filter($repo->rules()['injuries']['fighter'], static fn(array $i): bool => $i['id'] === ($injury['id'] ?? '')))[0] ?? null;
            if ($known === null) {
                continue;
            }
            foreach ($known['mods'] ?? [] as $stat => $delta) {
                $mods[$stat] = ($mods[$stat] ?? 0) + $delta;
                $injuries[] = ['id' => $known['id'], 'fr' => "{$known['name']} : {$delta} {$repo->rules()['stat_labels'][$stat]}", 'stat' => $stat, 'delta' => $delta];
            }
            if (!isset($known['mods'])) {
                $injuries[] = ['id' => $known['id'], 'fr' => $known['name'], 'stat' => '', 'delta' => 0];
            }
        }
        $name = NecromundaGang::text($f['name'] ?? '', 80);
        return [
            'uid' => $f['uid'] ?? '', 'type_id' => $type['id'] ?? 'custom', 'name' => $name ?: ($type['name'] ?? 'Combattant'),
            'custom' => $type !== null ? null : [
                'name' => 'Combattant libre', 'subtypes' => [self::ROLES[NecromundaGang::text($f['category'] ?? '', 20)] ?? 'Ganger'],
                'cost' => NecromundaGang::int($f['cost'] ?? 0, 0, 2000), 'xp' => 0, 'included' => $f['armour'] ?? '',
                'stats' => array_map(static fn(mixed $v): string => preg_match('/^\d/', NecromundaGang::text($v, 4)) === 1 ? NecromundaGang::text($v, 4) : '-', is_array($f['stats'] ?? null) ? $f['stats'] : []),
            ],
            'equipment' => array_map(static fn(array $i): array => self::item($i, $catalog, $founded), NecromundaGang::list($f['equipment'] ?? [])),
            'mods' => $mods, 'value_add' => $value, 'xp' => NecromundaGang::int($f['xp'] ?? 0, 0, 9999), 'injuries' => $injuries,
            'skills_text' => implode(', ', $skills), 'status' => $f['status'] ?? 'active',
        ];
    }

    /** Un objet payé à un autre prix que celui du catalogue garde le prix payé. */
    private static function item(array $item, array $catalog, bool $founded): array
    {
        $uid = NecromundaGang::uid('i');
        foreach ($catalog['equipment'] as $known) {
            if ($known['id'] === ($item['id'] ?? '') && (!$founded || (int)($item['cost'] ?? $known['cost']) === $known['cost'])) {
                return ['uid' => $uid, 'id' => $known['id'], 'list' => $catalog['id']];
            }
        }
        $category = array_search($item['category'] ?? '', self::CATEGORIES, true);
        $name = NecromundaGang::text($item['name'] ?? '', 80) ?: 'Objet';
        return ['uid' => $uid, 'list' => NecromundaRepository::FREE_LIST, 'id' => NecromundaRepository::freeItemId(
            $name, NecromundaGang::int($item['cost'] ?? 0, 0, 5000), $category === false ? 6 : $category, !empty($item['unwieldy'])
        )];
    }

    private static function territoryId(NecromundaRepository $repo, array $territory): string
    {
        $name = NecromundaGang::text($territory['name'] ?? '', 80) ?: 'Territoire';
        $income = NecromundaGang::text($territory['income'] ?? '', 40);
        foreach ($repo->rules()['territories'] as $known) {
            if ($known['name'] === $name && (string)$known['income'] === $income) {
                return $known['id'];
            }
        }
        return NecromundaRepository::freeTerritoryId($name, $income);
    }

    private static function territoryUid(array $territory): string
    {
        return 't_' . substr((string)preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($territory['id'] ?? '')), 0, 38);
    }

    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
