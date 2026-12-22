<?php
declare(strict_types=1);

// Tests Necromunda : données, composition, achats, après-partie et cycle de campagne.
foreach (['Config', 'Database', 'NecromundaRepository', 'NecromundaGang', 'NecromundaCampaign', 'NecromundaStore', 'NecromundaLeague'] as $file) {
    require_once dirname(__DIR__) . "/src/{$file}.php";
}

use WarCreator\Config;
use WarCreator\Database;
use WarCreator\NecromundaCampaign;
use WarCreator\NecromundaGang;
use WarCreator\NecromundaLeague;
use WarCreator\NecromundaRepository;
use WarCreator\NecromundaStore;

$passed = 0;
$failed = 0;
function check(bool $ok, string $label): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . "\n";
}

$repo = new NecromundaRepository();
$gangs = new NecromundaGang($repo);
$campaign = new NecromundaCampaign($repo, $gangs);
$do = static function (array &$gang, string $op, array $params = []) use ($campaign): array {
    $result = $campaign->apply($gang, $op, $params);
    $gang = $result['gang'];
    return $result;
};
$refuses = static function (array $gang, string $op, array $params, string $needle) use ($campaign): bool {
    try {
        $campaign->apply($gang, $op, $params);
    } catch (RuntimeException $e) {
        return str_contains($e->getMessage(), $needle);
    }
    return false;
};
$find = static fn(array $gang, string $uid): ?array => array_values(array_filter($gang['fighters'], static fn(array $f): bool => $f['uid'] === $uid))[0] ?? null;

// --- Données
$skills = [];
foreach ($repo->rules()['skill_sets'] as $set) {
    $skills = array_merge($skills, array_column($set['skills'], 'id'));
}
$bad = [];
foreach ($repo->index()['gangs'] as $meta) {
    $gang = $repo->gang($meta['id']);
    $lists = array_merge(array_column($gang['equipment'], 'list'), ['trading_post']);
    foreach ($gang['fighters'] as $type) {
        if (count($type['stats']) !== 13 || $type['cost'] <= 0 || $type['subtypes'] === []) {
            $bad[] = "{$meta['id']}/{$type['id']} profil";
        }
        if ($type['buy'] === 'list' && $type['lists'] === [] && $meta['id'] !== 'venator') {
            $bad[] = "{$meta['id']}/{$type['id']} sans liste";
        }
        foreach ($type['lists'] as $list) {
            if (!in_array($list, $lists, true)) {
                $bad[] = "{$meta['id']}/{$type['id']} liste {$list}";
            }
        }
    }
    foreach ($gang['equipment'] as $item) {
        if ($item['kind'] === 'pet' && $repo->fighterType($gang, $item['fighter']) === null) {
            $bad[] = "{$meta['id']}/{$item['id']} animal";
        }
    }
}
check(count($repo->index()['gangs']) === 19 && $bad === [], '19 gangs cohérents ' . implode(', ', $bad));
foreach (['fighter', 'vehicle', 'spyrer'] as $table) {
    $covered = 0;
    foreach ($repo->rules()['injuries'][$table] as $row) {
        for ($d = $row['from']; $d <= $row['to']; $d++) {
            $covered += $d % 10 >= 1 && $d % 10 <= 6 ? 1 : 0;
        }
    }
    check($covered === 36, "Table de blessures {$table} : 36 résultats de D66 couverts");
}
check($repo->fighterType($repo->gang('house_cawdor'), 'redemptionist_deacon')['cost'] === 100, 'Errata 09/2026 : Redemptionist Deacon à 100 crédits');

// --- Création
$g = $gangs->create('house_escher', 'Les Vipères');
$do($g, 'add_fighter', ['type_id' => 'escher_gang_queen', 'name' => 'Vex']);
$do($g, 'add_fighter', ['type_id' => 'escher_gang_matriarch', 'name' => 'Nyx']);
check($gangs->evaluate($g)['valid'], 'Un Champion pour un Chef respecte le ratio');
$do($g, 'add_fighter', ['type_id' => 'escher_death_maiden', 'name' => 'Lame']);
check(!$gangs->evaluate($g)['valid'], 'Deux Champions pour un seul autre combattant : refusé');
$do($g, 'add_fighter', ['type_id' => 'escher_gang_sister', 'name' => 'Ash']);
$do($g, 'add_fighter', ['type_id' => 'escher_little_sister', 'name' => 'Pip']);
[$vex, $nyx, $lame, $ash, $pip] = array_column($g['fighters'], 'uid');
check(in_array('Ash : choisissez une spécialisation.', $gangs->evaluate($g)['errors'], true), 'Spécialisation obligatoire');
$do($g, 'update_fighter', ['uid' => $ash, 'specialization' => 'gunner']);
$do($g, 'update_fighter', ['uid' => $vex, 'start_skill' => 'Dodge']);
check($refuses($g, 'update_fighter', ['uid' => $nyx, 'start_skill' => 'Fast Shot'], 'primaires'), 'Compétence de départ : listes primaires uniquement');
check($refuses($g, 'buy', ['uid' => $vex, 'id' => 'venom_claw', 'list' => 'house_escher'], 'autre type'), 'Venom claw réservée à la Death-Maiden');
check($refuses($g, 'buy', ['uid' => $vex, 'id' => 'boltgun', 'list' => 'trading_post'], 'pas accessible'), 'Pas de Comptoir à la création');
$do($g, 'buy', ['uid' => $lame, 'id' => 'venom_claw', 'list' => 'house_escher']);
$do($g, 'buy', ['uid' => $vex, 'id' => 'autogun', 'list' => 'house_escher', 'upgrades' => ['warp_rounds']]);
$do($g, 'buy', ['uid' => $vex, 'id' => 'phyrr_cat', 'list' => 'house_escher']);
$e = $gangs->evaluate($g);
check($e['rating'] === 135 + 100 + 130 + 40 + 25 + 50 + 30 + 80 && $e['credits'] === 1000 - 590, "Coûts : valeur {$e['rating']}, reste {$e['credits']}");
check($e['valid'], 'Liste valide ' . implode(' ', $e['errors']));
$heavy = $g;
$do($heavy, 'buy', ['uid' => $ash, 'id' => 'heavy_stubber', 'list' => 'house_escher']);
$do($heavy, 'buy', ['uid' => $ash, 'id' => 'heavy_stubber', 'list' => 'house_escher']);
check(!$gangs->evaluate($heavy)['valid'], 'Deux armes à deux emplacements : dépassement signalé');
$tampered = $g;
$tampered['fighters'][0]['cost'] = 1;
$tampered['fighters'][0]['equipment'][0]['cost'] = 0;
check($gangs->evaluate($gangs->normalize($tampered))['rating'] === 590, 'Les coûts envoyés par le navigateur sont ignorés');

// --- Campagne : bataille
$do($g, 'start_campaign', ['territory' => 'corpse_farm']);
check($g['credits'] === 410 && $g['phase'] === 'occupation' && count($g['territories']) === 2, 'Lancement : solde versé, deux territoires');
check($refuses($g, 'buy', ['uid' => $ash, 'id' => 'lasgun', 'list' => 'house_escher'], 'après-cycle'), 'Achats fermés hors après-cycle');
$before = $g;
$do($g, 'battle', [
    'opponent' => 'Les Marteaux', 'result' => 'win', 'credits' => 40, 'stake' => 'tunnels', 'territory' => 'gain', 'held_field' => true,
    'fighters' => [
        ['uid' => $vex, 'si' => 1, 'ooa' => 2, 'elite' => 1, 'objective' => true],
        ['uid' => $nyx, 'fate' => 'ooa', 'injury' => 51],
        ['uid' => $lame, 'fate' => 'ooa', 'injury' => 64],
        ['uid' => $ash, 'fate' => 'si', 'succumb' => 2, 'injury' => 61, 'escape' => 3, 'ransom' => 2],
        ['uid' => $pip, 'ooa' => 3, 'elite' => 3, 'assist' => 2],
    ],
]);
check($find($g, $vex)['xp'] === 61 + 1 + 1 + 4 + 1 + 1, 'XP : participation, blessure, Hors de Combat, élite, objectif');
check($find($g, $nyx)['status'] === 'recovery' && $gangs->stat($g, $find($g, $nyx), 'BS') === '4+', 'Eye Injury : convalescence et BS 3+ devient 4+');
check($find($g, $lame)['status'] === 'critical' && $find($g, $ash)['status'] === 'captured' && $find($g, $ash)['ransom'] === 20, 'État critique et capture avec rançon');
check($g['credits'] === 450 && $g['reputation'] === 2 && count($g['territories']) === 3 && $g['totals']['ooa'] === 5, 'Récompense, réputation, territoire et total');
check($refuses($g, 'battle', ['result' => 'win', 'fighters' => [['uid' => $nyx]]], 'pas disponible'), 'Un convalescent ne peut pas combattre');
check($refuses($g, 'battle', ['result' => 'win', 'credits' => 70, 'fighters' => [['uid' => $vex]]], 'Récompense impossible'), 'Récompense hors des bornes des dés refusée');
$undone = $g;
$do($undone, 'undo');
unset($undone['checkpoint'], $before['checkpoint']);
check($undone === $before, 'Annuler la bataille restaure exactement le gang');

// --- Après-cycle
$settlement = $g['territories'][0]['uid'];
$do($g, 'cycle', [
    'actions' => [
        ['uid' => $vex, 'action' => 'medical', 'target' => $lame, 'extra' => 1, 'roll' => 3],
        ['uid' => $pip, 'action' => 'work'],
    ],
    'boons' => [$settlement => 'alt'],
    'ransoms' => [$ash => true],
]);
// 450 + 15 (travail) + 25 (Corpse Farm) + 20 (Tunnels) + 20 (réputation) - 80 (Doc) - 20 (rançon)
check($g['credits'] === 430, "Revenus, Doc et rançon : {$g['credits']} crédits");
check($find($g, $lame)['status'] === 'recovery' && $find($g, $ash)['status'] === 'recovery', 'Soignée et libérée : convalescence');
$do($g, 'add_fighter', ['type_id' => 'escher_gang_sister', 'name' => 'Nova']);
check($g['credits'] === 415 && $g['market']['discounts'] === [], 'Settlement : Ganger à 25 crédits de moins, une seule fois');
check($refuses($g, 'buy', ['uid' => $vex, 'id' => 'boltgun', 'list' => 'trading_post'], 'Comptoir'), 'Comptoir fermé sans visite');

$do($g, 'update_fighter', ['uid' => end($g['fighters'])['uid'], 'specialization' => 'medic']);

// Avancées : 7 XP déclenche une avancée (FAQ), 13 XP une promotion
check($gangs->pending($find($g, $pip)) === ['kind' => 'advance', 'threshold' => 4, 'count' => 4], 'Recrue à 13 XP : trois jets puis une promotion');
check($refuses($g, 'advance', ['uid' => $pip, 'roll' => 5, 'choice' => 's'], 'ne permet pas'), 'Avancée trop chère pour le jet refusée');
$do($g, 'advance', ['uid' => $pip, 'roll' => 5, 'choice' => 'primary', 'skill' => 'Sprint']);
$do($g, 'advance', ['uid' => $pip, 'roll' => 9, 'choice' => 'ws']);
$do($g, 'advance', ['uid' => $pip, 'roll' => 2, 'choice' => 'rand_primary', 'set' => 'agility']);
$p = $find($g, $pip);
check(count($p['skills']) === 2 && $gangs->stat($g, $p, 'WS') === '4+' && $p['value_add'] === 30, 'Compétences, WS amélioré et valeur +30');
check($gangs->pending($p)['kind'] === 'promotion', 'Promotion en attente à 13 XP');
$do($g, 'advance', ['uid' => $pip, 'specialization' => 'scout']);
$p = $find($g, $pip);
check(in_array('Ganger', $p['subtypes'], true) && !in_array('Prospect', $p['subtypes'], true) && $p['value_add'] === 45 && $gangs->pending($p) === null, 'Recrue promue Ganger spécialiste (+15)');
$do($g, 'close_cycle');
check($g['cycle'] === 2 && $g['market'] === null && $find($g, $nyx)['status'] === 'active', 'Cycle 2 : convalescences terminées');

// Mort du chef et succession
$do($g, 'battle', ['opponent' => 'X', 'result' => 'loss', 'held_field' => false, 'fighters' => [['uid' => $vex, 'fate' => 'ooa', 'injury' => 66], ['uid' => $ash]]]);
check($find($g, $vex) === null && $g['stash'] === [] && count($g['memorial']) === 1, 'Chef mort, terrain perdu : équipement perdu');
check($gangs->evaluate($g)['leader_candidates'] === [$nyx], 'Succession : le Champion non solitaire est prioritaire');
check($refuses($g, 'promote_leader', ['uid' => $lame], 'prioritaire'), 'Un Loner passe après');
$do($g, 'promote_leader', ['uid' => $nyx]);
check($gangs->access($g, $find($g, $nyx))['primary'] === ['agility', 'savant'] && $gangs->evaluate($g)['valid'], 'Le nouveau chef prend les listes du rôle de chef');

// Comptoir, vente et transfert
$do($g, 'cycle', ['actions' => [['uid' => $nyx, 'action' => 'trading']]]);
check($g['market']['tp'] === 2, 'Un chef rapporte 2 TP');
$do($g, 'buy', ['uid' => $nyx, 'id' => 'boltgun', 'list' => 'trading_post']);
$gun = $find($g, $nyx)['equipment'][0]['uid'];
check($g['market']['tp'] === 0 && $refuses($g, 'move', ['item' => $gun, 'to' => 'stash'], 'FAQ'), 'TP dépensés, objet neuf non transférable');
$do($g, 'close_cycle');
$do($g, 'cycle');
$do($g, 'move', ['item' => $gun, 'to' => 'stash']);
$credits = $g['credits'];
$do($g, 'sell', ['item' => $gun]);
check($g['credits'] === $credits + 28, 'Revente à moitié prix, arrondi au supérieur');
$do($g, 'close_cycle');
check($g['phase'] === 'downtime', 'Cycle 4 : Trêve');
check($refuses($g, 'battle', ['result' => 'win', 'fighters' => [['uid' => $nyx]]], 'Trêve'), 'Pas de combat pendant la Trêve');
$credits = $g['credits'];
$do($g, 'cycle');
$afterIncome = $g['credits'];
$do($g, 'add_fighter', ['type_id' => 'escher_gang_sister']);
check($g['credits'] === $afterIncome && $g['market']['grant'] === 210, 'Trêve : 250 crédits dépensés avant la réserve');
$do($g, 'close_cycle');
$do($g, 'battle', ['result' => 'loss', 'stake' => 'tunnels', 'territory' => 'lose', 'credits' => 60, 'fighters' => [['uid' => $nyx]]]);
check($g['phase'] === 'takeover' && count($g['territories']) === 2 && $g['reputation'] === 1, 'Conquête : territoire et réputation perdus');
check($refuses($g, 'battle', ['result' => 'loss', 'stake' => 'settlement', 'territory' => 'lose', 'fighters' => [['uid' => $nyx]]], 'ne peut pas être perdu'), 'Le Settlement est intouchable');

// --- Gangs particuliers
$v = $gangs->create('venator');
$do($v, 'add_fighter', ['type_id' => 'house_hunt_leader', 'legacy' => 'house_goliath']);
$uid = $v['fighters'][0]['uid'];
$do($v, 'buy', ['uid' => $uid, 'id' => 'sumpkroc', 'list' => 'house_goliath']);
check($gangs->evaluate($v)['rating'] === 195, 'Venator : animal de sa maison d\'origine');
$do($v, 'buy', ['uid' => $uid, 'id' => 'meltagun', 'list' => 'trading_post']);
$do($v, 'buy', ['uid' => $uid, 'id' => 'power_sword', 'list' => 'trading_post']);
check(!$gangs->evaluate($v)['valid'], 'Venator : 5 TP au maximum à la création');
$o = $gangs->create('outcast');
$do($o, 'add_fighter', ['type_id' => 'outcast_leader', 'archetype' => 'gunslinger', 'profile' => 3]);
check($gangs->access($o, $o['fighters'][0])['primary'] === ['savant', 'shooting'] && $gangs->stat($o, $o['fighters'][0], 'M') === '4"', 'Paria : archétype et profil choisis');
$m = $gangs->create('blades_of_the_matriarch');
$do($m, 'add_fighter', ['type_id' => 'escher_huntress']);
check($gangs->evaluate($m)['valid'], 'Lames de la Matriarche : pas de chef requis');
$errors = [];
foreach ($repo->index()['gangs'] as $meta) {
    $x = $gangs->create($meta['id']);
    foreach ($repo->gang($meta['id'])['fighters'] as $type) {
        if (!in_array('Pet', $type['subtypes'], true)) {
            $do($x, 'add_fighter', ['type_id' => $type['id']]);
        }
    }
    $gangs->evaluate($x);
    foreach ($x['fighters'] as $f) {
        foreach ($gangs->shop($x, $f) as $item) {
            if ($item['why'] === null) {
                try {
                    $campaign->apply($x, 'buy', ['uid' => $f['uid'], 'id' => $item['id'], 'list' => $item['list']]);
                } catch (RuntimeException $ex) {
                    $errors[] = "{$meta['id']}/{$f['type_id']}/{$item['id']} : {$ex->getMessage()}";
                }
            }
        }
    }
}
check($errors === [], 'Tout objet proposé dans les 19 gangs est achetable ' . implode(' | ', array_slice($errors, 0, 5)));

// --- Enregistrement
$db = new Database(new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:']));
$db->pdo()->exec("INSERT INTO users (id, username, email, password_hash, created_at, updated_at) VALUES (1, 'a', 'a@x', 'h', '2026', '2026'), (2, 'b', 'b@x', 'h', '2026', '2026')");
$store = new NecromundaStore($db, $gangs);
$saved = $store->save(1, $g, 0);
$id = $saved['gang']['id'];
$loaded = $store->load($id, 1);
check($loaded['gang'] === $saved['gang'] && $loaded['is_owner'], 'Enregistrement puis relecture identiques, étape annulable comprise');
$second = $store->save(1, $loaded['gang'], 1);
$stale = false;
try {
    $store->save(1, $loaded['gang'], 1);
} catch (RuntimeException $ex) {
    $stale = $ex->getCode() === 409;
}
check($second['revision'] === 2 && $stale, 'Une version périmée n\'écrase pas la plus récente');
$private = false;
try {
    $store->load($id, 2);
} catch (RuntimeException $ex) {
    $private = $ex->getCode() === 403;
}
check($private && !$store->delete(2, $id), 'Gang privé : illisible et non supprimable par un autre compte');
$copy = $store->save(2, $loaded['gang'], 0);
check($copy['gang']['id'] !== $id && $store->load($id, 1)['revision'] === 2, 'Un autre compte crée une copie sans toucher l\'original');
check($store->delete(1, $id) && $store->listForUser(1) === [], 'Suppression');

// --- Campagnes partagées
$denied = static function (callable $task): int {
    try {
        $task();
    } catch (RuntimeException $e) {
        return $e->getCode();
    }
    return 0;
};
$db->pdo()->exec("INSERT INTO users (id, username, email, password_hash, created_at, updated_at) VALUES (3, 'c', 'c@x', 'h', '2026', '2026'), (4, 'd', 'd@x', 'h', '2026', '2026')");
$league = new NecromundaLeague($db, $repo, $store, $campaign);
$cid = $league->create(1, 'Sous-ruche');
$code = $league->get(1, $cid)['join_code'];
$g['notes'] = 'plan secret';
$strong = $store->save(2, ['id' => ''] + $g, 0)['gang']['id'];
$fresh = $store->save(3, $gangs->create('house_goliath', 'Marteaux'), 0)['gang']['id'];
$outsider = $store->save(4, $gangs->create('house_orlock', 'Étrangers'), 0)['gang']['id'];
check($denied(fn() => $league->get(2, $cid)) === 403 && $denied(fn() => $league->join(2, 'FAUXCODE', $strong)) === 404, 'Campagne : fermée sans le code');
check($denied(fn() => $league->join(2, $code, $fresh)) === 404, 'Campagne : impossible d\'engager le gang d\'un autre');
$league->join(2, strtolower($code), $strong);
$league->join(3, $code, $fresh);
check($denied(fn() => $league->join(2, $code, $strong)) === 409, 'Campagne : un gang n\'en suit qu\'une à la fois');
$view = $league->get(3, $cid);
check($view['join_code'] === null && $view['standings'][0]['id'] === $strong && count($view['standings'][0]['leads']) === 5 && $view['standings'][1]['leads'] === [], 'Campagne : classement et Triomphes, code réservé à l\'arbitre');
check($view['feed'] !== [] && $view['feed'][0]['gang'] === $g['name'], 'Campagne : fil des batailles');
$shared = $store->load($strong, 3);
check(!$shared['is_owner'] && $shared['gang']['notes'] === '' && $shared['gang']['checkpoint'] === null, 'Campagne : un participant lit les gangs, sans les notes privées');
check($denied(fn() => $store->load($strong, 4)) === 403 && $denied(fn() => $store->load($strong, null)) === 403 && $store->load($strong, 1)['gang']['id'] === $strong, 'Campagne : gang lisible par l\'arbitre, fermé aux autres');
check($denied(fn() => $league->drawMatches(2, $cid, 1)) === 403 && $denied(fn() => $league->update(2, $cid, ['name' => 'x'])) === 403 && $denied(fn() => $league->delete(3, $cid)) === 403, 'Campagne : gestion réservée à l\'arbitre');
check($league->drawMatches(1, $cid, 1) === null && $denied(fn() => $league->drawMatches(1, $cid, 1)) === 400, 'Tirage : une seule rencontre par gang et par cycle');
$match = $league->get(1, $cid)['matches'][0];
check($league->forGang($strong)['planned'][0]['opponent'] === 'Marteaux', 'Rencontre prévue proposée au rapport de bataille');
$side = $match['gang_a'] === $strong ? 'a' : 'b';
$league->setResult(2, $cid, $match['id'], $side, true);
check($denied(fn() => $league->setResult(3, $cid, $match['id'], 'draw', true)) === 409 && $denied(fn() => $league->setResult(4, $cid, $match['id'], 'draw')) === 403, 'Résultat : un report automatique n\'écrase rien, un tiers ne peut pas saisir');
$extra = [$fresh, $strong];
for ($i = 0; $i < 3; $i++) {
    $extra[] = $new = $store->save(4, $gangs->create('house_escher', "Extra {$i}"), 0)['gang']['id'];
    $league->join(4, $code, $new);
}
$rest = $league->drawMatches(1, $cid, 2);
$second = array_values(array_filter($league->get(1, $cid)['matches'], static fn(array $m): bool => $m['cycle'] === 2));
$used = array_merge(array_column($second, 'gang_a'), array_column($second, 'gang_b'));
$rematch = array_filter($second, static fn(array $m): bool => in_array($m['gang_a'], [$strong, $fresh], true) && in_array($m['gang_b'], [$strong, $fresh], true));
check($rest !== null && count($second) === 2 && count(array_unique($used)) === 4 && $rematch === [], 'Tirage impair : un gang au repos, pas de revanche');
check($denied(fn() => $league->removeGang(2, $cid, $fresh)) === 403, 'Un joueur ne peut pas exclure un rival');
$store->delete(3, $fresh);
$after = $league->get(1, $cid);
check(count($after['standings']) === 4 && in_array('Marteaux', [$after['matches'][count($after['matches']) - 1]['name_a'], $after['matches'][count($after['matches']) - 1]['name_b']], true), 'Gang supprimé : sorti du classement, résultat conservé');
$league->update(1, $cid, ['status' => 'ended']);
check($denied(fn() => $league->join(4, $code, $outsider)) === 400 && $denied(fn() => $league->setResult(1, $cid, $match['id'], 'draw')) === 400, 'Campagne terminée : plus d\'inscription ni de résultat');
$league->update(1, $cid, ['status' => 'open', 'new_code' => true]);
check($denied(fn() => $league->preview(4, $code)) === 404, 'Nouveau code : l\'ancien ne marche plus');
$league->removeGang(2, $cid, $strong);
check($denied(fn() => $league->get(2, $cid)) === 403 && $denied(fn() => $store->load($strong, 4)) === 403, 'Gang retiré : accès refermé dans les deux sens');

// Bataille saisie une seule fois par l'arbitre
$make = static function (int $user, string $name) use ($gangs, $do, $store): string {
    $x = $gangs->create('house_escher', $name);
    $x['phase'] = 'takeover';
    $x['credits'] = 100;
    $x['reputation'] = 5;
    $x['territories'] = [['uid' => 't1', 'id' => 'settlement'], ['uid' => 't2', 'id' => 'tunnels']];
    $do($x, 'set', ['settings' => ['free_edit' => true]]);
    $do($x, 'add_fighter', ['type_id' => 'escher_gang_sister']);
    return $store->save($user, $x, 0)['gang']['id'];
};
[$one, $two] = [$make(2, 'Rouges'), $make(3, 'Bleus')];
$newCode = $league->get(1, $cid)['join_code'];
$league->join(2, $newCode, $one, true);
$league->join(3, $newCode, $two);
$league->addMatch(1, $cid, ['cycle' => 9, 'gang_a' => $one, 'gang_b' => $two]);
$mid = $league->get(1, $cid)['matches'][0]['id'];
$read = static fn(string $id, int $user): array => $store->load($id, $user)['gang'];
$entry = ['result' => 'a', 'stake' => 'b:tunnels', 'credits_a' => 70, 'credits_b' => 30, 'ooa_a' => 2, 'ooa_b' => 1];
$start = [$read($one, 2), $read($two, 3)];
check($denied(fn() => $league->enterBattle(1, $cid, $mid, $entry)) === 403 && $read($one, 2) === $start[0], 'Arbitre : refusé sans l\'accord des deux joueurs, rien n\'est écrit');
check($denied(fn() => $league->setConsent(1, $cid, $two, true)) === 403, 'Arbitre : ne peut pas donner l\'accord à la place du joueur');
$league->setConsent(3, $cid, $two, true);
check($denied(fn() => $league->enterBattle(2, $cid, $mid, $entry)) === 403, 'Arbitre : saisie réservée à l\'arbitre');
check($denied(fn() => $league->enterBattle(1, $cid, $mid, ['stake' => 'a:tunnels'] + $entry)) === 400 && $denied(fn() => $league->enterBattle(1, $cid, $mid, ['credits_b' => 35] + $entry)) === 400
    && $read($one, 2) === $start[0] && $read($two, 3) === $start[1], 'Arbitre : une saisie refusée ne modifie aucun des deux gangs');
$league->enterBattle(1, $cid, $mid, $entry);
[$r, $b] = [$read($one, 2), $read($two, 3)];
check($r['credits'] === $start[0]['credits'] + 70 && $b['credits'] === $start[1]['credits'] + 30 && $r['reputation'] === 7 && $b['reputation'] === 4, 'Arbitre : crédits et réputation versés aux deux gangs');
check(count($r['territories']) === 3 && array_column($b['territories'], 'id') === ['settlement'] && $r['totals']['wins'] === 1 && $b['totals']['losses'] === 1 && $r['totals']['ooa'] === 2, 'Arbitre : le territoire passe au vainqueur, totaux à jour');
check($denied(fn() => $league->enterBattle(1, $cid, $mid, $entry)) === 409 && $denied(fn() => $league->setResult(2, $cid, $mid, 'draw')) === 409 && $denied(fn() => $league->deleteMatch(1, $cid, $mid)) === 409, 'Arbitre : ni double saisie, ni résultat modifié en douce');
$sister = $r['fighters'][0]['uid'];
$do($r, 'fighter_reports', ['ref' => $mid, 'fighters' => [['uid' => $sister, 'ooa' => 2]]]);
check($r['fighters'][0]['xp'] > $start[0]['fighters'][0]['xp'] && $r['totals']['ooa'] === 2 && $r['totals']['battles'] === 1 && $refuses($r, 'fighter_reports', ['ref' => $mid, 'fighters' => [['uid' => $sister]]], 'Aucune bataille'), 'Joueur : XP notée une fois, sans compter la bataille deux fois');
$store->save(2, $r, $store->load($one, 2)['revision']);
$notes = $league->cancelBattle(1, $cid, $mid);
[$r2, $b2] = [$read($one, 2), $read($two, 3)];
check($r2['credits'] === $start[0]['credits'] && $b2['credits'] === $start[1]['credits'] && $r2['reputation'] === 5 && $b2['reputation'] === 5 && $r2['territories'] === $start[0]['territories'] && $b2['territories'] === $start[1]['territories']
    && $r2['totals'] === $start[0]['totals'] && $b2['log'] === $start[1]['log'], 'Annulation : les deux gangs retrouvent leur état');
check(count($notes) === 1 && str_contains($notes[0], 'Rouges'), 'Annulation : signale l\'XP déjà notée');
$league->addTerritory(1, $cid, 'tunnels');
$league->enterBattle(1, $cid, $mid, ['result' => 'b', 'stake' => 'free:tunnels']);
$log = $read($one, 2)['log'];
check(count($read($two, 3)['territories']) === 3 && count($read($one, 2)['territories']) === 2 && $league->get(1, $cid)['territories'] === [] && end($log)['reported'], 'Territoire libre conquis ; l\'XP déjà notée n\'est pas redemandée');
$league->addMatch(1, $cid, ['cycle' => 10, 'gang_a' => $one, 'gang_b' => $two]);
$mid2 = $league->get(1, $cid)['matches'][0]['id'];
$league->enterBattle(1, $cid, $mid2, ['result' => 'a', 'stake' => 'b:tunnels']);
$league->enterBattle(1, $cid, (function () use ($league, $cid, $one, $two): int {
    $league->addMatch(1, $cid, ['cycle' => 11, 'gang_a' => $one, 'gang_b' => $two]);
    return $league->get(1, $cid)['matches'][0]['id'];
})(), ['result' => 'a', 'stake' => 'b:tunnels']);
check($denied(fn() => $league->cancelBattle(1, $cid, $mid)) === 409 && $league->get(1, $cid)['territories'] === [], 'Annulation refusée si le territoire a encore changé de main');
$league->setConsent(2, $cid, $one, false);
check($denied(fn() => $league->cancelBattle(1, $cid, $mid2)) === 403, 'Accord retiré : l\'arbitre n\'écrit plus dans le gang');

$league->delete(1, $cid);
check($league->listForUser(1) === [] && $store->load($strong, 2)['gang']['id'] === $strong, 'Campagne supprimée : les gangs restent');

// --- Campagne suivante
$ended = static function () use ($gangs, $do, $repo): array {
    $g = $gangs->create('house_escher', 'Les Survivantes');
    $id = static fn(string $sub): string => array_values(array_filter($repo->gang('house_escher')['fighters'], static fn(array $t): bool => in_array($sub, $t['subtypes'], true)))[0]['id'];
    foreach (['Leader', 'Champion', 'Ganger', 'Ganger', 'Ganger'] as $sub) {
        $do($g, 'add_fighter', ['type_id' => $id($sub)]);
    }
    foreach ($g['fighters'] as $i => $f) {
        $do($g, 'update_fighter', ['uid' => $f['uid'], 'name' => "Combattante {$i}", 'specialization' => $repo->rules()['specializations'][0]['id']]);
    }
    $do($g, 'start_campaign', ['territory' => 'tunnels', 'settings' => ['campaign_name' => 'Secteur 7']]);
    return ['phase' => 'ended', 'cycle' => 7, 'credits' => 340, 'reputation' => 12, 'tactics' => [$repo->rules()['tactics'][0]['name']],
        'totals' => ['battles' => 6, 'wins' => 4, 'losses' => 1, 'draws' => 1, 'ooa' => 9]] + $g;
};
$old = $ended();
[$boss, $champ, $g1, $g2, $g3] = array_column($old['fighters'], 'uid');
$old['fighters'][1]['xp'] += 5;
$old['fighters'][1]['injuries'] = [['id' => 'x', 'fr' => 'Borgne', 'stat' => 'BS', 'delta' => 1, 'cycle' => 3]];
$old['fighters'][2]['status'] = 'captured';
$weapon = array_values(array_filter($gangs->shop(['phase' => 'creation'] + $old, $old['fighters'][1]), static fn(array $i): bool => $i['kind'] === 'weapon' && $i['why'] === null))[0];
$old['fighters'][1]['equipment'] = [['uid' => 'arme1', 'id' => $weapon['id'], 'list' => $weapon['list'], 'upgrades' => [], 'fresh' => false]];
$old = $gangs->normalize($old);
check($refuses(['phase' => 'takeover'] + $old, 'new_campaign', [], 'en cours') && $refuses($old, 'new_campaign', ['bonus' => 'inconnu'], 'inconnu'), 'Campagne suivante : seulement après la fin, avec un Triomphe connu');

$next = $old;
$do($next, 'new_campaign', ['mode' => 'enduring', 'triumphs' => ['dominator'], 'bonus' => 'creditor']);
$ev = $gangs->evaluate($next);
$past = $next['chapters'][0];
check($next['phase'] === 'creation' && $next['fighters'] === [] && count($ev['veterans']) === 4 && $ev['credits'] === 1100 && $next['reputation'] === 1 && $next['territories'] === [] && $next['tactics'] === [] && $next['totals']['battles'] === 0, 'Refondation : tout repart de zéro, 1000 crédits plus le bonus Creditor');
check($past['name'] === 'Secteur 7' && $past['battles'] === 6 && $past['wins'] === 4 && $past['territories'] === 2 && $past['triumphs'] === ['dominator', 'creditor'] && count($next['log']) === count($old['log']) + 1, 'Refondation : bilan archivé, historique conservé');
check($next['memorial'][0]['name'] === 'Combattante 0' && $next['memorial'][0]['campaign'] === 'Secteur 7' && $next['memorial'][0]['cycle'] === 7, 'Refondation : l\'ancien chef se retire');
$heir = array_column(array_filter($ev['veterans'], static fn(array $v): bool => $v['heir']), 'uid');
$leaderType = array_values(array_filter($repo->gang('house_escher')['fighters'], static fn(array $t): bool => in_array('Leader', $t['subtypes'], true)))[0]['id'];
check($heir === [$champ] && $refuses($next, 'rehire', ['uid' => $g1, 'leader' => true], 'prioritaire') && $refuses($next, 'add_fighter', ['type_id' => $leaderType], 'vétérans'), 'Refondation : le nouveau chef est un vétéran');
$do($next, 'rehire', ['uid' => $champ, 'leader' => true]);
$chief = $find($next, $champ);
check(NecromundaGang::is($chief, 'Leader') && !NecromundaGang::is($chief, 'Champion') && $chief['xp'] === $old['fighters'][1]['xp'] && count($chief['injuries']) === 1 && count($chief['equipment']) === 1
    && $gangs->evaluate($next)['credits'] === 1100 - $gangs->fighterCost($old, $old['fighters'][1]), 'Vétéran : revient à sa valeur avec XP, séquelles et équipement');
check($refuses($next, 'sell', ['item' => 'arme1'], 'garde son équipement') && $refuses($next, 'move', ['item' => 'arme1', 'to' => 'stash'], 'garde son équipement')
    && $refuses($next, 'clone_fighter', ['uid' => $g1], 'introuvable') && $refuses($next, 'rehire', ['uid' => $champ], 'déjà'), 'Vétéran : ni revente à plein tarif, ni doublon');
$do($next, 'rehire', ['uid' => $g1]);
check($find($next, $g1)['status'] === 'active' && $refuses($next, 'clone_fighter', ['uid' => $g1], 'tel quel') && $refuses($next, 'update_fighter', ['uid' => $g1, 'specialization' => 'x'], 'tel quel'), 'Vétéran : capturé libéré, non copiable');
$do($next, 'buy', ['uid' => $champ, 'id' => $weapon['id'], 'list' => $weapon['list']]);
$bought = $find($next, $champ)['equipment'][1];
$sold = $next;
$do($sold, 'sell', ['item' => $bought['uid']]);
check(count($find($sold, $champ)['equipment']) === 1, 'Refondation : un achat du jour reste annulable');
$do($next, 'remove_fighter', ['uid' => $g1]);
$do($next, 'rehire', ['uid' => $g1]);
$do($next, 'start_campaign', ['territory' => 'tunnels']);
check($next['phase'] === 'occupation' && $next['veterans'] === [] && count($next['memorial']) === 3 && !$find($next, $champ)['equipment'][1]['fresh'] && $refuses($next, 'rehire', ['uid' => $g2], 'refondation'), 'Lancement : les vétérans laissés entrent au mémorial');
$do($next, 'undo');
check($next['phase'] === 'creation' && count($next['veterans']) === 4, 'Lancement annulé : les vétérans sont de nouveau proposés');

$undone = $old;
$do($undone, 'new_campaign', ['mode' => 'enduring']);
$do($undone, 'undo');
check($undone['phase'] === 'ended' && $undone['fighters'] === $old['fighters'] && $undone['chapters'] === [], 'Passage à la campagne suivante annulable');

$kept = $old;
$do($kept, 'new_campaign', ['mode' => 'keep', 'bonus' => 'slaughterer', 'territory' => 'tunnels', 'settings' => ['campaign_name' => 'Secteur 8', 'takeover_cycles' => 2]]);
check($kept['phase'] === 'occupation' && $kept['cycle'] === 1 && count($kept['fighters']) === 5 && $kept['credits'] === 340 && $kept['settings']['campaign_name'] === 'Secteur 8' && $kept['settings']['takeover_cycles'] === 2 && count($kept['territories']) === 2 && $kept['totals']['battles'] === 0, 'Règle maison : tout le gang continue');
$xp = static fn(int ...$n): array => ['fighters' => array_map(static fn(string $uid, int $x): array => ['uid' => $uid, 'xp' => $x], array_slice([$boss, $champ, $g1, $g2], 0, count($n)), $n)];
check($refuses($kept, 'legacy_xp', $xp(4), 'Entre 0') && $refuses($kept, 'legacy_xp', $xp(3, 3, 3, 3), 'Répartissez') && $refuses($kept, 'legacy_xp', ['fighters' => [['uid' => $boss, 'xp' => 3], ['uid' => $boss, 'xp' => 3]]], 'Entre 0'), 'Slaughterer : 3 XP par vétéran, 9 au total');
$do($kept, 'legacy_xp', $xp(3, 3, 3));
check($find($kept, $boss)['xp'] === $old['fighters'][0]['xp'] + 3 && $refuses($kept, 'legacy_xp', $xp(1), 'Aucune XP'), 'Slaughterer : réparti une seule fois');
$bonus = static function (string $id) use ($old, $do): array {
    $g = $old;
    $do($g, 'new_campaign', ['mode' => 'keep', 'bonus' => $id]);
    return $g;
};
check(count($bonus('dominator')['territories']) === 3 && $bonus('warmonger')['reputation'] === 3 && $bonus('creditor')['credits'] === 440, 'Bonus Dominator, Warmonger et Creditor');
$petItem = array_values(array_filter($gangs->shop(['phase' => 'creation'] + $old, $old['fighters'][0]), static fn(array $i): bool => $i['kind'] === 'pet' && $i['why'] === null))[0];
$zoo = ['settings' => ['free_edit' => true] + $old['settings'], 'credits' => 5000] + $old;
$do($zoo, 'buy', ['uid' => $boss, 'id' => $petItem['id'], 'list' => $petItem['list']]);
$do($zoo, 'buy', ['uid' => $champ, 'id' => $petItem['id'], 'list' => $petItem['list']]);
$do($zoo, 'new_campaign', ['mode' => 'enduring']);
$do($zoo, 'rehire', ['uid' => $champ, 'leader' => true]);
$animal = $zoo['fighters'][1];
check(count($zoo['veterans']) === 5 && count($zoo['fighters']) === 2 && $animal['owner'] === $champ && $refuses($zoo, 'remove_fighter', ['uid' => $animal['uid']], 'tel quel')
    && $gangs->evaluate($zoo)['veterans'][0]['cost'] === $gangs->rating($zoo), 'Animal : revient avec son propriétaire, coût compris');

echo "\nNECROMUNDA : {$passed} PASS / {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
