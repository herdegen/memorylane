<?php

namespace App\Services;

/**
 * Le texte d'un document découpé pour la liseuse : paragraphes, rattachés à
 * une page (« Page 03 » seul sur sa ligne, ou « Page 6 – … ») et à une langue
 * (ce qui suit « Traduction » est la traduction ; chaque page repart sur
 * l'original). Le texte reste stocké d'un bloc dans media.transcription
 * (cherchable) : on corrige un paragraphe en remplaçant ses octets.
 */
class DocumentText
{
    private const PAGE = '/^[=#*\s]*Page\s+0*(\d{1,4})[ \t]*(?:[–—-][ \t]*|(?=\n)|$)/u';

    private const TRANSLATION = '/^[=#*\s]*Traduction(?:\s+française)?[ \t]*(?::[ \t]*|(?=\n)|$)/u';

    /**
     * @return array{paragraphs: list<array{i:int, page:?int, lang:string, text:string, start:int, length:int}>, pages: list<int>, bilingual: bool}
     */
    public static function parse(?string $text): array
    {
        $text = str_replace("\r\n", "\n", (string) $text);
        $paragraphs = [];
        $pages = [];
        $page = null;
        $lang = 'original';
        $bilingual = false;

        foreach (preg_split('/\n[ \t]*(?:\n[ \t]*)+/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) as [$chunk, $offset]) {
            $trimmed = trim($chunk);
            if ($trimmed === '') {
                continue;
            }
            $start = $offset + strlen($chunk) - strlen(ltrim($chunk));

            if (preg_match(self::PAGE, $trimmed, $m)) {
                $page = (int) $m[1];
                $lang = 'original';
                if (! in_array($page, $pages, true)) {
                    $pages[] = $page;
                }
                [$trimmed, $start] = self::afterMarker($trimmed, $start, $m[0]);
                if ($trimmed === '') {
                    continue;
                }
            }
            if (preg_match(self::TRANSLATION, $trimmed, $m)) {
                $lang = 'translation';
                $bilingual = true;
                [$trimmed, $start] = self::afterMarker($trimmed, $start, $m[0]);
                if ($trimmed === '') {
                    continue;
                }
            }

            $paragraphs[] = [
                'i' => count($paragraphs),
                'page' => $page,
                'lang' => $lang,
                'text' => $trimmed,
                'start' => $start,
                'length' => strlen($trimmed),
            ];
        }

        return ['paragraphs' => $paragraphs, 'pages' => $pages, 'bilingual' => $bilingual];
    }

    /** Le paragraphe n° $index, ou null. */
    public static function paragraph(?string $text, int $index): ?array
    {
        return self::parse($text)['paragraphs'][$index] ?? null;
    }

    /**
     * Remplace le paragraphe n° $index s'il vaut toujours $before (sinon
     * quelqu'un l'a modifié entre-temps : null).
     */
    public static function replace(?string $text, int $index, string $before, string $after): ?string
    {
        $text = str_replace("\r\n", "\n", (string) $text);
        $p = self::parse($text)['paragraphs'][$index] ?? null;
        if (! $p || $p['text'] !== trim(str_replace("\r\n", "\n", $before))) {
            return null;
        }

        return substr_replace($text, self::clean($after), $p['start'], $p['length']);
    }

    /**
     * Texte saisi pour un paragraphe : une ligne vide en créerait un nouveau
     * (et décalerait tous les suivants), on la réduit à un retour à la ligne.
     */
    public static function clean(string $value): string
    {
        $value = trim(str_replace("\r\n", "\n", $value));

        return (string) preg_replace('/\n[ \t]*(?:\n[ \t]*)+/', "\n", $value);
    }

    /** Une saisie qui commence comme « Page 3 » ou « Traduction » changerait le découpage. */
    public static function looksLikeMarker(string $value): bool
    {
        $value = self::clean($value);

        return (bool) (preg_match(self::PAGE, $value) || preg_match(self::TRANSLATION, $value));
    }

    private static function afterMarker(string $trimmed, int $start, string $marker): array
    {
        $rest = substr($trimmed, strlen($marker));
        $lead = strlen($rest) - strlen(ltrim($rest));

        return [trim($rest), $start + strlen($marker) + $lead];
    }
}
