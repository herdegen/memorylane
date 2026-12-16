<?php

namespace App\Services;

use App\Models\ContentTranslation;
use App\Support\ExternalHttp;
use App\Support\Locales;
use Illuminate\Support\Facades\Http;

/**
 * Traduction automatique des contenus écrits par la famille (DeepL). Seuls
 * les textes jamais traduits partent chez DeepL, par lots ; les noms de
 * personnes et de lieux sont laissés à DeepL, qui les respecte en général.
 * Sans clé (DEEPL_API_KEY), la traduction est indisponible.
 */
class ContentTranslator
{
    /** Code DeepL de la langue cible. */
    private const TARGET = ['fr' => 'FR', 'en' => 'EN-GB', 'es' => 'ES', 'de' => 'DE'];

    private const BATCH = 40;

    public static function available(): bool
    {
        return filled(config('services.deepl.key'));
    }

    /**
     * Traductions de plusieurs textes vers une langue : [texte d'origine =>
     * texte traduit], dans le même ordre. Un texte déjà dans la langue cible
     * est rendu tel quel.
     *
     * @param  list<string|null>  $texts
     * @return array<string, string>
     */
    public function translate(array $texts, string $locale): array
    {
        abort_unless(Locales::supports($locale), 422);
        $texts = array_values(array_unique(array_filter(array_map(fn ($t) => is_string($t) ? $t : null, $texts), fn ($t) => trim((string) $t) !== '')));
        if ($texts === []) {
            return [];
        }

        $hash = fn (string $t) => hash('sha256', $t);
        $known = ContentTranslation::where('target_locale', $locale)
            ->whereIn('source_hash', array_map($hash, $texts))
            ->pluck('text', 'source_hash');

        $missing = array_values(array_filter($texts, fn ($t) => ! isset($known[$hash($t)])));
        foreach (array_chunk($missing, self::BATCH) as $chunk) {
            foreach ($this->deepl($chunk, $locale) as $i => [$translated, $source]) {
                $row = ContentTranslation::updateOrCreate(
                    ['source_hash' => $hash($chunk[$i]), 'target_locale' => $locale],
                    ['text' => $translated, 'source_locale' => $source],
                );
                $known[$row->source_hash] = $row->text;
            }
        }

        $out = [];
        foreach ($texts as $t) {
            $out[$t] = $known[$hash($t)] ?? $t;
        }

        return $out;
    }

    /** @return list<array{0: string, 1: ?string}> texte traduit, langue détectée */
    private function deepl(array $texts, string $locale): array
    {
        $key = (string) config('services.deepl.key');
        $host = str_ends_with($key, ':fx') ? 'https://api-free.deepl.com' : 'https://api.deepl.com';

        $response = Http::withHeaders([
            'Authorization' => 'DeepL-Auth-Key '.$key,
            'User-Agent' => ExternalHttp::userAgent(),
        ])->timeout(60)->retry(2, 1500, throw: false)
            ->post($host.'/v2/translate', [
                'text' => $texts,
                'target_lang' => self::TARGET[$locale],
                'preserve_formatting' => true,
            ])->throw();

        return array_map(function ($t) use ($locale) {
            $source = strtolower(substr((string) ($t['detected_source_language'] ?? ''), 0, 2)) ?: null;

            return [(string) $t['text'], $source];
        }, $response->json('translations', []));
    }
}
