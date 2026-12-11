<?php

namespace App\Support;

use App\Models\Person;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Classement des personnes trouvées par une recherche, aligné sur le helper
 * des sélecteurs (resources/js/utils/personSearch.js) : dès que le texte
 * correspond vraiment, le plus proche parent passe devant. « marie » donne sa
 * grand-mère Marie-Anne avant une lointaine « Marie NEU ».
 */
class PersonRanking
{
    /**
     * @param  Collection<int, Person>  $people
     * @param  array<string, float>  $closeness  id → proximité (plus petit = plus proche)
     */
    public static function sort(Collection $people, string $query, array $closeness): Collection
    {
        $q = self::normalize($query);

        return $people->sortBy(function (Person $p) use ($q, $closeness) {
            $names = array_filter([self::normalize($p->name ?? ''), self::normalize($p->birthName() ?? '')]);

            return [
                self::tier($names, $q),
                $closeness[$p->id] ?? PHP_FLOAT_MAX,
                // À proximité égale : le nom le plus près du texte tapé, puis
                // le plus récent (familles d'aujourd'hui = plus de photos).
                $names ? min(array_map(fn ($n) => abs(mb_strlen($n) - mb_strlen($q)), $names)) : PHP_INT_MAX,
                -($p->birth_date?->timestamp ?? PHP_INT_MIN + 1),
                $p->name,
            ];
        })->values();
    }

    /**
     * 0 chaque mot tapé est un mot du nom ou en commence un, 1 les mots tapés
     * sont contenus ailleurs dans le nom, 2 sinon (faute de frappe, notes…).
     */
    private static function tier(array $names, string $q): int
    {
        $tokens = array_filter(explode(' ', $q), fn ($t) => $t !== '');
        $words = explode(' ', implode(' ', $names));
        $every = fn (callable $test) => collect($tokens)->every(fn ($t) => collect($words)->contains(fn ($w) => $test($w, $t)));

        return match (true) {
            ! $tokens || ! $names => 2,
            $every(str_starts_with(...)) => 0,
            $every(str_contains(...)) => 1,
            default => 2,
        };
    }

    /** Minuscules sans accents ; tirets, apostrophes et ponctuation valent une espace. */
    private static function normalize(string $s): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($s))));
    }
}
