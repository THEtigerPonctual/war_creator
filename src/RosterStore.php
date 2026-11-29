<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

class RosterStore
{
    private string $storageDir;

    public function __construct(?string $storageDir = null)
    {
        $this->storageDir = $storageDir ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rosters';
        if (!is_dir($this->storageDir)) {
            mkdir($this->storageDir, 0775, true);
        }
    }

    public function listRosters(): array
    {
        $files = glob($this->storageDir . DIRECTORY_SEPARATOR . '*.json') ?: [];
        $items = [];
        foreach ($files as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }
            $items[] = [
                'id' => $data['id'] ?? basename($file, '.json'),
                'name' => $data['name'] ?? 'Liste sans nom',
                'army_id' => $data['army_id'] ?? '',
                'army_name' => $data['army_name'] ?? '',
                'points_limit' => (int)($data['points_limit'] ?? 2000),
                'total_points' => (int)($data['total_points'] ?? 0),
                'mode' => $data['mode'] ?? 'standard',
                'character_count' => isset($data['character_count']) ? (int)$data['character_count'] : null,
                'unit_count' => isset($data['unit_count']) ? (int)$data['unit_count'] : count($data['entries'] ?? []),
                'valid' => (bool)($data['valid'] ?? false),
                'updated_at' => $data['updated_at'] ?? date('c', filemtime($file) ?: time()),
            ];
        }
        usort($items, fn($a, $b) => strcmp($b['updated_at'], $a['updated_at']));
        return $items;
    }

    public function loadRoster(string $id): array
    {
        $safe = $this->sanitizeId($id);
        $path = $this->storageDir . DIRECTORY_SEPARATOR . "{$safe}.json";
        if (!is_file($path)) {
            throw new RuntimeException("Liste sauvegardée introuvable : {$safe}");
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            throw new RuntimeException("Fichier de liste corrompu : {$safe}");
        }
        return $data;
    }

    public function saveRoster(array $payload, array $army, array $evaluation): array
    {
        $id = !empty($payload['id']) ? $this->sanitizeId((string)$payload['id']) : $this->generateId((string)($payload['name'] ?? $army['id']));
        $now = date('c');

        $record = [
            'id' => $id,
            'name' => trim((string)($payload['name'] ?? '')) ?: ('Armée ' . $army['name']),
            'army_id' => $army['id'],
            'army_name' => $army['name'],
            'mode' => (($payload['mode'] ?? 'standard') === 'border_patrol') ? 'border_patrol' : 'standard',
            'points_limit' => (int)($payload['points_limit'] ?? 2000),
            'allow_special_characters' => !empty($payload['allow_special_characters']),
            'chaos_general_faction' => $evaluation['chaos_general_faction'] ?? null,
            'total_points' => $evaluation['total_points'],
            'character_count' => $evaluation['character_count'] ?? 0,
            'unit_count' => $evaluation['unit_count'] ?? 0,
            'valid' => $evaluation['valid'],
            'notes' => (string)($payload['notes'] ?? ''),
            'entries' => $payload['entries'] ?? [],
            'updated_at' => $now,
        ];

        $path = $this->storageDir . DIRECTORY_SEPARATOR . "{$id}.json";
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($path, $json) === false) {
            throw new RuntimeException("Impossible de sauvegarder la liste.");
        }
        return $record;
    }

    public function deleteRoster(string $id): bool
    {
        $safe = $this->sanitizeId($id);
        $path = $this->storageDir . DIRECTORY_SEPARATOR . "{$safe}.json";
        if (!is_file($path)) {
            return false;
        }
        return unlink($path);
    }

    private function sanitizeId(string $id): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $id) ?? '';
        if ($clean === '') {
            throw new RuntimeException("Identifiant de liste invalide.");
        }
        return substr($clean, 0, 80);
    }

    private function generateId(string $seed): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $seed) ?? 'roster');
        $slug = trim($slug, '_');
        if ($slug === '') {
            $slug = 'roster';
        }
        return substr($slug, 0, 32) . '_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
    }
}
