<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\Story;
use App\Models\Tag;
use App\Services\GenealogyService;
use App\Services\MediaService;
use App\Support\PersonRanking;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class SearchController extends Controller
{
    /** Le moteur a échoué au moins une fois pendant cette requête. */
    private bool $failed = false;

    public function __construct(
        protected MediaService $mediaService,
        protected GenealogyService $genealogy,
    ) {}

    /**
     * Recherche unifiée du cercle affiché : personnes, albums, histoires, tags
     * et photos que le compte a le droit de VOIR (pas seulement les siens : la
     * plupart des membres n'ont rien envoyé eux-mêmes).
     *
     * Les droits sont calculés en base puis donnés au moteur en filtre : trier
     * après coup perdrait des résultats, le moteur n'en rendant que quelques-uns.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $query = $validated['q'];
        $user = $request->user();

        $media = $this->searchWithin(Media::class, $query, fn () => Media::inContext($user)->pluck('media.id'), 8, ['conversions']);
        $media->each(function ($item) {
            $item->thumbnail_url = $this->mediaService->thumbnailUrl($item, ['thumbnail', 'small']);
        });

        $payload = [
            'media' => $media->map(fn ($m) => [
                'id'            => $m->id,
                'original_name' => $m->original_name,
                'title'         => $m->title,
                'type'          => $m->type,
                'thumbnail_url' => $m->thumbnail_url,
            ])->values(),
            'people' => $this->rankedPeople($query),
            'albums' => $this->searchWithin(Album::class, $query, fn () => Album::accessibleBy($user)->inContext($user)->pluck('albums.id'), 5)
                ->map(fn ($a) => [
                    'id'          => $a->id,
                    'name'        => $a->name,
                    'description' => $a->description,
                ])->values(),
            // Pas d'histoires dans un cercle d'amis (même règle que le menu).
            'stories' => $user->currentCircle()?->isFriends() ? [] : $this->searchWithin(Story::class, $query, fn () => Story::inContext($user)->pluck('stories.id'), 3)
                ->map(fn ($s) => [
                    'id'      => $s->id,
                    'title'   => $s->title,
                    'summary' => $s->summary,
                ])->values(),
            // Un tag ouvre « Mes photos » : seulement ceux de mes photos.
            'tags' => $this->searchWithin(Tag::class, $query, fn () => Tag::whereHas('media', fn ($m) => $m->where('user_id', $user->id))->pluck('tags.id'), 5)
                ->map(fn ($t) => [
                    'id'    => $t->id,
                    'name'  => $t->name,
                    'color' => $t->color,
                ])->values(),
        ];

        // Moteur en panne et rien à montrer : le dire, plutôt qu'un faux
        // « Aucun résultat ».
        abort_if($this->failed && collect($payload)->every(fn ($group) => count($group) === 0), 503, __('La recherche est momentanément indisponible.'));

        return response()->json($payload);
    }

    /** Recherche limitée à une liste d'identifiants autorisés. */
    private function searchWithin(string $model, string $query, callable $allowed, int $limit, array $with = []): Collection
    {
        return $this->safeSearch(function () use ($model, $query, $allowed, $limit, $with) {
            $ids = $allowed()->unique()->values()->all();

            return $ids === [] ? [] : $model::search($query)
                ->whereIn('id', $ids)
                ->query(fn ($builder) => $builder->with($with))
                ->take($limit)
                ->get();
        });
    }

    /**
     * Isole les échecs du moteur (index absent, panne) : les autres groupes
     * restent affichés, et l'échec est retenu pour ne pas être passé sous silence.
     */
    private function safeSearch(callable $search): Collection
    {
        try {
            return collect($search());
        } catch (\Throwable $e) {
            report($e);
            $this->failed = true;

            return collect();
        }
    }

    /**
     * Personnes de la recherche globale, re-classées après Scout : dès que le
     * texte correspond vraiment, la proximité de parenté décide (voir
     * PersonRanking). On classe un large lot de fiches légères — un prénom
     * courant a des dizaines d'homonymes — avant de charger les 5 retenues.
     */
    private function rankedPeople(string $query): Collection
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
                // Années de vie : distingue les homonymes.
                'years'      => $this->lifeYears($p),
                'avatar_url' => $this->personAvatarUrl($p),
            ])->values();
    }

    private function lifeYears(Person $p): ?string
    {
        $birth = $p->birth_date?->format('Y');
        $death = $p->death_date?->format('Y');

        return match (true) {
            $birth && $death => "$birth – $death",
            (bool) $birth => $birth,
            (bool) $death => "† $death",
            default => null,
        };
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
