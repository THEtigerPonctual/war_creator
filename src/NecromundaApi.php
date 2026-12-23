<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/** Actions « necro_* » de public/api.php. Le paramètre « edition » de l'adresse (2026 par défaut) choisit les règles et les gangs. */
class NecromundaApi
{
    private const MAX_GANG_BYTES = 1500000;

    private NecromundaRepository $repo;
    private NecromundaGang $gangs;
    private NecromundaStore $store;
    private NecromundaLeague $league;

    public function __construct(private Database $db, private Auth $auth, string $edition = '2026')
    {
        $this->repo = new NecromundaRepository($edition);
        $this->gangs = new NecromundaGang($this->repo);
        $this->store = new NecromundaStore($db, $this->gangs, $edition);
        $this->league = new NecromundaLeague($db, $this->repo, $this->store, new NecromundaCampaign($this->repo, $this->gangs));
    }

    /**
     * @param callable(): array $body corps JSON de la requête
     * @param callable(): void $requirePost vérifie la méthode POST et le jeton CSRF
     */
    public function handle(string $action, callable $body, callable $requirePost): array
    {
        switch ($action) {
            case 'necro_bootstrap':
                $user = $this->auth->currentUser();
                if ($this->repo->edition() === '2017') {
                    try {
                        (new Necromunda2017Import($this->db))->run();
                    } catch (\PDOException $e) {
                        // La page reste utilisable ; la prochaine ouverture réessaie.
                        error_log("Reprise Necromunda 2017 : {$e->getMessage()}");
                    }
                }
                return [
                    'user' => $user,
                    'csrf_token' => $this->auth->getCsrfToken(),
                    'allow_registration' => $this->auth->allowRegistration(),
                    'index' => $this->repo->index(),
                    'rules' => $this->repo->rules(),
                    'gangs' => $user !== null ? $this->store->listForUser($user['id']) : [],
                    'campaigns' => $user !== null ? $this->league->listForUser($user['id']) : [],
                ];

            case 'necro_catalog':
                return ['catalog' => $this->repo->gang((string)($_GET['id'] ?? ''))];

            case 'necro_new':
                $p = $body();
                return $this->state($this->gangs->create((string)($p['gang_id'] ?? ''), (string)($p['name'] ?? '')));

            case 'necro_evaluate':
                return $this->state($this->gangs->normalize($this->gangFrom($body())));

            case 'necro_op':
                $p = $body();
                $campaign = new NecromundaCampaign($this->repo, $this->gangs);
                $result = $campaign->apply($this->gangFrom($p), (string)($p['op'] ?? ''), is_array($p['params'] ?? null) ? $p['params'] : []);
                return $this->state($result['gang']) + ['message' => $result['message'], 'lines' => $result['lines']];

            case 'necro_shop':
                $p = $body();
                $gang = $this->gangs->normalize($this->gangFrom($p));
                $fighter = null;
                if (($p['uid'] ?? 'stash') !== 'stash') {
                    $found = array_values(array_filter($gang['fighters'], static fn(array $f): bool => $f['uid'] === $p['uid']));
                    $fighter = $found[0] ?? throw new RuntimeException('Combattant introuvable.', 404);
                }
                return ['items' => $this->gangs->shop($gang, $fighter)];

            case 'necro_load':
                $loaded = $this->store->load((string)($_GET['id'] ?? ''), $this->auth->currentUser()['id'] ?? null);
                return $this->state($loaded['gang']) + [
                    'is_owner' => $loaded['is_owner'], 'author' => $loaded['author'], 'revision' => $loaded['revision'],
                    'campaign' => $loaded['is_owner'] ? $this->league->forGang($loaded['gang']['id']) : null,
                ];

            case 'necro_save':
                $requirePost();
                $user = $this->auth->requireUser();
                $p = $body();
                $saved = $this->store->save($user['id'], $this->gangFrom($p), (int)($p['revision'] ?? 0));
                return $this->state($saved['gang']) + ['revision' => $saved['revision'], 'gangs' => $this->store->listForUser($user['id'])];

            case 'necro_delete':
                $requirePost();
                $user = $this->auth->requireUser();
                if (!$this->store->delete($user['id'], (string)($body()['id'] ?? ''))) {
                    throw new RuntimeException('Gang introuvable.', 404);
                }
                return ['gangs' => $this->store->listForUser($user['id'])];

            case 'necro_campaign':
                $user = $this->auth->requireUser();
                return ['campaign' => $this->league->get($user['id'], (string)($_GET['id'] ?? ''))];

            case 'necro_campaign_preview':
                $user = $this->auth->requireUser();
                return ['preview' => $this->league->preview($user['id'], (string)($_GET['code'] ?? ''))];

            case 'necro_campaign_op':
                $requirePost();
                return $this->campaignOp($this->auth->requireUser()['id'], $body());
        }
        throw new RuntimeException("Action API inconnue : {$action}", 400);
    }

    /** Modifie une campagne partagée, puis renvoie son nouvel état (null si le joueur n'y a plus accès). */
    private function campaignOp(int $userId, array $p): array
    {
        $id = (string)($p['id'] ?? '');
        $rest = null;
        $notes = [];
        switch ((string)($p['op'] ?? '')) {
            case 'create':
                $id = $this->league->create($userId, (string)($p['name'] ?? ''));
                break;
            case 'join':
                $gangId = (string)($p['gang_id'] ?? '');
                $id = !empty($p['engage'])
                    ? $this->league->joinAsMember($userId, $id, $gangId, !empty($p['arbiter_writes']))
                    : $this->league->join($userId, (string)($p['code'] ?? ''), $gangId, !empty($p['arbiter_writes']));
                break;
            case 'update':
                $this->league->update($userId, $id, $p);
                break;
            case 'delete':
                $this->league->delete($userId, $id);
                $id = '';
                break;
            case 'remove_gang':
                $this->league->removeGang($userId, $id, (string)($p['gang_id'] ?? ''));
                break;
            case 'add_match':
                $this->league->addMatch($userId, $id, $p);
                break;
            case 'draw_matches':
                $rest = $this->league->drawMatches($userId, $id, NecromundaGang::int($p['cycle'] ?? 1, 1, 99));
                break;
            case 'set_result':
                $this->league->setResult($userId, $id, (int)($p['match'] ?? 0), (string)($p['result'] ?? ''), !empty($p['first_only']));
                break;
            case 'enter_battle':
                $this->league->enterBattle($userId, $id, (int)($p['match'] ?? 0), $p);
                break;
            case 'cancel_battle':
                $notes = $this->league->cancelBattle($userId, $id, (int)($p['match'] ?? 0));
                break;
            case 'consent':
                $this->league->setConsent($userId, $id, (string)($p['gang_id'] ?? ''), !empty($p['allowed']));
                break;
            case 'add_territory':
                $this->league->addTerritory($userId, $id, (string)($p['territory'] ?? ''), (string)($p['name'] ?? ''), (string)($p['income'] ?? ''));
                break;
            case 'remove_territory':
                $this->league->removeTerritory($userId, $id, (string)($p['territory'] ?? ''));
                break;
            case 'delete_match':
                $this->league->deleteMatch($userId, $id, (int)($p['match'] ?? 0));
                break;
            default:
                throw new RuntimeException('Action de campagne inconnue.', 400);
        }
        $campaigns = $this->league->listForUser($userId);
        $visible = in_array($id, array_column($campaigns, 'id'), true);
        return ['campaign' => $visible ? $this->league->get($userId, $id) : null, 'campaigns' => $campaigns, 'rest' => $rest, 'notes' => $notes];
    }

    private function state(array $gang): array
    {
        return ['gang' => $gang, 'evaluation' => $this->gangs->evaluate($gang), 'items' => $this->ownedItems($gang)];
    }

    /** Fiches des objets possédés, pour que la page n'ait pas à charger tous les catalogues. */
    private function ownedItems(array $gang): array
    {
        $out = [];
        foreach (array_merge($gang['stash'], ...array_column($gang['fighters'], 'equipment')) as $owned) {
            $out[$owned['list'] . '/' . $owned['id']] = $this->repo->item($owned['id'], $owned['list']);
        }
        foreach ($gang['fighters'] as $fighter) {
            $type = $this->gangs->typeOf($gang, $fighter);
            $out['type/' . $fighter['uid']] = array_intersect_key($type, array_flip(['name', 'weapons', 'included', 'options', 'profiles', 'legacies', 'buy', 'promotion_optional', 'access_by_archetype']));
        }
        return $out;
    }

    private function gangFrom(array $body): array
    {
        $gang = $body['gang'] ?? null;
        if (!is_array($gang) || strlen((string)json_encode($gang)) > self::MAX_GANG_BYTES) {
            throw new RuntimeException('Gang absent ou trop volumineux.', 400);
        }
        return $gang;
    }
}
