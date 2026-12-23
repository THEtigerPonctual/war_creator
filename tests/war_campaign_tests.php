<?php
declare(strict_types=1);

// Tests des campagnes Battle et 40K : règles de progression, puis campagne partagée en base.
foreach (['Config', 'Database', 'Auth', 'AccountData', 'Repository', 'CostCalculator', 'V6Validator', 'RulesEngine', 'RosterInput', 'RosterStore', 'ArmyGenerator', 'GameJournal', 'Collection', 'WarCampaign'] as $file) {
    require_once dirname(__DIR__) . "/src/{$file}.php";
}

use WarCreator\AccountData;
use WarCreator\ArmyGenerator;
use WarCreator\Auth;
use WarCreator\Collection;
use WarCreator\Config;
use WarCreator\CostCalculator;
use WarCreator\Database;
use WarCreator\GameJournal;
use WarCreator\Repository;
use WarCreator\RosterStore;
use WarCreator\RulesEngine;
use WarCreator\V6Validator;
use WarCreator\WarCampaign;
use WarCreator\WarProgress;

$passed = 0;
$failed = 0;
function check(bool $ok, string $label): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . "\n";
}
/** Code de l'erreur attendue, ou 0 si l'action est acceptée. */
$refusal = static function (callable $task): int {
    try {
        $task();
    } catch (RuntimeException $e) {
        return $e->getCode();
    }
    return 0;
};

$repo = new Repository();
foreach ($repo->getEditions() as $edition) {
    $rules = WarProgress::rules($edition['id']);
    if ($rules['sources'] === [] || $rules['help'] === []) {
        check(false, "{$edition['id']} : règles sans source ni aide");
    }
}
check(WarProgress::rules('w40k_v5')['borrowed_from'] === 'w40k_v10' && WarProgress::rules('wfb_tow')['borrowed_from'] === null, 'Règles : chaque édition en a, un emprunt est signalé');

$dice = [];
$progress = new WarProgress(static function (int $sides) use (&$dice): int {
    return array_shift($dice) ?? throw new LogicException("Dé D{$sides} imprévu");
});
$entry = static fn(string $uid, string $slot = 'troops', array $more = []): array => $more + [
    'uid' => $uid, 'unit_id' => "unit_{$uid}", 'name' => ucfirst($uid), 'custom_name' => '', 'slot' => $slot, 'size' => 10, 'max_size' => 20,
    'costs' => ['total' => 100], 'profiles' => [['Cd' => '8']], 'is_general' => false, 'is_special_character' => false,
];
$unit = static fn(array $army, string $uid): array => array_column($army['units'], null, 'uid')[$uid];
$battle = ['result' => 'win', 'phase' => 1, 'counted_games' => 0];

// --- Croisade 40K V10
$army = $progress->sync(WarProgress::newArmy('w40k_v10'), [$entry('chef', 'hq', ['size' => 1]), $entry('squad'), $entry('epic', 'hq', ['is_special_character' => true])]);
$army = $progress->report($army, $battle, ['chef' => ['status' => 'ok', 'kills' => 4, 'marked' => true, 'xp' => 1], 'squad' => ['status' => 'ok', 'kills' => 2], 'epic' => ['status' => 'destroyed']]);
check($unit($army, 'chef')['xp'] === 6 && $unit($army, 'chef')['rank'] === 1 && $unit($army, 'chef')['owed'] === 1, 'V10 : 1 XP de bataille, 1 pour 3 ennemis, 3 de grandeur, 1 en plus, donc un rang et un honneur');
check($unit($army, 'squad')['xp'] === 1 && $unit($army, 'epic')['xp'] === 0 && $army['rp'] === 6 && $army['totals']['points'] === 2, 'V10 : héros épique sans XP ni test, 1 point de réquisition');
$army = $progress->report($army, $battle, ['squad' => ['status' => 'ok', 'kills' => 1]]);
check($unit($army, 'squad')['xp'] === 3, 'V10 : le troisième ennemi détruit compte d\'une partie à l\'autre');
check($refusal(fn() => $progress->report($army, $battle, ['chef' => ['status' => 'ok', 'marked' => 1], 'squad' => ['status' => 'ok', 'marked' => 1]])) === 400, 'V10 : une seule unité Promise à la grandeur');

$army = $progress->addHonour($army, 'chef', ['kind' => 'weapon', 'weapon' => 'Épée', 'mod_1' => 'Brutale', 'mod_2' => 'Précise']);
check(WarProgress::crusadePoints($unit($army, 'chef')) === 1 && $unit($army, 'chef')['owed'] === 0, 'V10 : arme modifiée, 1 point de croisade');
check($refusal(fn() => $progress->addHonour($army, 'chef', ['kind' => 'trait', 'name' => 'X'])) === 400, 'V10 : pas d\'honneur sans rang gagné');

$dice = [1];
$army = $progress->report($army, $battle, ['chef' => ['status' => 'destroyed'], 'squad' => ['status' => 'destroyed', 'die' => 2]]);
check(count($unit($army, 'chef')['pending']) === 1 && $unit($army, 'squad')['pending'] === [], 'V10 : test de Mise hors de combat raté sur 1, réussi sur 2');
$scarred = $progress->resolve($army, 'chef', ['choice' => 'scar', 'scar' => 'weary']);
check($unit($scarred, 'chef')['scars'][0]['id'] === 'weary' && WarProgress::crusadePoints($unit($scarred, 'chef')) === 0, 'V10 : cicatrice choisie, -1 point de croisade');
$blown = $progress->resolve($army, 'chef', ['choice' => 'blow', 'honour' => 0]);
check($unit($blown, 'chef')['honours'] === [] && $refusal(fn() => $progress->resolve($blown, 'chef', ['choice' => 'blow'])) === 400, 'V10 : coup dévastateur, un honneur perdu, une seule fois');
$again = $progress->report($scarred, $battle, ['chef' => ['status' => 'destroyed', 'die' => 2]]);
check(count($unit($again, 'chef')['pending']) === 1, 'V10 : Lasse des combats fait rater un 2');
$repaired = $progress->requisition($scarred, 'repair', 'chef', ['scar_index' => 0]);
check($repaired['rp'] === $scarred['rp'] - 2 && $unit($repaired, 'chef')['scars'] === [], 'V10 : soin à 1 PR plus 1 par honneur');
$poor = ['rp' => 0] + $scarred;
check($refusal(fn() => $progress->requisition($poor, 'supply', '', [])) === 400, 'V10 : pas de réquisition sans points');
$doomed = $scarred;
foreach ($doomed['units'] as &$u) {
    if ($u['uid'] === 'chef') {
        $u['honours'] = [];
        $u['scars'] = array_slice(WarProgress::rules('w40k_v10')['scars'], 0, 3);
    }
}
unset($u);
check($unit($progress->report($doomed, $battle, ['chef' => ['status' => 'destroyed', 'die' => 1]]), 'chef')['retired'], 'V10 : trois cicatrices et aucun honneur, perdue définitivement');

$capped = $progress->edit($army, 'squad', ['xp' => 29, 'progresses' => 1]);
$capped = $progress->report($capped, $battle, ['squad' => ['status' => 'ok', 'marked' => true]]);
check($unit($capped, 'squad')['xp'] === 30 && $unit($capped, 'squad')['rank'] === 2, 'V10 : hors Personnages, 30 XP au plus');
$capped['rp'] = 5;
$legend = $progress->requisition($capped, 'veterans', 'squad', []);
$legend = $progress->report($legend, $battle, ['squad' => ['status' => 'ok', 'kills' => 0]]);
check($legend['rp'] === 3 && $unit($legend, 'squad')['rank'] === 3, 'V10 : Vétérans légendaires à 3 PR, puis rang Héroïque');
$owing = $legend;
for ($i = 0; $i < 3; $i++) {
    $owing = $progress->addHonour($owing, 'squad', ['kind' => 'trait', 'name' => "T{$i}"]);
}
check(count($unit($owing, 'squad')['honours']) === 3 && $refusal(fn() => $progress->addHonour($legend, 'squad', ['kind' => 'relic', 'name' => 'R', 'tier' => 'artificer'])) === 400, 'V10 : reliques réservées aux Personnages');
$full = $progress->edit($capped, 'squad', ['xp' => 30, 'progresses' => 1, 'extra_name' => 'A']);
$full = $progress->edit($full, 'squad', ['xp' => 30, 'progresses' => 1, 'extra_name' => 'B']);
$full = $progress->addHonour($full, 'squad', ['kind' => 'trait', 'name' => 'C']);
check($refusal(fn() => $progress->addHonour($full, 'squad', ['kind' => 'trait', 'name' => 'D'])) === 400
    && array_column($unit($progress->addHonour($full, 'squad', ['kind' => 'trait', 'name' => 'D', 'replace' => 0]), 'squad')['honours'], 'name') === ['B', 'C', 'D'], 'V10 : au-delà de 3 honneurs, il faut en abandonner un');
check($unit($progress->edit($capped, 'squad', ['xp' => 3, 'progresses' => 1]), 'squad')['owed'] === 0, 'Correction : une XP rabaissée retire le rang immérité');

$start = $progress->sync(WarProgress::newArmy('w40k_v10'), [$entry('chef', 'hq'), $entry('second', 'hq')]);
$hero = $progress->requisition($start, 'hero', 'chef', ['name' => 'Voile']);
check($hero['rp'] === 4 && $refusal(fn() => $progress->requisition($hero, 'hero', 'second', ['name' => 'Lame'])) === 400, 'V10 : une seule Amélioration au départ de la croisade');

// --- Croisade 40K V9
$nine = $progress->sync(WarProgress::newArmy('w40k_v9'), [$entry('squad')]);
$nine = $progress->edit($nine, 'squad', ['xp' => 31, 'progresses' => 1]);
check($unit($nine, 'squad')['rank'] === 3, 'V9 : une unité hors Personnage peut devenir Héroïque');
$nine = $progress->report($nine, $battle, ['squad' => ['status' => 'destroyed', 'die' => 1, 'marked' => true]]);
$dice = [4];
$nine = $progress->resolve($nine, 'squad', ['choice' => 'blow']);
check($unit($nine, 'squad')['xp'] === 27 && $nine['rp'] === 5, 'V9 : le coup dévastateur retire D6 XP et l\'XP de la partie, 5 PR au plus');

// --- Sentier de la gloire (The Old World)
$tow = $progress->sync(WarProgress::newArmy('wfb_tow'), [$entry('lances', 'core'), $entry('canon', 'special', ['size' => 1, 'max_size' => 1]), $entry('duc', 'lord', ['size' => 1, 'is_general' => true, 'profiles' => [['Cd' => '9']]])]);
$tow = $progress->report($tow, ['crushing' => true, 'painted' => true] + $battle, ['lances' => ['status' => 'ok', 'kills' => 1, 'standards' => 1], 'canon' => ['status' => 'ok', 'kills' => 2], 'duc' => ['status' => 'ok', 'kills' => 1]]);
check($unit($tow, 'lances')['xp'] === 3 && $unit($tow, 'canon')['xp'] === 0 && $unit($tow, 'duc')['xp'] === 3 && $tow['totals']['points'] === 4, 'TOW : survie, ennemis et trophées, bonus du Général, machine sans XP, victoire écrasante peinte');
$low = $progress->rollVeteran($tow, 'lances', 2);
check($unit($low, 'lances')['xp'] === 3 && $refusal(fn() => $progress->rollVeteran($low, 'lances', 6)) === 400, 'TOW : 5 ou moins garde l\'XP, un seul essai par partie');
$vet = $progress->rollVeteran($tow, 'lances', 6);
check($unit($vet, 'lances')['honours'][0]['kind'] === 'reroll' && $unit($vet, 'lances')['xp'] === 0, 'TOW : 6 + 3 = 9, relance des 1');
$lord = $progress->rollVeteran($tow, 'duc', 6);
check($unit($lord, 'duc')['honours'][0]['kind'] === 'ld', 'TOW : table des personnages, +1 en Commandement');
$lord = $progress->report($lord, $battle, ['duc' => ['status' => 'ok', 'kills' => 1]]);
$lord = $progress->rollVeteran($lord, 'duc', 5);
check(count($unit($lord, 'duc')['honours']) === 1 && $unit($lord, 'duc')['xp'] === 3, 'TOW : Commandement déjà à 10, l\'XP est gardée');
$skilled = $progress->edit($vet, 'lances', ['xp' => 6, 'progresses' => 1]);
$skilled = $progress->report($skilled, $battle, ['lances' => ['status' => 'half']]);
$skilled = $progress->rollVeteran($skilled, 'lances', 5);
$skilled = $progress->resolve($skilled, 'lances', ['choice' => 'CC']);
check(count($unit($skilled, 'lances')['honours']) === 2 && $unit($skilled, 'lances')['pending'] === [], 'TOW : 11, choix de la CC ; sous la moitié, pas d\'XP de survie');
check($unit($progress->report($skilled, $battle, ['lances' => ['status' => 'destroyed', 'die' => 3]]), 'lances')['honours'] === [], 'TOW : pertes insurmontables');
$lose = $progress->report($skilled, $battle, ['lances' => ['status' => 'quarter', 'die' => 4]]);
$lose = $progress->resolve($lose, 'lances', ['honour' => 0]);
check(count($unit($lose, 'lances')['honours']) === 1, 'TOW : pertes terribles, une capacité perdue au choix');
check($unit($progress->report($skilled, $battle, ['lances' => ['status' => 'fled', 'die' => 6, 'kills' => 3]]), 'lances')['xp'] === 1, 'TOW : en fuite, aucune XP, sauf la leçon retenue');
$dice = [2];
$bigger = $progress->sync($progress->edit($vet, 'lances', ['xp' => 5, 'progresses' => 1]), [$entry('lances', 'core', ['size' => 15])]);
check($unit($progress->report($bigger, $battle, ['lances' => ['status' => 'ok']]), 'lances')['xp'] === 4, 'TOW : 5 recrues ou plus, -D3 XP');
$limited = $progress->report($tow, ['counted_games' => 1, 'painted' => true] + $battle, ['duc' => ['status' => 'ok']]);
check($limited['totals']['points'] === 5 && $limited['totals']['wins'] === 2, 'Points de campagne : au-delà des parties comptées, seulement le bonus de peinture');

// --- Troupes d'élite (Battle V5)
$five = $progress->sync(WarProgress::newArmy('wfb_v5'), [$entry('archers', 'core', ['size' => 20]), $entry('heros', 'hero', ['size' => 1])]);
$five = $progress->report($five, $battle, ['archers' => ['status' => 'ok', 'standards' => 4], 'heros' => ['status' => 'ok', 'feats' => 2]]);
check(count($unit($five, 'archers')['honours']) === 3 && $unit($five, 'archers')['honours'][2]['size'] === 20 && count($unit($five, 'heros')['honours']) === 2, 'V5 : 3 étendards au plus, hauts faits du personnage');
$five = $progress->report($five, $battle, ['archers' => ['status' => 'fled'], 'heros' => ['status' => 'destroyed']]);
check($unit($five, 'archers')['honours'] === [] && $unit($five, 'heros')['retired'], 'V5 : élite démoralisée, vétéran tué');
check($unit($progress->undo($five), 'heros')['retired'] === false && $progress->undo($five)['totals']['battles'] === 1, 'Annuler rend l\'état d\'avant la partie');

// --- Liste modifiée
$list = $progress->sync($vet, [$entry('duc', 'lord', ['size' => 1])]);
check(!$unit($list, 'lances')['in_list'] && count($list['units']) === 3, 'Liste : une unité retirée garde son expérience en réserve');
$back = $progress->sync($list, [$entry('neuf', 'core', ['unit_id' => 'unit_lances'])]);
check(count($unit($back, 'neuf')['honours']) === 1, 'Liste : la même unité, remise sous un autre identifiant, retrouve son expérience');
check($progress->sync(WarProgress::newArmy('wfb_tow'), [$entry('a')])['units'] !== [] && $progress->sync($progress->sync(WarProgress::newArmy('wfb_tow'), [$entry('a')]), [])['units'] === [], 'Liste : une unité sans histoire disparaît');

// --- Campagne partagée
$db = new Database(new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:']));
$db->ensureSchema();
$db->pdo()->exec("INSERT INTO users (id, username, email, password_hash, created_at, updated_at) VALUES (1, 'ana', 'a@x', 'h', '2026', '2026'), (2, 'bob', 'b@x', 'h', '2026', '2026'), (3, 'cy', 'c@x', 'h', '2026', '2026')");
$auth = new Auth($db);
$calculator = new CostCalculator($repo);
$validator = new V6Validator($repo, $calculator);
$engine = new RulesEngine($repo, $calculator, $validator);
$generator = new ArmyGenerator($repo, $validator, $engine);
$rosters = new RosterStore($db);
$journal = new GameJournal($db, $auth);
$war = new WarCampaign($db, $auth, $repo, $engine, $rosters, $journal, new Collection($db, $auth, $repo, $calculator));
$makeRoster = static function (int $userId, string $armyId, string $edition) use ($repo, $engine, $generator, $rosters): string {
    $army = $repo->getArmy($armyId);
    $made = $generator->generate($army, 1000, 'equilibree', 'standard', $edition);
    return $rosters->saveRoster($userId, ['edition_id' => $edition] + $made['roster'], $army, $engine->validate($army, $made['roster']))['id'];
};
$op = static fn(int $userId, string $name, array $p = []): array => $war->operate($userId, ['op' => $name] + $p);

$rosterA = $makeRoster(1, 'empire', 'wfb_v6');
$rosterB = $makeRoster(2, 'skaven', 'wfb_v6');
$c = $op(1, 'create', ['name' => 'Tempête', 'edition_id' => 'wfb_v6'])['campaign'];
$cid = $c['id'];
check($refusal(fn() => $war->get(2, $cid)) === 403 && $refusal(fn() => $op(2, 'join', ['id' => $cid, 'roster_id' => $rosterB])) === 403, 'Campagne : fermée sans le code');
check($refusal(fn() => $op(2, 'join', ['code' => $c['join_code'], 'roster_id' => $rosterA])) === 400, 'Campagne : impossible d\'engager la liste d\'un autre');
$armyA = $op(1, 'join', ['id' => $cid, 'roster_id' => $rosterA])['army'];
$armyB = $op(2, 'join', ['code' => strtolower($c['join_code']), 'roster_id' => $rosterB])['army'];
check($refusal(fn() => $op(1, 'join', ['id' => $cid, 'roster_id' => $rosterA])) === 400, 'Campagne : une liste ne suit qu\'une campagne à la fois');
$view = $war->get(2, $cid);
check($view['join_code'] === null && count($view['standings']) === 2 && $refusal(fn() => $op(2, 'draw_matches', ['id' => $cid])) === 403, 'Campagne : code et tirage réservés à l\'arbitre');
$op(1, 'draw_matches', ['id' => $cid]);
$match = $war->get(1, $cid)['matches'][0];
check($refusal(fn() => $op(1, 'draw_matches', ['id' => $cid])) === 400, 'Campagne : pas de second tirage dans la même phase');

$uid = $armyA['units'][0]['uid'];
$other = array_values(array_filter($armyA['units'], static fn(array $u): bool => $u['size'] > 1))[0]['uid'];
$sent = ['army' => $armyA['id'], 'id' => $cid, 'match' => $match['id'], 'result' => 'win', 'played_on' => '2026-12-20', 'units' => [$uid => ['status' => 'ok', 'kills' => 2], $other => ['status' => 'ok']]];
check($refusal(fn() => $op(2, 'report', $sent)) === 403 && $refusal(fn() => $op(1, 'report', ['units' => []] + $sent)) === 400 && $journal->listForUser(1) === [], 'Partie : refusée sur l\'armée d\'un autre ; un rapport refusé n\'ajoute rien au journal');
$after = $op(1, 'report', $sent);
$log = $journal->listForUser(1);
check($after['army']['units'][0]['xp'] >= 3 && count($log) === 1 && $log[0]['opponent'] === 'bob' && $log[0]['roster_id'] === $rosterA, 'Partie : expérience gagnée et partie ajoutée au journal');
$side = $match['army_a'] === $armyA['id'] ? 'a' : 'b';
check($war->get(2, $cid)['matches'][0]['result'] === $side && $after['campaign']['standings'][0]['points'] === 2, 'Partie : résultat reporté sur la rencontre et au classement');
$sentB = ['army' => $armyB['id'], 'units' => [$armyB['units'][0]['uid'] => ['status' => 'ok']], 'result' => 'win'] + $sent;
check($refusal(fn() => $op(2, 'report', $sentB)) === 409 && $refusal(fn() => $op(1, 'report', $sent)) === 409 && $refusal(fn() => $op(1, 'set_result', ['id' => $cid, 'match' => $match['id'], 'result' => 'draw'])) === 409, 'Partie : résultat contradictoire, second envoi et changement refusés');
$op(2, 'report', ['result' => 'loss'] + $sentB);
$op(1, 'undo', ['army' => $armyA['id'], 'id' => $cid]);
check($war->army(1, $armyA['id'])['units'][0]['xp'] === 0 && $war->get(1, $cid)['matches'][0]['result'] === $side, 'Annuler : l\'autre joueur a aussi porté la partie, son résultat reste');
$op(2, 'undo', ['army' => $armyB['id'], 'id' => $cid]);
check($war->get(1, $cid)['matches'][0]['result'] === 'planned', 'Annuler : sans rapport, la rencontre est de nouveau à jouer');

$games = $war->army(1, $armyA['id'])['games'];
$fromJournal = ['game_id' => $games[0]['id'], 'result' => 'loss'] + $sent;
$after = $op(1, 'report', $fromJournal);
check($after['army']['totals']['wins'] === 1 && count($journal->listForUser(1)) === 1 && $after['army']['games'] === [], 'Journal : la partie choisie garde son résultat, sans doublon');
check($refusal(fn() => $op(1, 'report', ['match' => 0] + $fromJournal)) === 409, 'Journal : une partie n\'est portée qu\'une fois');
$veteran = $war->forRoster(1, $rosterA);
check($veteran['campaign'] === 'Tempête' && isset($veteran['units']->{$uid}) && $war->forRoster(2, $rosterA) === null, 'Mode partie : progression de la liste, lisible par son joueur seulement');

$op(1, 'edit_unit', ['army' => $armyA['id'], 'uid' => $uid, 'xp' => 5, 'progresses' => true, 'note' => 'plan secret']);
$seen = $war->army(2, $armyA['id']);
check(!$seen['editable'] && !isset($seen['units'][0]['note'], $seen['games']) && $refusal(fn() => $war->army(3, $armyA['id'])) === 403, 'Armée : lisible par les participants, sans les notes');
$saved = $rosters->loadRoster($rosterA, 1);
array_shift($saved['entries']);
$rosters->saveRoster(1, $saved, $repo->getArmy('empire'), $engine->validate($repo->getArmy('empire'), $saved));
check(count(array_filter($war->army(1, $armyA['id'])['units'], static fn(array $u): bool => !$u['in_list'] && $u['uid'] === $uid && $u['xp'] === 5)) === 1, 'Liste modifiée : l\'unité retirée passe en réserve');

$op(1, 'update', ['id' => $cid, 'status' => 'ended']);
check($refusal(fn() => $op(1, 'edit_unit', ['army' => $armyA['id'], 'uid' => $uid])) === 400, 'Campagne terminée : plus aucun changement');
$next = $op(1, 'create', ['name' => 'Suite', 'edition_id' => 'wfb_v6'])['campaign'];
$moved = $op(1, 'join', ['id' => $next['id'], 'roster_id' => $rosterA, 'carry' => $armyA['id']]);
check(array_sum(array_column($moved['army']['units'], 'xp')) >= 5 && $moved['army']['totals']['battles'] === 0 && count($war->get(1, $cid)['standings']) === 2, 'Campagne suivante : les vétérans continuent, l\'ancien classement reste');
$op(1, 'delete', ['id' => $next['id']]);
$free = $war->home(1)['free_armies'];
check(count($free) === 1 && $refusal(fn() => $op(2, 'delete_army', ['army' => $free[0]['id']])) === 403, 'Campagne supprimée : l\'armée garde sa progression');
$rosters->deleteRoster(2, $rosterB);
$op(1, 'update', ['id' => $cid, 'status' => 'open']);
check($war->army(2, $armyB['id'])['warning'] !== '' && count($war->army(2, $armyB['id'])['units']) > 0, 'Liste supprimée : l\'armée reste, avec un avertissement');

$account = new AccountData($db);
check(count($account->export(1)['armees_en_campagne']) === 2 && isset($account->export(1)['armees_en_campagne'][0]['data_json']['units']), 'Compte : armées de campagne dans l\'export');
$account->delete(1);
check($war->get(2, $cid)['is_arbiter'] === true && count($war->get(2, $cid)['standings']) === 1, 'Compte supprimé : la campagne passe à un autre participant');

echo "\nCAMPAGNES BATTLE ET 40K : {$passed} PASS / {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
