<?php
declare(strict_types=1);

namespace WarCreator;

class CombatSimulator
{
    /**
     * Simulateur officiel Warhammer Fantasy Battles 6e édition (Livre de Règles p. 60, 67, 70).
     */
    public function simulate(array $in): array
    {
        $mode = ($in['mode'] ?? 'melee') === 'shooting' ? 'shooting' : 'melee';
        $attacks = max(1, min(100, (int)($in['attacks'] ?? 10)));
        $wsAtt = max(1, min(10, (int)($in['ws_att'] ?? 4)));
        $bsAtt = max(1, min(10, (int)($in['bs_att'] ?? 3)));
        $wsDef = max(1, min(10, (int)($in['ws_def'] ?? 3)));
        $str = max(1, min(10, (int)($in['strength'] ?? 3)));
        $tough = max(1, min(10, (int)($in['toughness'] ?? 3)));
        $armourSave = (int)($in['armour_save'] ?? 5); // 7 = aucune sauvegarde
        $wardSave = (int)($in['ward_save'] ?? 7);     // 7 = aucune invulnérable

        // Modificateurs officiels V6
        $hatred = !empty($in['hatred']);                // Relance jets pour toucher ratés (CàC)
        $poison = !empty($in['poison']);                // 6 pour toucher = blesse auto
        $killingBlow = !empty($in['killing_blow']);     // 6 pour blesser = ignore armure (infanterie)
        $greatWeapon = !empty($in['great_weapon']);     // +2 Force
        $lanceCharge = !empty($in['lance_charge']);     // +2 Force en charge
        $armourPiercing = !empty($in['armour_piercing']); // -1 supplémentaire à la Svg d'armure
        $shootMod = (int)($in['shoot_mod'] ?? 0);       // ex: -1 mouvement, -1 longue portée, -1 couvert

        if ($greatWeapon) $str = min(10, $str + 2);
        if ($lanceCharge) $str = min(10, $str + 2);

        // 1. Jet pour Toucher officiel V6 (Livre de Règles p. 59 & 67)
        if ($mode === 'melee') {
            $toHit = $this->meleeToHitTarget($wsAtt, $wsDef);
            $pHitBase = $this->probD6($toHit);
            $pHit = $hatred ? ($pHitBase + (1.0 - $pHitBase) * $pHitBase) : $pHitBase;
            // En V6, un 6 obtenu sur une relance (Haine) déclenche aussi les Attaques Empoisonnées
            $pSix = $hatred ? ((1.0 / 6.0) + (1.0 - $pHitBase) * (1.0 / 6.0)) : (1.0 / 6.0);
            $pPoisonAutoWound = ($poison && $toHit <= 6) ? $pSix : 0.0;
        } else {
            $rawTarget = 7 - $bsAtt - $shootMod; // shootMod est négatif (-1, -2...)
            $toHit = max(2, $rawTarget);
            if ($toHit <= 6) {
                $pHit = $this->probD6($toHit);
                $pPoisonAutoWound = ($poison && $toHit <= 6) ? (1.0 / 6.0) : 0.0;
            } else {
                // Tir V6 > 6+ : nécessite 6 puis relance (7+ = 6 puis 4+, 8+ = 6 puis 5+, 9+ = 6 puis 6+, 10+ impossible)
                $secondMap = [7 => 4, 8 => 5, 9 => 6];
                $pHit = isset($secondMap[$toHit]) ? (1.0 / 6.0) * $this->probD6($secondMap[$toHit]) : 0.0;
                $pPoisonAutoWound = 0.0; // En V6, Poison ne fonctionne pas si 7+ pour toucher
            }
        }

        // 2. Jet pour Blesser officiel V6 (Force vs Endurance)
        $toWound = $this->toWoundTarget($str, $tough);
        $pWound = $toWound !== null ? $this->probD6($toWound) : 0.0;

        // 3. Modificateur de Sauvegarde d'Armure officiel V6 (Force 4 = -1, Force 5 = -2, etc.)
        $saveMod = max(0, $str - 3) + ($armourPiercing ? 1 : 0);
        $effectiveArmour = ($armourSave <= 6) ? ($armourSave + $saveMod) : 7;
        $pFailArmour = ($effectiveArmour <= 6) ? (1.0 - $this->probD6($effectiveArmour)) : 1.0;
        $pFailWard = ($wardSave <= 6) ? (1.0 - $this->probD6($wardSave)) : 1.0;

        // Calcul précis des espérances (séparation propre Poison vs Coup Fatal V6 : les blessures auto Poison ne lancent pas le jet pour blesser)
        $expectedHits = $attacks * $pHit;
        $poisonAutoWounds = ($poison && $pPoisonAutoWound > 0) ? ($attacks * $pPoisonAutoWound) : 0.0;
        $normalHits = max(0.0, $expectedHits - $poisonAutoWounds);
        $normalWounds = $normalHits * $pWound;
        $expectedWounds = $poisonAutoWounds + $normalWounds;

        if ($killingBlow && $mode === 'melee' && $toWound !== null) {
            // 1/6 des touches normales qui lancent pour blesser sont des Coups Fatals (ignorent l'armure, invulnérable autorisée)
            $kbWounds = $normalHits * (1.0 / 6.0);
            $nonKbWounds = max(0.0, $normalWounds - $kbWounds) + $poisonAutoWounds;
            $expectedUnsaved = ($kbWounds * $pFailWard) + ($nonKbWounds * $pFailArmour * $pFailWard);
        } else {
            $expectedUnsaved = $expectedWounds * $pFailArmour * $pFailWard;
        }

        return [
            'mode' => $mode,
            'attacks' => $attacks,
            'effective_strength' => $str,
            'to_hit' => $toHit <= 9 ? "{$toHit}+" : 'Impossible',
            'to_wound' => $toWound !== null ? "{$toWound}+" : 'Impossible',
            'armour_modifier' => $saveMod > 0 ? "-{$saveMod}" : '0',
            'effective_armour_save' => $effectiveArmour <= 6 ? "{$effectiveArmour}+" : 'Aucune',
            'ward_save' => $wardSave <= 6 ? "{$wardSave}+" : 'Aucune',
            'expected_hits' => round($expectedHits, 2),
            'expected_wounds' => round($expectedWounds, 2),
            'expected_casualties' => round($expectedUnsaved, 2),
        ];
    }

    /**
     * Table Pour Toucher Corps à Corps officielle V6 (Livre de Règles p. 67).
     */
    private function meleeToHitTarget(int $wsAtt, int $wsDef): int
    {
        if ($wsAtt > $wsDef) return 3;
        if ($wsDef > ($wsAtt * 2)) return 5;
        return 4;
    }

    /**
     * Table Pour Blesser officielle V6 (Livre de Règles p. 67).
     */
    private function toWoundTarget(int $str, int $tough): ?int
    {
        $diff = $str - $tough;
        if ($diff >= 2) return 2;
        if ($diff === 1) return 3;
        if ($diff === 0) return 4;
        if ($diff === -1) return 5;
        if ($diff === -2 || $diff === -3) return 6;
        return null; // Impossible si F <= E - 4
    }

    private function probD6(int $target): float
    {
        if ($target <= 1) return 1.0;
        if ($target > 6) return 0.0;
        return (7 - $target) / 6.0;
    }
}
