<?php

namespace App\Support;

/**
 * Langue probable d'un texte (fr, de, en, es), d'après ses petits mots les
 * plus courants. Sert à ne proposer ou ne faire une traduction que pour un
 * texte écrit dans une autre langue que celle visée. Null si on ne sait pas.
 */
class TextLanguage
{
    private const WORDS = [
        'fr' => ['le', 'la', 'les', 'des', 'est', 'et', 'une', 'du', 'que', 'qui', 'dans', 'pour', 'sur', 'avec', 'pas', 'au', 'il', 'elle', 'son', 'sa', 'ses', 'à', 'été', 'leur', 'mais', 'nous'],
        'de' => ['der', 'die', 'das', 'und', 'ist', 'den', 'dem', 'des', 'ein', 'eine', 'mit', 'von', 'zu', 'auf', 'nicht', 'sich', 'im', 'auch', 'wird', 'wurde', 'für', 'bei', 'als', 'seine', 'ihre'],
        'en' => ['the', 'and', 'of', 'to', 'is', 'was', 'in', 'that', 'with', 'for', 'his', 'her', 'on', 'at', 'by', 'from', 'were', 'which', 'this', 'are'],
        'es' => ['el', 'los', 'las', 'y', 'es', 'de', 'una', 'que', 'en', 'con', 'por', 'para', 'del', 'su', 'sus', 'se', 'fue', 'como', 'pero', 'lo'],
    ];

    public static function detect(?string $text): ?string
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower((string) $text), -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 4) {
            return null;
        }
        $scores = [];
        foreach (self::WORDS as $lang => $list) {
            $set = array_flip($list);
            $scores[$lang] = count(array_filter($words, fn ($w) => isset($set[$w])));
        }
        arsort($scores);
        [$best, $second] = array_values($scores) + [0, 0];

        return $best >= 2 && $best > $second * 1.3 ? array_key_first($scores) : null;
    }
}
