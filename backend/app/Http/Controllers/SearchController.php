<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\Tag;
use App\Services\GenealogyService;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SearchController extends Controller
{
    public function __construct(
        protected MediaService $mediaService,
        protected GenealogyService $genealogy,
    ) {}

    /**
     * Recherche unifiée : médias, personnes, albums et tags en une requête.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $query = $validated['q'];

        $userId = auth()->id();

        // Médias privés : on contraint l'hydratation aux médias du propriétaire.
        // On élargit le take() car le filtre user_id s'applique après le scoring
        // Scout (sinon on risque de perdre des résultats pertinents).
        $media = $this->safeSearch(fn () => Media::search($query)
            ->query(fn ($builder) => $builder->with('conversions')->where('user_id', $userId)->withoutClipSources())
            ->take(30)
            ->get()
            ->take(8));

        $media->each(function ($item) {
            $item->thumbnail_url = $this->mediaService->thumbnailUrl($item, ['thumbnail', 'small']);
        });

        return response()->json([
            'media' => $media->map(fn ($m) => [
                'id'            => $m->id,
                'original_name' => $m->original_name,
                'title'         => $m->title,
                'type'          => $m->type,
                'thumbnail_url' => $m->thumbnail_url,
            ])->values(),
            'people' => $this->rankedPeople($query),
            'albums' => $this->safeSearch(fn () => Album::search($query)
                ->query(fn ($builder) => $builder->where('user_id', $userId))
                ->take(30)->get()->take(5))
                ->map(fn ($a) => [
                    'id'          => $a->id,
                    'name'        => $a->name,
                    'description' => $a->description,
                ])->values(),
            'tags' => $this->safeSearch(fn () => Tag::search($query)->take(5)->get())
                ->map(fn ($t) => [
                    'id'    => $t->id,
                    'name'  => $t->name,
                    'color' => $t->color,
                ])->values(),
        ]);
    }

    /**
     * Exécute une recherche Scout en isolant les échecs (ex. index Meilisearch
     * absent quand un modèle n'a encore aucun enregistrement) : renvoie une
     * collection vide au lieu de faire échouer toute la recherche.
     */
    private function safeSearch(callable $search): \Illuminate\Support\Collection
    {
        try {
            return collect($search());
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * Personnes de la recherche globale, re-classées après Scout :
     *   1. pertinence textuelle — l'exact avant les voisins fautés (« rene
     *      kormann » avant « Renée Bormann » ou « Anna Maria ») ;
     *   2. proximité de parenté au user connecté (les proches d'abord) ;
     *   3. date de naissance décroissante (familles récentes = + de photos) ;
     *   4. nom.
     * On élargit le take() Scout pour avoir assez de candidats à re-trier avant
     * de couper à 5. La proximité reste un DÉPARTAGE derrière la pertinence :
     * un proche mal orthographié ne double pas l'exact recherché.
     */
    private function rankedPeople(string $query): \Illuminate\Support\Collection
    {
        // Fiches visibles seulement (autres cercles exclus) ; take élargi car
        // le filtre s'applique après Meilisearch.
        $people = $this->safeSearch(fn () => Person::search($query)
            // Cercle courant seulement : famille et amis sont deux mondes.
            ->query(fn ($b) => $b->inContext(auth()->user())->with('avatar.conversions')->withMatchedFacesCount())
            ->take(60)->get());

        if ($people->isEmpty()) {
            return collect();
        }

        $distance = $this->genealogy->closeness(auth()->user()->person_id);
        $normalizedQuery = $this->normalize($query);

        return $people
            ->sort(function (Person $a, Person $b) use ($distance, $normalizedQuery) {
                // Nom d'usage ou nom de naissance : le meilleur des deux.
                $ta = min($this->relevanceTier($a->name, $normalizedQuery), $this->relevanceTier($a->birthName() ?? '', $normalizedQuery));
                $tb = min($this->relevanceTier($b->name, $normalizedQuery), $this->relevanceTier($b->birthName() ?? '', $normalizedQuery));
                if ($ta !== $tb) {
                    return $ta <=> $tb;
                }

                $pa = $distance[$a->id] ?? PHP_FLOAT_MAX;
                $pb = $distance[$b->id] ?? PHP_FLOAT_MAX;
                if ($pa !== $pb) {
                    return $pa <=> $pb;
                }

                $da = $a->birth_date?->timestamp ?? PHP_INT_MIN;
                $db = $b->birth_date?->timestamp ?? PHP_INT_MIN;
                if ($da !== $db) {
                    return $db <=> $da; // récent d'abord
                }

                return strcmp($a->name, $b->name);
            })
            ->take(5)
            ->map(fn ($p) => [
                'id'         => $p->id,
                'name'       => $p->name,
                'avatar_url' => $this->personAvatarUrl($p),
            ])->values();
    }

    /**
     * Niveau de pertinence textuelle (plus bas = meilleur) : 0 exact, 1 tous les
     * mots de la requête sont des mots entiers du nom (« hofe » dans « marie
     * hofe »), 2 commence par la requête, 3 tous les mots présents, 4 sinon.
     * Insensible aux accents et à la casse (cohérent avec Meilisearch et le
     * helper client).
     */
    private function relevanceTier(string $name, string $normalizedQuery): int
    {
        $n = $this->normalize($name);
        if ($n === '') {
            return 4;
        }
        if ($n === $normalizedQuery) {
            return 0;
        }

        $tokens = array_values(array_filter(explode(' ', $normalizedQuery), fn ($t) => $t !== ''));
        $words = explode(' ', $n);
        if ($tokens && ! array_diff($tokens, $words)) {
            return 1;
        }
        if (str_starts_with($n, $normalizedQuery)) {
            return 2;
        }
        foreach ($tokens as $token) {
            if (! str_contains($n, $token)) {
                return 4;
            }
        }

        return $tokens ? 3 : 4;
    }

    /**
     * Minuscules, sans accents (translittération Str::ascii), espaces normalisés.
     */
    private function normalize(string $s): string
    {
        return preg_replace('/\s+/', ' ', trim(Str::lower(Str::ascii($s))));
    }

    /**
     * URL d'avatar d'une personne : photo de profil signée sinon (fallback)
     * le recadrage du visage tagué (endpoint people.faceAvatar). Nécessite
     * `avatar.conversions` et `matched_faces_count` chargés.
     */
    private function personAvatarUrl(Person $person): ?string
    {
        return $person->avatarUrl();
    }
}
