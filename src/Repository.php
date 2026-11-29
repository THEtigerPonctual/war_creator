<?php
declare(strict_types=1);

namespace WarCreator;

use RuntimeException;

class Repository
{
    private string $dataDir;
    private ?array $rulesCache = null;
    private ?array $indexCache = null;
    /** @var array<string, array> */
    private array $armyCache = [];

    public function __construct(?string $dataDir = null)
    {
        $this->dataDir = $dataDir ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data';
    }

    public function getRules(): array
    {
        if ($this->rulesCache === null) {
            $path = $this->dataDir . DIRECTORY_SEPARATOR . 'rules_v6.json';
            $this->rulesCache = $this->readJson($path);
        }
        return $this->rulesCache;
    }

    public function getArmiesIndex(): array
    {
        if ($this->indexCache === null) {
            $path = $this->dataDir . DIRECTORY_SEPARATOR . 'armies_index.json';
            $this->indexCache = $this->readJson($path);
        }
        return $this->indexCache;
    }

    public function getArmy(string $armyId): array
    {
        $safeId = preg_replace('/[^a-z0-9_]/', '', strtolower($armyId));
        if ($safeId === '' || $safeId !== $armyId) {
            throw new RuntimeException("Identifiant d'armée invalide : {$armyId}");
        }
        if (!isset($this->armyCache[$safeId])) {
            $path = $this->dataDir . DIRECTORY_SEPARATOR . 'armies' . DIRECTORY_SEPARATOR . "{$safeId}.json";
            if (!is_file($path)) {
                throw new RuntimeException("Armée introuvable : {$safeId}");
            }
            $this->armyCache[$safeId] = $this->readJson($path);
        }
        return $this->armyCache[$safeId];
    }

    public function getUnitsById(array $army): array
    {
        $map = [];
        foreach ($army['units'] ?? [] as $u) {
            $map[$u['id']] = $u;
        }
        foreach ($this->getMercenaryUnitsForArmy($army) as $mu) {
            $map[$mu['id']] = $mu;
        }
        return $map;
    }

    /**
     * Retourne les unités Mercenaires (Chiens de Guerre & Régiments de Renom) recrutables en choix Rare
     * par une armée V6 selon les règles officielles (Recueil 2002 / Chroniques 2004 / LA Ogres 2005).
     */
    public function getMercenaryUnitsForArmy(array $army): array
    {
        $armyId = (string)($army['id'] ?? '');
        if ($armyId === '' || $armyId === 'dogs_of_war') {
            return [];
        }
        if (isset($army['allows_mercenaries']) && !$army['allows_mercenaries']) {
            return [];
        }
        // Règle officielle V6 (LA Bretonnie p. 65) : la Bretonnie interdit totalement les Mercenaires.
        // L'Armée Tueuse de Karak Kadrin (Tempête du Chaos) dispose directement des Pirates de Long Drong en Spécial sans autres Mercenaires.
        if (in_array($armyId, ['bretonnia', 'slayer_army'], true)) {
            return [];
        }

        $dow = $this->getArmy('dogs_of_war');
        $goodOrder = ['empire', 'army_of_middenland', 'dwarfs_2001', 'dwarfs_2006', 'high_elves', 'high_elf_sea_patrol', 'wood_elves', 'lizardmen', 'lizardmen_southlands', 'cult_of_sotek', 'kislev'];
        $evilFactions = ['forces_of_chaos', 'chaos_dwarfs', 'skaven', 'clan_pestilens', 'dark_elves', 'cult_of_slaanesh', 'vampire_counts', 'army_of_sylvania'];
        $undeadFactions = ['vampire_counts', 'army_of_sylvania', 'tomb_kings'];
        $lizardFactions = ['lizardmen', 'lizardmen_southlands', 'cult_of_sotek'];
        $dwarfFactions = ['dwarfs_2001', 'dwarfs_2006', 'slayer_army'];
        $elfFactions = ['high_elves', 'high_elf_sea_patrol', 'wood_elves'];

        $excludedDowOnly = [
            'mercenary general', 'wizard lord', 'mercenary captain', 'hireling wizard',
            'paymaster', '0-1 paymasters bodyguard', 'paymasters bodyguard',
            'borgio', 'ghazak khan', 'lorenzo lupo', 'lucrezzia belladonna',
            'marco colombo', 'amazon serpent priestess', 'giants of albion',
        ];

        $genericMultiAllowed = [
            'pikemen', 'crossbowmen', 'duellists', 'heavy cavalry', 'light cavalry',
            'dwarfs', 'ogres', 'norse marauders', '0-1 halflings', 'halfling hot pot',
            'cannon', 'giant', 'ogre bulls', 'ironguts', 'leadbelchers', 'maneaters',
            'rhinox riders', 'fenbeasts',
        ];

        $result = [];
        foreach ($dow['units'] ?? [] as $u) {
            $en = strtolower((string)($u['name_en'] ?? ''));

            // Exclure les personnages / unités strictement réservés à l'armée Mercenaires pure
            $skip = false;
            foreach ($excludedDowOnly as $kw) {
                if (str_contains($en, $kw)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }

            // Éviter le doublon des unités Ogres Mercenaires dans l'armée Royaumes Ogres elle-même
            if ($armyId === 'ogre_kingdoms' && in_array($en, ['ogre bulls', 'ironguts', 'leadbelchers', 'maneaters', 'rhinox riders'], true)) {
                continue;
            }

            // Restrictions officielles V6 « Pour qui combattent-ils ? » par Régiment de Renom
            if (str_contains($en, 'long drong')) {
                if (!in_array($armyId, array_merge(['empire', 'army_of_middenland', 'kislev'], $dwarfFactions, $lizardFactions, $elfFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'ruglud')) {
                if (in_array($armyId, array_merge($dwarfFactions, $elfFactions, $lizardFactions, ['army_of_middenland']), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'oglah khan')) {
                if (in_array($armyId, array_merge($dwarfFactions, $elfFactions, $lizardFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'cursed company')) {
                if (in_array($armyId, $undeadFactions, true)) {
                    continue;
                }
            } elseif (str_contains($en, 'tichi')) {
                if (in_array($armyId, array_merge($evilFactions, $undeadFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'asarnil')) {
                if (in_array($armyId, array_merge(['high_elves', 'high_elf_sea_patrol'], $evilFactions, $undeadFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'truthsayer')) {
                if (in_array($armyId, $evilFactions, true)) {
                    continue;
                }
            } elseif (str_contains($en, 'dark emissary')) {
                if (in_array($armyId, $goodOrder, true)) {
                    continue;
                }
            } elseif (str_contains($en, 'gotrek')) {
                if (!in_array($armyId, ['empire', 'army_of_middenland', 'dwarfs_2001', 'dwarfs_2006', 'kislev'], true)) {
                    continue;
                }
            } elseif (str_contains($en, 'lumpin croop') || str_contains($en, 'halfling')) {
                if (in_array($armyId, array_merge($evilFactions, $undeadFactions, ['orcs_and_goblins']), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'mengil')) {
                // Officiel WD 318 / Chroniques : Mengil Manhide interdit aux Hauts Elfes, Elfes Sylvains, Nains et Bretonnie
                if (in_array($armyId, array_merge($dwarfFactions, $elfFactions), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'anakonda')) {
                // Officiel Lustrie / WD 308 : Amazones d'Anakonda recrutables par Hommes-Lézards, Ordre et Ogres (jamais Chaos/EN/Skavens/MV/O&G)
                if (in_array($armyId, array_merge($evilFactions, $undeadFactions, ['orcs_and_goblins']), true)) {
                    continue;
                }
            } elseif (str_contains($en, 'goblin hewer') || str_contains($en, 'malakai')) {
                // Officiel Tempête du Chaos 2004 : Faucheuse de Malakai recrutable par Empire, Middenland, Kislev (déjà présente nativement chez Nains / Tueurs)
                if (!in_array($armyId, ['empire', 'army_of_middenland', 'kislev'], true)) {
                    continue;
                }
            }

            // Détermination du choix et de la pondération officielle V6 en allié
            $slot = 'rare';
            $weights = ['rare' => 1];
            $isGeneric = in_array($en, $genericMultiAllowed, true);
            $maxPerArmy = $isGeneric ? ($u['max_per_army'] ?? null) : 1;

            if (str_contains($en, 'tichi') && in_array($armyId, $lizardFactions, true)) {
                // Officiel V6 : les Chevaucheurs de Tichi-Huichi comptent comme choix SPÉCIAL chez les Hommes-Lézards
                $slot = 'special';
                $weights = ['special' => 1];
            } elseif (str_contains($en, 'asarnil')) {
                // Officiel Chroniques 2004 : Asarnil coûte 2 choix Rares en allié d'une autre armée
                $slot = 'rare';
                $weights = ['rare' => 2];
            } elseif (str_contains($en, 'truthsayer') || str_contains($en, 'dark emissary') || str_contains($en, 'gotrek')) {
                // Officiel V6 : 1 choix Rare + 1 choix Héros
                $slot = 'rare';
                $weights = ['rare' => 1, 'hero' => 1];
            }

            $copy = $u;
            $copy['id'] = 'merc__' . $u['id'];
            $copy['slot'] = $slot;
            $copy['slot_weights'] = $weights;
            $copy['is_mercenary'] = true;
            $copy['is_regiment_of_renown'] = !$isGeneric;
            $copy['counts_toward_core'] = false;
            $copy['can_be_general'] = false;
            $copy['can_be_bsb'] = false;
            $copy['max_per_army'] = $maxPerArmy;
            $result[] = $copy;
        }

        return $result;
    }

    public function getMagicItemsForArmy(array $army): array
    {
        $rules = $this->getRules();
        $isDwarf = in_array($army['id'], ['dwarfs_2001', 'dwarfs_2006', 'slayer_army'], true);
        $items = [];
        if (!$isDwarf) {
            foreach ($rules['common_magic_items'] ?? [] as $it) {
                $items[$it['id']] = $it;
            }
        }
        foreach ($army['magic_items'] ?? [] as $it) {
            $items[$it['id']] = $it;
        }
        return $items;
    }

    public function getLoresForArmy(array $army): array
    {
        $rules = $this->getRules();
        $allowed = $army['lore_access'] ?? [];
        $result = [];
        foreach ($rules['lores_of_magic'] ?? [] as $lore) {
            if (in_array($lore['id'], $allowed, true)) {
                $result[] = $lore;
            }
        }
        return $result;
    }

    private function readJson(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("Fichier de données manquant : {$path}");
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Impossible de lire le fichier : {$path}");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException("JSON invalide dans : {$path}");
        }
        return $decoded;
    }
}
