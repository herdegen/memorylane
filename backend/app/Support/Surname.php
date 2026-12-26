<?php

namespace App\Support;

/**
 * Nom de famille en capitales, comme sur les actes : « Duband » → « DUBAND »,
 * « Le Goff » → « LE GOFF ». Les particules écrites en minuscules le restent
 * (« de REILHAC », « d'HAILLE ») ; un nom à surnom ou à variante (« GAINET dit
 * MESLOYE », « WEISS ou WEIS ») n'est pas retouché.
 */
class Surname
{
    private const PARTICLES = ['de', 'du', 'des', 'la', 'le', 'les', 'von', 'van', 'der', 'den', 'zu'];
    private const LEAVE = '/(^|[\s(])(dit|dite|ou|appelé|veuve|der)([\s)]|$)/iu';

    public static function format(?string $name): ?string
    {
        $name = $name === null ? null : trim($name);
        if ($name === null || $name === '' || preg_match(self::LEAVE, $name)) {
            return $name;
        }

        // « de Reilhac », « COLARD de CHAMPVANS » : particules voulues en
        // minuscules ; « De angulo de garcia » : simple saisie, tout monte.
        $words = preg_split('/\s+/u', $name);
        $isParticle = fn (string $w) => in_array($w, self::PARTICLES, true);
        $keep = $isParticle($words[0])
            || collect($words)->reject($isParticle)->every(fn ($w) => $w === mb_strtoupper($w));

        return implode(' ', array_map(function (string $word) use ($isParticle, $keep) {
            if ($keep && $isParticle($word)) {
                return $word;
            }
            // d'Haille → d'HAILLE
            if (preg_match('/^(d[\'’])(.+)$/u', $word, $m)) {
                return $m[1].mb_strtoupper($m[2]);
            }

            return mb_strtoupper($word);
        }, $words));
    }
}
