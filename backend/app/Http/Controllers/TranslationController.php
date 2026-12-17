<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Person;
use App\Models\Story;
use App\Services\ContentTranslator;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Traduction automatique, à la demande, des contenus qu'on a le droit de
 * lire : une histoire, une photo ou un document, les notes d'une fiche.
 * La réponse reprend la forme du contenu, champ par champ.
 */
class TranslationController extends Controller
{
    public function __construct(private ContentTranslator $translator) {}

    public function story(Request $request, Story $story)
    {
        abort_unless($story->isVisibleTo($request->user()), 404);
        // Une histoire est traduite à l'enregistrement : sans clé, on rend ce qui l'est déjà.
        $locale = $this->locale($request, requireKey: false);
        $mediaIds = $story->mediaIds();
        $media = Media::accessibleBy($request->user())->whereIn('id', $mediaIds)->get(['id', 'title', 'transcription'])->keyBy('id');

        $texts = ContentTranslator::storyTexts($story);
        foreach ($media as $m) {
            array_push($texts, $m->title, $m->transcription);
        }
        return response()->json(['locale' => $locale, 'texts' => $this->run($texts, $locale)]);
    }

    public function media(Request $request, Media $media)
    {
        Gate::authorize('view', $media);
        $locale = $this->locale($request);
        return response()->json(['locale' => $locale, 'texts' => $this->run([$media->title, $media->description, $media->transcription], $locale)]);
    }

    public function person(Request $request, Person $person)
    {
        abort_unless(Person::visibleTo($request->user())->whereKey($person->id)->exists(), 404);
        $locale = $this->locale($request);
        // Notes traduites ligne à ligne : les mentions répétées d'une fiche à
        // l'autre (« D'après l'arbre Geneanet… ») ne le sont qu'une fois.
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $person->notes)), 'strlen'));

        return response()->json(['locale' => $locale, 'texts' => $this->run($lines, $locale)]);
    }

    /**
     * Traductions déjà faites de textes que le lecteur a sous les yeux
     * (moments de la frise, albums) : jamais d'appel à DeepL ici.
     */
    public function lookup(Request $request)
    {
        $data = $request->validate([
            'texts' => ['required', 'array', 'max:400'],
            'texts.*' => ['nullable', 'string', 'max:5000'],
        ]);
        $locale = $this->locale($request);
        $texts = array_values(array_filter($data['texts'], fn ($t) => is_string($t) && trim($t) !== ''));

        return response()->json(['locale' => $locale, 'texts' => $this->translator->translate($texts, $locale, fetch: false)]);
    }

    // Sans clé DeepL : seulement les traductions déjà faites (à la main).
    private function locale(Request $request, bool $requireKey = false): string
    {
        $locale = $request->validate(['locale' => ['nullable', 'string']])['locale'] ?? app()->getLocale();
        abort_unless(Locales::supports($locale), 422);
        abort_if($requireKey && ! ContentTranslator::available(), 503, __('La traduction automatique n’est pas disponible.'));
        abort_if($request->user()->isGuest() || $request->user()->simple_mode, 403);

        return $locale;
    }

    /**
     * Traduit les textes (par lots) : [texte d'origine => traduction]. Les
     * lignes d'un texte multiligne (désaccords) sont aussi traduites une à une.
     *
     * @return array<string, string>
     */
    private function run(array $texts, string $locale): array
    {
        // Garde-fou : au plus 60 demandes de traduction DeepL par heure et par compte.
        if (ContentTranslator::available()) {
            $key = 'translations:'.auth()->id();
            abort_if(RateLimiter::tooManyAttempts($key, 60), 429, __('Trop de traductions demandées : réessayez dans un moment.'));
            RateLimiter::hit($key, 3600);
        }
        try {
            $map = $this->translator->translate($texts, $locale);
        } catch (\Throwable $e) {
            report($e);
            abort(502, __('La traduction n’a pas pu être faite. Réessayez dans un moment.'));
        }

        return $map;
    }
}
