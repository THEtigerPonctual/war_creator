<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

/** Catalogue Necromunda (édition 2026) : règles, gangs et Comptoir, lus dans data/necromunda/. */
class NecromundaRepository
{
    private string $dir;
    /** @var array<string, array> */
    private array $cache = [];

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? dirname(__DIR__) . '/data/necromunda';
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
        return null;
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
