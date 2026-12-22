<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/** Actions « necro17_* » de public/api.php (édition 2017). */
class Necromunda2017Api
{
    private Necromunda2017Rules $rules;
    private Necromunda2017Store $store;

    public function __construct(Database $db, private Auth $auth)
    {
        $this->rules = new Necromunda2017Rules();
        $this->store = new Necromunda2017Store($db, $this->rules);
    }

    /**
     * @param callable(): array $body corps JSON de la requête
     * @param callable(): void $requirePost vérifie la méthode POST et le jeton CSRF
     */
    public function handle(string $action, callable $body, callable $requirePost): array
    {
        if ($action === 'necro17_bootstrap') {
            $user = $this->auth->currentUser();
            return [
                'user' => $user,
                'csrf_token' => $this->auth->getCsrfToken(),
                'allow_registration' => $this->auth->allowRegistration(),
                'catalog' => $this->rules->catalog(),
                'gangs' => $user !== null ? $this->store->listGangs($user['id']) : [],
                'campaigns' => $user !== null ? $this->store->listCampaigns($user['id']) : [],
            ];
        }
        if ($action === 'necro17_evaluate') {
            return ['evaluation' => $this->rules->evaluate($this->rules->normalize($body()))];
        }
        if ($action === 'necro17_gang') {
            return $this->state($this->store->loadGang($this->text($_GET), $this->auth->requireUser()['id']));
        }
        if ($action === 'necro17_campaign') {
            return ['campaign' => $this->store->loadCampaign($this->text($_GET), $this->auth->requireUser()['id'])];
        }

        // Toutes les autres actions écrivent
        $requirePost();
        $userId = $this->auth->requireUser()['id'];
        $p = $body();
        switch ($action) {
            case 'necro17_save_gang':
                return $this->state($this->store->saveGang($userId, $p));
            case 'necro17_delete_gang':
                $this->store->deleteGang($userId, $this->text($p));
                return [];
            case 'necro17_create_campaign':
                return ['campaign' => $this->store->createCampaign($userId, $this->text($p, 'name'))];
            case 'necro17_join_campaign':
                return ['campaign' => $this->store->joinCampaign($userId, $this->text($p, 'code'), $this->text($p, 'gang_id'))];
            case 'necro17_leave_campaign':
                $this->store->leaveCampaign($userId, $this->text($p, 'gang_id'));
                return [];
            case 'necro17_update_campaign':
                return ['campaign' => $this->store->updateCampaign($userId, $p)];
            case 'necro17_delete_campaign':
                $this->store->deleteCampaign($userId, $this->text($p));
                return [];
            case 'necro17_record_battle':
                return ['campaign' => $this->store->recordBattle($userId, $p)];
            case 'necro17_delete_battle':
                return ['campaign' => $this->store->deleteBattle($userId, $this->text($p))];
        }
        throw new RuntimeException("Action API inconnue : {$action}", 400);
    }

    private function state(array $gang): array
    {
        return ['gang' => $gang, 'evaluation' => $this->rules->evaluate($gang)];
    }

    private function text(array $values, string $key = 'id'): string
    {
        return is_scalar($values[$key] ?? null) ? (string)$values[$key] : '';
    }
}
