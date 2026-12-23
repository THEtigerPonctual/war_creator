<?php
declare(strict_types=1);

// Tests Necromunda édition 2017 : données, composition, évolution et campagnes, séparées de celles de 2026.
foreach (['Config', 'Database', 'Auth', 'Necromunda2017Rules', 'Necromunda2017Store', 'NecromundaRepository', 'NecromundaGang', 'NecromundaCampaign', 'NecromundaStore', 'NecromundaLeague'] as $file) {
    require_once dirname(__DIR__) . "/src/{$file}.php";
}

use WarCreator\Auth;
use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Necromunda2017Rules;
use WarCreator\Necromunda2017Store;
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

function throwsCode(callable $fn, int $code): bool
{
    try {
        $fn();
    } catch (\RuntimeException $e) {
        return $e->getCode() === $code;
    }
    return false;
}

$necro = new Necromunda2017Rules();
$houses = array_column($necro->catalog()['houses'], 'id');
check($houses === ['cawdor', 'delaque', 'escher', 'goliath', 'van_saar', 'libre'], '5 maisons + gang libre');

$covered = [];
foreach ($necro->catalog()['injuries'] as $injury) {
    foreach (range(1, 6) as $d1) {
        foreach (range(1, 6) as $d2) {
            $roll = $d1 * 10 + $d2;
            if ($roll >= $injury['min'] && $roll <= $injury['max']) {
                $covered[] = $roll;
            }
        }
    }
}
check(count($covered) === 36 && count(array_unique($covered)) === 36, 'la table D66 couvre chaque résultat une seule fois');

$goliath = [
    'name' => 'Les Enclumes', 'house_id' => 'goliath',
    'fighters' => [
        ['uid' => 'l', 'type' => 'leader', 'cost' => 1, 'equipment' => [['id' => 'krumper', 'cost' => 1]]],
        ['uid' => 'c', 'type' => 'champion', 'equipment' => [['id' => 'fusil_pompe_combat']]],
        ['uid' => 'g1', 'type' => 'ganger', 'equipment' => [['id' => 'lance_grenades']]],
        ['uid' => 'g2', 'type' => 'ganger', 'equipment' => [['id' => 'stub_cannon']]],
        ['uid' => 'g3', 'type' => 'ganger'],
        ['uid' => 'j', 'type' => 'juve', 'equipment' => [['id' => 'stub']]],
    ],
];
$ng = $necro->normalize($goliath);
$ne = $necro->evaluate($ng);
// 145+70 + 110+60 + 60+55 + 60+20 + 60 + 25+5 = 670
check($ne['valid'] && $ne['rating'] === 670 && $ng['credits'] === 330, 'coûts du catalogue imposés à la création (670 crédits, reste 330)');

$bad = $goliath;
$bad['fighters'][1]['type'] = 'leader';
$bad['fighters'][3]['equipment'] = [['id' => 'lance_grenades']];
$bad['fighters'][4]['equipment'] = [['id' => 'krumper'], ['id' => 'renderizer']];
$bad['fighters'][5]['equipment'] = [['id' => 'marteau_energetique']];
$badErrors = implode(' | ', $necro->evaluate($necro->normalize($bad))['errors']);
check(
    str_contains($badErrors, 'un seul Chef') && str_contains($badErrors, 'un seul Ganger') && str_contains($badErrors, 'arme lourde')
    && str_contains($badErrors, 'trop d\'armes') && str_contains($badErrors, 'Kid'),
    'composition interdite détectée (chef, arme spéciale, arme lourde, emplacements, Kid)'
);

$hurt = $necro->normalize(['house_id' => 'goliath', 'founded' => true, 'fighters' => [[
    'uid' => 'x', 'type' => 'leader', 'injuries' => [['id' => 'oeil'], ['id' => 'boiteux']],
    'advances' => [['label' => 'CC', 'stat' => 'WS', 'xp' => 6, 'credits' => 20], ['label' => 'PV', 'stat' => 'W', 'credits' => 45]],
]]]);
$hs = $necro->evaluate($hurt)['fighters']->x;
check(
    $hs['stats']['BS'] === '4+' && $hs['stats']['M'] === '3' && $hs['stats']['WS'] === '2+' && $hs['stats']['W'] === '3' && $hs['cost'] === 210,
    'blessures et progressions modifient profil et valeur'
);
$junk = $necro->normalize(['house_id' => 'libre', 'fighters' => ['x', ['stats' => 'zz', 'cost' => [], 'equipment' => 'a', 'name' => ['b']]], 'log' => 3]);
check(count($junk['fighters']) === 1 && $junk['fighters'][0]['cost'] === 0, 'données malformées neutralisées');


$necroDb = new Database(new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:']));
$necroStore = new Necromunda2017Store($necroDb, $necro);
$arb = (new Auth($necroDb, false))->register('ArbitreNecro', 'arbitre@ruche.necro', 'SousRuche123')['id'];
$foe = (new Auth($necroDb, false))->register('RivalNecro', 'rival@ruche.necro', 'SousRuche123')['id'];
$out = (new Auth($necroDb, false))->register('IntrusNecro', 'intrus@ruche.necro', 'SousRuche123')['id'];

$goliath['notes'] = 'Plan secret';
$draft = $necroStore->saveGang($arb, $goliath);
$gA = $necroStore->saveGang($arb, array_merge($draft, ['founded' => true]));
$gB = $necroStore->saveGang($foe, array_merge($goliath, ['name' => 'Les Rivaux', 'founded' => true]));
check(!$draft['founded'] && $gA['founded'] && $gA['credits'] === 330 && $gA['rating'] === 670, 'brouillon sauvegardé puis gang fondé avec 330 crédits en réserve');
check(throwsCode(fn() => $necroStore->saveGang($arb, array_merge($bad, ['founded' => true])), 400), 'fondation refusée si le gang est invalide');
check(
    throwsCode(fn() => $necroStore->loadGang($gA['id'], $foe), 404)
    && throwsCode(fn() => $necroStore->saveGang($foe, $gA), 404)
    && throwsCode(fn() => $necroStore->deleteGang($foe, $gA['id']), 404),
    'le gang d\'un autre joueur est inaccessible hors campagne'
);

$camp = $necroStore->createCampaign($arb, 'Guerre du Dôme 7');
$necroStore->joinCampaign($arb, $camp['join_code'], $gA['id']);
$foeView = $necroStore->joinCampaign($foe, strtolower($camp['join_code']), $gB['id']);
check(count($foeView['gangs']) === 2 && $foeView['join_code'] === null && !$foeView['is_arbitrator'], 'campagne rejointe avec le code d\'invitation');
check(
    $necroStore->loadGang($gA['id'], $foe)['is_owner'] === false && throwsCode(fn() => $necroStore->loadCampaign($camp['id'], $out), 404),
    'les membres voient les gangs de la campagne, pas les autres comptes'
);

check(
    $necroStore->loadGang($gA['id'], $foe)['notes'] === '' && $necroStore->loadGang($gA['id'], $arb)['notes'] === 'Plan secret',
    'les notes d\'un gang restent privées'
);
$camp = $necroStore->updateCampaign($arb, ['id' => $camp['id'], 'territories' => [['name' => 'Mine', 'income' => 'D6x10', 'holder' => $gB['id']]]]);
$battle = [
    'campaign_id' => $camp['id'], 'scenario' => 'Embuscade', 'result' => 'a', 'territory_id' => $camp['territories'][0]['id'],
    'a' => ['gang_id' => $gA['id'], 'credits' => 50, 'reputation' => 2],
    'b' => ['gang_id' => $gB['id'], 'credits' => 10, 'reputation' => -5],
];
check(throwsCode(fn() => $necroStore->recordBattle($foe, $battle), 403), 'seul l\'arbitre enregistre une bataille');
$camp = $necroStore->recordBattle($arb, $battle);
$afterA = $necroStore->loadGang($gA['id'], $arb);
$afterB = $necroStore->loadGang($gB['id'], $foe);
check(
    $afterA['credits'] === 380 && $afterA['reputation'] === 3 && $afterB['credits'] === 340 && $afterB['reputation'] === 0
    && $camp['territories'][0]['holder'] === $gA['id'] && $camp['gangs'][0]['id'] === $gA['id'] && $camp['gangs'][0]['wins'] === 1,
    'bataille appliquée aux crédits, réputations, territoire et classement'
);
check(throwsCode(fn() => $necroStore->saveGang($foe, array_merge($gB, ['name' => 'Écrasement'])), 409), 'une version périmée n\'écrase pas les gains de l\'arbitre');

$camp = $necroStore->deleteBattle($arb, $camp['battles'][0]['id']);
$undoA = $necroStore->loadGang($gA['id'], $arb);
$undoB = $necroStore->loadGang($gB['id'], $foe);
check(
    $undoA['credits'] === 330 && $undoA['reputation'] === 1 && $undoB['credits'] === 330 && $undoB['reputation'] === 1
    && $camp['territories'][0]['holder'] === $gB['id'] && $camp['battles'] === [],
    'annuler une bataille rétablit exactement l\'état précédent'
);
$fight = ['campaign_id' => $camp['id'], 'result' => 'a', 'a' => ['gang_id' => $gA['id']], 'b' => ['gang_id' => $gB['id']]];
$necroStore->updateCampaign($arb, ['id' => $camp['id'], 'status' => 'finished']);
check(throwsCode(fn() => $necroStore->recordBattle($arb, $fight), 409), 'une campagne terminée refuse les batailles');
$necroStore->updateCampaign($arb, ['id' => $camp['id'], 'status' => 'active']);
$necroStore->leaveCampaign($foe, $gB['id']);
check($necroStore->loadCampaign($camp['id'], $arb)['territories'][0]['holder'] === '', 'quitter la campagne libère les territoires');
$necroStore->deleteCampaign($arb, $camp['id']);
check($necroStore->loadGang($gA['id'], $arb)['campaign_id'] === null, 'supprimer une campagne conserve les gangs');

$repo26 = new NecromundaRepository();
$gangs26 = new NecromundaGang($repo26);
$store26 = new NecromundaStore($necroDb, $gangs26);
$league26 = new NecromundaLeague($necroDb, $repo26, $store26, new NecromundaCampaign($repo26, $gangs26));
$code17 = $necroStore->createCampaign($arb, 'Ruche 2017')['join_code'];
$camp26 = $league26->get($arb, $league26->create($arb, 'Ruche 2026'));
check(
    throwsCode(fn() => $necroStore->joinCampaign($arb, $camp26['join_code'], $gA['id']), 404)
    && throwsCode(fn() => $league26->preview($arb, $code17), 404),
    'le code d\'une campagne 2026 est inconnu en 2017, et inversement'
);
check(
    array_column($necroStore->listCampaigns($arb), 'name') === ['Ruche 2017'] && array_column($league26->listForUser($arb), 'name') === ['Ruche 2026']
    && $store26->listForUser($arb) === [],
    'gangs et campagnes de 2017 absents des listes 2026, et inversement'
);

$made = 0;
try {
    while ($made < 100) {
        $necroStore->createCampaign($foe, 'Série');
        $made++;
    }
} catch (RuntimeException $e) {
    check($e->getCode() === 409, 'le plafond de campagnes répond 409');
}
check($made === 20, 'un compte arbitre au plus 20 campagnes');

echo "\nRÉSULTAT : {$passed} PASS / {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
