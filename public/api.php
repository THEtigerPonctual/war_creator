<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/CostCalculator.php';
require_once dirname(__DIR__) . '/src/V6Validator.php';
require_once dirname(__DIR__) . '/src/RosterStore.php';
require_once dirname(__DIR__) . '/src/Exporter.php';
require_once dirname(__DIR__) . '/src/Analytics.php';
require_once dirname(__DIR__) . '/src/ArmyGenerator.php';
require_once dirname(__DIR__) . '/src/CombatSimulator.php';

use WarCreator\Repository;
use WarCreator\CostCalculator;
use WarCreator\V6Validator;
use WarCreator\RosterStore;
use WarCreator\Exporter;
use WarCreator\Analytics;
use WarCreator\ArmyGenerator;
use WarCreator\CombatSimulator;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$repo = new Repository();
$calculator = new CostCalculator($repo);
$validator = new V6Validator($repo, $calculator);
$store = new RosterStore();
$exporter = new Exporter();
$analytics = new Analytics();
$generator = new ArmyGenerator($repo, $validator);
$simulator = new CombatSimulator();

$action = (string)($_GET['action'] ?? '');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

$readBody = static function (): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
};

$respond = static function (array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

try {
    switch ($action) {
        case 'bootstrap':
            $respond([
                'ok' => true,
                'rules' => $repo->getRules(),
                'armies' => $repo->getArmiesIndex(),
                'rosters' => $store->listRosters(),
                'templates' => $generator->getTemplates(),
            ]);

        case 'army':
            $armyId = (string)($_GET['id'] ?? '');
            $army = $repo->getArmy($armyId);
            $respond([
                'ok' => true,
                'army' => $army,
                'mercenaries' => $repo->getMercenaryUnitsForArmy($army),
                'magic_items' => array_values($repo->getMagicItemsForArmy($army)),
                'lores' => $repo->getLoresForArmy($army),
            ]);

        case 'evaluate':
            $payload = $readBody();
            $armyId = (string)($payload['army_id'] ?? '');
            $army = $repo->getArmy($armyId);
            $eval = $validator->validate($army, $payload);
            $eval['analytics'] = $analytics->analyze($army, $eval);
            $respond([
                'ok' => true,
                'evaluation' => $eval,
            ]);

        case 'generate':
            $payload = $readBody();
            $armyId = (string)($payload['army_id'] ?? 'empire');
            $pointsLimit = (int)($payload['points_limit'] ?? 2000);
            $style = (string)($payload['style'] ?? 'equilibree');
            $mode = (string)($payload['mode'] ?? 'standard');
            $army = $repo->getArmy($armyId);
            $gen = $generator->generate($army, $pointsLimit, $style, $mode);
            $gen['evaluation']['analytics'] = $analytics->analyze($army, $gen['evaluation']);
            $respond([
                'ok' => true,
                'roster' => $gen['roster'],
                'evaluation' => $gen['evaluation'],
            ]);

        case 'templates':
            $respond([
                'ok' => true,
                'templates' => $generator->getTemplates(),
            ]);

        case 'bestiary':
            $all = [];
            foreach ($repo->getArmiesIndex() as $meta) {
                $a = $repo->getArmy($meta['id']);
                foreach ($a['units'] as $u) {
                    $all[] = [
                        'id' => $u['id'],
                        'army_id' => $a['id'],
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
                    ];
                }
            }
            $respond([
                'ok' => true,
                'units' => $all,
            ]);

        case 'simulate':
            $payload = $readBody();
            $result = $simulator->simulate($payload);
            $respond([
                'ok' => true,
                'result' => $result,
            ]);

        case 'rosters':
            $respond([
                'ok' => true,
                'rosters' => $store->listRosters(),
            ]);

        case 'roster':
            $id = (string)($_GET['id'] ?? '');
            $roster = $store->loadRoster($id);
            $army = $repo->getArmy((string)$roster['army_id']);
            $eval = $validator->validate($army, $roster);
            $eval['analytics'] = $analytics->analyze($army, $eval);
            $respond([
                'ok' => true,
                'roster' => $roster,
                'evaluation' => $eval,
            ]);

        case 'save_roster':
            if ($method !== 'POST') {
                $respond(['ok' => false, 'error' => 'Méthode POST requise.'], 405);
            }
            $payload = $readBody();
            $army = $repo->getArmy((string)($payload['army_id'] ?? ''));
            $eval = $validator->validate($army, $payload);
            $saved = $store->saveRoster($payload, $army, $eval);
            $respond([
                'ok' => true,
                'roster' => $saved,
                'evaluation' => $eval,
                'rosters' => $store->listRosters(),
            ]);

        case 'delete_roster':
            $id = (string)($_GET['id'] ?? ($readBody()['id'] ?? ''));
            $deleted = $store->deleteRoster($id);
            $respond([
                'ok' => $deleted,
                'rosters' => $store->listRosters(),
            ], $deleted ? 200 : 404);

        case 'export':
            $payload = $readBody();
            $format = (string)($payload['format'] ?? 'text');
            $army = $repo->getArmy((string)($payload['army_id'] ?? ''));
            $eval = $validator->validate($army, $payload);
            if ($format === 'bbcode') {
                $content = $exporter->toBBCode($army, $payload, $eval);
            } elseif ($format === 'json') {
                $content = json_encode([
                    'roster' => $payload,
                    'evaluation' => $eval,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            } else {
                $content = $exporter->toPlainText($army, $payload, $eval);
            }
            $respond([
                'ok' => true,
                'format' => $format,
                'content' => $content,
                'evaluation' => $eval,
            ]);

        default:
            $respond(['ok' => false, 'error' => "Action API inconnue : {$action}"], 400);
    }
} catch (\Throwable $e) {
    $respond(['ok' => false, 'error' => $e->getMessage()], 400);
}
