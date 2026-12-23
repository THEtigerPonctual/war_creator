<?php
declare(strict_types=1);

namespace WarCreator;

use Closure;
use RuntimeException;

/**
 * Progression des unités d'une armée en campagne Battle ou 40K : expérience, honneurs, cicatrices.
 * Ne touche pas à la base : chaque méthode reçoit l'armée (tableau) et la renvoie modifiée.
 * Les règles de chaque édition sont dans data/campaign_rules.json.
 */
class WarProgress
{
    private const MAX_LOG = 200;
    private const MAX_UNITS = 300;
    private const MAX_XP = 999;
    private const STATUSES = ['absent', 'ok', 'half', 'quarter', 'destroyed', 'fled'];

    private static ?array $data = null;
    private Closure $roll;

    /** @param callable(int): int|null $roll lance un dé à N faces ; remplacé dans les tests */
    public function __construct(?callable $roll = null)
    {
        $this->roll = $roll === null ? static fn(int $sides): int => random_int(1, $sides) : Closure::fromCallable($roll);
    }

    /** @return array règles de l'édition, avec « borrowed_from » si elles viennent d'une autre édition */
    public static function rules(string $editionId): array
    {
        self::$data ??= json_decode((string)file_get_contents(dirname(__DIR__) . '/data/campaign_rules.json'), true, 32, JSON_THROW_ON_ERROR);
        $entry = self::$data['by_edition'][$editionId] ?? throw new RuntimeException('Cette édition n\'a pas de campagne.', 400);
        return self::$data['systems'][$entry['system']] + ['borrowed_from' => $entry['from']];
    }

    public static function newArmy(string $editionId): array
    {
        $rules = self::rules($editionId);
        return [
            'edition' => $editionId, 'rp' => $rules['rp_start'] ?? 0, 'supply' => $rules['supply_start'] ?? 0,
            'units' => [], 'log' => [], 'undo' => null,
            'totals' => ['battles' => 0, 'wins' => 0, 'losses' => 0, 'draws' => 0, 'points' => 0, 'kills' => 0],
        ];
    }

    // ------------------------------------------------------------------ Lien avec la liste

    /**
     * Aligne les unités suivies sur la liste d'armée. Une unité retirée de la liste reste en réserve avec son expérience.
     *
     * @param list<array> $entries unités évaluées par RulesEngine
     */
    public function sync(array $army, array $entries): array
    {
        $known = $army['units'];
        $units = $matched = [];
        foreach ($entries as $entry) {
            $index = $this->findUnit($known, $matched, $entry);
            $unit = $index === null ? $this->newUnit($army, $entry) : $known[$index];
            if ($index !== null) {
                $matched[$index] = true;
            }
            $units[] = array_merge($unit, self::snapshot($entry), ['in_list' => true]);
        }
        foreach (array_diff_key($known, $matched) as $unit) {
            // Une unité sans histoire n'encombre pas la réserve
            if ($unit['battles'] > 0 || $unit['xp'] > 0 || $unit['honours'] !== []) {
                $units[] = array_merge($unit, ['in_list' => false]);
            }
        }
        $army['units'] = array_slice($units, 0, self::MAX_UNITS);
        return $army;
    }

    /** Même identifiant, ou à défaut même unité quand la liste a été remplacée par une autre. */
    private function findUnit(array $known, array $matched, array $entry): ?int
    {
        foreach ($known as $i => $unit) {
            if (!isset($matched[$i]) && $unit['uid'] === $entry['uid'] && $unit['unit_id'] === $entry['unit_id']) {
                return $i;
            }
        }
        foreach ($known as $i => $unit) {
            if (!isset($matched[$i]) && !$unit['in_list'] && !$unit['retired'] && $unit['unit_id'] === $entry['unit_id']) {
                return $i;
            }
        }
        return null;
    }

    private static function snapshot(array $entry): array
    {
        $leadership = array_map(static fn(array $p): int => (int)($p['Cd'] ?? 0), $entry['profiles'] ?? []);
        return [
            'uid' => (string)$entry['uid'], 'unit_id' => (string)$entry['unit_id'],
            'name' => (string)(($entry['custom_name'] ?? '') ?: $entry['name']),
            'size' => max(1, (int)$entry['size']), 'points' => (int)($entry['costs']['total'] ?? 0), 'slot' => (string)$entry['slot'],
            'character' => in_array($entry['slot'], ['lord', 'hero', 'hq'], true),
            'general' => !empty($entry['is_general']), 'ld' => max([0, ...$leadership]),
        ];
    }

    private function newUnit(array $army, array $entry): array
    {
        $unit = self::snapshot($entry);
        // À 40K, les héros épiques ne progressent pas. À Battle, ce sont les machines, chars et monstres : le site
        // ne connaît pas le type de troupe, il devine d'après l'effectif et le joueur corrige.
        $progresses = self::rules($army['edition'])['family'] === 'crusade'
            ? empty($entry['is_special_character'])
            : $unit['character'] || $unit['size'] > 1 || (int)($entry['max_size'] ?? 1) > 1;
        return $unit + [
            'in_list' => true, 'progresses' => $progresses, 'retired' => false,
            'xp' => 0, 'rank' => 0, 'owed' => 0, 'battles' => 0, 'kills' => 0, 'veteran' => false, 'can_roll' => false,
            'last_size' => 0, 'honours' => [], 'scars' => [], 'pending' => [], 'note' => '',
        ];
    }

    // ------------------------------------------------------------------ Après la partie

    /**
     * Porte une partie dans l'armée : expérience de chaque unité, tests des unités détruites, points de campagne.
     *
     * @param array $battle result, phase, counted_games, crushing, painted, opponent, scenario, played_on, game_id, match_id
     * @param array<string, array> $reports par uid : status, kills, standards, feats, xp, marked, die
     */
    public function report(array $army, array $battle, array $reports): array
    {
        $rules = self::rules($army['edition']);
        $before = array_merge($army, ['undo' => null]);
        if (!in_array($battle['result'], ['win', 'loss', 'draw'], true)) {
            throw new RuntimeException('Indiquez le résultat de la partie.', 400);
        }
        if (count(array_filter($reports, static fn(mixed $r): bool => is_array($r) && !empty($r['marked']))) > 1) {
            throw new RuntimeException('Une seule unité peut être Promise à la grandeur.', 400);
        }
        $notes = [];
        $played = $kills = 0;
        foreach ($army['units'] as &$unit) {
            $report = is_array($reports[$unit['uid']] ?? null) ? $reports[$unit['uid']] : [];
            $status = in_array($report['status'] ?? null, self::STATUSES, true) ? $report['status'] : 'absent';
            if ($status === 'absent' || $unit['retired'] || !$unit['in_list']) {
                continue;
            }
            $r = [
                'status' => $status, 'kills' => self::int($report['kills'] ?? 0, 0, 99), 'standards' => self::int($report['standards'] ?? 0, 0, 20),
                'feats' => self::int($report['feats'] ?? 0, 0, 5), 'xp' => self::int($report['xp'] ?? 0, 0, 30), 'marked' => !empty($report['marked']),
                // Lancé seulement si l'unité doit passer un test
                'die' => fn(): int => $this->die($report['die'] ?? null), 'won' => $battle['result'] === 'win',
            ];
            $played++;
            $kills += $r['kills'];
            $unit['battles']++;
            $line = match ($rules['family']) {
                'crusade' => $this->reportCrusade($rules, $unit, $r),
                'glory' => $this->reportGlory($unit, $r),
                default => $this->reportFeats($rules, $unit, $r),
            };
            $unit['kills'] += $r['kills'];
            $unit['last_size'] = $unit['size'];
            if ($line !== '') {
                $notes[] = "{$unit['name']} : {$line}";
            }
        }
        unset($unit);
        if ($played === 0) {
            throw new RuntimeException('Indiquez au moins une unité qui a joué.', 400);
        }
        $points = $this->campaignPoints($army, $battle);
        $army['totals']['battles']++;
        $army['totals'][['win' => 'wins', 'loss' => 'losses', 'draw' => 'draws'][$battle['result']]]++;
        $army['totals']['points'] += $points;
        $army['totals']['kills'] += $kills;
        if ($rules['family'] === 'crusade') {
            $army['rp'] = min($rules['rp_max'], $army['rp'] + 1);
        }
        $army = $this->log($army, 'battle', '', $notes, [
            'result' => $battle['result'], 'phase' => $battle['phase'], 'points' => $points, 'opponent' => self::text($battle['opponent'] ?? '', 120),
            'scenario' => self::text($battle['scenario'] ?? '', 120), 'played_on' => (string)($battle['played_on'] ?? ''),
            'game_id' => $battle['game_id'] ?? null, 'match_id' => $battle['match_id'] ?? null,
        ]);
        $army['undo'] = $before;
        return $army;
    }

    /** Annule la dernière partie portée, avec tout ce qui a été choisi ou dépensé depuis. */
    public function undo(array $army): array
    {
        return $army['undo'] ?? throw new RuntimeException('Aucune partie à annuler.', 400);
    }

    /** Battle : 3 points pour une victoire écrasante, 2 victoire, 1 égalité, 1 de plus si l'armée est peinte. 40K : 2, 1, 0. */
    private function campaignPoints(array $army, array $battle): int
    {
        $isBattle = str_starts_with($army['edition'], 'wfb');
        $points = ['win' => $isBattle && !empty($battle['crushing']) ? 3 : 2, 'draw' => 1, 'loss' => 0][$battle['result']];
        $limit = (int)($battle['counted_games'] ?? 0);
        $already = count(array_filter($army['log'], static fn(array $e): bool => $e['type'] === 'battle' && $e['phase'] === $battle['phase']));
        if ($limit > 0 && $already >= $limit) {
            $points = 0;
        }
        return $points + ($isBattle && !empty($battle['painted']) ? 1 : 0);
    }

    private function reportCrusade(array $rules, array &$unit, array $r): string
    {
        if (!$unit['progresses']) {
            return '';
        }
        $scars = array_column($unit['scars'], 'id');
        if ($r['marked'] && array_intersect($scars, ['disgraced', 'shame']) !== []) {
            throw new RuntimeException("{$unit['name']} porte une cicatrice qui l'empêche d'être Promise à la grandeur.", 400);
        }
        $step = $rules['xp']['kills_per_xp'];
        $battleXp = $rules['xp']['battle'] + ($r['marked'] ? $rules['xp']['marked'] : 0) + $r['xp'];
        $gained = $this->addXp($rules, $unit, $battleXp + intdiv($unit['kills'] + $r['kills'], $step) - intdiv($unit['kills'], $step));
        $line = "+{$gained} XP";
        if ($r['status'] === 'destroyed') {
            // « Lasse des combats » retire 1 au test, réussi à partir de 2
            $die = $r['die']();
            $failed = $die - (in_array('weary', $scars, true) ? 1 : 0) < 2;
            $line .= ", détruite, test de Mise hors de combat {$die} : " . ($failed ? 'raté' : 'réussi');
            if ($failed) {
                $full = $rules['scars_max'] !== null && count($unit['scars']) >= $rules['scars_max'];
                if ($full && $unit['honours'] === []) {
                    $unit['retired'] = true;
                    $line .= ', perdue définitivement';
                } else {
                    $unit['pending'][] = ['type' => 'ooa', 'xp' => min($gained, $battleXp)];
                }
            }
        }
        return $line;
    }

    private function addXp(array $rules, array &$unit, int $xp): int
    {
        $capped = $rules['unit_xp_cap'] !== null && !$unit['character'] && !$unit['veteran'];
        $before = $unit['xp'];
        $unit['xp'] = max($before, min($capped ? $rules['unit_xp_cap'] : self::MAX_XP, $before + $xp));
        $this->promote($rules, $unit);
        return $unit['xp'] - $before;
    }

    /** Chaque rang atteint pour la première fois donne un honneur à choisir. */
    private function promote(array $rules, array &$unit): void
    {
        $cap = $unit['character'] || $unit['veteran'] ? count($rules['ranks']) - 1 : $rules['unit_rank_cap'];
        while ($unit['rank'] < $cap && $unit['xp'] >= $rules['ranks'][$unit['rank'] + 1]['xp']) {
            $unit['rank']++;
            $unit['owed']++;
        }
    }

    private function reportGlory(array &$unit, array $r): string
    {
        if (!$unit['progresses']) {
            return '';
        }
        $parts = [];
        // Des recrues diluent l'expérience d'une unité vétéran
        if ($unit['honours'] !== [] && $unit['last_size'] > 0 && $unit['size'] - $unit['last_size'] >= 5 && $unit['xp'] > 0) {
            $lost = min($unit['xp'], ($this->roll)(3));
            $unit['xp'] -= $lost;
            $parts[] = "-{$lost} XP pour les recrues";
        }
        $out = in_array($r['status'], ['destroyed', 'fled'], true);
        $gained = 0;
        if ($r['status'] !== 'fled' && !($unit['character'] && $out)) {
            $survived = $unit['character'] ? !$out : $r['status'] === 'ok';
            $gained = ($survived ? 1 : 0) + $r['kills'] + $r['standards'];
        }
        // Le Général gagne son XP de victoire comme les autres : seulement s'il tient encore le terrain
        if ($unit['character'] && $unit['general'] && $r['won'] && !$out) {
            $gained++;
        }
        $unit['xp'] = min(self::MAX_XP, $unit['xp'] + $gained);
        $unit['can_roll'] = true;
        $parts[] = "+{$gained} XP";
        if ($unit['honours'] !== [] && ($out || (!$unit['character'] && $r['status'] === 'quarter'))) {
            $die = $r['die']();
            $parts[] = "test des pertes {$die} : " . $this->gloryLosses($unit, $die);
        }
        return implode(', ', $parts);
    }

    private function gloryLosses(array &$unit, int $die): string
    {
        if ($die <= 3) {
            $unit['honours'] = [];
            $unit['pending'] = [];
            $unit['xp'] = 0;
            return 'capacités et XP perdues';
        }
        if ($die === 4 || ($unit['character'] && $die === 5)) {
            $unit['pending'][] = ['type' => 'lose'];
            return 'une capacité à perdre';
        }
        if ($die === 6 && !$unit['character']) {
            $unit['xp']++;
            return 'leçon retenue, +1 XP';
        }
        return 'sans conséquence';
    }

    private function reportFeats(array $rules, array &$unit, array $r): string
    {
        if (!$unit['progresses']) {
            return '';
        }
        $have = count($unit['honours']);
        if ($unit['character']) {
            if ($r['status'] === 'destroyed') {
                // Seul un vétéran est retiré : un personnage ordinaire revient à la partie suivante
                if ($have === 0) {
                    return '';
                }
                $unit['retired'] = true;
                return 'vétéran tombé au combat';
            }
            $new = min($rules['feats_max'] - $have, $r['feats']);
            for ($i = 0; $i < $new; $i++) {
                $unit['honours'][] = ['kind' => 'feat', 'name' => 'Haut fait ' . ($have + $i + 1), 'text' => $rules['feats'][$have + $i], 'cp' => 0];
            }
            return $new > 0 ? "+{$new} haut" . ($new > 1 ? 's' : '') . ' fait' . ($new > 1 ? 's' : '') : '';
        }
        if (in_array($r['status'], ['destroyed', 'fled'], true)) {
            $unit['honours'] = [];
            return $have > 0 ? 'statut d\'élite perdu' : '';
        }
        $new = min($rules['elite_max'] - $have, $r['standards']);
        for ($i = 0; $i < $new; $i++) {
            $unit['honours'][] = ['kind' => 'elite', 'name' => 'Troupe d\'élite', 'text' => $rules['elite_text'], 'cp' => 0, 'size' => $have === 0 ? $unit['size'] : $unit['honours'][0]['size']];
        }
        return $new > 0 ? "+{$new} étendard" . ($new > 1 ? 's pris' : ' pris') : '';
    }

    // ------------------------------------------------------------------ Choix du joueur

    /** Lance un D6 + XP sur la table des vétérans (Battle). Une seule tentative par unité entre deux parties. */
    public function rollVeteran(array $army, string $uid, mixed $die = null): array
    {
        $rules = $this->family($army, 'glory');
        $unit = &$this->unit($army, $uid);
        if (!$unit['can_roll'] || $unit['xp'] < 1 || !$unit['progresses'] || $unit['retired']) {
            throw new RuntimeException('Cette unité doit avoir de l\'XP et jouer une partie avant de lancer le dé.', 400);
        }
        $value = $this->die($die);
        $total = $value + $unit['xp'];
        foreach ($rules[$unit['character'] ? 'character_table' : 'unit_table'] as $row) {
            if ($row['max'] === null || $total <= $row['max']) {
                break;
            }
        }
        $count = static fn(string $kind): int => count(array_filter($unit['honours'], static fn(array $h): bool => $h['kind'] === $kind));
        $wasted = $row['id'] === 'ld' && $unit['ld'] > 0 && $unit['ld'] + $count('ld') >= 10;
        $unit['can_roll'] = false;
        $title = "{$unit['name']} : {$value} + {$unit['xp']} XP = {$total}, {$row['name']}" . ($wasted ? ' (Commandement déjà à 10, l\'XP est gardée)' : '');
        if ($row['id'] !== 'none' && !$wasted) {
            $unit['xp'] = 0;
            if (in_array($row['id'], ['skill', 'ap'], true)) {
                $unit['pending'][] = ['type' => $row['id'], 'name' => $row['name']];
            } else {
                $unit['honours'][] = ['kind' => $row['id'], 'name' => $row['name'], 'text' => $row['text'], 'cp' => 0];
            }
        }
        unset($unit);
        return $this->log($army, 'event', $title);
    }

    /** Répond au premier choix en attente d'une unité : test raté, capacité à perdre, caractéristique ou arme à améliorer. */
    public function resolve(array $army, string $uid, array $p): array
    {
        $rules = self::rules($army['edition']);
        $unit = &$this->unit($army, $uid);
        $pending = array_shift($unit['pending']) ?? throw new RuntimeException('Aucun choix en attente pour cette unité.', 400);
        $choice = (string)($p['choice'] ?? '');
        switch ($pending['type']) {
            case 'skill':
                $stat = in_array($choice, ['CC', 'CT'], true) ? $choice : throw new RuntimeException('Choisissez CC ou CT.', 400);
                $unit['honours'][] = ['kind' => 'skill', 'name' => $pending['name'], 'text' => "+1 en {$stat} (10 au plus)", 'cp' => 0];
                $title = "+1 en {$stat}";
                break;
            case 'ap':
                $weapon = $this->required($p['weapon'] ?? '', 'Indiquez l\'arme améliorée.');
                $unit['honours'][] = ['kind' => 'ap', 'name' => $pending['name'], 'text' => "{$weapon} : pénétration d'armure améliorée de 1 (-5 au plus)", 'cp' => 0];
                $title = "{$weapon} améliorée";
                break;
            case 'lose':
                $title = $unit['honours'] === [] ? 'aucune capacité à perdre' : 'perd ' . $this->takeHonour($unit, $p['honour'] ?? null)['name'];
                break;
            default:
                $title = $this->resolveOutOfAction($rules, $unit, $pending, $choice, $p);
        }
        $title = "{$unit['name']} : {$title}";
        unset($unit);
        return $this->log($army, 'event', $title);
    }

    private function resolveOutOfAction(array $rules, array &$unit, array $pending, string $choice, array $p): string
    {
        if ($choice === 'blow') {
            if ($rules['blow'] === 'honour') {
                if ($unit['honours'] === []) {
                    throw new RuntimeException('Cette unité n\'a aucun honneur à perdre.', 400);
                }
                return 'coup dévastateur, perd ' . $this->takeHonour($unit, $p['honour'] ?? null)['name'];
            }
            $lost = min($unit['xp'], ($this->roll)(6) + $pending['xp']);
            $unit['xp'] -= $lost;
            return "coup dévastateur, -{$lost} XP";
        }
        if ($choice !== 'scar') {
            throw new RuntimeException('Choisissez le coup dévastateur ou la cicatrice.', 400);
        }
        if ($rules['scars_max'] !== null && count($unit['scars']) >= $rules['scars_max']) {
            throw new RuntimeException("Cette unité a déjà {$rules['scars_max']} cicatrices : choisissez le coup dévastateur.", 400);
        }
        $scar = $this->pickScar($rules, $unit, $p);
        $unit['scars'][] = $scar;
        return "cicatrice, {$scar['name']}";
    }

    private function pickScar(array $rules, array $unit, array $p): array
    {
        if ($rules['scars'] === []) {
            if (count($unit['scars']) >= 10) {
                throw new RuntimeException('Cette unité a déjà 10 cicatrices.', 400);
            }
            return ['id' => 'custom', 'name' => $this->required($p['name'] ?? '', 'Indiquez le nom de la cicatrice.'), 'text' => self::text($p['text'] ?? '', 200)];
        }
        $have = array_column($unit['scars'], 'id');
        $free = array_values(array_filter($rules['scars'], static fn(array $s): bool => !in_array($s['id'], $have, true)));
        $wanted = (string)($p['scar'] ?? '');
        if ($wanted === '') {
            return $free[($this->roll)(count($free)) - 1];
        }
        return array_values(array_filter($free, static fn(array $s): bool => $s['id'] === $wanted))[0]
            ?? throw new RuntimeException('Cette unité a déjà cette cicatrice.', 400);
    }

    /** Honneur de bataille gagné par un rang (40K). « replace » désigne l'honneur abandonné quand l'unité est au maximum. */
    public function addHonour(array $army, string $uid, array $p): array
    {
        $rules = $this->family($army, 'crusade');
        $unit = &$this->unit($army, $uid);
        if ($unit['owed'] < 1) {
            throw new RuntimeException('Cette unité n\'a pas d\'honneur à choisir.', 400);
        }
        $unit['owed']--;
        $honour = $this->honourFrom($rules, $unit, $p);
        $this->storeHonour($rules, $unit, $honour, $p['replace'] ?? null);
        $title = "{$unit['name']} : {$honour['name']}";
        unset($unit);
        return $this->log($army, 'event', $title);
    }

    private function storeHonour(array $rules, array &$unit, array $honour, mixed $replace): void
    {
        $max = $unit['character'] || $unit['veteran'] ? $rules['honours_max_character'] : $rules['honours_max'];
        if (self::honourCount($unit) >= $max) {
            if ($replace === null || $replace === '') {
                throw new RuntimeException("Cette unité a déjà {$max} honneurs : choisissez celui qu'elle abandonne.", 400);
            }
            $this->takeHonour($unit, $replace);
        }
        $unit['honours'][] = $honour;
    }

    private function honourFrom(array $rules, array $unit, array $p): array
    {
        $kind = (string)($p['kind'] ?? '');
        if (!in_array($kind, array_column($rules['honours'], 'id'), true)) {
            throw new RuntimeException('Choisissez un type d\'honneur.', 400);
        }
        if ($kind === 'weapon' && $rules['weapon_mods'] !== []) {
            $weapon = $this->required($p['weapon'] ?? '', 'Indiquez l\'arme modifiée.');
            [$one, $two] = [(string)($p['mod_1'] ?? ''), (string)($p['mod_2'] ?? '')];
            $texts = array_column($rules['weapon_mods'], 'text', 'name');
            if ($one === '' && $two === '') {
                $names = array_keys($texts);
                $first = ($this->roll)(count($names)) - 1;
                $one = $names[$first];
                array_splice($names, $first, 1);
                $two = $names[($this->roll)(count($names)) - 1];
            }
            if ($one === $two || !isset($texts[$one], $texts[$two])) {
                throw new RuntimeException('Choisissez deux modifications différentes, ou laissez les deux au hasard.', 400);
            }
            return ['kind' => $kind, 'name' => "Arme modifiée : {$weapon}", 'text' => "{$one} ({$texts[$one]}), {$two} ({$texts[$two]})", 'cp' => 1];
        }
        $name = $this->required($p['name'] ?? '', 'Indiquez le nom de l\'honneur.');
        if (in_array($name, array_column($unit['honours'], 'name'), true)) {
            throw new RuntimeException('Cette unité a déjà cet honneur.', 400);
        }
        $honour = ['kind' => $kind, 'name' => $name, 'text' => self::text($p['text'] ?? '', 300), 'cp' => 1];
        if ($kind === 'relic') {
            $relic = array_column($rules['relics'], null, 'id')[(string)($p['tier'] ?? '')] ?? throw new RuntimeException('Choisissez la catégorie de la relique.', 400);
            if (!$unit['character'] || $unit['rank'] < $relic['rank']) {
                throw new RuntimeException("{$relic['name']} : réservée à un Personnage de rang {$rules['ranks'][$relic['rank']]['name']} ou plus.", 400);
            }
            $honour['cp'] = $relic['cp'];
        }
        return $honour;
    }

    /** Dépense de points de réquisition (40K). */
    public function requisition(array $army, string $kind, string $uid, array $p): array
    {
        $rules = $this->family($army, 'crusade');
        $v10 = $rules['blow'] === 'honour';
        if ($kind === 'supply') {
            $army = $this->pay($army, 1);
            $army['supply'] += $rules['supply_step'];
            return $this->log($army, 'event', "Réquisition : limite d'approvisionnement portée à {$army['supply']} {$rules['supply_unit']} (1 PR)");
        }
        $unit = $this->unit($army, $uid);
        $honours = self::honourCount($unit);
        switch ($kind) {
            case 'repair':
                $index = self::int($p['scar_index'] ?? -1, -1, 99);
                $scar = $unit['scars'][$index] ?? throw new RuntimeException('Choisissez la cicatrice à soigner.', 400);
                $cost = $v10 ? min(5, 1 + $honours) : 1;
                array_splice($unit['scars'], $index, 1);
                $label = "Réparation et récupération, {$unit['name']} perd {$scar['name']}";
                break;
            case 'recruits':
                $cost = $v10 ? min(4, 1 + (int)ceil($honours / 2)) : 1;
                $label = "Recrues fraîches, {$unit['name']}";
                break;
            case 'rearm':
                $cost = 1;
                $label = "Réarmement, {$unit['name']}";
                break;
            case 'veterans':
                if (!$v10 || $unit['character'] || $unit['veteran'] || $unit['xp'] < $rules['unit_xp_cap']) {
                    throw new RuntimeException('Vétérans légendaires : pour une unité hors Personnage qui a atteint 30 XP.', 400);
                }
                $cost = 3;
                $unit['veteran'] = true;
                $label = "Vétérans légendaires, {$unit['name']}";
                break;
            case 'hero':
                [$cost, $label] = $this->renownedHero($rules, $army, $unit, $p, $v10);
                break;
            default:
                throw new RuntimeException('Réquisition inconnue.', 400);
        }
        $army = $this->pay($army, $cost);
        $target = &$this->unit($army, $uid);
        $target = $unit;
        unset($target);
        return $this->log($army, 'event', "Réquisition : {$label} ({$cost} PR)");
    }

    /** V10 : Amélioration, au départ ou à la place d'un honneur de rang. V9 : trait de seigneur de guerre ou relique. */
    private function renownedHero(array $rules, array $army, array &$unit, array $p, bool $v10): array
    {
        $isEnhancement = static fn(array $h): bool => $h['kind'] === 'enhancement';
        if (!$unit['character'] || !$unit['progresses']) {
            throw new RuntimeException('Réservé à un Personnage, hors héros épique.', 400);
        }
        $name = $this->required($p['name'] ?? '', 'Indiquez le nom de l\'amélioration.');
        $honour = ['kind' => 'enhancement', 'name' => $name, 'text' => self::text($p['text'] ?? '', 300), 'cp' => $v10 ? 0 : 1];
        if (!$v10) {
            if (count(array_filter($unit['honours'], $isEnhancement)) >= 10) {
                throw new RuntimeException('Ce Personnage a déjà 10 améliorations.', 400);
            }
            $unit['honours'][] = $honour;
            return [1, "{$unit['name']} gagne {$name}"];
        }
        if (array_filter($unit['honours'], $isEnhancement) !== [] || array_intersect(array_column($unit['scars'], 'id'), ['disgraced', 'shame']) !== []) {
            throw new RuntimeException('Ce Personnage a déjà une Amélioration, ou une cicatrice qui l\'en prive.', 400);
        }
        $others = count(array_filter($army['units'], static fn(array $u): bool => array_filter($u['honours'], $isEnhancement) !== []));
        if ($unit['owed'] > 0) {
            $unit['owed']--;
        } elseif ($army['totals']['battles'] > 0 || $others > 0) {
            throw new RuntimeException('Les Héros renommés s\'achètent au départ de la croisade pour un seul Personnage, puis à la place d\'un honneur de rang.', 400);
        }
        $unit['honours'][] = $honour;
        return [min(3, 1 + $others), "Héros renommés, {$unit['name']} gagne {$name}"];
    }

    private function pay(array $army, int $cost): array
    {
        if ($army['rp'] < $cost) {
            throw new RuntimeException("Il faut {$cost} points de réquisition, vous en avez {$army['rp']}.", 400);
        }
        $army['rp'] -= $cost;
        return $army;
    }

    /** Corrections à la main : récompense de scénario, règle maison, erreur de saisie. */
    public function edit(array $army, string $uid, array $p): array
    {
        $rules = self::rules($army['edition']);
        $unit = &$this->unit($army, $uid);
        $unit['note'] = self::text($p['note'] ?? $unit['note'], 500);
        $unit['progresses'] = !empty($p['progresses']);
        $unit['retired'] = !empty($p['retired']);
        $unit['kills'] = self::int($p['kills'] ?? $unit['kills'], 0, 9999);
        if ($rules['family'] !== 'feats') {
            $xp = self::int($p['xp'] ?? $unit['xp'], 0, self::MAX_XP);
            $lowered = $xp < $unit['xp'];
            $unit['xp'] = $xp;
            // Une XP saisie par erreur ne doit pas laisser un rang et un honneur immérités
            while ($rules['family'] === 'crusade' && $lowered && $unit['rank'] > 0 && $xp < $rules['ranks'][$unit['rank']]['xp']) {
                $unit['rank']--;
                $unit['owed'] = max(0, $unit['owed'] - 1);
            }
        }
        if ($rules['family'] === 'crusade') {
            $this->promote($rules, $unit);
        }
        foreach (['honours', 'scars'] as $list) {
            $drop = array_map('intval', is_array($p["drop_{$list}"] ?? null) ? $p["drop_{$list}"] : []);
            $unit[$list] = array_values(array_filter($unit[$list], static fn(int $i): bool => !in_array($i, $drop, true), ARRAY_FILTER_USE_KEY));
        }
        $extra = self::text($p['extra_name'] ?? '', 120);
        if ($extra !== '') {
            if (count($unit['honours']) >= 20) {
                throw new RuntimeException('Cette unité a déjà 20 honneurs ou capacités.', 400);
            }
            $unit['honours'][] = ['kind' => 'other', 'name' => $extra, 'text' => self::text($p['extra_text'] ?? '', 300), 'cp' => $rules['family'] === 'crusade' ? 1 : 0];
        }
        $title = "{$unit['name']} : fiche corrigée à la main";
        unset($unit);
        return $this->log($army, 'event', $title);
    }

    /** Retire de la réserve une unité qui n'est plus dans la liste. */
    public function dropUnit(array $army, string $uid): array
    {
        $unit = $this->unit($army, $uid);
        if ($unit['in_list']) {
            throw new RuntimeException('Retirez d\'abord cette unité de votre liste.', 400);
        }
        $army['units'] = array_values(array_filter($army['units'], static fn(array $u): bool => $u['uid'] !== $uid));
        return $this->log($army, 'event', "{$unit['name']} quitte la campagne");
    }

    // ------------------------------------------------------------------ Lecture

    /** Points de croisade : la somme des honneurs, moins un par cicatrice. */
    public static function crusadePoints(array $unit): int
    {
        return array_sum(array_column($unit['honours'], 'cp')) - count($unit['scars']);
    }

    /** Rang ou titre affiché à côté du nom, vide pour une unité sans distinction. */
    public static function title(array $rules, array $unit): string
    {
        return match ($rules['family']) {
            'crusade' => $unit['progresses'] ? $rules['ranks'][$unit['rank']]['name'] : '',
            'glory' => $unit['honours'] !== [] ? 'Vétéran' : '',
            default => $unit['honours'] === [] ? '' : ($unit['character'] ? 'Vétéran' : 'Élite'),
        };
    }

    // ------------------------------------------------------------------ Outils

    /** L'Amélioration d'un Personnage n'est pas un Honneur de bataille : elle ne compte pas dans le maximum. */
    private static function honourCount(array $unit): int
    {
        return count(array_filter($unit['honours'], static fn(array $h): bool => $h['kind'] !== 'enhancement'));
    }

    private function family(array $army, string $family): array
    {
        $rules = self::rules($army['edition']);
        if ($rules['family'] !== $family) {
            throw new RuntimeException('Cette action n\'existe pas pour cette édition.', 400);
        }
        return $rules;
    }

    private function &unit(array &$army, string $uid): array
    {
        foreach ($army['units'] as &$unit) {
            if ($unit['uid'] === $uid) {
                return $unit;
            }
        }
        throw new RuntimeException('Unité introuvable dans cette armée.', 404);
    }

    private function takeHonour(array &$unit, mixed $index): array
    {
        $honour = is_numeric($index) ? ($unit['honours'][(int)$index] ?? null) : null;
        if ($honour === null) {
            throw new RuntimeException('Choisissez l\'honneur ou la capacité à retirer.', 400);
        }
        array_splice($unit['honours'], (int)$index, 1);
        return $honour;
    }

    /** Dé lancé par le joueur, ou par le site si la case est vide. */
    private function die(mixed $value): int
    {
        if ($value === null || $value === '') {
            return ($this->roll)(6);
        }
        if (!is_numeric($value) || (int)$value < 1 || (int)$value > 6) {
            throw new RuntimeException('Un D6 va de 1 à 6.', 400);
        }
        return (int)$value;
    }

    private function log(array $army, string $type, string $title, array $notes = [], array $extra = []): array
    {
        $army['log'][] = ['type' => $type, 'at' => gmdate('c'), 'title' => $title, 'notes' => $notes] + $extra;
        $army['log'] = array_slice($army['log'], -self::MAX_LOG);
        return $army;
    }

    private function required(mixed $value, string $message): string
    {
        return self::text($value, 120) ?: throw new RuntimeException($message, 400);
    }

    public static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string)$value), 0, $max, 'UTF-8') : '';
    }

    public static function int(mixed $value, int $min, int $max): int
    {
        return is_numeric($value) ? max($min, min($max, (int)$value)) : $min;
    }
}
