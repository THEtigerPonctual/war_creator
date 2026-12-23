<?php
declare(strict_types=1);

// Tests Necromunda édition 2017 : règles propres à l'édition, reprise des anciennes tables, séparation avec 2026.
foreach (['Config', 'Database', 'Auth', 'CampaignTools', 'NecromundaRepository', 'NecromundaGang', 'NecromundaCampaign', 'NecromundaStore', 'NecromundaLeague', 'Necromunda2017Import'] as $file) {
    require_once dirname(__DIR__) . "/src/{$file}.php";
}

use WarCreator\Auth;
use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Necromunda2017Import;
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

$repo = new NecromundaRepository('2017');
$gangs = new NecromundaGang($repo);
$campaign = new NecromundaCampaign($repo, $gangs);
$apply = static fn(array $gang, string $op, array $p = []): array => $campaign->apply($gang, $op, $p)['gang'];

// ------------------------------------------------------------------ Données

check(array_column($repo->index()['gangs'], 'id') === ['cawdor', 'delaque', 'escher', 'goliath', 'van_saar', 'libre'], '5 maisons + gang libre');
$covered = [];
foreach ($repo->rules()['injuries']['fighter'] as $injury) {
    foreach (range(1, 6) as $d1) {
        foreach (range(1, 6) as $d2) {
            $roll = $d1 * 10 + $d2;
            if ($roll >= $injury['from'] && $roll <= $injury['to']) {
                $covered[] = $roll;
            }
        }
    }
}
check(count($covered) === 36 && count(array_unique($covered)) === 36, 'la table D66 couvre chaque résultat une seule fois');
$keys = static fn(NecromundaRepository $r): array => array_diff(array_keys($r->rules()), ['manual', 'edition']);
check(array_diff($keys(new NecromundaRepository()), $keys($repo)) === [], 'les deux éditions décrivent leurs règles avec les mêmes champs');
check(throwsCode(static fn() => new NecromundaRepository('1995'), 400), 'édition inconnue refusée');

// ------------------------------------------------------------------ Fondation

$item = static fn(string $id): array => ['uid' => 'i_' . $id, 'id' => $id, 'list' => 'goliath'];
$goliath = [
    'name' => 'Les Enclumes', 'gang_id' => 'goliath',
    'fighters' => [
        ['uid' => 'l', 'type_id' => 'leader', 'name' => 'Krag', 'equipment' => [$item('krumper')]],
        ['uid' => 'c', 'type_id' => 'champion', 'equipment' => [$item('fusil_pompe_combat')]],
        ['uid' => 'g1', 'type_id' => 'ganger', 'equipment' => [$item('lance_grenades')]],
        ['uid' => 'g2', 'type_id' => 'ganger', 'equipment' => [$item('stub_cannon')]],
        ['uid' => 'g3', 'type_id' => 'ganger'],
        ['uid' => 'j', 'type_id' => 'juve', 'equipment' => [$item('stub')]],
    ],
];
$gang = $gangs->normalize($goliath);
$ev = $gangs->evaluate($gang);
// 145+70 + 110+60 + 60+55 + 60+20 + 60 + 25+5 = 670
check($ev['valid'] && $ev['rating'] === 670 && $ev['credits'] === 330, 'coûts du catalogue imposés à la création (670 crédits, reste 330)');

$bad = $goliath;
$bad['fighters'][1]['type_id'] = 'leader';
$bad['fighters'][3]['equipment'] = [$item('lance_grenades')];
$bad['fighters'][4]['equipment'] = [$item('krumper'), $item('renderizer')];
$bad['fighters'][5]['equipment'] = [$item('marteau_energetique')];
$badErrors = implode(' | ', $gangs->evaluate($gangs->normalize($bad))['errors']);
check(
    str_contains($badErrors, 'un seul Ganger') && str_contains($badErrors, 'Catégorie d\'arme') && str_contains($badErrors, 'crédits au maximum') && str_contains($badErrors, 'Chef'),
    'composition interdite détectée (chef, arme spéciale, arme lourde, arme trop chère pour un Kid)'
);
$slots = $goliath;
$slots['fighters'][4]['equipment'] = [$item('stub_cannon'), $item('stub_cannon'), $item('stub_cannon'), $item('stub_cannon')];
check(!$gangs->evaluate($gangs->normalize($slots))['valid'], 'plus de trois armes : refusé');
$junk = $gangs->normalize(['gang_id' => 'libre', 'fighters' => ['x', ['type_id' => 'custom', 'custom' => ['stats' => 'zz', 'cost' => []], 'equipment' => 'a', 'name' => ['b']]], 'log' => 3]);
check(count($junk['fighters']) === 1 && $gangs->evaluate($junk)['rating'] === 0, 'données malformées neutralisées');

$free = $apply($gang, 'buy_custom', ['uid' => 'g3', 'name' => 'Harpon ~ maison', 'cost' => 35, 'cat' => 0]);
$evFree = $gangs->evaluate($free);
check($evFree['credits'] === 295 && $evFree['fighters']['g3']['cost'] === 95 && $evFree['valid'], 'objet hors liste : son coût entre dans la valeur');
check(throwsCode(static fn() => $apply($gang, 'buy_custom', ['uid' => 'g3', 'name' => ' ', 'cost' => 5]), 400), 'objet sans nom refusé');

// ------------------------------------------------------------------ Campagne

$started = $apply($gang, 'start_campaign', ['territory' => 'mine', 'settings' => ['occupation_cycles' => 2]]);
check($started['credits'] === 330 && array_column($started['territories'], 'id') === ['mine'], 'campagne lancée avec le territoire choisi, sans second territoire imposé');
check($apply($gang, 'start_campaign', [])['territories'] === [], 'campagne lancée sans territoire');

$fought = $apply($started, 'battle', [
    'result' => 'win', 'opponent' => 'Rivaux', 'credits' => 45, 'bonus_reputation' => 2,
    'fighters' => [
        ['uid' => 'l', 'fate' => 'ok', 'ooa' => 2, 'bonus' => 7],
        ['uid' => 'c', 'fate' => 'ooa', 'injury' => 52],
        ['uid' => 'g1', 'fate' => 'ooa', 'injury' => 61],
        ['uid' => 'g2', 'fate' => 'ooa', 'injury' => 66],
    ],
]);
$by = array_column($fought['fighters'], null, 'uid');
check(
    $fought['credits'] === 375 && $fought['reputation'] === 3 && $by['l']['xp'] === 7 && $by['l']['kills'] === 2 && $by['c']['xp'] === 0,
    'bataille : seuls comptent les crédits, la réputation et l\'XP saisis'
);
$evFought = $gangs->evaluate($fought);
check($by['c']['status'] === 'recovery' && $evFought['fighters']['c']['stats']['BS'] === '5+' && $by['g1']['status'] === 'critical', 'séquelle 52 : CT dégradée ; 61 : état critique');
check(!isset($by['g2']) && array_column($fought['stash'], 'id') === ['stub_cannon'] && count($fought['memorial']) === 1, 'mort : mémorial, et son équipement revient à la réserve');

check(throwsCode(static fn() => $apply($fought, 'cycle', ['incomes' => []]), 400), 'après-cycle : le sort d\'un combattant critique est demandé');
$cycled = $apply($fought, 'cycle', ['incomes' => [$fought['territories'][0]['uid'] => 40], 'care' => ['g1' => ['fate' => 'saved', 'cost' => 30]]]);
check($cycled['credits'] === 385 && array_column($cycled['fighters'], 'status', 'uid')['g1'] === 'recovery', 'après-cycle : revenu saisi, Doc payé, combattant sauvé');
$rolled = $apply($fought, 'cycle', ['care' => ['g1' => ['fate' => 'lost']]])['credits'] - 375;
check($rolled >= 10 && $rolled <= 60 && $rolled % 10 === 0, 'après-cycle : revenu D6x10 lancé par le site');

check(throwsCode(static fn() => $apply($cycled, 'advance', ['uid' => 'l', 'stat' => 'WS', 'xp' => 8]), 400), 'avancée refusée sans assez d\'XP');
$advanced = $apply($cycled, 'advance', ['uid' => 'l', 'stat' => 'W', 'label' => 'Tueur né', 'xp' => 6, 'value' => 45]);
$leader = $advanced['fighters'][0];
$evLeader = $gangs->evaluate($advanced)['fighters']['l'];
check($leader['xp'] === 1 && $leader['skills_text'] === 'Tueur né' && $evLeader['stats']['W'] === '3' && $evLeader['cost'] === 260, 'avancée : XP dépensée, profil, compétence et valeur');

$healed = $apply($advanced, 'remove_injury', ['uid' => 'c', 'injury' => 0]);
check($gangs->evaluate($healed)['fighters']['c']['stats']['BS'] === '4+', 'séquelle retirée à la main : profil rétabli');
$hired = $apply($gangs->create('libre'), 'add_custom', ['name' => 'Slag', 'cost' => 120, 'subtypes' => ['Leader'], 'stats' => ['WS' => '3', 'Int' => '-']]);
$fixed = $apply($hired, 'update_fighter', ['uid' => $hired['fighters'][0]['uid'], 'custom' => ['name' => 'Slag', 'cost' => 100, 'subtypes' => ['Leader'], 'stats' => ['WS' => '4', 'Int' => '-']]]);
$row = array_values($gangs->evaluate($fixed)['fighters'])[0];
check($row['cost'] === 100 && $row['stats']['WS'] === '4+' && $row['stats']['Int'] === '-', 'profil saisi à la main : corrigé après le recrutement');

$second = $apply($advanced, 'close_cycle');
check($second['phase'] === 'occupation' && $second['cycle'] === 2, 'pas de Trêve entre deux cycles');
$ended = $apply($apply($second, 'cycle', []), 'close_cycle');
check($ended['phase'] === 'ended' && $ended['cycle'] === 2, 'fin de campagne après le nombre de cycles choisi');
check($apply($started, 'end_campaign')['phase'] === 'ended' && $apply($apply($started, 'end_campaign'), 'undo')['phase'] === 'occupation', 'campagne arrêtée avant son terme, annulable');
$again = $apply($ended, 'new_campaign', ['mode' => 'keep', 'triumphs' => ['dominator'], 'bonus' => 'dominator', 'territory' => '', 'settings' => []]);
check($again['phase'] === 'occupation' && $again['cycle'] === 1 && count($again['chapters']) === 1 && ($again['carry']['triumph'] ?? '') === '', 'nouvelle campagne : bilan gardé, aucun bonus de 2026');
$land = $apply($started, 'adjust', ['territory_name' => 'Puits de Krag', 'territory_income' => '25']);
check($repo->territory($land['territories'][1]['id'])['name'] === 'Puits de Krag', 'territoire hors liste ajouté');

// ------------------------------------------------------------------ Reprise des anciennes tables

$db = new Database(new Config(null, ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => ':memory:']));
$auth = new Auth($db, false);
$arb = $auth->register('ArbitreNecro', 'arbitre@ruche.necro', 'SousRuche123')['id'];
$foe = $auth->register('RivalNecro', 'rival@ruche.necro', 'SousRuche123')['id'];
$out = $auth->register('IntrusNecro', 'intrus@ruche.necro', 'SousRuche123')['id'];
// Lignes écrites par l'ancien code de 2017, telles qu'il les laissait en base
$old = json_decode((string)file_get_contents(__DIR__ . '/fixtures/necromunda2017_avant.json'), true);
foreach ($old as $table => $rows) {
    foreach ($rows as $row) {
        $db->pdo()->prepare("INSERT INTO {$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    }
}
$import = new Necromunda2017Import($db);
check($import->run() === ['gangs' => 4, 'campaigns' => 2] && $import->run() === ['gangs' => 0, 'campaigns' => 0], 'anciens gangs et campagnes repris une seule fois');

$store = new NecromundaStore($db, $gangs, '2017');
$league = new NecromundaLeague($db, $repo, $store, $campaign);
$ids = array_column($old['necro17_gangs'], 'id', 'name');
$mine = $store->load($ids['Les Enclumes'], $arb)['gang'];
$evMine = $gangs->evaluate($mine);
check(
    $mine['phase'] === 'occupation' && $mine['cycle'] === 3 && $evMine['rating'] === 565 && $mine['credits'] === 380 && $mine['reputation'] === 3 && $mine['settings']['free_edit'],
    'gang fondé : valeur, crédits, réputation et cycle inchangés'
);
$krag = $evMine['fighters']['l'];
check(
    $krag['stats'] === ['M' => '4"', 'WS' => '2+', 'BS' => '4+', 'S' => '4', 'T' => '4', 'W' => '2', 'I' => '3+', 'A' => '3', 'Ld' => '6+', 'Cl' => '5+', 'Wil' => '8+', 'Int' => '7+'],
    'combattant : progressions et séquelles donnent le même profil'
);
$chief = $mine['fighters'][0];
check($krag['cost'] === 250 && $chief['xp'] === 9 && $chief['skills_text'] === 'Nerfs d\'acier, Tueur né' && $chief['status'] === 'recovery', 'combattant : valeur, XP, compétences et état');
$stash = array_map(static fn(array $i): string => $repo->item($i['id'], $i['list'])['name'], $mine['stash']);
check(count($mine['memorial']) === 2 && count($mine['fighters']) === 4 && in_array('Porte-bonheur', $stash, true) && count($stash) === 2, 'morts et partis au mémorial, leur équipement en réserve');
$draft = $store->load($ids['Brouillon'], $arb)['gang'];
check($draft['phase'] === 'creation' && $gangs->evaluate($draft)['credits'] === 330 && $gangs->evaluate($draft)['valid'], 'brouillon repris, prêt à être fondé');
$own = $store->load($ids['Orlock maison'], $foe)['gang'];
$slag = $gangs->evaluate($own)['fighters']['o'];
check($slag['cost'] === 230 && $slag['stats']['WS'] === '3+' && $slag['stats']['Int'] === '-' && $slag['slots']['used'] === 2, 'gang libre : profil, coût et arme encombrante saisis à la main');

$campId = array_column($old['necro17_campaigns'], 'id', 'name')['Guerre du Dôme 7'];
$view = $league->get($arb, $campId);
$row = array_column($view['standings'], null, 'name');
check(
    count($view['standings']) === 2 && $view['notes'] === 'Samedi' && $row['Les Enclumes']['wins'] === 1 && $row['Les Rivaux']['losses'] === 1
    && $row['Les Enclumes']['territories'] === ['mine'] && $repo->territory($view['territories'][0])['name'] === 'Puits de Krag',
    'campagne : gangs, résultats et territoires repris'
);
check($league->preview($out, array_column($old['necro17_campaigns'], 'join_code', 'name')['Guerre du Dôme 7'])['name'] === 'Guerre du Dôme 7', 'le code d\'invitation reste le même');
$byName = array_column($league->listForUser($foe), 'status', 'name');
check($byName == ['Guerre du Dôme 7' => 'open', 'Vieille ruche' => 'ended'], 'une campagne terminée le reste');
$league->cancelBattle($arb, $campId, $view['matches'][0]['id']);
$undone = $store->load($ids['Les Enclumes'], $arb)['gang'];
$rival = $store->load($ids['Les Rivaux'], $foe)['gang'];
check(
    $undone['credits'] === 330 && $undone['reputation'] === 1 && $undone['territories'] === [] && $rival['credits'] === 330 && count($rival['territories']) === 1,
    'une ancienne bataille s\'annule encore, territoire compris'
);

// ------------------------------------------------------------------ Rencontre saisie par l'arbitre

$match = $league->get($arb, $campId)['matches'][0]['id'];
$before = $rival['reputation'];
check(throwsCode(static fn() => $league->enterBattle($foe, $campId, $match, ['result' => 'a']), 403), 'seul l\'arbitre saisit une bataille');
$league->enterBattle($arb, $campId, $match, ['result' => 'b', 'stake' => 'free:' . $view['territories'][0], 'credits_a' => 5, 'credits_b' => 60, 'reputation_b' => 3]);
$won = $store->load($ids['Les Rivaux'], $foe)['gang'];
check($won['credits'] === 390 && $won['reputation'] === $before + 3 && count($won['territories']) === 2, 'bataille portée dans les deux gangs, territoire hors liste compris');
check(throwsCode(static fn() => $store->load($ids['Brouillon'], $foe), 403) && throwsCode(static fn() => $league->get($out, $campId), 403), 'un compte extérieur ne voit ni le gang ni la campagne');

// ------------------------------------------------------------------ Séparation des éditions

$repo26 = new NecromundaRepository();
$gangs26 = new NecromundaGang($repo26);
$store26 = new NecromundaStore($db, $gangs26);
$league26 = new NecromundaLeague($db, $repo26, $store26, new NecromundaCampaign($repo26, $gangs26));
$camp26 = $league26->get($arb, $league26->create($arb, 'Ruche 2026'));
$code17 = $view['join_code'];
check(
    throwsCode(static fn() => $league->preview($arb, $camp26['join_code']), 404) && throwsCode(static fn() => $league26->preview($arb, $code17), 404)
    && throwsCode(static fn() => $league26->get($arb, $campId), 404) && throwsCode(static fn() => $league->join($arb, $camp26['join_code'], $ids['Brouillon']), 404),
    'le code d\'une campagne 2026 est inconnu en 2017, et inversement'
);
check(
    array_column($league26->listForUser($arb), 'name') === ['Ruche 2026'] && $store26->listForUser($arb) === []
    && throwsCode(static fn() => $store26->load($ids['Les Enclumes'], $arb), 404) && throwsCode(static fn() => $league26->join($arb, $camp26['join_code'], $ids['Brouillon']), 404),
    'gangs et campagnes de 2017 absents de 2026'
);

$store->delete($arb, $ids['Brouillon']);
check((int)$db->pdo()->query("SELECT COUNT(*) FROM necro17_gangs WHERE name = 'Brouillon'")->fetchColumn() === 0, 'supprimer un gang repris efface aussi son ancienne copie');
$made = 0;
try {
    while ($made < 100) {
        $league->create($out, 'Série');
        $made++;
    }
} catch (RuntimeException) {
    // plafond atteint
}
check($made > 0 && $made < 100, "un compte arbitre au plus {$made} campagnes par édition");

echo "\nRÉSULTAT : {$passed} PASS / {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
