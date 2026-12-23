<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/**
 * Catalogue d'une édition de Necromunda : règles, gangs et Comptoir. Chaque édition a son dossier dans data/,
 * au même format ; le reste du code est commun.
 */
class NecromundaRepository
{
    /** Dossier de données de chaque édition. */
    public const EDITIONS = ['2026' => 'necromunda', '2017' => 'necromunda2017'];
    /** Liste des objets saisis par le joueur : nom, coût, catégorie et emplacements sont écrits dans l'identifiant. */
    public const FREE_LIST = 'libre';
    /** Catégories d'un objet libre ; une arme compte dans les emplacements. */
    public const FREE_CATEGORIES = ['Armes de base', 'Corps à corps', 'Pistolets', 'Armes spéciales', 'Armes lourdes', 'Grenades', 'Équipement'];

    private string $dir;
    /** @var array<string, array> */
    private array $cache = [];

    public function __construct(private string $edition = '2026')
    {
        $folder = self::EDITIONS[$edition] ?? throw new RuntimeException('Édition de Necromunda inconnue.', 400);
        $this->dir = dirname(__DIR__) . '/data/' . $folder;
    }

    public function edition(): string
    {
        return $this->edition;
    }

    /** Édition sans barème fiable pour l'XP, les récompenses et le Doc : le joueur saisit lui-même ces valeurs. */
    public function manual(): bool
    {
        return !empty($this->rules()['manual']);
    }

    public function index(): array
    {
        return $this->read('index.json');
    }

    public function rules(): array
    {
        return $this->read('rules.json');
    }

    public function tradingPost(): array
    {
        return $this->read('trading_post.json')['items'];
    }

    public function gang(string $id): array
    {
        foreach ($this->index()['gangs'] as $meta) {
            if ($meta['id'] === $id) {
                return $this->read("gangs/{$id}.json");
            }
        }
        throw new RuntimeException("Gang Necromunda inconnu : {$id}", 404);
    }

    public function fighterType(array $gang, string $typeId): ?array
    {
        foreach ($gang['fighters'] as $type) {
            if ($type['id'] === $typeId) {
                return $type;
            }
        }
        return null;
    }

    /** Cherche un objet dans une liste précise. La liste « trading_post » désigne le Comptoir. */
    public function item(string $itemId, string $listId): ?array
    {
        if ($listId === self::FREE_LIST) {
            return $this->freeItem($itemId);
        }
        if ($listId === 'trading_post') {
            return $this->find($this->tradingPost(), $itemId, $listId);
        }
        foreach ($this->index()['gangs'] as $meta) {
            $found = $this->find($this->gang($meta['id'])['equipment'], $itemId, $listId);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    public function territory(string $id): ?array
    {
        foreach ($this->rules()['territories'] as $territory) {
            if ($territory['id'] === $id) {
                return $territory;
            }
        }
        if (preg_match('/^libre~([^~]{1,80})~([^~]{0,40})$/u', $id, $m) === 1) {
            return ['id' => $id, 'name' => $m[1], 'fr' => $m[1], 'income' => $m[2]];
        }
        return null;
    }

    /** Identifiant d'un territoire absent de la liste, avec son revenu : un nombre ou une formule comme « D6x10 ». */
    public static function freeTerritoryId(string $name, string $income): string
    {
        $clean = static fn(string $text, int $max): string => trim(mb_substr(str_replace('~', ' ', $text), 0, $max, 'UTF-8'));
        $name = $clean($name, 80) ?: throw new RuntimeException('Donnez un nom au territoire.', 400);
        return "libre~{$name}~{$clean($income, 40)}";
    }

    public static function freeItemId(string $name, int $cost, int $category, bool $twoSlots): string
    {
        $name = trim(mb_substr(str_replace('~', ' ', $name), 0, 80, 'UTF-8')) ?: throw new RuntimeException('Donnez un nom à l\'objet.', 400);
        $category = isset(self::FREE_CATEGORIES[$category]) ? $category : count(self::FREE_CATEGORIES) - 1;
        $slots = $category < 5 ? ($twoSlots ? 2 : 1) : 0;
        return "{$name}~{$cost}~{$category}~{$slots}";
    }

    private function freeItem(string $id): ?array
    {
        if (preg_match('/^([^~]{1,80})~(\d{1,4})~([0-6])~([0-2])$/u', $id, $m) !== 1) {
            return null;
        }
        return [
            'id' => $id, 'name' => $m[1], 'cost' => (int)$m[2], 'tp' => 0, 'cat' => self::FREE_CATEGORIES[(int)$m[3]],
            'kind' => (int)$m[3] < 6 ? 'weapon' : 'gear', 'list' => self::FREE_LIST, 'slots' => (int)$m[4], 'upgrades' => [], 'profiles' => [],
        ];
    }

    private function find(array $items, string $itemId, string $listId): ?array
    {
        foreach ($items as $item) {
            if ($item['id'] === $itemId && $item['list'] === $listId) {
                return $item;
            }
        }
        return null;
    }

    private function read(string $file): array
    {
        if (!isset($this->cache[$file])) {
            $raw = @file_get_contents($this->dir . '/' . $file);
            $data = $raw === false ? null : json_decode($raw, true);
            if (!is_array($data)) {
                throw new RuntimeException("Données Necromunda illisibles : {$file}", 500);
            }
            $this->cache[$file] = $data;
        }
        return $this->cache[$file];
    }
}
