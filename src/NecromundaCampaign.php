<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/**
 * Actions sur un gang : recrutement, achats, rapport de bataille, après-cycle, avancées.
 * Chaque appel reçoit l'état complet du gang et rend le nouvel état ; rien n'est enregistré ici.
 * Les jets de dés peuvent être fournis par le joueur ; à défaut, le serveur les lance.
 */
class NecromundaCampaign
{
    /** @var string[] */
    private array $lines = [];

    public function __construct(private NecromundaRepository $repo, private NecromundaGang $gangs)
    {
    }

    /** @return array{gang: array, message: string, lines: string[]} */
    public function apply(array $rawGang, string $op, array $p): array
    {
        $gang = $this->gangs->normalize($rawGang);
        $this->lines = [];
        $message = match ($op) {
            'set' => $this->set($gang, $p),
            'add_fighter' => $this->addFighter($gang, $p),
            'add_custom' => $this->addCustom($gang, $p),
            'clone_fighter' => $this->cloneFighter($gang, $p),
            'update_fighter' => $this->updateFighter($gang, $p),
            'remove_fighter' => $this->removeFighter($gang, $p),
            'remove_injury' => $this->removeInjury($gang, $p),
            'toggle_option' => $this->toggle($gang, $p, 'options'),
            'toggle_mutation' => $this->toggle($gang, $p, 'mutations'),
            'buy' => $this->buy($gang, $p),
            'buy_custom' => $this->buyCustom($gang, $p),
            'upgrade_item' => $this->upgradeItem($gang, $p),
            'sell' => $this->sell($gang, $p),
            'move' => $this->move($gang, $p),
            'start_campaign' => $this->startCampaign($gang, $p),
            'battle' => $this->battle($gang, $p),
            'fighter_reports' => $this->fighterReports($gang, $p),
            'cycle' => $this->cycle($gang, $p),
            'close_cycle' => $this->closeCycle($gang),
            'end_campaign' => $this->endCampaign($gang),
            'advance' => $this->advance($gang, $p),
            'promote_leader' => $this->promoteLeader($gang, $p),
            'adjust' => $this->adjust($gang, $p),
            'new_campaign' => $this->newCampaign($gang, $p),
            'rehire' => $this->rehire($gang, $p),
            'legacy_xp' => $this->legacyXp($gang, $p),
            'undo' => $this->undo($gang),
            default => throw new RuntimeException("Action Necromunda inconnue : {$op}", 400),
        };
        return ['gang' => $this->gangs->normalize($gang), 'message' => $message, 'lines' => $this->lines];
    }

    // ------------------------------------------------------------------ Gang et combattants

    private function set(array &$gang, array $p): string
    {
        foreach (['name', 'notes'] as $key) {
            if (isset($p[$key])) {
                $gang[$key] = $p[$key];
            }
        }
        $settings = is_array($p['settings'] ?? null) ? $p['settings'] : [];
        if ($gang['phase'] !== 'creation') {
            // Affiliation, voie, budget : fixés à la fondation du gang.
            $settings = array_intersect_key($settings, array_flip(['campaign_name', 'free_edit', 'occupation_cycles', 'takeover_cycles']));
        }
        $gang['settings'] = array_merge($gang['settings'], $settings);
        return 'Gang mis à jour.';
    }

    private function addFighter(array &$gang, array $p): string
    {
        $catalog = $this->repo->gang($gang['gang_id']);
        $type = $this->repo->fighterType($catalog, (string)($p['type_id'] ?? ''))
            ?? throw new RuntimeException('Type de combattant inconnu.', 400);
        if (in_array('Pet', $type['subtypes'], true)) {
            throw new RuntimeException("Un animal s'achète depuis l'armurerie de son propriétaire.", 400);
        }
        $fighter = $this->newFighter($gang, $type['id'], $p);
        $this->requireHeir($gang, $fighter);
        $cost = $this->gangs->baseCost($gang, $fighter);
        $this->payRecruit($gang, $fighter, $cost);
        $gang['fighters'][] = $fighter;
        return "{$fighter['name']} rejoint le gang ({$cost} crédits).";
    }

    private function addCustom(array &$gang, array $p): string
    {
        $custom = $this->gangs->normalizeCustom($p);
        $fighter = $this->newFighter($gang, 'custom', ['custom' => $custom, 'name' => $custom['name']]);
        $this->requireHeir($gang, $fighter);
        $this->payRecruit($gang, $fighter, $custom['cost']);
        $gang['fighters'][] = $fighter;
        return "{$fighter['name']} rejoint le gang ({$custom['cost']} crédits).";
    }

    private function newFighter(array $gang, string $typeId, array $p): array
    {
        $raw = array_intersect_key($p, array_flip(['name', 'profile', 'legacy', 'archetype', 'custom', 'owner']));
        $probe = ['gang_id' => $gang['gang_id'], 'fighters' => [$raw + ['type_id' => $typeId]]];
        return $this->gangs->normalize($probe)['fighters'][0];
    }

    private function payRecruit(array &$gang, array $fighter, int $cost): void
    {
        if ($gang['phase'] === 'creation') {
            return;
        }
        $this->requireMarket($gang);
        foreach ($gang['market']['discounts'] ?? [] as $i => $discount) {
            $match = $discount['kind'] === 'ganger'
                ? NecromundaGang::is($fighter, 'Ganger')
                : NecromundaGang::is($fighter, 'Hanger-on') && stripos($fighter['name'], $discount['recruit']) !== false;
            if ($match) {
                $cost = max(0, $cost - $discount['value']);
                array_splice($gang['market']['discounts'], $i, 1);
                break;
            }
        }
        $this->pay($gang, $cost, true);
    }

    private function cloneFighter(array &$gang, array $p): string
    {
        if ($gang['phase'] !== 'creation') {
            throw new RuntimeException('La copie est réservée à la création du gang.', 400);
        }
        $copy = $gang['fighters'][$this->indexOf($gang, $p)];
        if (NecromundaGang::is($copy, 'Leader')) {
            throw new RuntimeException('Un gang ne peut avoir qu\'un seul Chef.', 400);
        }
        $this->requireOwnChoice($gang, $copy);
        $copy['uid'] = NecromundaGang::uid('f');
        $copy['name'] .= ' (copie)';
        foreach ($copy['equipment'] as &$item) {
            $item['uid'] = NecromundaGang::uid('i');
        }
        unset($item);
        $gang['fighters'][] = $copy;
        return "{$copy['name']} ajouté.";
    }

    private function updateFighter(array &$gang, array $p): string
    {
        $fighter = &$gang['fighters'][$this->indexOf($gang, $p)];
        foreach (['name', 'notes', 'skills_text'] as $key) {
            if (isset($p[$key])) {
                $fighter[$key] = $p[$key];
            }
        }
        if (is_array($p['custom'] ?? null) && $fighter['custom'] !== null) {
            $this->requireOwnChoice($gang, $fighter);
            $custom = $this->gangs->normalizeCustom($p['custom']);
            // Un rôle gagné en campagne (chef, champion) reste, sauf si le joueur change celui de la fiche.
            if ($custom['subtypes'] !== $fighter['custom']['subtypes']) {
                $fighter['subtypes'] = $custom['subtypes'];
            }
            $fighter['custom'] = $custom;
        }
        $creation = $gang['phase'] === 'creation';
        if (array_intersect_key($p, array_flip(['profile', 'legacy', 'archetype', 'specialization', 'start_skill', 'owner'])) !== []) {
            $this->requireOwnChoice($gang, $fighter);
        }
        foreach (['profile', 'legacy', 'archetype'] as $key) {
            if (isset($p[$key]) && ($creation || $gang['market'] !== null)) {
                $fighter[$key] = $p[$key];
            }
        }
        if (isset($p['owner'])) {
            $fighter['owner'] = $p['owner'];
        }
        if (isset($p['specialization']) && ($creation || $fighter['specialization'] === null)) {
            $fighter['specialization'] = $p['specialization'];
        }
        if (isset($p['start_skill']) && ($creation || $fighter['start_skill'] === null)) {
            if (!in_array($p['start_skill'], $this->gangs->startSkills($gang, $fighter), true)) {
                throw new RuntimeException('La compétence de départ se choisit parmi les listes primaires.', 400);
            }
            $fighter['start_skill'] = $p['start_skill'];
        }
        return "{$fighter['name']} mis à jour.";
    }

    /** Correction ou soin convenu à la table ; ailleurs, une séquelle se soigne pendant l'après-cycle. */
    private function removeInjury(array &$gang, array $p): string
    {
        $fighter = &$gang['fighters'][$this->indexOf($gang, $p)];
        $index = (int)($p['injury'] ?? -1);
        if (!$this->repo->manual() && !$gang['settings']['free_edit']) {
            throw new RuntimeException('Les séquelles se soignent pendant l\'après-cycle.', 400);
        }
        if (!isset($fighter['injuries'][$index])) {
            throw new RuntimeException('Séquelle introuvable.', 400);
        }
        $name = $fighter['injuries'][$index]['fr'];
        $this->heal($fighter, $index);
        return "{$fighter['name']} : {$name} retirée.";
    }

    private function removeFighter(array &$gang, array $p): string
    {
        $index = $this->indexOf($gang, $p);
        $fighter = $gang['fighters'][$index];
        if ($gang['phase'] === 'creation') {
            if ($fighter['owner'] !== null) {
                $this->requireOwnChoice($gang, $fighter);
            }
            array_splice($gang['fighters'], $index, 1);
            $gang['fighters'] = array_values(array_filter($gang['fighters'], static fn(array $f): bool => $f['owner'] !== $fighter['uid']));
            return "{$fighter['name']} retiré de la liste.";
        }
        $this->discard($gang, $fighter['uid'], 'Retraite', true);
        return "{$fighter['name']} prend sa retraite.";
    }

    private function toggle(array &$gang, array $p, string $key): string
    {
        $fighter = &$gang['fighters'][$this->indexOf($gang, $p)];
        $id = (string)($p['id'] ?? '');
        $this->requireOwnChoice($gang, $fighter);
        $before = $this->gangs->baseCost($gang, $fighter);
        if (in_array($id, $fighter[$key], true)) {
            if ($gang['phase'] !== 'creation') {
                throw new RuntimeException('Cette option est définitive une fois la campagne lancée.', 400);
            }
            $fighter[$key] = array_values(array_diff($fighter[$key], [$id]));
        } else {
            if ($gang['phase'] !== 'creation' && $fighter['battles'] > 0) {
                throw new RuntimeException('Cette option se choisit au recrutement.', 400);
            }
            $fighter[$key][] = $id;
            $cost = $this->gangs->baseCost($gang, $fighter) - $before;
            if ($gang['phase'] !== 'creation') {
                $this->requireMarket($gang);
                $this->pay($gang, $cost, true);
            }
        }
        return "{$fighter['name']} mis à jour.";
    }

    // ------------------------------------------------------------------ Armurerie

    private function buy(array &$gang, array $p): string
    {
        $creation = $gang['phase'] === 'creation';
        $toStash = ($p['uid'] ?? '') === 'stash';
        $index = $toStash ? null : $this->indexOf($gang, $p);
        $fighter = $toStash ? null : $gang['fighters'][$index];
        $listId = (string)($p['list'] ?? '');
        $item = $this->repo->item((string)($p['id'] ?? ''), $listId) ?? throw new RuntimeException('Objet inconnu.', 400);
        if (!$creation) {
            $this->requireMarket($gang);
        }
        if ($listId !== NecromundaRepository::FREE_LIST && !in_array($listId, $this->gangs->openLists($gang, $fighter), true)) {
            throw new RuntimeException("Cette liste d'équipement n'est pas accessible ici.", 400);
        }
        if ($fighter !== null && ($why = $this->gangs->equipProblem($gang, $fighter, $item)) !== null) {
            throw new RuntimeException("{$item['name']} : {$why}", 400);
        }

        if ($item['kind'] === 'pet') {
            if ($fighter === null || !$this->gangs->petAllowed($gang, $fighter, $listId)) {
                throw new RuntimeException('Un animal doit avoir un propriétaire autorisé.', 400);
            }
            $pet = $this->newFighter($gang, $item['fighter'], ['owner' => $fighter['uid']]);
            if (!$creation) {
                $this->pay($gang, $item['cost'], true);
            }
            array_splice($gang['fighters'], $index + 1, 0, [$pet]);
            return "{$item['name']} acheté pour {$fighter['name']}.";
        }

        $owned = ['uid' => NecromundaGang::uid('i'), 'id' => $item['id'], 'list' => $listId, 'upgrades' => NecromundaGang::list($p['upgrades'] ?? [], false), 'fresh' => !$creation || NecromundaGang::refounding($gang)];
        if (!$creation) {
            if ($listId === 'trading_post') {
                $this->spendTp($gang, $this->gangs->itemTp($owned));
            }
            $this->pay($gang, $this->gangs->itemCost($owned), $listId !== 'trading_post');
        }
        if ($toStash) {
            $gang['stash'][] = $owned;
            return "{$item['name']} ajouté à la réserve.";
        }
        $gang['fighters'][$index]['equipment'][] = $owned;
        return "{$item['name']} acheté pour {$fighter['name']}.";
    }

    /** Objet absent des listes (autre livre, règle maison), dont le joueur donne le nom et le coût. */
    private function buyCustom(array &$gang, array $p): string
    {
        $id = NecromundaRepository::freeItemId(NecromundaGang::text($p['name'] ?? '', 80), NecromundaGang::int($p['cost'] ?? 0, 0, 5000), (int)($p['cat'] ?? 6), !empty($p['two_slots']));
        return $this->buy($gang, ['uid' => $p['uid'] ?? '', 'id' => $id, 'list' => NecromundaRepository::FREE_LIST]);
    }

    private function upgradeItem(array &$gang, array $p): string
    {
        $item = &$this->itemRef($gang, (string)($p['item'] ?? ''));
        $upgrade = (string)($p['upgrade'] ?? '');
        $before = [$this->gangs->itemCost($item), $this->gangs->itemTp($item)];
        if (in_array($upgrade, $item['upgrades'], true)) {
            if ($gang['phase'] !== 'creation') {
                throw new RuntimeException('Cette munition est déjà achetée.', 400);
            }
            $this->requireNewItem($gang, $item);
            $item['upgrades'] = array_values(array_diff($item['upgrades'], [$upgrade]));
            return 'Option retirée.';
        }
        $item['upgrades'][] = $upgrade;
        if ($gang['phase'] !== 'creation') {
            $this->requireMarket($gang);
            $tp = $this->gangs->itemTp($item) - $before[1];
            if ($item['list'] === 'trading_post') {
                $this->spendTp($gang, $tp);
            }
            $this->pay($gang, $this->gangs->itemCost($item) - $before[0], $item['list'] !== 'trading_post');
        }
        return 'Option ajoutée.';
    }

    private function sell(array &$gang, array $p): string
    {
        $uid = (string)($p['item'] ?? '');
        $creation = $gang['phase'] === 'creation';
        foreach ($gang['stash'] as $i => $owned) {
            if ($owned['uid'] === $uid) {
                $name = $this->itemName($owned);
                array_splice($gang['stash'], $i, 1);
                if ($creation) {
                    return "{$name} retiré.";
                }
                $this->requireMarket($gang);
                $price = max(5, (int)ceil($this->gangs->itemCost($owned) / 2));
                $gang['credits'] += $price;
                return "{$name} vendu pour {$price} crédits.";
            }
        }
        if (!$creation) {
            throw new RuntimeException("Placez d'abord l'objet dans la réserve pour le vendre.", 400);
        }
        foreach ($gang['fighters'] as &$fighter) {
            foreach ($fighter['equipment'] as $i => $owned) {
                if ($owned['uid'] === $uid) {
                    $this->requireNewItem($gang, $owned);
                    array_splice($fighter['equipment'], $i, 1);
                    return $this->itemName($owned) . ' retiré.';
                }
            }
        }
        throw new RuntimeException('Objet introuvable.', 404);
    }

    /** Transfert entre combattants et réserve (étape « Redistribuer l'équipement »). */
    private function move(array &$gang, array $p): string
    {
        $uid = (string)($p['item'] ?? '');
        $to = (string)($p['to'] ?? '');
        if ($gang['phase'] !== 'creation') {
            $this->requireMarket($gang);
        }
        $owned = $this->itemRef($gang, $uid);
        $this->requireNewItem($gang, $owned);
        $item = $this->repo->item($owned['id'], $owned['list']);
        if ($to === 'stash' && $owned['fresh'] && !$this->repo->manual() && $gang['phase'] !== 'creation' && !$gang['settings']['free_edit']) {
            throw new RuntimeException("{$item['name']} vient d'être acheté : il ne peut pas aller dans la réserve pendant cet après-cycle (FAQ 09/2026).", 400);
        }
        if ($to !== 'stash') {
            $target = $gang['fighters'][$this->indexOf($gang, ['uid' => $to])];
            if (($why = $this->gangs->equipProblem($gang, $target, $item)) !== null) {
                throw new RuntimeException("{$item['name']} : {$why}", 400);
            }
        }
        $drop = static fn(array $items): array => array_values(array_filter($items, static fn(array $i): bool => $i['uid'] !== $uid));
        $gang['stash'] = $drop($gang['stash']);
        foreach ($gang['fighters'] as &$fighter) {
            $fighter['equipment'] = $drop($fighter['equipment']);
        }
        unset($fighter);
        if ($to === 'stash') {
            $gang['stash'][] = $owned;
            return "{$item['name']} placé dans la réserve.";
        }
        $index = $this->indexOf($gang, ['uid' => $to]);
        $gang['fighters'][$index]['equipment'][] = $owned;
        return "{$item['name']} confié à {$gang['fighters'][$index]['name']}.";
    }

    // ------------------------------------------------------------------ Campagne

    private function startCampaign(array &$gang, array $p): string
    {
        if ($gang['phase'] !== 'creation') {
            throw new RuntimeException('La campagne a déjà commencé.', 400);
        }
        $errors = $this->gangs->evaluate($gang)['errors'];
        if ($errors !== []) {
            throw new RuntimeException('Corrigez la liste avant de lancer la campagne : ' . $errors[0], 400);
        }
        $this->checkpoint($gang, 'Lancement de la campagne');
        $left = $this->gangs->creditsLeft($gang);
        $this->lines[] = "{$left} crédits non dépensés versés à la réserve.";
        $this->leaveVeterans($gang);
        $this->clearFresh($gang);
        $this->openCampaign($gang, $p, $left);
        return 'La campagne commence !';
    }

    /** Premier cycle : réglages, crédits et territoires de départ. */
    private function openCampaign(array &$gang, array $p, int $credits): void
    {
        $settings = is_array($p['settings'] ?? null) ? $p['settings'] : [];
        $gang['settings'] = array_merge($gang['settings'], array_intersect_key($settings, array_flip(['campaign_name', 'occupation_cycles', 'takeover_cycles'])));
        $gang['phase'] = 'occupation';
        $gang['cycle'] = 1;
        $gang['credits'] = $credits;
        if ($this->repo->manual()) {
            $gang['territories'] = [];
            if (($p['territory'] ?? '') !== '') {
                $first = $this->territoryFrom((string)$p['territory']);
                $gang['territories'][] = ['uid' => NecromundaGang::uid('t'), 'id' => $first['id']];
                $this->lines[] = "Territoire de départ : {$first['name']}.";
            }
            $this->log($gang, 'start', 'Début de campagne', '');
            return;
        }
        $home = $gang['gang_id'] === 'spyre_hunting' ? 'spyrer_base_camp' : 'settlement';
        $gang['territories'] = [['uid' => NecromundaGang::uid('t'), 'id' => $home]];
        $second = $this->territoryFrom((string)($p['territory'] ?? 'random'));
        $gang['territories'][] = ['uid' => NecromundaGang::uid('t'), 'id' => $second['id']];
        $this->lines[] = "Territoires de départ : {$this->repo->territory($home)['name']} et {$second['name']}.";
        if (($gang['carry']['triumph'] ?? '') === 'dominator') {
            $extra = $this->territoryFrom('random');
            $gang['territories'][] = ['uid' => NecromundaGang::uid('t'), 'id' => $extra['id']];
            $this->lines[] = "Bonus Dominator : territoire supplémentaire, {$extra['name']}.";
        }
        $this->log($gang, 'start', 'Début de campagne', '');
    }

    private function battle(array &$gang, array $p): string
    {
        $this->requireBattlePhase($gang);
        $result = (string)($p['result'] ?? '');
        if (!in_array($result, ['win', 'loss', 'draw'], true)) {
            throw new RuntimeException('Indiquez le résultat de la bataille.', 400);
        }
        $reports = $this->participants($gang, $p);
        $this->checkpoint($gang, 'Bataille contre ' . (NecromundaGang::text($p['opponent'] ?? '', 80) ?: 'un gang rival'));
        $kills = 0;
        foreach ($reports as $uid => $report) {
            $kills += $this->fighterReport($gang, (string)$uid, $report, !empty($p['held_field']));
        }
        $this->battleOutcome($gang, $p, $result, $kills);
        $scenario = NecromundaGang::text($p['scenario'] ?? '', 90);
        $title = $gang['checkpoint']['label'] . ($scenario !== '' ? " ({$scenario})" : '');
        $this->log($gang, 'battle', $title, $result);
        return ['win' => 'Victoire enregistrée.', 'loss' => 'Défaite enregistrée.', 'draw' => 'Égalité enregistrée.'][$result];
    }

    private function requireBattlePhase(array $gang): void
    {
        if (!in_array($gang['phase'], ['occupation', 'takeover'], true) && !($gang['phase'] === 'downtime' && $gang['settings']['free_edit'])) {
            throw new RuntimeException($gang['phase'] === 'downtime' ? 'C\'est la Trêve : aucun combat ce cycle.' : 'Lancez d\'abord la campagne.', 400);
        }
        if ($gang['market'] !== null) {
            throw new RuntimeException("Terminez l'après-cycle en cours avant de saisir une nouvelle bataille.", 400);
        }
    }

    /** Rapports des combattants présents, par identifiant. */
    private function participants(array $gang, array $p): array
    {
        $reports = [];
        foreach (NecromundaGang::list($p['fighters'] ?? []) as $report) {
            $fighter = $gang['fighters'][$this->indexOf($gang, $report)];
            if ($fighter['status'] !== 'active') {
                throw new RuntimeException("{$fighter['name']} n'est pas disponible pour cette bataille.", 400);
            }
            $reports[$fighter['uid']] = $report;
        }
        if ($reports === []) {
            throw new RuntimeException('Cochez au moins un participant.', 400);
        }
        return $reports;
    }

    /** Totaux, crédits, réputation et territoire d'une bataille, hors combattants. */
    private function battleOutcome(array &$gang, array $p, string $result, int $kills): void
    {
        $phase = $gang['phase'] === 'takeover' ? 'takeover' : 'occupation';
        $stake = $this->repo->territory((string)($p['stake'] ?? ''));
        $gang['totals']['battles']++;
        $gang['totals'][['win' => 'wins', 'loss' => 'losses', 'draw' => 'draws'][$result]]++;
        $gang['totals']['ooa'] += $kills;

        // Récompenses
        $manual = $this->repo->manual();
        $earned = $manual ? NecromundaGang::int($p['credits'] ?? 0, 0, 10000) : $this->reward($phase, $result, $p['credits'] ?? null);
        $this->lines[] = "Récompense de bataille : +{$earned} crédits.";
        if (!empty($p['side_job']) && !$manual) {
            $side = $this->reward($phase, 'side_job', $p['side_credits'] ?? null);
            if ($stake !== null && $stake['id'] === 'fence_hangout') {
                $side += 10 * $this->d(3);
            }
            $earned += $side;
            $this->lines[] = "Mission secondaire réussie : +{$side} crédits.";
        }
        if ($gang['gang_id'] === 'venator' && $kills >= 3) {
            $earned += 20;
            $this->lines[] = 'Primes de Venator (3 ennemis Hors de Combat) : +20 crédits.';
        }
        if ($stake !== null && $stake['id'] === 'corpse_farm' && $kills > 0) {
            $earned += 10 * $kills;
            $this->lines[] = 'Corpse Farm : +' . 10 * $kills . ' crédits.';
        }
        $extra = NecromundaGang::int($p['bonus_credits'] ?? 0, -5000, 5000);
        if ($extra !== 0) {
            $earned += $extra;
            $this->lines[] = 'Ajustement : ' . sprintf('%+d', $extra) . ' crédits.';
        }
        $gang['credits'] = max(0, $gang['credits'] + $earned);

        // Territoire et réputation : les gains d'abord, puis les pertes.
        $rules = $this->repo->rules()['campaign']['rewards'][$phase] ?? ['win_rep' => 0, 'territory_loss_rep' => 0];
        if ($result === 'win' && $rules['win_rep'] > 0) {
            $gang['reputation'] += $rules['win_rep'];
            $this->lines[] = "Victoire : +{$rules['win_rep']} réputation.";
        }
        $repBonus = NecromundaGang::int($p['bonus_reputation'] ?? 0, -20, 20);
        if ($repBonus !== 0) {
            $gang['reputation'] = max($this->gangs->minReputation(), $gang['reputation'] + $repBonus);
            $this->lines[] = ($manual ? 'Réputation : ' : 'Ajustement : ') . sprintf('%+d', $repBonus) . ($manual ? '.' : ' réputation.');
        }
        $change = (string)($p['territory'] ?? 'none');
        if ($change === 'gain' && $result === 'win' && $stake !== null) {
            $gang['territories'][] = ['uid' => NecromundaGang::uid('t'), 'id' => $stake['id']];
            $this->lines[] = "Territoire conquis : {$stake['name']}.";
        } elseif ($change === 'lose' && $result === 'loss' && $stake !== null) {
            $this->loseTerritory($gang, $stake);
            if ($rules['territory_loss_rep'] > 0) {
                $gang['reputation'] = max(1, $gang['reputation'] - $rules['territory_loss_rep']);
                $this->lines[] = "Territoire perdu : -{$rules['territory_loss_rep']} réputation.";
            }
        } elseif ($change !== 'none') {
            throw new RuntimeException("Le sort du territoire ne correspond pas au résultat de la bataille.", 400);
        }
        if (($notes = NecromundaGang::text($p['notes'] ?? '', 280)) !== '') {
            $this->lines[] = "Note : {$notes}";
        }
    }

    // ------------------------------------------------------------------ Bataille saisie par l'arbitre

    /**
     * Applique une bataille saisie par l'arbitre : tout sauf l'XP et les blessures, que le joueur note ensuite.
     *
     * @param int $ref numéro de la rencontre, qui relie la ligne d'historique à la campagne
     * @return array{gang: array, delta: array} nouvel état et ce qu'il faudra retirer en cas d'annulation
     */
    public function applyArbiterBattle(array $rawGang, int $ref, array $p, bool $reported): array
    {
        $gang = $this->gangs->normalize($rawGang);
        $this->requireBattlePhase($gang);
        $before = $gang;
        $this->lines = ['Bataille saisie par l\'arbitre de la campagne.'];
        $kills = NecromundaGang::int($p['ooa'] ?? 0, 0, 99);
        $this->battleOutcome($gang, $p, $p['result'], $kills);
        $scenario = NecromundaGang::text($p['scenario'] ?? '', 90);
        $this->log($gang, 'battle', 'Bataille contre ' . $p['opponent'] . ($scenario !== '' ? " ({$scenario})" : ''), $p['result']);
        $gang['log'][array_key_last($gang['log'])] += ['ref' => $ref, 'reported' => $reported];
        // Annuler une étape antérieure effacerait cette bataille sans prévenir l'arbitre.
        $gang['checkpoint'] = null;

        $uids = static fn(array $g): array => array_column($g['territories'], 'id', 'uid');
        return ['gang' => $this->gangs->normalize($gang), 'delta' => [
            'credits' => $gang['credits'] - $before['credits'],
            'reputation' => $gang['reputation'] - $before['reputation'],
            'result' => $p['result'],
            'ooa' => $kills,
            'gained' => array_diff_key($uids($gang), $uids($before)),
            'lost' => array_diff_key($uids($before), $uids($gang)),
        ]];
    }

    /** @return array{gang: array, reported: bool, short: int} gang remis en état, XP déjà notée ou non, crédits déjà dépensés */
    public function cancelArbiterBattle(array $rawGang, int $ref, array $delta): array
    {
        $gang = $this->gangs->normalize($rawGang);
        if ($gang['chapters'] !== [] && !in_array($ref, array_column($gang['log'], 'ref'), true)) {
            throw new RuntimeException("{$gang['name']} est passé à une autre campagne : cette bataille ne peut plus être annulée.", 409);
        }
        foreach ($delta['gained'] as $uid => $id) {
            $index = array_search($uid, array_column($gang['territories'], 'uid'), true);
            if ($index === false) {
                throw new RuntimeException("{$gang['name']} ne tient plus {$this->repo->territory($id)['name']}. Annulez d'abord la bataille qui le lui a fait perdre.", 409);
            }
            array_splice($gang['territories'], $index, 1);
        }
        foreach ($delta['lost'] as $uid => $id) {
            $gang['territories'][] = ['uid' => $uid, 'id' => $id];
        }
        $short = max(0, $delta['credits'] - $gang['credits']);
        $gang['credits'] = max(0, $gang['credits'] - $delta['credits']);
        $gang['reputation'] = max($this->gangs->minReputation(), $gang['reputation'] - $delta['reputation']);
        $totals = &$gang['totals'];
        foreach (['battles' => 1, ['win' => 'wins', 'loss' => 'losses', 'draw' => 'draws'][$delta['result']] => 1, 'ooa' => $delta['ooa']] as $key => $n) {
            $totals[$key] = max(0, $totals[$key] - $n);
        }
        unset($totals);
        $reported = false;
        foreach ($gang['log'] as $i => $entry) {
            if (($entry['ref'] ?? 0) === $ref) {
                $reported = $entry['reported'];
                array_splice($gang['log'], $i, 1);
                break;
            }
        }
        $gang['checkpoint'] = null;
        return ['gang' => $this->gangs->normalize($gang), 'reported' => $reported, 'short' => $short];
    }

    /** Le joueur note l'XP et les blessures d'une bataille déjà saisie par l'arbitre. */
    private function fighterReports(array &$gang, array $p): string
    {
        $ref = (int)($p['ref'] ?? 0);
        $index = null;
        foreach ($gang['log'] as $i => $entry) {
            if (($entry['ref'] ?? 0) === $ref && !$entry['reported']) {
                $index = $i;
            }
        }
        if ($index === null) {
            throw new RuntimeException('Aucune bataille en attente de rapport.', 400);
        }
        $reports = $this->participants($gang, $p);
        $this->checkpoint($gang, 'Rapport des combattants');
        foreach ($reports as $uid => $report) {
            $this->fighterReport($gang, (string)$uid, $report, !empty($p['held_field']));
        }
        $gang['log'][$index]['reported'] = true;
        $gang['log'][$index]['lines'] = [...$gang['log'][$index]['lines'], ...$this->lines];
        return 'Rapport des combattants enregistré.';
    }

    /** Expérience, blessures et mort d'un participant. Retourne ses ennemis mis Hors de Combat. */
    private function fighterReport(array &$gang, string $uid, array $r, bool $heldField): int
    {
        $xpRules = $this->repo->rules()['xp']['battle'];
        $fighter = &$gang['fighters'][$this->indexOf($gang, ['uid' => $uid])];
        $si = NecromundaGang::int($r['si'] ?? 0, 0, 30);
        $ooa = NecromundaGang::int($r['ooa'] ?? 0, 0, 30);
        $elite = NecromundaGang::int($r['elite'] ?? 0, 0, $ooa);
        $xp = $xpRules === null ? NecromundaGang::int($r['bonus'] ?? 0, 0, 20) : $xpRules['participation'] + $si * $xpRules['serious_injury'] + $ooa * $xpRules['out_of_action']
            + $elite * $xpRules['elite_bonus'] + NecromundaGang::int($r['assist'] ?? 0, 0, 20) * $xpRules['assist']
            + (!empty($r['objective']) ? $xpRules['objective'] : 0) + NecromundaGang::int($r['bonus'] ?? 0, 0, 20);
        $fighter['xp'] += $xp;
        $fighter['battles']++;
        $fighter['kills'] += $ooa;
        if (NecromundaGang::is($fighter, 'Spyrer')) {
            $fighter['kill_count'] += $ooa;
        }
        $this->lines[] = "{$fighter['name']} : +{$xp} XP" . ($ooa > 0 ? " ({$ooa} Hors de Combat)" : '') . '.';

        $fate = (string)($r['fate'] ?? 'ok');
        if ($fate === 'si') {
            $roll = $this->roll($r['succumb'] ?? null, 6);
            if ($roll > 2) {
                $this->lines[] = "{$fighter['name']} survit à ses blessures ({$roll}).";
                return $ooa;
            }
            $this->lines[] = "{$fighter['name']} succombe à ses blessures ({$roll}).";
            $fate = 'ooa';
        }
        if ($fate === 'ooa') {
            $d66 = isset($r['injury']) && $r['injury'] !== '' ? (int)$r['injury'] : $this->d66();
            $this->injure($gang, $uid, $d66, $r, $heldField);
        }
        return $ooa;
    }

    private function injure(array &$gang, string $uid, int $d66, array $r, bool $heldField, bool $nested = false): void
    {
        $fighter = &$gang['fighters'][$this->indexOf($gang, ['uid' => $uid])];
        $table = $this->typeTable($gang, $fighter);
        $injury = $this->lookup($this->repo->rules()['injuries'][$table], $d66);
        $name = $fighter['name'];
        $this->lines[] = "{$name} : {$d66}, {$injury['name']} ({$injury['fr']}).";

        if (!empty($injury['multiple'])) {
            for ($i = $this->roll($r['d3'] ?? null, 3); $i > 0; $i--) {
                do {
                    $again = $this->d66();
                } while ($again >= 65);
                $this->injure($gang, $uid, $again, $r, $heldField, true);
            }
            return;
        }
        if (!empty($injury['xp_d3'])) {
            $gain = $this->roll($nested ? null : ($r['d3'] ?? null), 3);
            $fighter['xp'] += $gain;
            $this->lines[] = "{$name} : +{$gain} XP.";
        }
        if (!empty($injury['mark'])) {
            $this->markInjury($gang, $fighter, $injury);
        }
        if (!empty($injury['recovery'])) {
            $fighter['status'] = 'recovery';
        }
        if (!empty($injury['repair'])) {
            foreach ($fighter['injuries'] as $i => $old) {
                if ($old['delta'] < 0) {
                    $this->heal($fighter, $i);
                    $this->lines[] = "{$name} : {$old['fr']} réparé.";
                    break;
                }
            }
        }
        if (!empty($injury['critical'])) {
            $fighter['status'] = 'critical';
        }
        if (!empty($injury['captured'])) {
            $escape = $this->roll($r['escape'] ?? null, 6);
            if ($escape === 1) {
                $this->discard($gang, $uid, 'Exécuté en captivité', true);
            } elseif ($escape <= 4) {
                $fighter['status'] = 'captured';
                $fighter['ransom'] = 10 * $this->roll($r['ransom'] ?? null, 6);
                $this->lines[] = "{$name} : rançon de {$fighter['ransom']} crédits à payer pendant l'après-cycle ({$escape}).";
            } else {
                $fighter['status'] = 'recovery';
                $this->lines[] = "{$name} s'évade et part en convalescence ({$escape}).";
            }
        }
        if (!empty($injury['dead'])) {
            $this->discard($gang, $uid, $injury['name'], $heldField || $this->repo->manual());
        }
    }

    private function markInjury(array $gang, array &$fighter, array $injury): void
    {
        if (isset($injury['mods'])) {
            // Séquelle de 2017 : elle peut toucher deux caractéristiques, notées et soignées séparément.
            foreach ($injury['mods'] as $stat => $delta) {
                $label = $this->repo->rules()['stat_labels'][$stat];
                $this->markInjury($gang, $fighter, ['id' => $injury['id'], 'fr' => "{$injury['name']} : {$delta} {$label}", 'stat' => $stat, 'delta' => $delta]);
            }
            return;
        }
        $stat = $injury['stat'] ?? '';
        $delta = (int)($injury['delta'] ?? 0);
        if ($stat !== '') {
            if ($this->gangs->canShift($gang, $fighter, $stat, $delta)) {
                $fighter['mods'][$stat] = ($fighter['mods'][$stat] ?? 0) + $delta;
            } else {
                $delta = 0;
                $this->lines[] = "{$fighter['name']} : {$this->repo->rules()['stat_labels'][$stat]} est déjà à sa limite.";
            }
        }
        $fighter['glitches'] += (int)($injury['glitch'] ?? 0);
        $fighter['injuries'][] = ['id' => $injury['id'], 'fr' => $injury['fr'], 'stat' => $stat, 'delta' => $delta, 'cycle' => $gang['cycle']];
    }

    /** Actions d'après-cycle, revenus, Doc et rançons ; ouvre ensuite les achats et les avancées. */
    private function cycle(array &$gang, array $p): string
    {
        if (in_array($gang['phase'], ['creation', 'ended'], true)) {
            throw new RuntimeException('Aucune campagne en cours.', 400);
        }
        if ($gang['market'] !== null) {
            throw new RuntimeException("L'après-cycle est déjà ouvert.", 400);
        }
        $this->checkpoint($gang, "Après-cycle {$gang['cycle']}");
        $rules = $this->repo->rules()['campaign'];
        if ($gang['gang_id'] === 'spyre_hunting' && ($p['rested'] ?? '') !== '') {
            $rested = &$gang['fighters'][$this->indexOf($gang, ['uid' => $p['rested']])];
            if ($rested['status'] === 'recovery' && NecromundaGang::is($rested, 'Spyrer')) {
                $rested['status'] = 'active';
                $this->lines[] = "{$rested['name']} se rétablit au camp de base.";
            }
            unset($rested);
        }

        $market = ['tp' => 0, 'trading' => false, 'grant' => $gang['phase'] === 'downtime' ? $rules['downtime_grant'] : 0, 'discounts' => []];
        $income = 0;
        $deferred = [];
        $done = [];
        $targets = [];
        $workers = 0;
        $workMax = $rules['work_max'] + ($gang['gang_id'] === 'house_orlock' ? 1 : 0);
        foreach (NecromundaGang::list($p['actions'] ?? []) as $act) {
            $action = (string)($act['action'] ?? '');
            if ($action === '' || $action === 'none') {
                continue;
            }
            $index = $this->indexOf($gang, $act);
            $fighter = &$gang['fighters'][$index];
            if (isset($done[$fighter['uid']])) {
                throw new RuntimeException("{$fighter['name']} ne peut faire qu'une action.", 400);
            }
            $done[$fighter['uid']] = true;
            $this->checkAction($gang, $fighter, $action);
            switch ($action) {
                case 'train':
                    $gain = $this->repo->rules()['xp']['train'];
                    $fighter['xp'] += $gain;
                    $this->lines[] = "{$fighter['name']} s'entraîne : +{$gain} XP.";
                    break;
                case 'work':
                case 'terrorise':
                    if (++$workers > ($action === 'work' ? $workMax : $rules['work_max'])) {
                        throw new RuntimeException('Trop de combattants exploitent un territoire.', 400);
                    }
                    $income += $action === 'work' ? $rules['work_income'] : $rules['terrorise_income'];
                    break;
                case 'trading':
                    $tp = NecromundaGang::is($fighter, 'Leader') ? 2 : 1;
                    if ($gang['gang_id'] === 'outcast' && $gang['settings']['affiliation'] === 'clanless' && !$market['trading']) {
                        $tp++;
                    }
                    $market['tp'] += $tp;
                    $market['trading'] = true;
                    $this->lines[] = "{$fighter['name']} visite le Comptoir : +{$tp} TP.";
                    break;
                case 'tactics':
                    $tactic = $this->lookup($this->repo->rules()['tactics'], $this->d66())['name'];
                    $gang['tactics'][] = $tactic;
                    $this->lines[] = "{$fighter['name']} met au point une tactique : {$tactic}.";
                    break;
                case 'evolution':
                    if ($fighter['kill_count'] < 4) {
                        throw new RuntimeException("{$fighter['name']} : il faut 4 victimes au compteur.", 400);
                    }
                    $fighter['kill_count'] -= 4;
                    if (!empty($act['clear'])) {
                        $this->clearGlitches($fighter);
                    } else {
                        $fighter['notes'] = trim($fighter['notes'] . "\nCycle {$gang['cycle']} : +1 palier d'augmentation.");
                        $this->lines[] = "{$fighter['name']} améliore sa combinaison (+1 palier, à préciser dans ses notes).";
                    }
                    break;
                case 'other':
                    $this->lines[] = "{$fighter['name']} : " . (NecromundaGang::text($act['note'] ?? '', 200) ?: 'action spéciale') . '.';
                    break;
                default: // medical, bionics, chop_shop, maintenance : payés après les revenus
                    $target = $action === 'medical' || $action === 'bionics' ? (string)($act['target'] ?? '') : $fighter['uid'];
                    if ($target === '' || ($target === $fighter['uid'] && in_array($action, ['medical', 'bionics'], true))) {
                        throw new RuntimeException("{$fighter['name']} : choisissez un autre combattant à soigner.", 400);
                    }
                    if (isset($targets[$target])) {
                        throw new RuntimeException('Un combattant ne peut être soigné que par une seule action.', 400);
                    }
                    $targets[$target] = $action;
                    $deferred[] = ['action' => $action, 'target' => $target] + $act;
            }
            unset($fighter);
        }
        foreach ($targets as $target => $action) {
            if ($action === 'bionics' && isset($done[$target])) {
                throw new RuntimeException('Un combattant qui reçoit une bionique ne peut pas agir pendant cet après-cycle.', 400);
            }
        }
        if ($income > 0) {
            $this->lines[] = "Exploitation des territoires ({$workers}) : +{$income} crédits.";
        }
        foreach ($gang['fighters'] as $fighter) {
            if ($fighter['status'] === 'active' && in_array('Connected', $this->gangs->skillsOf($gang, $fighter), true) && !NecromundaGang::is($fighter, 'Spyrer')) {
                $market['tp']++;
                $market['trading'] = true;
                $this->lines[] = "{$fighter['name']} (Connected) : +1 TP.";
            }
        }

        // Revenus
        $income += $this->boons($gang, $market, is_array($p['boons'] ?? null) ? $p['boons'] : [], is_array($p['incomes'] ?? null) ? $p['incomes'] : []);
        $reputation = $this->gangs->reputation($gang);
        $repIncome = $rules['reputation_income'] * $reputation;
        $income += $repIncome;
        if ($repIncome > 0) {
            $this->lines[] = "Réputation {$reputation} : +{$repIncome} crédits.";
        }
        $gang['credits'] += $income;

        // Mise à jour du gang : Doc, bioniques, garage, rançons
        foreach ($deferred as $act) {
            $this->treat($gang, $act);
        }
        if ($this->repo->manual()) {
            $this->manualCare($gang, is_array($p['care'] ?? null) ? $p['care'] : []);
        }
        $paid = is_array($p['ransoms'] ?? null) ? $p['ransoms'] : [];
        foreach ($gang['fighters'] as $fighter) {
            if ($this->repo->manual()) {
                break;
            }
            if ($fighter['status'] === 'captured') {
                $index = $this->indexOf($gang, $fighter);
                if (!empty($paid[$fighter['uid']])) {
                    $this->pay($gang, $fighter['ransom'], false);
                    $gang['fighters'][$index]['status'] = 'recovery';
                    $gang['fighters'][$index]['ransom'] = 0;
                    $this->lines[] = "{$fighter['name']} libéré contre {$fighter['ransom']} crédits.";
                } else {
                    $this->discard($gang, $fighter['uid'], 'Rançon impayée', true);
                }
            } elseif ($fighter['status'] === 'critical' && !$this->isVehicle($gang, $fighter)) {
                $this->discard($gang, $fighter['uid'], 'État critique non soigné', true);
            }
        }
        $gang['market'] = $market;
        if ($market['grant'] > 0) {
            $this->lines[] = "Trêve : {$market['grant']} crédits à dépenser maintenant (recrues et liste du gang).";
        }
        $this->log($gang, 'cycle', "Après-cycle {$gang['cycle']}", '');
        return "Après-cycle ouvert : résolvez les avancées et faites vos achats.";
    }

    /** Doc et rançons d'une édition sans barème : le joueur donne l'issue et le prix payé. */
    private function manualCare(array &$gang, array $care): void
    {
        foreach (array_column($gang['fighters'], 'status', 'uid') as $uid => $status) {
            if (!in_array($status, ['critical', 'captured'], true)) {
                continue;
            }
            $choice = is_array($care[$uid] ?? null) ? $care[$uid] : [];
            $saved = $choice['fate'] ?? ($status === 'captured' ? 'wait' : '');
            if (!in_array($saved, ['saved', 'lost', 'wait'], true) || ($saved === 'wait' && $status === 'critical')) {
                throw new RuntimeException('Indiquez ce que devient chaque combattant en état critique.', 400);
            }
            $fighter = &$gang['fighters'][$this->indexOf($gang, ['uid' => (string)$uid])];
            if ($saved === 'wait' && $status === 'captured') {
                $this->lines[] = "{$fighter['name']} reste captif.";
            } elseif ($saved === 'saved') {
                $cost = NecromundaGang::int($choice['cost'] ?? 0, 0, 5000);
                $this->pay($gang, $cost, false);
                $fighter['status'] = 'recovery';
                $this->lines[] = $fighter['name'] . ($status === 'critical' ? ' est sauvé par le Doc' : ' est libéré') . " ({$cost} crédits).";
            } else {
                $this->discard($gang, (string)$uid, $status === 'critical' ? 'État critique non soigné' : 'Mort en captivité', true);
            }
            unset($fighter);
        }
    }

    private function checkAction(array $gang, array $fighter, string $action): void
    {
        if ($action === 'chop_shop') {
            if (!$this->isVehicle($gang, $fighter)) {
                throw new RuntimeException('Le garage est réservé aux véhicules.', 400);
            }
            return; // Un véhicule endommagé peut être conduit au garage.
        }
        if ($fighter['status'] !== 'active') {
            throw new RuntimeException("{$fighter['name']} n'est pas en état d'agir.", 400);
        }
        if (!in_array($action, $this->gangs->actionsFor($gang, $fighter), true)) {
            throw new RuntimeException("{$fighter['name']} ne peut pas faire cette action.", 400);
        }
    }

    /** @param array<string, mixed> $given revenu obtenu par le joueur, par territoire (vide : le serveur lance les dés) */
    private function boons(array &$gang, array &$market, array $choices, array $given): int
    {
        $total = 0;
        $spyrers = $gang['gang_id'] === 'spyre_hunting';
        foreach ($gang['territories'] as $held) {
            $territory = $this->repo->territory($held['id']);
            if (!$spyrers && ($territory['tp'] ?? 0) > 0) {
                $market['tp'] += $territory['tp'];
                $market['trading'] = true;
                $this->lines[] = "{$territory['name']} : +{$territory['tp']} TP.";
            }
            if (!$spyrers && ($choices[$held['uid']] ?? '') === 'alt' && isset($territory['alt'])) {
                if ($territory['alt_type'] === 'items') {
                    for ($i = 0; $i < $territory['alt_value']; $i++) {
                        $gang['stash'][] = ['uid' => NecromundaGang::uid('i'), 'id' => $territory['alt_item'], 'list' => 'trading_post', 'upgrades' => [], 'fresh' => false];
                    }
                } else {
                    $market['discounts'][] = ['kind' => $territory['alt_type'] === 'hanger_on' ? 'hanger_on' : 'ganger', 'recruit' => $territory['recruit'] ?? '', 'value' => $territory['alt_value']];
                }
                $this->lines[] = "{$territory['name']} : {$territory['alt']}.";
                continue;
            }
            $income = $spyrers ? 15 : $this->territoryIncome($territory['income'], $given[$held['uid']] ?? '');
            $total += $income;
            $this->lines[] = "{$territory['name']} : +{$income} crédits.";
        }
        return $total;
    }

    /** Revenu fixe, ou formule de dés comme « 2D6x5 ». Un texte libre ne rapporte que ce que le joueur saisit. */
    private function territoryIncome(int|string $formula, mixed $given): int
    {
        if (is_numeric($formula)) {
            return (int)$formula;
        }
        if (is_numeric($given)) {
            return NecromundaGang::int($given, 0, 5000);
        }
        if (preg_match('/^(\d?)D(\d{1,2})(?:\s*[x×]\s*(\d{1,3}))?$/iu', $formula, $m) !== 1 || (int)$m[2] < 1) {
            return 0;
        }
        $sum = 0;
        for ($i = (int)($m[1] ?: 1); $i > 0; $i--) {
            $sum += $this->d((int)$m[2]);
        }
        return $sum * (int)($m[3] ?? 1);
    }

    private function treat(array &$gang, array $act): void
    {
        $rules = $this->repo->rules()['campaign'];
        $uid = $act['target'];
        $fighter = &$gang['fighters'][$this->indexOf($gang, ['uid' => $uid])];
        switch ($act['action']) {
            case 'medical':
                if ($fighter['status'] !== 'critical' || $this->isVehicle($gang, $fighter)) {
                    throw new RuntimeException("{$fighter['name']} n'est pas dans un état critique.", 400);
                }
                $extra = NecromundaGang::int($act['extra'] ?? 0, 0, 5);
                $this->pay($gang, $rules['doc_cost'] + $extra * $rules['doc_bonus_cost'], false);
                $roll = $this->roll($act['roll'] ?? null, 6);
                $total = $roll + $extra;
                if ($total <= 1) {
                    $this->lines[] = "Doc : complications ({$roll}).";
                    $this->discard($gang, $uid, 'Mort sur la table du Doc', true);
                } elseif ($total <= 3) {
                    $second = $this->roll($act['roll2'] ?? null, 6);
                    $this->lines[] = "Doc : {$fighter['name']} est stabilisé ({$total}).";
                    $fighter['status'] = 'recovery';
                    $this->injure($gang, $uid, 50 + $second, [], true);
                } else {
                    $fighter['status'] = 'recovery';
                    $this->lines[] = "Doc : {$fighter['name']} se rétablit complètement ({$total}).";
                }
                break;
            case 'maintenance':
                $this->pay($gang, $rules['suit_maintenance_cost'], false);
                $this->clearGlitches($fighter);
                break;
            default: // bionics et chop_shop
                $picked = array_unique(array_map('intval', is_array($act['injuries'] ?? null) ? $act['injuries'] : []));
                rsort($picked);
                $critical = $act['action'] === 'chop_shop' && $fighter['status'] === 'critical' && !empty($act['critical']);
                if ($picked === [] && !$critical) {
                    throw new RuntimeException("{$fighter['name']} : choisissez au moins une séquelle à traiter.", 400);
                }
                $price = $rules[$act['action'] === 'bionics' ? 'bionics_cost' : 'chop_shop_cost'];
                foreach ($picked as $i) {
                    if (!isset($fighter['injuries'][$i])) {
                        throw new RuntimeException('Séquelle introuvable.', 400);
                    }
                    $this->pay($gang, $price, false);
                    $this->lines[] = "{$fighter['name']} : {$fighter['injuries'][$i]['fr']} supprimé ({$price} crédits).";
                    $this->heal($fighter, $i);
                }
                if ($critical) {
                    $this->pay($gang, $price, false);
                    $fighter['status'] = 'active';
                    $this->lines[] = "{$fighter['name']} : dégâts critiques réparés ({$price} crédits).";
                }
        }
    }

    private function closeCycle(array &$gang): string
    {
        if ($gang['market'] === null) {
            throw new RuntimeException("Ouvrez d'abord l'après-cycle.", 400);
        }
        $this->checkpoint($gang, "Clôture du cycle {$gang['cycle']}");
        foreach ($gang['fighters'] as &$fighter) {
            $fighter['status'] = $fighter['status'] === 'recovery' ? 'active' : $fighter['status'];
        }
        unset($fighter);
        $this->clearFresh($gang);
        $closed = $gang['cycle'];
        $gang['market'] = null;
        $gang['cycle']++;
        $occupation = $gang['settings']['occupation_cycles'];
        $total = $this->gangs->totalCycles($gang);
        $gang['phase'] = match (true) {
            $gang['cycle'] <= $occupation => 'occupation',
            $total === $occupation => 'ended',
            $gang['cycle'] === $occupation + 1 => 'downtime',
            $gang['cycle'] <= $total => 'takeover',
            default => 'ended',
        };
        if ($gang['phase'] === 'ended') {
            $gang['cycle'] = $closed;
            $this->lines[] = 'Fin de campagne : comparez vos totaux avec les autres joueurs pour attribuer les Triomphes.';
        } else {
            $this->lines[] = 'Convalescences terminées, le cycle ' . $gang['cycle'] . ' commence (' . $this->repo->rules()['campaign']['phases'][$gang['phase']]['name'] . ').';
        }
        $this->log($gang, 'close', "Fin du cycle {$closed}", '');
        return $gang['phase'] === 'ended' ? 'La campagne est terminée.' : "Cycle {$gang['cycle']} commencé.";
    }

    /** Le groupe s'arrête avant le dernier cycle prévu. */
    private function endCampaign(array &$gang): string
    {
        if (in_array($gang['phase'], ['creation', 'ended'], true)) {
            throw new RuntimeException('Aucune campagne en cours.', 400);
        }
        $this->checkpoint($gang, 'Fin de campagne');
        foreach ($gang['fighters'] as &$fighter) {
            $fighter['status'] = $fighter['status'] === 'recovery' ? 'active' : $fighter['status'];
        }
        unset($fighter);
        $gang['market'] = null;
        $gang['phase'] = 'ended';
        $this->lines[] = "Campagne arrêtée au cycle {$gang['cycle']}.";
        $this->log($gang, 'close', 'Fin de campagne', '');
        return 'La campagne est terminée.';
    }

    // ------------------------------------------------------------------ Progression

    private function advance(array &$gang, array $p): string
    {
        if ($gang['market'] === null && !$gang['settings']['free_edit']) {
            throw new RuntimeException("Les avancées se résolvent pendant l'après-cycle.", 400);
        }
        $rules = $this->repo->rules();
        $fighter = &$gang['fighters'][$this->indexOf($gang, $p)];
        if ($this->repo->manual()) {
            return $this->manualAdvance($gang, $fighter, $p);
        }
        $pending = $this->gangs->pending($fighter);
        if ($pending === null) {
            throw new RuntimeException("{$fighter['name']} n'a pas d'avancée en attente.", 400);
        }
        $optional = !empty($this->gangs->typeOf($gang, $fighter)['promotion_optional']);
        if ($pending['kind'] === 'promotion' && !($optional && !empty($p['decline']))) {
            $spec = (string)($p['specialization'] ?? '');
            if (!in_array($spec, array_column($rules['specializations'], 'id'), true)) {
                throw new RuntimeException('Choisissez la spécialisation du nouveau Ganger.', 400);
            }
            $fighter['subtypes'] = array_values(array_unique(array_merge(array_diff($fighter['subtypes'], ['Prospect']), ['Ganger', 'Specialist'])));
            $fighter['specialization'] = $spec;
            $fighter['value_add'] += $rules['xp']['prospect_promotion_cost'];
            $fighter['rank']++;
            if ($optional) {
                $fighter['melee_only'] = true;
                foreach ($fighter['equipment'] as $i => $owned) {
                    if ($this->gangs->equipProblem($gang, $fighter, $this->repo->item($owned['id'], $owned['list'])) !== null) {
                        $gang['stash'][] = $owned;
                        unset($fighter['equipment'][$i]);
                    }
                }
                $fighter['equipment'] = array_values($fighter['equipment']);
            }
            return "{$fighter['name']} devient Ganger spécialiste !";
        }

        $roll = isset($p['roll']) && $p['roll'] !== '' ? (int)$p['roll'] : 0;
        if ($roll < 2 || $roll > 12) {
            throw new RuntimeException('Indiquez le résultat des 2D6 (2 à 12).', 400);
        }
        $choice = null;
        $possible = false;
        $open = $this->gangs->advanceChoices($gang, $fighter);
        foreach ($rules['advancements'] as $adv) {
            $possible = $possible || ($adv['min'] <= $roll && isset($open[$adv['id']]));
            $choice = $adv['id'] === ($p['choice'] ?? '') ? $adv : $choice;
        }
        if ($choice === null) {
            throw new RuntimeException('Choisissez une avancée.', 400);
        }
        if ($possible && $choice['min'] > $roll) {
            throw new RuntimeException("Un {$roll} ne permet pas cette avancée.", 400);
        }
        if (!isset($open[$choice['id']])) {
            throw new RuntimeException('Cette avancée dépasse le maximum ou ne propose aucune compétence.', 400);
        }
        if (isset($choice['stat'])) {
            $fighter['mods'][$choice['stat']] = ($fighter['mods'][$choice['stat']] ?? 0) + 1;
            $label = $choice['label'];
        } else {
            $label = $this->learn($fighter, $choice, $open[$choice['id']], $p);
        }
        $fighter['value_add'] += $choice['cost'];
        $fighter['rank']++;
        $message = "{$fighter['name']} : {$label} (+{$choice['cost']} crédits de valeur).";
        if ($pending['threshold'] === $rules['xp']['champion_promotion'] && NecromundaGang::is($fighter, 'Ganger')) {
            $fighter['subtypes'] = array_values(array_unique(array_merge(array_diff($fighter['subtypes'], ['Ganger']), ['Champion'])));
            $message .= ' Il est promu Champion !';
        }
        return $message;
    }

    /** Progression d'une édition sans barème : le joueur donne le coût en XP et la hausse de valeur. */
    private function manualAdvance(array $gang, array &$fighter, array $p): string
    {
        $labels = $this->repo->rules()['stat_labels'];
        $stat = (string)($p['stat'] ?? '');
        $skill = NecromundaGang::text($p['label'] ?? '', 80);
        $xp = NecromundaGang::int($p['xp'] ?? 0, 0, 500);
        $value = NecromundaGang::int($p['value'] ?? 0, 0, 1000);
        if ($xp > $fighter['xp']) {
            throw new RuntimeException("{$fighter['name']} n'a que {$fighter['xp']} XP à dépenser.", 400);
        }
        if (!isset($labels[$stat]) && $skill === '') {
            throw new RuntimeException('Choisissez une caractéristique ou nommez la compétence apprise.', 400);
        }
        $gained = [];
        if (isset($labels[$stat])) {
            if (!$this->gangs->canShift($gang, $fighter, $stat, 1)) {
                throw new RuntimeException("{$labels[$stat]} est déjà à sa limite.", 400);
            }
            $fighter['mods'][$stat] = ($fighter['mods'][$stat] ?? 0) + 1;
            $gained[] = "{$labels[$stat]} améliorée";
        }
        if ($skill !== '') {
            $text = $fighter['skills_text'] === '' ? $skill : "{$fighter['skills_text']}, {$skill}";
            if (mb_strlen($text, 'UTF-8') > 400) {
                throw new RuntimeException('La liste de compétences est pleine : raccourcissez-la dans « Modifier ».', 400);
            }
            $fighter['skills_text'] = $text;
            $gained[] = $skill;
        }
        $fighter['xp'] -= $xp;
        $fighter['value_add'] += $value;
        return "{$fighter['name']} : " . implode(', ', $gained) . " (-{$xp} XP, +{$value} crédits de valeur).";
    }

    /** @param array<string, string[]> $choices compétences disponibles par liste */
    private function learn(array &$fighter, array $choice, array $choices, array $p): string
    {
        $skill = (string)($p['skill'] ?? '');
        if ($skill === '' && !empty($choice['random'])) {
            $set = $choices[$p['set'] ?? ''] ?? throw new RuntimeException('Choisissez la liste de compétences à tirer.', 400);
            $skill = $set[random_int(0, count($set) - 1)];
        }
        if (!in_array($skill, array_merge(...array_values($choices)), true)) {
            throw new RuntimeException('Choisissez une compétence disponible.', 400);
        }
        $fighter['skills'][] = $skill;
        return "apprend {$skill}";
    }

    private function promoteLeader(array &$gang, array $p): string
    {
        foreach ($gang['fighters'] as $fighter) {
            if (NecromundaGang::is($fighter, 'Leader')) {
                throw new RuntimeException('Le gang a déjà un chef.', 400);
            }
        }
        $fighter = &$gang['fighters'][$this->indexOf($gang, $p)];
        if (!in_array($fighter['uid'], $this->gangs->leaderCandidates($gang), true)) {
            throw new RuntimeException('Un autre combattant est prioritaire pour devenir chef.', 400);
        }
        $this->crown($gang, $fighter);
        $this->lines[] = "{$fighter['name']} prend la tête du gang.";
        $this->log($gang, 'leader', 'Nouveau chef', '');
        return "{$fighter['name']} est le nouveau chef.";
    }

    private function crown(array $gang, array &$fighter): void
    {
        $fighter['subtypes'] = array_values(array_unique(array_merge(
            array_diff($fighter['subtypes'], ['Loner', 'Champion', 'Ganger', 'Prospect']),
            ['Leader']
        )));
        foreach ($this->repo->gang($gang['gang_id'])['fighters'] as $type) {
            $path = $gang['gang_id'] !== 'house_cawdor' || in_array(ucfirst($gang['settings']['path']), $type['subtypes'], true);
            if ($path && in_array('Leader', $type['subtypes'], true)) {
                $fighter['role_type_id'] = $type['id'];
                break;
            }
        }
    }

    /** Correction manuelle (arbitre, objet spécial, erreur de saisie), toujours notée dans l'historique. */
    private function adjust(array &$gang, array $p): string
    {
        if ($gang['phase'] === 'creation') {
            throw new RuntimeException('Les ajustements servent pendant la campagne.', 400);
        }
        $reason = NecromundaGang::text($p['reason'] ?? '', 160);
        foreach (['credits' => 0, 'reputation' => $this->gangs->minReputation()] as $key => $min) {
            $delta = NecromundaGang::int($p[$key] ?? 0, -10000, 10000);
            if ($delta !== 0) {
                $gang[$key] = max($min, $gang[$key] + $delta);
                $this->lines[] = ($key === 'credits' ? 'Crédits ' : 'Réputation ') . sprintf('%+d', $delta) . '.';
            }
        }
        if (($p['add_territory'] ?? '') !== '') {
            $territory = $this->territoryFrom((string)$p['add_territory']);
            $gang['territories'][] = ['uid' => NecromundaGang::uid('t'), 'id' => $territory['id']];
            $this->lines[] = "Territoire ajouté : {$territory['name']}.";
        }
        if (trim((string)($p['territory_name'] ?? '')) !== '') {
            $territory = $this->territoryFrom(NecromundaRepository::freeTerritoryId((string)$p['territory_name'], (string)($p['territory_income'] ?? '')));
            $gang['territories'][] = ['uid' => NecromundaGang::uid('t'), 'id' => $territory['id']];
            $this->lines[] = "Territoire ajouté : {$territory['name']}.";
        }
        if (($p['remove_territory'] ?? '') !== '') {
            $held = array_column($gang['territories'], 'id', 'uid');
            $this->loseTerritory($gang, $this->repo->territory($held[$p['remove_territory']] ?? '') ?? throw new RuntimeException('Territoire introuvable.', 404));
        }
        if (($p['use_tactic'] ?? '') !== '') {
            $i = array_search($p['use_tactic'], $gang['tactics'], true);
            if ($i !== false) {
                array_splice($gang['tactics'], (int)$i, 1);
                $this->lines[] = "Tactique retirée : {$p['use_tactic']}.";
            }
        }
        if (($p['uid'] ?? '') !== '') {
            $fighter = &$gang['fighters'][$this->indexOf($gang, $p)];
            $xp = NecromundaGang::int($p['xp'] ?? 0, -500, 500);
            if ($xp !== 0) {
                $fighter['xp'] = max(0, $fighter['xp'] + $xp);
                $this->lines[] = "{$fighter['name']} : " . sprintf('%+d', $xp) . ' XP.';
            }
            if (in_array($p['status'] ?? '', NecromundaGang::STATUSES, true) && $p['status'] !== $fighter['status']) {
                $fighter['status'] = $p['status'];
                $this->lines[] = "{$fighter['name']} : état modifié.";
            }
        }
        if ($this->lines === []) {
            throw new RuntimeException('Aucun changement demandé.', 400);
        }
        $this->log($gang, 'adjust', 'Ajustement' . ($reason !== '' ? " : {$reason}" : ''), '');
        return 'Ajustement enregistré.';
    }

    private function undo(array &$gang): string
    {
        if ($gang['checkpoint'] === null) {
            throw new RuntimeException('Aucune étape à annuler.', 400);
        }
        $label = $gang['checkpoint']['label'];
        $gang = ['id' => $gang['id'], 'is_public' => $gang['is_public']] + $gang['checkpoint']['gang'];
        return "Étape annulée : {$label}.";
    }

    // ------------------------------------------------------------------ Campagne suivante

    /**
     * Passe à la campagne suivante en archivant celle qui s'achève.
     * « enduring » : règle officielle, le gang est refondé et reprend ses anciens au prix fort.
     * « keep » : règle maison, combattants, réserve et crédits restent en place.
     */
    private function newCampaign(array &$gang, array $p): string
    {
        if ($gang['phase'] !== 'ended') {
            throw new RuntimeException('Terminez d\'abord la campagne en cours.', 400);
        }
        $rules = $this->repo->rules();
        // Les bonus de Triomphe sont une règle de 2026.
        $bonus = $this->repo->manual() ? '' : (string)($p['bonus'] ?? '');
        $known = array_column($rules['triumphs'], 'name', 'id');
        if ($bonus !== '' && !isset($known[$bonus])) {
            throw new RuntimeException('Triomphe inconnu.', 400);
        }
        $won = array_values(array_unique(array_intersect([...NecromundaGang::list($p['triumphs'] ?? [], false), $bonus], array_keys($known))));
        $keep = ($p['mode'] ?? '') === 'keep';
        $evaluation = $this->gangs->evaluate($gang);
        // Le reste se corrige en recrutant, ce qui n'est possible qu'une fois la campagne suivante ouverte.
        if ($keep && count(array_filter($gang['fighters'], static fn(array $f): bool => NecromundaGang::is($f, 'Leader'))) !== 1) {
            throw new RuntimeException('Le gang doit avoir un chef avant de continuer.', 400);
        }
        $this->checkpoint($gang, 'Passage à une nouvelle campagne');

        $name = $gang['settings']['campaign_name'] ?: 'Campagne ' . (count($gang['chapters']) + 1);
        $gang['chapters'][] = [
            'name' => $name, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'cycles' => $gang['cycle'], 'triumphs' => $won,
            'territories' => count($gang['territories']), 'reputation' => $evaluation['reputation'],
            'wealth' => $evaluation['wealth'], 'rating' => $evaluation['rating'],
        ] + $gang['totals'];
        $this->lines[] = $won === [] ? 'Aucun Triomphe.' : 'Triomphes : ' . implode(', ', array_map(static fn(string $id): string => $known[$id], $won)) . '.';
        $this->log($gang, 'chapter', "Fin de « {$name} »", '');
        foreach ($gang['log'] as &$entry) {
            // L'arbitre de l'ancienne campagne n'a plus la main sur ces batailles.
            unset($entry['ref'], $entry['reported']);
        }
        unset($entry);
        $this->stampMemorial($gang, $name);

        $start = $rules['next_campaign'];
        $gang['carry'] = ['triumph' => $bonus, 'xp' => $bonus === 'slaughterer' ? $start['xp'] : 0];
        $gang['reputation'] = $rules['creation']['reputation'] + ($bonus === 'warmonger' ? $start['reputation'] : 0);
        $gang['totals'] = [];
        $gang['tactics'] = [];
        $gang['territories'] = [];
        $gang['settings']['campaign_name'] = '';
        foreach ($gang['fighters'] as &$fighter) {
            $fighter = ['status' => 'active', 'ransom' => 0, 'veteran' => true] + $fighter;
        }
        unset($fighter);
        $extra = $bonus === 'creditor' ? $start['credits'] : 0;
        $this->lines = $bonus === '' ? [] : ["Bonus {$known[$bonus]} retenu pour cette campagne."];
        if ($keep) {
            $this->lines[] = 'Combattants, réserve et crédits conservés.';
            $this->openCampaign($gang, $p, $gang['credits'] + $extra);
            return 'La nouvelle campagne commence !';
        }

        $gang['phase'] = 'creation';
        $gang['cycle'] = 1;
        $gang['credits'] = 0;
        $gang['stash'] = [];
        $gang['settings']['budget'] = $rules['creation']['budget'] + $extra;
        $gone = [];
        foreach ($gang['fighters'] as $fighter) {
            if (NecromundaGang::is($fighter, 'Leader')) {
                $gone[] = $fighter['uid'];
                $this->remember($gang, $fighter, 'Se retire, son histoire est écrite', $name);
                $this->lines[] = "{$fighter['name']} se retire. Un vétéran doit prendre sa place.";
            }
        }
        // Un animal suit son propriétaire ; sans propriétaire présent, il ne peut pas être repris.
        $staying = array_diff(array_column($gang['fighters'], 'uid'), $gone);
        $gang['veterans'] = array_values(array_filter($gang['fighters'], static fn(array $f): bool =>
            in_array($f['uid'], $staying, true)
            && (NecromundaGang::is($f, 'Pet') ? in_array($f['owner'], $staying, true) : true)));
        $gang['fighters'] = [];
        return 'Le gang se refonde : reprenez ses vétérans.';
    }

    /** Reprend un vétéran à sa valeur, avec son équipement, ses compétences, son XP et ses séquelles. */
    private function rehire(array &$gang, array $p): string
    {
        if (!NecromundaGang::refounding($gang)) {
            throw new RuntimeException('Les vétérans se reprennent pendant la refondation du gang.', 400);
        }
        $uid = (string)($p['uid'] ?? '');
        $asLeader = !empty($p['leader']);
        if ($asLeader && !in_array($uid, $this->gangs->heirs($gang), true)) {
            throw new RuntimeException('Un autre combattant est prioritaire pour devenir chef.', 400);
        }
        $present = array_column($gang['fighters'], 'uid');
        if (!in_array($uid, $present, true)) {
            $veteran = $gang['veterans'][$this->indexOf(['fighters' => $gang['veterans']], ['uid' => $uid])];
            if ($veteran['owner'] !== null) {
                throw new RuntimeException('Un animal revient avec son propriétaire.', 400);
            }
            $gang['fighters'][] = $veteran;
            foreach ($gang['veterans'] as $other) {
                if ($other['owner'] === $uid) {
                    $gang['fighters'][] = $other;
                }
            }
        } elseif (!$asLeader) {
            throw new RuntimeException('Ce vétéran a déjà rejoint le gang.', 400);
        }
        $fighter = &$gang['fighters'][$this->indexOf($gang, ['uid' => $uid])];
        if ($asLeader) {
            $this->crown($gang, $fighter);
            return "{$fighter['name']} prend la tête du gang.";
        }
        return "{$fighter['name']} reprend du service.";
    }

    /** Bonus Slaughterer : XP répartie entre les vétérans une fois le gang refondé. */
    private function legacyXp(array &$gang, array $p): string
    {
        $left = $gang['carry']['xp'] ?? 0;
        if ($left === 0 || in_array($gang['phase'], ['creation', 'ended'], true)) {
            throw new RuntimeException('Aucune XP de Triomphe à répartir.', 400);
        }
        $max = $this->repo->rules()['next_campaign']['xp_each'];
        $given = [];
        foreach (NecromundaGang::list($p['fighters'] ?? []) as $row) {
            $xp = (int)($row['xp'] ?? 0);
            $index = $this->indexOf($gang, $row);
            if ($xp < 0 || $xp > $max || isset($given[$index])) {
                throw new RuntimeException("Entre 0 et {$max} XP par vétéran.", 400);
            }
            if ($xp > 0 && !$gang['fighters'][$index]['veteran']) {
                throw new RuntimeException("{$gang['fighters'][$index]['name']} n'est pas un vétéran.", 400);
            }
            $given[$index] = $xp;
        }
        $sum = array_sum($given);
        if ($sum === 0 || $sum > $left) {
            throw new RuntimeException("Répartissez entre 1 et {$left} XP.", 400);
        }
        $this->checkpoint($gang, 'XP de Triomphe');
        foreach (array_filter($given) as $index => $xp) {
            $gang['fighters'][$index]['xp'] += $xp;
            $this->lines[] = "{$gang['fighters'][$index]['name']} gagne {$xp} XP.";
        }
        $gang['carry']['xp'] = 0;
        $this->log($gang, 'legacy', 'XP du Triomphe Slaughterer', '');
        return "{$sum} XP réparties.";
    }

    /** Les vétérans qui n'ont pas été repris entrent au mémorial. */
    private function leaveVeterans(array &$gang): void
    {
        $present = array_column($gang['fighters'], 'uid');
        $names = [];
        foreach ($gang['veterans'] as $veteran) {
            if (!in_array($veteran['uid'], $present, true) && $veteran['owner'] === null) {
                $this->remember($gang, $veteran, 'N\'a pas suivi le gang', end($gang['chapters'])['name'] ?? '');
                $names[] = $veteran['name'];
            }
        }
        if ($names !== []) {
            $this->lines[] = 'Ont quitté le gang : ' . implode(', ', $names) . '.';
        }
        $gang['veterans'] = [];
    }

    private function remember(array &$gang, array $fighter, string $cause, string $campaign): void
    {
        $last = end($gang['chapters']);
        $gang['memorial'][] = [
            'name' => $fighter['name'], 'type' => $this->gangs->typeOf($gang, $fighter)['name'], 'xp' => $fighter['xp'],
            'kills' => $fighter['kills'], 'cycle' => $campaign !== '' && $last !== false ? $last['cycles'] : $gang['cycle'],
            'cause' => $cause, 'campaign' => $campaign,
        ];
    }

    private function stampMemorial(array &$gang, string $campaign): void
    {
        foreach ($gang['memorial'] as &$entry) {
            $entry['campaign'] = $entry['campaign'] ?: $campaign;
        }
    }

    private function requireHeir(array $gang, array $fighter): void
    {
        if (NecromundaGang::is($fighter, 'Leader') && $this->gangs->heirs($gang) !== []) {
            throw new RuntimeException('Le chef d\'un gang refondé se choisit parmi ses vétérans.', 400);
        }
    }

    /** Un vétéran revient tel quel : ses choix passés ne se refont pas pendant la refondation. */
    private function requireOwnChoice(array $gang, array $fighter): void
    {
        if ($fighter['veteran'] && NecromundaGang::refounding($gang)) {
            throw new RuntimeException("{$fighter['name']} est un vétéran : il revient tel quel.", 400);
        }
    }

    private function requireNewItem(array $gang, array $owned): void
    {
        if (!$owned['fresh'] && NecromundaGang::refounding($gang)) {
            throw new RuntimeException('Un vétéran garde son équipement jusqu\'au premier après-cycle.', 400);
        }
    }

    // ------------------------------------------------------------------ Outils

    private function clearFresh(array &$gang): void
    {
        foreach ($gang['fighters'] as &$fighter) {
            foreach ($fighter['equipment'] as &$item) {
                $item['fresh'] = false;
            }
            unset($item);
        }
        unset($fighter);
        foreach ($gang['stash'] as &$item) {
            $item['fresh'] = false;
        }
    }

    private function checkpoint(array &$gang, string $label): void
    {
        $before = $gang;
        $before['checkpoint'] = null;
        $gang['checkpoint'] = ['label' => $label, 'gang' => $before];
    }

    private function log(array &$gang, string $type, string $title, string $result): void
    {
        $gang['log'][] = [
            'type' => $type, 'title' => $title, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'cycle' => $gang['cycle'], 'result' => $result,
            'lines' => $this->lines,
            'rating' => $this->gangs->rating($gang),
            'wealth' => $this->gangs->rating($gang) + $gang['credits'] + $this->gangs->stashValue($gang),
            'reputation' => $this->gangs->reputation($gang),
        ];
    }

    private function requireMarket(array &$gang): void
    {
        if ($gang['market'] === null && !$gang['settings']['free_edit']) {
            throw new RuntimeException("Les recrutements et achats se font pendant l'après-cycle.", 400);
        }
    }

    private function spendTp(array &$gang, int $tp): void
    {
        if ($gang['settings']['free_edit']) {
            return;
        }
        if (!$gang['market']['trading']) {
            throw new RuntimeException('Personne n\'a visité le Comptoir pendant cet après-cycle.', 400);
        }
        if ($gang['market']['tp'] < $tp) {
            throw new RuntimeException("Il faut {$tp} TP, il en reste {$gang['market']['tp']}.", 400);
        }
        $gang['market']['tp'] -= $tp;
    }

    private function pay(array &$gang, int $cost, bool $grantAllowed): void
    {
        $grant = $grantAllowed ? min($cost, $gang['market']['grant'] ?? 0) : 0;
        if ($gang['credits'] < $cost - $grant) {
            throw new RuntimeException("Crédits insuffisants : {$cost} nécessaires, " . ($gang['credits'] + $grant) . ' disponibles.', 400);
        }
        if ($grant > 0) {
            $gang['market']['grant'] -= $grant;
        }
        $gang['credits'] -= $cost - $grant;
    }

    /** Retire un combattant ; son équipement rejoint la réserve sauf pour les Brutes et Suiveurs. */
    private function discard(array &$gang, string $uid, string $cause, bool $keepGear): void
    {
        $index = $this->indexOf($gang, ['uid' => $uid]);
        $fighter = $gang['fighters'][$index];
        if ($keepGear && !NecromundaGang::is($fighter, 'Brute', 'Hanger-on')) {
            foreach ($fighter['equipment'] as $item) {
                $gang['stash'][] = $item;
            }
        }
        $this->remember($gang, $fighter, $cause, '');
        array_splice($gang['fighters'], $index, 1);
        $this->lines[] = "{$fighter['name']} quitte le gang : {$cause}.";
    }

    private function heal(array &$fighter, int $index): void
    {
        $injury = $fighter['injuries'][$index];
        if ($injury['stat'] !== '' && $injury['delta'] !== 0) {
            $fighter['mods'][$injury['stat']] = ($fighter['mods'][$injury['stat']] ?? 0) - $injury['delta'];
        }
        array_splice($fighter['injuries'], $index, 1);
    }

    private function clearGlitches(array &$fighter): void
    {
        for ($i = count($fighter['injuries']) - 1; $i >= 0; $i--) {
            if (str_starts_with($fighter['injuries'][$i]['id'], 'g_')) {
                $this->heal($fighter, $i);
            }
        }
        $fighter['glitches'] = 0;
        $this->lines[] = "{$fighter['name']} : défaillances de la combinaison effacées.";
    }

    private function loseTerritory(array &$gang, array $territory): void
    {
        if (!empty($territory['fixed'])) {
            throw new RuntimeException("{$territory['name']} ne peut pas être perdu.", 400);
        }
        foreach ($gang['territories'] as $i => $held) {
            if ($held['id'] === $territory['id']) {
                array_splice($gang['territories'], $i, 1);
                $this->lines[] = "Territoire perdu : {$territory['name']}.";
                return;
            }
        }
        throw new RuntimeException("Le gang ne possède pas {$territory['name']}.", 400);
    }

    private function territoryFrom(string $id): array
    {
        if ($id === 'random' && $this->repo->manual()) {
            $all = $this->repo->rules()['territories'];
            return $all[random_int(0, count($all) - 1)];
        }
        if ($id === 'random') {
            $d66 = $this->d66();
            foreach (array_reverse($this->repo->rules()['territories']) as $territory) {
                if (isset($territory['roll']) && $d66 >= $territory['roll']) {
                    return $territory;
                }
            }
        }
        $territory = $this->repo->territory($id);
        if ($territory === null || !empty($territory['fixed'])) {
            throw new RuntimeException('Territoire inconnu.', 400);
        }
        return $territory;
    }

    private function reward(string $phase, string $kind, mixed $given): int
    {
        $formula = $this->repo->rules()['campaign']['rewards'][$phase][$kind];
        preg_match('/^(\d?)D(\d)×10$/', $formula, $m);
        $dice = (int)($m[1] ?: 1);
        $faces = (int)$m[2];
        if ($given === null || $given === '') {
            $sum = 0;
            for ($i = 0; $i < $dice; $i++) {
                $sum += $this->d($faces);
            }
            return 10 * $sum;
        }
        $value = (int)$given;
        if ($value % 10 !== 0 || $value < 10 * $dice || $value > 10 * $dice * $faces) {
            throw new RuntimeException("Récompense impossible : {$formula} donne de " . 10 * $dice . ' à ' . 10 * $dice * $faces . ' crédits.', 400);
        }
        return $value;
    }

    private function lookup(array $table, int $d66): array
    {
        if (intdiv($d66, 10) >= 1 && intdiv($d66, 10) <= 6 && $d66 % 10 >= 1 && $d66 % 10 <= 6) {
            foreach ($table as $row) {
                if ($d66 >= $row['from'] && $d66 <= $row['to']) {
                    return $row;
                }
            }
        }
        throw new RuntimeException("Résultat de D66 invalide : {$d66}.", 400);
    }

    private function typeTable(array $gang, array $fighter): string
    {
        return $this->isVehicle($gang, $fighter) ? 'vehicle' : (NecromundaGang::is($fighter, 'Spyrer') ? 'spyrer' : 'fighter');
    }

    private function isVehicle(array $gang, array $fighter): bool
    {
        return $this->gangs->typeOf($gang, $fighter)['type'] === 'Vehicle';
    }

    private function itemName(array $owned): string
    {
        return $this->repo->item($owned['id'], $owned['list'])['name'];
    }

    private function &itemRef(array &$gang, string $uid): array
    {
        foreach ($gang['stash'] as &$item) {
            if ($item['uid'] === $uid) {
                return $item;
            }
        }
        unset($item);
        foreach ($gang['fighters'] as &$fighter) {
            foreach ($fighter['equipment'] as &$item) {
                if ($item['uid'] === $uid) {
                    return $item;
                }
            }
            unset($item);
        }
        throw new RuntimeException('Objet introuvable.', 404);
    }

    private function indexOf(array $gang, array $p): int
    {
        foreach ($gang['fighters'] as $i => $fighter) {
            if ($fighter['uid'] === ($p['uid'] ?? null)) {
                return $i;
            }
        }
        throw new RuntimeException('Combattant introuvable.', 404);
    }

    private function roll(mixed $given, int $faces): int
    {
        if ($given === null || $given === '') {
            return $this->d($faces);
        }
        $value = (int)$given;
        if ($value < 1 || $value > $faces) {
            throw new RuntimeException("Résultat de D{$faces} invalide : {$value}.", 400);
        }
        return $value;
    }

    private function d(int $faces): int
    {
        return random_int(1, $faces);
    }

    private function d66(): int
    {
        return 10 * $this->d(6) + $this->d(6);
    }
}
