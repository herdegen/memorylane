<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Pourquoi un résultat de recherche correspond : dans son nom, ou seulement
 * mentionné dans un texte. Sans accents ni casse, faute de frappe tolérée
 * dans les noms (mêmes seuils que les index : 1 faute dès 4 lettres, 2 dès 6).
 */
class TextMatch
{
    /** 2 : tous les mots cherchés sont dans le nom ; 1 : une partie ; 0 : aucun. */
    public static function score(?string $name, string $query): int
    {
        $tokens = self::words($query);
        $words = self::words($name);
        if ($tokens === [] || $words === []) {
            return 0;
        }
        $found = count(array_filter($tokens, fn ($t) => self::inWords($t, $words)));

        return match (true) {
            $found === count($tokens) => 2,
            $found > 0 => 1,
            default => 0,
        };
    }

    /**
     * Passage d'un texte où figure le premier mot cherché (« … Décédé à Metz
     * le 11 janvier… »), ou null si un des mots n'y est pas. Pas de faute
     * tolérée ici : dans un long texte, tout finirait par correspondre.
     */
    public static function excerpt(?string $text, string $query, int $around = 45): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
        $tokens = self::words($query);
        if ($text === '' || $tokens === []) {
            return null;
        }
        // Plié caractère par caractère : les positions restent celles du texte.
        $chars = mb_str_split($text);
        $folded = '';
        $origin = [];
        foreach ($chars as $i => $c) {
            $f = preg_replace('/[^a-z0-9]/', ' ', Str::lower(Str::ascii($c))) ?: ' ';
            foreach (str_split($f) as $x) {
                $folded .= $x;
                $origin[] = $i;
            }
        }
        $at = null;
        foreach ($tokens as $t) {
            if (! preg_match('/(?<![a-z0-9])'.preg_quote($t, '/').'/', $folded, $m, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $at ??= $origin[$m[0][1]];
        }
        $from = max(0, $at - $around);
        $to = min(count($chars), $at + mb_strlen($tokens[0]) + $around);
        $cut = implode('', array_slice($chars, $from, $to - $from));
        // Pas de mot coupé en deux aux extrémités.
        $cut = $from > 0 ? preg_replace('/^\S*\s/u', '', $cut) : $cut;
        $cut = $to < count($chars) ? preg_replace('/\s\S*$/u', '', $cut) : $cut;

        return ($from > 0 ? '…' : '').trim($cut).($to < count($chars) ? '…' : '');
    }

    /** Chaque mot cherché est un mot entier du nom, sans faute tolérée. */
    public static function hasWords(?string $name, string $query): bool
    {
        $tokens = self::words($query);

        return $tokens !== [] && array_diff($tokens, self::words($name)) === [];
    }

    private static function inWords(string $token, array $words): bool
    {
        $n = strlen($token);
        $typos = $n >= 6 ? 2 : ($n >= 4 ? 1 : 0);
        foreach ($words as $w) {
            if (str_contains($w, $token)) {
                return true;
            }
            if ($typos && $w[0] === $token[0] && (levenshtein($token, $w) <= $typos || levenshtein($token, substr($w, 0, $n)) <= $typos - 1)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function words(?string $s): array
    {
        return preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii((string) $s)), -1, PREG_SPLIT_NO_EMPTY);
    }
}
