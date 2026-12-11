<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\Tag;
use App\Services\GenealogyService;
use App\Services\MediaService;
use App\Support\PersonRanking;
use Illuminate\Http\Request;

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
     * Personnes de la recherche globale, re-classées après Scout : dès que le
     * texte correspond vraiment, la proximité de parenté décide (voir
     * PersonRanking). On classe un large lot de fiches légères — un prénom
     * courant a des dizaines d'homonymes — avant de charger les 5 retenues.
     */
    private function rankedPeople(string $query): \Illuminate\Support\Collection
    {
        $user = auth()->user();
        // Cercle courant seulement : famille et amis sont deux mondes.
        $candidates = $this->safeSearch(fn () => Person::search($query)
            ->query(fn ($b) => $b->inContext($user))
            ->take(500)->get());

        if ($candidates->isEmpty()) {
            return collect();
        }

        $ids = PersonRanking::sort($candidates, $query, $this->genealogy->closeness($user->person_id))
            ->take(5)->pluck('id');
        $people = Person::whereIn('id', $ids)->with('avatar.conversions')->withMatchedFacesCount()->get()->keyBy('id');

        return $ids->map(fn ($id) => $people->get($id))->filter()
            ->map(fn (Person $p) => [
                'id'         => $p->id,
                'name'       => $p->name,
                'avatar_url' => $this->personAvatarUrl($p),
            ])->values();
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
