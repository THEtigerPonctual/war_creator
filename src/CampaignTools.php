<?php
declare(strict_types=1);

namespace WarCreator;

/** Outils communs aux campagnes partagées de Necromunda, Battle et 40K. */
class CampaignTools
{
    /** Sans 0/O ni 1/I/L, pour un code facile à dicter. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 10;

    public static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        return $code;
    }

    public static function cleanCode(string $code): string
    {
        return (string)preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
    }

    /**
     * Associe les participants au hasard : chacun affronte en priorité quelqu'un qu'il a peu rencontré.
     *
     * @param list<string> $pool identifiants à associer
     * @param array<string, array<string, int>> $met nombre de rencontres entre deux participants
     * @param array<string, int> $played nombre de rencontres de chacun
     * @return array{0: list<array{0: string, 1: string}>, 1: string|null} paires, et participant au repos si le nombre est impair
     */
    public static function pair(array $pool, array $met, array $played): array
    {
        shuffle($pool);
        // Celui qui se repose est celui qui a le plus joué, donc le dernier servi.
        usort($pool, static fn(string $x, string $y): int => ($played[$x] ?? 0) <=> ($played[$y] ?? 0));
        $rest = count($pool) % 2 === 1 ? array_pop($pool) : null;
        $pairs = [];
        while ($pool !== []) {
            $one = array_shift($pool);
            $best = 0;
            foreach ($pool as $i => $other) {
                if (($met[$one][$other] ?? 0) < ($met[$one][$pool[$best]] ?? 0)) {
                    $best = $i;
                }
            }
            $pairs[] = [$one, array_splice($pool, $best, 1)[0]];
        }
        return [$pairs, $rest];
    }
}
