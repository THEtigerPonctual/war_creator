<?php
declare(strict_types=1);

// Empêcher PHP d'injecter des avertissements HTML (<br /><b>...) dans les réponses JSON
@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('html_errors', '0');
ob_start();

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        if (ob_get_level() > 0) {
            @ob_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'error' => 'Erreur interne serveur PHP : ' . $err['message'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/Auth.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/CostCalculator.php';
require_once dirname(__DIR__) . '/src/V6Validator.php';
require_once dirname(__DIR__) . '/src/RulesEngine.php';
require_once dirname(__DIR__) . '/src/RosterStore.php';
require_once dirname(__DIR__) . '/src/Exporter.php';
require_once dirname(__DIR__) . '/src/Analytics.php';
require_once dirname(__DIR__) . '/src/ArmyGenerator.php';
require_once dirname(__DIR__) . '/src/CombatSimulator.php';
require_once dirname(__DIR__) . '/src/NecromundaRules.php';
require_once dirname(__DIR__) . '/src/NecromundaStore.php';

use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Auth;
use WarCreator\Repository;
use WarCreator\CostCalculator;
use WarCreator\V6Validator;
use WarCreator\RulesEngine;
use WarCreator\RosterStore;
use WarCreator\Exporter;
use WarCreator\Analytics;
use WarCreator\ArmyGenerator;
use WarCreator\CombatSimulator;
use WarCreator\NecromundaRules;
use WarCreator\NecromundaStore;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$config = new Config();
$db = new Database($config);
$auth = new Auth($db);
$repo = new Repository(null, $db);
$calculator = new CostCalculator($repo);
$v6Validator = new V6Validator($repo, $calculator);
$rulesEngine = new RulesEngine($repo, $calculator, $v6Validator);
$store = new RosterStore($db);
$exporter = new Exporter();
$analytics = new Analytics();
$generator = new ArmyGenerator($repo, $v6Validator, $rulesEngine);
$simulator = new CombatSimulator();
$necroRules = new NecromundaRules();
$necroStore = new NecromundaStore($db, $necroRules);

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

$getCsrfHeader = static function (): ?string {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (is_string($token) && $token !== '') {
        return $token;
    }
    return null;
};

$requirePostAndCsrf = static function () use ($method, $auth, $getCsrfHeader): void {
    if ($method !== 'POST') {
        throw new \RuntimeException('Méthode POST requise.', 405);
    }
    $auth->verifyCsrfToken($getCsrfHeader());
};

// Données de catalogue : le navigateur les garde et ne les retélécharge que si elles ont changé
$catalogCache = static function () use ($repo): void {
    $tag = $repo->catalogFingerprint();
    header('Cache-Control: private, no-cache');
    header('ETag: "' . $tag . '"');
    // Comparaison souple : mod_deflate ajoute « -gzip » à l'ETag
    if (str_contains((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $tag)) {
        ob_clean();
        http_response_code(304);
        exit;
    }
};

$respond = static function (array $data, int $status = 200): void {
    if (ob_get_level() > 0) {
        @ob_clean();
    }
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

try {
    switch ($action) {
        case 'health':
            try {
                $health = $db->healthCheck();
                $repo->syncCatalogToDatabase(false);
                $respond([
                    'ok' => true,
                    'db_connected' => $health['connected'],
                    'db_driver' => $health['driver'],
                    'tables' => $db->tableStats(),
                    'php_version' => PHP_VERSION,
                    'env' => $config->isProduction() ? 'production' : 'development',
                ]);
            } catch (\Throwable $dbErr) {
                $respond([
                    'ok' => false,
                    'db_connected' => false,
                    'db_driver' => $db->driver(),
                    'error' => $dbErr->getMessage(),
                ], 503);
            }

        case 'bootstrap':
            $auth->startSession();
            $user = null;
            $rosters = [];
            $dbError = null;
            try {
                $user = $auth->currentUser();
                if ($user !== null) {
                    $rosters = $store->listRostersForUser($user['id']);
                }
                $repo->syncCatalogToDatabase(false);
            } catch (\Throwable $e) {
                $dbError = $e->getMessage();
            }
            $armiesWfb = $repo->getArmiesIndex('wfb');
            $armies40k = $repo->getArmiesIndex('w40k');
            $respond([
                'ok' => true,
                'user' => $user,
                'csrf_token' => $auth->getCsrfToken(),
                'allow_registration' => $auth->allowRegistration(),
                'db_driver' => $db->driver(),
                'db_ready' => $dbError === null,
                'db_error' => $dbError,
                'game_systems' => $repo->getGameSystems(),
                'editions' => $repo->getEditions(),
                'rules_by_system' => [
                    'wfb' => $repo->getRules('wfb'),
                    'w40k' => $repo->getRules('w40k'),
                ],
                'armies' => array_merge($armiesWfb, $armies40k),
                'rosters' => $rosters,
                'templates' => $generator->getTemplates(),
            ]);

        case 'auth_me':
            $auth->startSession();
            $user = $auth->currentUser();
            $respond([
                'ok' => true,
                'user' => $user,
                'csrf_token' => $auth->getCsrfToken(),
                'allow_registration' => $auth->allowRegistration(),
            ]);

        case 'auth_register':
            $requirePostAndCsrf();
            $payload = $readBody();
            $user = $auth->register(
                (string)($payload['username'] ?? ''),
                (string)($payload['email'] ?? ''),
                (string)($payload['password'] ?? '')
            );
            $respond([
                'ok' => true,
                'user' => $user,
                'csrf_token' => $auth->getCsrfToken(),
                'rosters' => $store->listRostersForUser($user['id']),
            ], 201);

        case 'auth_login':
            $requirePostAndCsrf();
            $payload = $readBody();
            $identifier = (string)($payload['identifier'] ?? ($payload['email'] ?? ($payload['username'] ?? '')));
            $user = $auth->login($identifier, (string)($payload['password'] ?? ''));
            $respond([
                'ok' => true,
                'user' => $user,
                'csrf_token' => $auth->getCsrfToken(),
                'rosters' => $store->listRostersForUser($user['id']),
            ]);

        case 'auth_logout':
            $requirePostAndCsrf();
            $auth->logout();
            $respond([
                'ok' => true,
                'user' => null,
                'csrf_token' => $auth->getCsrfToken(),
                'rosters' => [],
            ]);

        case 'auth_update_profile':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $payload = $readBody();
            $updated = $auth->updateProfile(
                $user['id'],
                (string)($payload['username'] ?? ''),
                (string)($payload['email'] ?? '')
            );
            $respond([
                'ok' => true,
                'user' => $updated,
            ]);

        case 'auth_change_password':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $payload = $readBody();
            $auth->changePassword(
                $user['id'],
                (string)($payload['current_password'] ?? ''),
                (string)($payload['new_password'] ?? '')
            );
            $respond([
                'ok' => true,
            ]);

        case 'auth_delete_account':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $payload = $readBody();
            $auth->deleteAccount($user['id'], (string)($payload['password'] ?? ''));
            $respond([
                'ok' => true,
                'user' => null,
                'csrf_token' => $auth->getCsrfToken(),
                'rosters' => [],
            ]);

        case 'army':
            $armyId = (string)($_GET['id'] ?? '');
            $army = $repo->getArmy($armyId);
            $catalogCache();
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
            $eval = $rulesEngine->validate($army, $payload);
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
            $editionId = (string)($payload['edition_id'] ?? '');
            $army = $repo->getArmy($armyId);
            $gen = $generator->generate($army, $pointsLimit, $style, $mode, $editionId);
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
            $gameSystem = isset($_GET['game_system']) ? (string)$_GET['game_system'] : null;
            $catalogCache();
            $respond([
                'ok' => true,
                'units' => $repo->getBestiary($gameSystem),
            ]);

        case 'simulate':
            $payload = $readBody();
            $result = $simulator->simulate($payload);
            $respond([
                'ok' => true,
                'result' => $result,
            ]);

        case 'rosters':
            $user = $auth->currentUser();
            if ($user === null) {
                $respond([
                    'ok' => true,
                    'rosters' => [],
                    'requires_auth' => true,
                ]);
            }
            $respond([
                'ok' => true,
                'rosters' => $store->listRostersForUser($user['id']),
            ]);

        case 'roster':
            $id = (string)($_GET['id'] ?? '');
            $roster = $store->loadRoster($id, $auth->currentUserId());
            $army = $repo->getArmy((string)$roster['army_id']);
            $eval = $rulesEngine->validate($army, $roster);
            $eval['analytics'] = $analytics->analyze($army, $eval);
            $respond([
                'ok' => true,
                'roster' => $roster,
                'evaluation' => $eval,
            ]);

        case 'save_roster':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $payload = $readBody();
            $army = $repo->getArmy((string)($payload['army_id'] ?? ''));
            $eval = $rulesEngine->validate($army, $payload);
            $saved = $store->saveRoster($user['id'], $payload, $army, $eval);
            $respond([
                'ok' => true,
                'roster' => $saved,
                'evaluation' => $eval,
                'rosters' => $store->listRostersForUser($user['id']),
                'user' => $auth->currentUser(),
            ]);

        case 'toggle_roster_visibility':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $payload = $readBody();
            $id = (string)($payload['id'] ?? '');
            $isPublic = !empty($payload['is_public']);
            $updated = $store->setVisibility($user['id'], $id, $isPublic);
            if (!$updated) {
                $respond(['ok' => false, 'error' => 'Liste introuvable ou non autorisée.'], 404);
            }
            $respond([
                'ok' => true,
                'id' => $id,
                'is_public' => $isPublic,
                'rosters' => $store->listRostersForUser($user['id']),
            ]);

        case 'delete_roster':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $payload = $readBody();
            $id = (string)($_GET['id'] ?? ($payload['id'] ?? ''));
            $deleted = $store->deleteRoster($user['id'], $id);
            $respond([
                'ok' => $deleted,
                'rosters' => $store->listRostersForUser($user['id']),
                'user' => $auth->currentUser(),
            ], $deleted ? 200 : 404);

        case 'export':
            $payload = $readBody();
            $format = (string)($payload['format'] ?? 'text');
            $army = $repo->getArmy((string)($payload['army_id'] ?? ''));
            $eval = $rulesEngine->validate($army, $payload);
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

        case 'necro_bootstrap':
            $auth->startSession();
            $user = $auth->currentUser();
            $respond([
                'ok' => true,
                'user' => $user,
                'csrf_token' => $auth->getCsrfToken(),
                'allow_registration' => $auth->allowRegistration(),
                'catalog' => $necroRules->catalog(),
                'gangs' => $user !== null ? $necroStore->listGangs($user['id']) : [],
                'campaigns' => $user !== null ? $necroStore->listCampaigns($user['id']) : [],
            ]);

        case 'necro_evaluate':
            $gang = $necroRules->normalize($readBody());
            $respond(['ok' => true, 'evaluation' => $necroRules->evaluate($gang)]);

        case 'necro_gang':
            $user = $auth->requireUser();
            $gang = $necroStore->loadGang((string)($_GET['id'] ?? ''), $user['id']);
            $respond(['ok' => true, 'gang' => $gang, 'evaluation' => $necroRules->evaluate($gang)]);

        case 'necro_save_gang':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $gang = $necroStore->saveGang($user['id'], $readBody());
            $respond(['ok' => true, 'gang' => $gang, 'evaluation' => $necroRules->evaluate($gang)]);

        case 'necro_delete_gang':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $necroStore->deleteGang($user['id'], (string)($readBody()['id'] ?? ''));
            $respond(['ok' => true]);

        case 'necro_campaign':
            $user = $auth->requireUser();
            $respond(['ok' => true, 'campaign' => $necroStore->loadCampaign((string)($_GET['id'] ?? ''), $user['id'])]);

        case 'necro_create_campaign':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $respond(['ok' => true, 'campaign' => $necroStore->createCampaign($user['id'], (string)($readBody()['name'] ?? ''))], 201);

        case 'necro_join_campaign':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $payload = $readBody();
            $respond(['ok' => true, 'campaign' => $necroStore->joinCampaign(
                $user['id'],
                (string)($payload['code'] ?? ''),
                (string)($payload['gang_id'] ?? '')
            )]);

        case 'necro_leave_campaign':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $necroStore->leaveCampaign($user['id'], (string)($readBody()['gang_id'] ?? ''));
            $respond(['ok' => true]);

        case 'necro_update_campaign':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $respond(['ok' => true, 'campaign' => $necroStore->updateCampaign($user['id'], $readBody())]);

        case 'necro_delete_campaign':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $necroStore->deleteCampaign($user['id'], (string)($readBody()['id'] ?? ''));
            $respond(['ok' => true]);

        case 'necro_record_battle':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $respond(['ok' => true, 'campaign' => $necroStore->recordBattle($user['id'], $readBody())], 201);

        case 'necro_delete_battle':
            $requirePostAndCsrf();
            $user = $auth->requireUser();
            $respond(['ok' => true, 'campaign' => $necroStore->deleteBattle($user['id'], (string)($readBody()['id'] ?? ''))]);

        default:
            $respond(['ok' => false, 'error' => "Action API inconnue : {$action}"], 400);
    }
} catch (\Throwable $e) {
    $code = (int)$e->getCode();
    $status = in_array($code, [400, 401, 403, 404, 405, 409, 429, 500, 503], true) ? $code : 400;
    $respond(['ok' => false, 'error' => $e->getMessage()], $status);
}
