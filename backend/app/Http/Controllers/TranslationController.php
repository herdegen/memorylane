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
        $locale = $this->locale($request);
        $story->load(['chapters', 'questions']);
        $mediaIds = $story->mediaIds();
        $media = Media::accessibleBy($request->user())->whereIn('id', $mediaIds)->get(['id', 'title', 'transcription'])->keyBy('id');

        $texts = [$story->title, $story->summary, $story->credits, ...collect(preg_split('/\R/', (string) $story->disagreements))->map(fn ($l) => trim(ltrim(trim($l), '-•*')))->all()];
        foreach ($story->chapters as $c) {
            $texts[] = $c->title;
            $texts[] = $c->when_label;
            foreach ($c->blocks ?? [] as $b) {
                array_push($texts, $b['text'] ?? null, $b['cite'] ?? null, $b['caption'] ?? null);
            }
        }
        foreach ($story->questions as $q) {
            $texts[] = $q->text;
        }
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
        return response()->json(['locale' => $locale, 'texts' => $this->run([$person->notes], $locale)]);
    }

    private function locale(Request $request): string
    {
        $locale = $request->validate(['locale' => ['nullable', 'string']])['locale'] ?? app()->getLocale();
        abort_unless(Locales::supports($locale), 422);
        abort_unless(ContentTranslator::available(), 503, __('La traduction automatique n’est pas disponible.'));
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
        // Garde-fou : au plus 60 demandes de traduction par heure et par compte.
        $key = 'translations:'.auth()->id();
        abort_if(RateLimiter::tooManyAttempts($key, 60), 429, __('Trop de traductions demandées : réessayez dans un moment.'));
        RateLimiter::hit($key, 3600);
        try {
            $map = $this->translator->translate($texts, $locale);
        } catch (\Throwable $e) {
            report($e);
            abort(502, __('La traduction n’a pas pu être faite. Réessayez dans un moment.'));
        }

        return $map;
    }
}
