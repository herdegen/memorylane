<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\Story;
use App\Models\Tag;
use App\Services\AlbumPlaces;
use App\Services\GenealogyService;
use App\Services\MediaService;
use App\Support\PersonRanking;
use App\Support\TextMatch;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class SearchController extends Controller
{
    /** Le moteur a échoué au moins une fois pendant cette requête. */
    private bool $failed = false;

    public function __construct(
        protected MediaService $mediaService,
        protected GenealogyService $genealogy,
        protected AlbumPlaces $albumPlaces,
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

        // Ce qui PORTE le nom cherché, puis ce qui en parle seulement : « metz »
        // ne doit pas donner Roger parce qu'une note dit qu'il y est mort, sans
        // le dire. Les simples mentions vont à la fin, avec le passage.
        $people = $this->rankedPeople($query);
        $albumIds = Album::accessibleBy($user)->inContext($user)->pluck('albums.id')->unique()->values()->all();
        $places = $this->albumPlaces->main($albumIds)->map(fn ($p) => $p['place'])->filter();
        $foundAlbums = $this->searchWithin(Album::class, $query, fn () => collect($albumIds), 40);
        // Pas d'histoires dans un cercle d'amis (même règle que le menu).
        $foundStories = $user->currentCircle()?->isFriends()
            ? collect()
            : $this->searchWithin(Story::class, $query, fn () => Story::inContext($user)->pluck('stories.id'), 12, ['chapters']);

        // Mots entiers seulement : « paul » ne propose pas Saint-Paulien.
        $here = $places->filter(fn ($place) => TextMatch::hasWords($place, $query));
        $albums = $this->named($foundAlbums, fn ($a) => $a->name, $query);
        // Albums pris dans un lieu qui porte ce nom, même si leur titre n'en dit rien.
        $albums = $albums->concat(
            $here->isEmpty() ? [] : Album::whereIn('id', $here->keys()->diff($albums->pluck('id')))->withMax('media as last_at', 'taken_at')->get()->sortByDesc('last_at')
        );
        $stories = $this->named($foundStories, fn ($s) => $s->title, $query)->take(3);

        $payload = [
            'media' => $media->map(fn ($m) => [
                'id'            => $m->id,
                'original_name' => $m->original_name,
                'title'         => $m->title,
                'type'          => $m->type,
                'thumbnail_url' => $m->thumbnail_url,
            ])->values(),
            'people' => $people['named'],
            // Le lieu lui-même : tous ses albums, sur la carte.
            'places' => $here->isEmpty() ? [] : [[
                'query' => $query,
                'names' => $here->map(fn ($p) => trim(explode(',', $p)[0]))->countBy()->sortDesc()->keys()->take(2)->implode(', '),
                'count' => $here->count(),
            ]],
            'albums' => $albums->take(6)->map(fn ($a) => [
                'id'          => $a->id,
                'name'        => $a->name,
                'description' => isset($places[$a->id]) ? trim(explode(',', $places[$a->id])[0]) : $a->description,
            ])->values(),
            'stories' => $stories->map(fn ($s) => [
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
            'mentions' => collect($people['mentions'])
                ->concat($foundStories->whereNotIn('id', $stories->pluck('id'))->map(fn ($s) => $this->mention(
                    "/stories/{$s->id}", $s->title,
                    $s->summary.' '.$s->chapters->map(fn ($c) => $c->title.' '.collect($c->blocks)->pluck('text')->filter()->implode(' '))->implode(' '), $query)))
                ->concat($foundAlbums->whereNotIn('id', $albums->pluck('id'))->map(fn ($a) => $this->mention("/albums/{$a->id}", $a->name, $a->description, $query)))
                ->filter()->take(6)->values(),
        ];

        // Moteur en panne et rien à montrer : le dire, plutôt qu'un faux
        // « Aucun résultat ».
        abort_if($this->failed && collect($payload)->every(fn ($group) => count($group) === 0), 503, __('La recherche est momentanément indisponible.'));

        return response()->json($payload);
    }

    /**
     * Résultats dont le NOM contient tous les mots cherchés ; à défaut, ceux qui
     * en contiennent une partie.
     */
    private function named(Collection $found, callable $name, string $query): Collection
    {
        $scores = $found->mapWithKeys(fn ($m) => [$m->id => TextMatch::score($name($m), $query)]);
        $best = $scores->max() ?? 0;

        return $best === 0 ? collect() : $found->filter(fn ($m) => $scores[$m->id] === $best)->values();
    }

    /** « Mentionné dans » : lien, titre et passage ; null si le texte ne le dit pas. */
    private function mention(string $url, string $title, ?string $text, string $query): ?array
    {
        $excerpt = TextMatch::excerpt($text, $query);

        return $excerpt === null ? null : ['url' => $url, 'title' => $title, 'excerpt' => $excerpt];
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
     *
     * @return array{named: Collection, mentions: Collection}
     */
    private function rankedPeople(string $query): array
    {
        $user = auth()->user();
        // Cercle courant seulement : famille et amis sont deux mondes.
        $candidates = $this->safeSearch(fn () => Person::search($query)
            ->query(fn ($b) => $b->inContext($user))
            ->take(500)->get());

        if ($candidates->isEmpty()) {
            return ['named' => collect(), 'mentions' => collect()];
        }

        $sorted = PersonRanking::sort($candidates, $query, $this->genealogy->closeness($user->person_id));
        $named = $this->named($sorted, fn (Person $p) => trim($p->name.' '.$p->birthName().' '.$p->maiden_name), $query)->take(5);
        $ids = $named->pluck('id');
        $mentions = $sorted->whereNotIn('id', $ids)
            ->map(fn (Person $p) => $this->mention("/people/{$p->id}", $p->name, $p->notes, $query))
            ->filter()->take(3)->values();
        $people = Person::whereIn('id', $ids)->with('avatar.conversions')->withMatchedFacesCount()->get()->keyBy('id');

        return ['mentions' => $mentions, 'named' => $ids->map(fn ($id) => $people->get($id))->filter()
            ->map(fn (Person $p) => [
                'id'         => $p->id,
                'name'       => $p->name,
                // Années de vie : distingue les homonymes.
                'years'      => $this->lifeYears($p),
                // Trouvée par son nom de naissance : le dire.
                'born_as'    => TextMatch::score($p->name, $query) < 2 && TextMatch::score($p->maiden_name, $query) > 0 ? $p->maiden_name : null,
                'avatar_url' => $this->personAvatarUrl($p),
            ])->values()];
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
