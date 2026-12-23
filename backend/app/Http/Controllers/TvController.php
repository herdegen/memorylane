<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\Story;
use App\Models\TvDevice;
use App\Models\User;
use App\Models\VoiceNote;
use App\Services\AlbumDiscovery;
use App\Services\GenealogyService;
use App\Services\MediaService;
use App\Services\QuestService;
use App\Support\PersonRanking;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Interface télévision (/tv/ecran) : « vue à 3 mètres », télécommande. Rien
 * à saisir, rien à envoyer : regarder les albums et les souvenirs, lancer un
 * diaporama, jouer à « Qui est-ce ? ». Mêmes droits de lecture qu'un membre
 * (cercle de la TV) ; les restrictions de la session sont dans RestrictTv.
 */
class TvController extends Controller
{
    /** Médias chargés au plus pour une visionneuse (album, proche, souvenirs). */
    private const ITEMS_LIMIT = 1500;

    /** Relations chargées pour un média de visionneuse. */
    /** Relations d'une photo à l'écran ; seuls les albums que le compte peut ouvrir (leur nom sert de légende). */
    private static function itemRelations(User $user): array
    {
        return ['conversions', 'people', 'albums' => fn ($q) => $q->accessibleBy($user), 'voiceNotes.person', 'voiceNotes.user'];
    }

    /** Rangées par thème de la page Albums (comme les filtres du site). */
    private const THEME_ROWS = [
        'voyage' => ['🧭', 'Voyages'], 'reunion' => ['👨‍👩‍👧', 'Réunions de famille'], 'mariage' => ['💍', 'Mariages'],
        'bapteme' => ['🕊️', 'Baptêmes & communions'], 'anniversaire' => ['🎈', 'Anniversaires'], 'fete' => ['🎉', 'Fêtes'],
    ];

    /** Emoji et libellé (au singulier) du thème d'un album. */
    private const THEME_LABELS = [
        'voyage' => ['🧭', 'Voyage'], 'reunion' => ['👨‍👩‍👧', 'Réunion de famille'], 'mariage' => ['💍', 'Mariage'],
        'bapteme' => ['🕊️', 'Baptême ou communion'], 'anniversaire' => ['🎈', 'Anniversaire'], 'fete' => ['🎉', 'Fête'],
        'archives' => ['📜', 'Archives'],
    ];

    /** Albums au plus dans une rangée. */
    private const ROW_LIMIT = 24;

    public function __construct(
        protected MediaService $mediaService,
        protected AlbumDiscovery $discovery,
        protected QuestService $quests,
        protected GenealogyService $genealogy,
        protected \App\Services\ThemeRecaps $recaps,
    ) {}

    public function home(Request $request)
    {
        $user = $request->user();
        $albums = $this->albumsInContext($user);
        $sections = $this->discovery->sections($user, $albums);

        return Inertia::render('Tv/Home', [
            ...$this->frame($request, 'home'),
            'hero' => $this->onThisDayHero($user) ?? $this->seasonHero($user) ?? $this->featuredHero($albums, $sections['featured']),
            'person' => $this->personOfTheDay($user),
            'facesToName' => $this->quests->faceQuestions($user, null, [], 0)['total'],
            'recaps' => $this->recapTiles($user),
            'albums' => $albums->sortByDesc('added_at')->take(self::ROW_LIMIT)->map(fn ($a) => $this->albumCard($a))->values(),
        ]);
    }

    /** « Noël à travers le temps », « Bretagne, d'été en été »… : les photos du récap, dans l'ordre. */
    public function recap(Request $request, string $theme)
    {
        $user = $request->user();
        $recap = $this->recaps->recap($user, $theme);
        abort_if($recap === null, 404);
        $slides = array_values(array_filter($recap['slides'], fn ($s) => $s['type'] === 'photo'));
        $media = Media::whereIn('id', array_column($slides, 'media_id'))->with(self::itemRelations($user))->get()->keyBy('id');
        $items = collect($slides)->filter(fn ($s) => isset($media[$s['media_id']]))
            ->map(fn ($s) => ['title' => $s['chapter']] + $this->item($media[$s['media_id']], $user))->values();

        return Inertia::render('Tv/Collection', [
            ...$this->frame($request, 'home'),
            'title' => $recap['title'],
            'subtitle' => trans_choice(':count photo|:count photos', $items->count()),
            'items' => $items,
            'gameAlbumId' => null,
        ]);
    }

    /** @return list<array{key: string, title: string, meta: string, cover: ?string, href: string}> */
    private function recapTiles(User $user): array
    {
        $list = $this->recaps->available($user);
        $covers = Media::with('conversions')->whereIn('id', array_column($list, 'cover'))->get()->keyBy('id');

        return array_map(fn ($r) => [
            'key' => $r['key'],
            'title' => $r['title'],
            'meta' => $r['from'].' → '.$r['to'],
            'cover' => isset($covers[$r['cover']]) ? $this->mediaService->thumbnailUrl($covers[$r['cover']], ['medium', 'large']) : null,
            'href' => route('tv.screen.recap', ['theme' => $r['key'], 'play' => 1]),
        ], $list);
    }

    /** Noël en décembre, la région des étés en été… */
    private function seasonHero(User $user): ?array
    {
        $season = $this->recaps->seasonal($user, today());
        if (! $season) {
            return null;
        }
        $cover = Media::with('conversions')->find($season['cover']);

        return [
            'kicker' => __('À travers le temps'),
            'title' => $season['title'],
            'sub' => $season['from'].' → '.$season['to'].' · '.trans_choice(':count photo|:count photos', $season['photos']),
            'image' => $cover ? $this->mediaService->thumbnailUrl($cover, ['large', 'medium']) : null,
            'href' => route('tv.screen.recap', ['theme' => $season['key'], 'play' => 1]),
            'action' => __('Lancer le diaporama'),
        ];
    }

    public function albums(Request $request)
    {
        $user = $request->user();
        $albums = $this->albumsInContext($user);
        $sections = $this->discovery->sections($user, $albums);
        $byId = $albums->keyBy('id');
        $cards = fn (array $ids) => collect($ids)->map(fn ($id) => $byId[$id] ?? null)->filter()
            ->take(self::ROW_LIMIT)->map(fn ($a) => $this->albumCard($a))->values();

        // Comme la page Albums du site : une rangée par décennie (la plus
        // récente d'abord), les archives à part (photos de plusieurs époques),
        // puis une rangée par thème, et tous les albums.
        $isArchive = fn ($id) => ($byId[$id]->theme ?? null) === 'archives';
        $rows = collect();
        foreach (array_reverse($sections['decades']) as $d) {
            $rows->push(['key' => 'decade-'.$d['decade'], 'title' => self::decadeTitle($d['decade']),
                'albums' => $cards(array_values(array_filter($d['ids'], fn ($id) => ! $isArchive($id))))]);
        }
        $rows->push(['key' => 'archives', 'title' => '📜 '.__('Archives de famille'),
            'albums' => $cards($albums->filter(fn ($a) => $a->theme === 'archives')->pluck('id')->all())]);
        foreach (self::THEME_ROWS as $theme => [$emoji, $label]) {
            $ids = $albums->filter(fn ($a) => $a->theme === $theme)->sortByDesc('first_at')->pluck('id')->all();
            if (count($ids) >= 2) {
                $rows->push(['key' => 'theme-'.$theme, 'title' => $emoji.' '.__($label), 'albums' => $cards($ids)]);
            }
        }
        $rows->push([
            'key' => 'all',
            'title' => __('Tous les albums'),
            'albums' => $albums->sortBy(fn ($a) => mb_strtolower($a->name))->map(fn ($a) => $this->albumCard($a))->values(),
        ]);

        $featured = $sections['featured'] && isset($byId[$sections['featured']['id']])
            ? $this->albumCard($byId[$sections['featured']['id']]) + ['reason' => $sections['featured']['reason']]
            : null;

        return Inertia::render('Tv/Albums', [
            ...$this->frame($request, 'albums'),
            'featured' => $featured,
            'rows' => $rows->filter(fn ($r) => $r['albums']->isNotEmpty())->values(),
        ]);
    }

    public function album(Request $request, Album $album)
    {
        Gate::authorize('view', $album);
        $user = $request->user();

        $media = $album->media()->whereIn('type', ['photo', 'video'])
            ->with(self::itemRelations($user))
            ->limit(self::ITEMS_LIMIT)->get();
        $dates = $media->pluck('taken_at')->filter();
        $index = $media->pluck('id')->flip();

        // Rubriques du thème, celles du site (les mariés, jour par jour, les
        // décennies…) : chacune devient une rangée parcourable.
        $album->setRelation('media', $media);
        $highlights = app(\App\Services\AlbumHighlights::class)->for($album, $user);
        $sections = [];
        $indices = fn (array $ids) => array_values(array_filter(array_map(fn ($id) => $index[$id] ?? null, $ids), fn ($i) => $i !== null));
        foreach ($highlights['sections'] ?? [] as $section) {
            switch ($section['type']) {
                case 'role':
                    $names = collect($section['people'])->pluck('first_name')->filter();
                    $items = $indices($section['ids'] ?? []);
                    if ($items) {
                        $title = $names->isNotEmpty() ? $names->join(' & ') : $section['title'];
                        $sections[] = ['key' => $section['key'], 'title' => $title, 'subtitle' => $section['title'] !== $title ? $section['title'] : null, 'items' => $items];
                    }
                    break;
                case 'tiles':
                case 'undated':
                    if ($items = $indices($section['ids'] ?? [])) {
                        $sections[] = ['key' => $section['key'], 'title' => $section['title'], 'subtitle' => $section['why'] ?? null, 'items' => $items];
                    }
                    break;
                case 'rows':
                    foreach ($section['rows'] as $row) {
                        if ($items = $indices($row['ids'] ?? [])) {
                            $sections[] = ['key' => $section['key'].'-'.$row['key'], 'title' => $row['title'], 'subtitle' => $row['subtitle'] ?? null, 'items' => $items];
                        }
                    }
                    break;
                case 'people':
                    $people = collect($section['people'])->map(fn ($p) => [
                        'id' => $p['id'], 'name' => $p['name'], 'avatar_url' => $p['avatar_url'] ?? null,
                        'sub' => trans_choice(':count photo|:count photos', count($p['ids'] ?? [])),
                        'items' => $indices($p['ids'] ?? []),
                    ])->filter(fn ($p) => $p['items'] !== [])->values();
                    if ($people->count() >= 2) {
                        $sections[] = ['key' => $section['key'], 'title' => $section['title'], 'subtitle' => $section['subtitle'] ?? null, 'people' => $people];
                    }
                    break;
            }
        }

        [$emoji, $label] = self::THEME_LABELS[$album->theme] ?? [null, null];
        $hero = $album->hero_media_id ? $media->firstWhere('id', $album->hero_media_id) : null;
        $hero ??= $album->cover_media_id ? $media->firstWhere('id', $album->cover_media_id) : null;
        $hero ??= $media->first();

        return Inertia::render('Tv/Album', [
            ...$this->frame($request, 'albums'),
            'album' => [
                'id' => $album->id,
                'title' => $album->name,
                'theme' => $label ? $emoji.' '.__($label) : null,
                'subtitle' => $this->countLabel($media).($dates->isNotEmpty() ? ' · '.$this->periodLabel($dates->min(), $dates->max()) : ''),
                'description' => $album->description,
                'hero' => $hero ? $this->mediaService->thumbnailUrl($hero, ['large', 'medium']) : null,
            ],
            'items' => $media->map(fn (Media $m) => $this->item($m, $user))->values(),
            'sections' => $sections,
            'gameAlbumId' => $album->id,
        ]);
    }

    /** « Les années 2020 » (en anglais « The 2020s »). */
    private static function decadeTitle(int $decade): string
    {
        return __('Les années :decade', ['decade' => $decade]);
    }

    /** Photos d'un proche (onglet Proches, carte « Personne du jour », recherche). */
    public function person(Request $request, string $person)
    {
        $user = $request->user();
        $person = Person::visibleTo($user)->with('avatar')->withMatchedFacesCount()->findOrFail($person);

        $media = $person->media()->inContext($user)->whereIn('type', ['photo', 'video'])
            ->with(self::itemRelations($user))
            ->orderByRaw('taken_at IS NULL')->orderBy('taken_at')
            ->limit(self::ITEMS_LIMIT)->get();

        $relation = null;
        if ($user->person_id && $user->person_id !== $person->id
            && $path = $this->genealogy->pathBetween($user->person_id, $person->id)) {
            $relation = GenealogyService::relationLabel($path['edges'], $person->gender);
        }

        $family = $this->familyMode($user);

        return Inertia::render('Tv/Person', [
            ...$this->frame($request, 'people'),
            'person' => [
                'id' => $person->id,
                'name' => $person->name,
                'relation' => $relation ? ucfirst($relation) : ($person->id === $user->person_id ? __('Vous') : null),
                'life' => $this->lifeLabel($person),
                'count' => $this->countLabel($media),
                'avatar' => $this->avatarUrl($person),
            ],
            'items' => $media->map(fn (Media $m) => $this->item($m, $user))->values(),
            // Frise et arbre : mode famille seulement (comme sur la fiche du site).
            'showLife' => $family,
            'inTree' => $family && $person->in_family_directory,
            'back' => url()->previous() !== url()->current() && str_contains(url()->previous(), '/tv/ecran/')
                ? url()->previous() : route('tv.screen.people'),
        ]);
    }

    /** « Ce jour-là » : les photos prises un même jour les années passées. */
    public function memories(Request $request)
    {
        $user = $request->user();
        $today = today();
        $media = $this->onThisDayQuery($user, $today)
            ->with(self::itemRelations($user))
            ->orderByDesc('taken_at')
            ->limit(self::ITEMS_LIMIT)->get();

        return Inertia::render('Tv/Collection', [
            ...$this->frame($request, 'home'),
            'title' => __('Ce jour-là, un :date', ['date' => $today->locale(app()->getLocale())->translatedFormat('j F')]),
            'subtitle' => __(':photos des années passées', ['photos' => $this->countLabel($media)]),
            'items' => $media->map(fn (Media $m) => $this->item($m, $user))->values(),
            'gameAlbumId' => null,
        ]);
    }

    public function game(Request $request)
    {
        $album = null;
        if ($id = $request->query('album')) {
            abort_unless(\Illuminate\Support\Str::isUuid((string) $id), 404);
            $album = Album::accessibleBy($request->user())->findOrFail($id);
        }

        return Inertia::render('Tv/Game', [
            ...$this->frame($request, 'game'),
            'album' => $album ? ['id' => $album->id, 'name' => $album->name] : null,
        ]);
    }

    /** Changer le cercle affiché sur cette TV (sans toucher à celui du téléphone). */
    public function circle(Request $request)
    {
        $validated = $request->validate(['household_id' => 'required|uuid']);
        $user = $request->user();
        abort_unless($user->circles()->contains('id', $validated['household_id']), 403);

        if ($device = $this->device($request)) {
            $device->forceFill(['household_id' => $validated['household_id']])->save();
        } else {
            // Aperçu depuis un navigateur ordinaire : c'est le cercle du compte.
            $user->forceFill(['current_household_id' => $validated['household_id']])->save();
        }

        return redirect()->route('tv.screen.home');
    }

    /** « Délier cette télévision » depuis la TV elle-même. */
    public function unlink(Request $request)
    {
        $device = $this->device($request);
        if (! $device) {
            return redirect()->route('dashboard');
        }

        $device->delete();
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Cookie::queue(Cookie::forget(TvDevice::COOKIE));

        return redirect()->route('tv.screen');
    }

    /** Photos : une carte par année (rangées par décennie), plus vidéos et souvenirs racontés. */
    public function photos(Request $request)
    {
        $user = $request->user();
        $base = fn () => Media::inContext($user)->whereIn('type', ['photo', 'video']);

        $years = $base()->whereNotNull('taken_at')->toBase()
            ->selectRaw('extract(year from taken_at)::int as y, count(*) as n')
            ->groupBy('y')->orderByDesc('y')->get();

        // Une couverture par année, la même toute la journée (photos avec des proches d'abord).
        $coverIds = $base()->where('type', 'photo')->whereNotNull('taken_at')->toBase()
            ->selectRaw('distinct on (extract(year from taken_at)) media.id, extract(year from taken_at)::int as y')
            ->orderByRaw('extract(year from taken_at), (exists (select 1 from detected_faces df where df.media_id = media.id and df.person_id is not null)) desc, md5(media.id::text || ?)', [today()->toDateString()])
            ->pluck('id', 'y');
        $covers = Media::with('conversions')->whereIn('id', $coverIds->values())->get()->keyBy('id');
        $cover = fn ($id) => isset($covers[$id]) ? $this->mediaService->thumbnailUrl($covers[$id], ['medium', 'small', 'thumbnail']) : null;

        $decades = $years->groupBy(fn ($r) => intdiv($r->y, 10) * 10)
            ->map(fn ($rows, $decade) => [
                'key' => 'decade-'.$decade,
                'title' => __('Les années :decade', ['decade' => $decade]),
                'tiles' => $rows->map(fn ($r) => [
                    'key' => 'y'.$r->y,
                    'title' => (string) $r->y,
                    'meta' => $this->countLabelOf((int) $r->n),
                    'cover' => $cover($coverIds[$r->y] ?? null),
                    'href' => route('tv.screen.photoSet', ['set' => $r->y]),
                ])->values(),
            ])->values();

        $special = collect();
        $videos = $base()->where('type', 'video')->count();
        if ($videos) {
            $first = $base()->where('type', 'video')->with('conversions')->latest('taken_at')->first();
            $special->push(['key' => 'videos', 'title' => __('Vidéos'), 'meta' => trans_choice(':count vidéo|:count vidéos', $videos),
                'cover' => $first ? $this->mediaService->thumbnailUrl($first, ['medium', 'small', 'thumbnail']) : null,
                'href' => route('tv.screen.photoSet', ['set' => 'videos'])]);
        }
        $voices = $base()->has('voiceNotes')->count();
        if ($voices) {
            $first = $base()->has('voiceNotes')->with('conversions')->latest('updated_at')->first();
            $special->push(['key' => 'voices', 'title' => __('Souvenirs racontés'), 'meta' => trans_choice(':count photo racontée|:count photos racontées', $voices),
                'cover' => $first ? $this->mediaService->thumbnailUrl($first, ['medium', 'small', 'thumbnail']) : null,
                'href' => route('tv.screen.photoSet', ['set' => 'souvenirs-racontes'])]);
        }
        $undated = $base()->whereNull('taken_at')->count();
        if ($undated) {
            $special->push(['key' => 'undated', 'title' => __('Sans date'), 'meta' => $this->countLabelOf($undated), 'cover' => null,
                'href' => route('tv.screen.photoSet', ['set' => 'sans-date'])]);
        }

        return Inertia::render('Tv/Photos', [
            ...$this->frame($request, 'photos'),
            'rows' => $special->isNotEmpty()
                ? collect([['key' => 'special', 'title' => __('À regarder'), 'tiles' => $special->values()]])->concat($decades)->values()
                : $decades,
        ]);
    }

    /** Une année, les vidéos, les souvenirs racontés ou les photos sans date. */
    public function photoSet(Request $request, string $set)
    {
        $user = $request->user();
        $query = Media::inContext($user)->whereIn('type', ['photo', 'video'])->with(self::itemRelations($user));

        [$title, $query] = match (true) {
            ctype_digit($set) && strlen($set) === 4 => [$set, $query->whereRaw('extract(year from taken_at) = ?', [(int) $set])->orderBy('taken_at')],
            $set === 'videos' => [__('Vidéos'), $query->where('type', 'video')->orderByRaw('taken_at IS NULL')->orderByDesc('taken_at')],
            $set === 'souvenirs-racontes' => [__('Souvenirs racontés'), $query->has('voiceNotes')->orderByRaw('taken_at IS NULL')->orderBy('taken_at')],
            $set === 'sans-date' => [__('Sans date'), $query->whereNull('taken_at')->orderBy('created_at')],
            default => abort(404),
        };
        $media = $query->limit(self::ITEMS_LIMIT)->get();

        return Inertia::render('Tv/Collection', [
            ...$this->frame($request, 'photos'),
            'title' => $title,
            'subtitle' => $this->countLabel($media),
            'items' => $media->map(fn (Media $m) => $this->item($m, $user))->values(),
            'gameAlbumId' => null,
            'back' => route('tv.screen.photos'),
        ]);
    }

    /** Proches : les fiches du cercle qui ont des photos, les plus proches d'abord. */
    public function people(Request $request)
    {
        $user = $request->user();
        $people = Person::inContext($user)
            ->with('avatar')->withMatchedFacesCount()
            ->withCount(['media as tv_photos' => fn ($q) => $q->inContext($user)->whereIn('type', ['photo', 'video'])])
            ->get()
            ->filter(fn (Person $p) => $p->tv_photos > 0);

        // Proximité ressentie (tante, neveux, cousins avant les arrière-grands-parents).
        $distance = $this->genealogy->closeness($user->person_id);
        $paths = $user->person_id ? $this->genealogy->pathsFrom($user->person_id, 4) : [];

        $card = function (Person $p) use ($paths, $user) {
            $relation = isset($paths[$p->id]) && $p->id !== $user->person_id
                ? GenealogyService::relationLabel($paths[$p->id], $p->gender) : null;

            return [
                'id' => $p->id,
                'name' => $p->name,
                'sub' => $p->id === $user->person_id ? __('Vous') : ($relation ? ucfirst($relation) : ($this->lifeLabel($p) ?? $this->countLabelOf($p->tv_photos))),
                'avatar_url' => $this->avatarUrl($p),
            ];
        };
        $sorted = $people->sortBy([
            fn ($a, $b) => ($distance[$a->id] ?? PHP_FLOAT_MAX) <=> ($distance[$b->id] ?? PHP_FLOAT_MAX),
            fn ($a, $b) => $b->tv_photos <=> $a->tv_photos,
            fn ($a, $b) => strcmp($a->name, $b->name),
        ]);

        $rows = collect([
            ['key' => 'close', 'title' => __('Les plus proches'), 'people' => $sorted->filter(fn ($p) => ($distance[$p->id] ?? 99) <= 2.2)],
            ['key' => 'family', 'title' => __('La famille'), 'people' => $sorted->filter(fn ($p) => isset($distance[$p->id]) && $distance[$p->id] > 2.2)],
            ['key' => 'others', 'title' => $distance ? __('Et aussi') : __('Proches'), 'people' => $sorted->filter(fn ($p) => ! isset($distance[$p->id]))
                ->sortByDesc('tv_photos')],
        ])->filter(fn ($r) => $r['people']->isNotEmpty())
            ->map(fn ($r) => ['key' => $r['key'], 'title' => $r['title'], 'people' => $r['people']->map($card)->values()])
            ->values();

        return Inertia::render('Tv/People', [
            ...$this->frame($request, 'people'),
            'rows' => $rows,
        ]);
    }

    public function search(Request $request)
    {
        return Inertia::render('Tv/Search', [
            ...$this->frame($request, 'search'),
            'voice' => true,
        ]);
    }

    /** Résultats de recherche (en tapant) : proches, albums, années. Fautes et accents tolérés. */
    public function searchResults(Request $request): JsonResponse
    {
        $q = trim((string) $request->validate(['q' => 'required|string|min:2|max:100'])['q']);
        $user = $request->user();
        $norm = fn (string $s) => preg_replace('/\s+/', ' ', trim(Str::lower(Str::ascii($s))));
        $nq = $norm($q);

        // Proches : Meilisearch (fautes tolérées), cercle de la TV seulement,
        // et seulement ceux qu'on voit sur des photos (rien à regarder sinon).
        $people = $this->safe(fn () => Person::search($q)
            ->query(fn ($b) => $b->inContext($user)
                ->whereHas('media', fn ($m) => $m->inContext($user)->whereIn('type', ['photo', 'video']))
                ->with('avatar')->withMatchedFacesCount())
            ->take(500)->get());
        // Les plus proches du compte d'abord, comme sur le site.
        $people = PersonRanking::sort($people, $q, $this->genealogy->closeness($user->person_id))
            ->take(12)
            ->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->name, 'sub' => $this->lifeLabel($p), 'avatar_url' => $this->avatarUrl($p)])
            ->values();

        // Albums du cercle : nom qui contient les mots, ou trouvé par Meilisearch.
        $albums = $this->albumsInContext($user);
        $scout = $this->safe(fn () => Album::search($q)->take(40)->keys())->flip();
        $tokens = array_filter(explode(' ', $nq));
        $albums = $albums->filter(fn (Album $a) => isset($scout[$a->id])
                || collect($tokens)->every(fn ($t) => str_contains($norm($a->name), $t)))
            ->take(12)->map(fn ($a) => $this->albumCard($a))->values();

        // Une année tapée (« 1998 ») : ses photos.
        $years = [];
        if (preg_match('/^(18|19|20)\d{2}$/', $q)) {
            $n = Media::inContext($user)->whereIn('type', ['photo', 'video'])->whereRaw('extract(year from taken_at) = ?', [(int) $q])->count();
            if ($n) {
                $years[] = ['key' => 'y'.$q, 'title' => $q, 'meta' => $this->countLabelOf($n), 'cover' => null, 'href' => route('tv.screen.photoSet', ['set' => $q])];
            }
        }

        return response()->json(['people' => $people, 'albums' => $albums, 'years' => $years]);
    }

    /** Cadre photo : un lot de photos du cercle tirées au sort (proches identifiés d'abord). */
    public function frameMode(Request $request): JsonResponse
    {
        $user = $request->user();
        $media = Media::inContext($user)->where('type', 'photo')
            ->with(['conversions', 'people', 'albums' => fn ($q) => $q->accessibleBy($user)])
            ->orderByRaw('(exists (select 1 from detected_faces df where df.media_id = media.id and df.person_id is not null)) desc')
            ->inRandomOrder()
            ->limit(400)->get()
            ->shuffle()->take(150);

        return response()->json(['items' => $media->map(fn (Media $m) => [
            'id' => $m->id,
            'src' => $this->mediaService->thumbnailUrl($m, ['large', 'medium']),
            'title' => SimpleModeController::caption($m),
            'when' => $m->taken_at ? self::dateLabel($m->taken_at) : null,
        ])->values()]);
    }

    // ---- Histoires de famille ---------------------------------------------

    /** Texte d'une page de lecture à 3 mètres : au plus ~ ce nombre de caractères. */
    private const STORY_PAGE_CHARS = 620;

    /** Les histoires publiées que le compte peut lire (et ses brouillons). */
    public function stories(Request $request)
    {
        $user = $request->user();
        $closeness = $this->genealogy->closeness($user->person_id);
        $stories = Story::inContext($user)->with(['people', 'chapters'])->get()
            ->sortBy(fn (Story $s) => [$closeness[$s->mainPerson()?->id] ?? PHP_INT_MAX, -($s->published_at ?? $s->updated_at)->timestamp])
            ->values();
        $covers = Media::accessibleBy($user)->whereIn('id', $stories->map(fn (Story $s) => $s->mediaIds()[0] ?? null)->filter()->all())
            ->with('conversions')->get()->keyBy('id');

        return Inertia::render('Tv/Stories', [
            ...$this->frame($request, 'stories'),
            'stories' => $stories->map(fn (Story $s) => [
                'id' => $s->id,
                'title' => $s->title,
                'summary' => $s->summary,
                'kind' => $s->kind,
                'period' => self::storyPeriod($s),
                'chapters' => $s->chapters->count(),
                'main' => $s->mainPerson()?->name,
                'draft' => $s->published_at === null,
                'cover' => ($c = $covers->get($s->mediaIds()[0] ?? '')) ? $this->mediaService->thumbnailUrl($c, ['large', 'medium']) : null,
            ])->values(),
        ]);
    }

    /**
     * Une histoire lue au salon : une suite de pages (couverture, ouverture de
     * chapitre, texte découpé à taille d'écran, citation, document en grand,
     * puis ce qu'on ignore et les questions), parcourues à la télécommande.
     */
    public function story(Request $request, Story $story)
    {
        $user = $request->user();
        abort_unless($story->isVisibleTo($user), 404);
        $story->load(['people', 'chapters', 'questions']);
        $media = Media::accessibleBy($user)->whereIn('id', $story->mediaIds())->with('conversions')->get()->keyBy('id');

        $pages = [[
            'type' => 'cover',
            'title' => $story->title,
            'summary' => $story->summary,
            'kind' => $story->kind,
            'period' => self::storyPeriod($story),
            'people' => $story->people->filter(fn (Person $p) => $p->isVisibleTo($user))->map(fn (Person $p) => $p->name)->values(),
            'credits' => $story->credits,
            'image' => ($c = $media->get($story->mediaIds()[0] ?? '')) ? $this->mediaService->thumbnailUrl($c, ['large', 'medium']) : null,
        ]];
        $total = $story->chapters->count();
        foreach ($story->chapters->values() as $i => $chapter) {
            $label = ['number' => $i + 1, 'total' => $total, 'title' => $chapter->title];
            $pages[] = ['type' => 'chapter', 'when' => $chapter->when_label] + $label;
            foreach ($chapter->blocks as $block) {
                switch ($block['type'] ?? null) {
                    case 'text':
                        foreach (self::storyChunks((string) $block['text']) as $chunk) {
                            $pages[] = ['type' => 'text', 'text' => $chunk, 'chapter' => $label];
                        }
                        break;
                    case 'quote':
                        $pages[] = ['type' => 'quote', 'text' => $block['text'], 'cite' => $block['cite'] ?? null, 'chapter' => $label];
                        break;
                    case 'media':
                        // Document que ce compte ne voit pas : pas de page.
                        if ($m = $media->get($block['media_id'] ?? '')) {
                            $pages[] = [
                                'type' => 'media',
                                'src' => $this->mediaService->thumbnailUrl($m, ['large', 'medium']),
                                'video' => $m->type === 'video',
                                'caption' => $block['caption'] ?? $m->title,
                                'chapter' => $label,
                            ];
                        }
                        break;
                }
            }
        }
        if (filled($story->disagreements) || $story->questions->isNotEmpty()) {
            $pages[] = [
                'type' => 'open',
                'unknown' => $story->disagreements,
                'questions' => $story->questions->pluck('text')->values(),
            ];
        }

        return Inertia::render('Tv/Story', [
            ...$this->frame($request, 'stories'),
            'story' => ['id' => $story->id, 'title' => $story->title],
            'pages' => $pages,
        ]);
    }

    /** Années couvertes par les chapitres (« 1915 – 1945 »). */
    private static function storyPeriod(Story $story): ?string
    {
        $years = $story->chapters->flatMap(fn ($c) => preg_match_all('/\b(1[0-9]{3}|20[0-9]{2})\b/', (string) $c->when_label, $m) ? $m[1] : [])->map(fn ($y) => (int) $y);

        return $years->isEmpty() ? null : ($years->min() === $years->max() ? (string) $years->min() : $years->min().' – '.$years->max());
    }

    /**
     * Découpe un paragraphe en pages lisibles à la télévision, aux fins de
     * phrases (une phrase trop longue reste entière).
     *
     * @return list<string>
     */
    private static function storyChunks(string $text): array
    {
        $sentences = preg_split('/(?<=[.!?…»])\s+(?=[A-ZÀ-ÖØ-Þ«“"(0-9])/u', trim($text)) ?: [$text];
        $chunks = [];
        $current = '';
        foreach ($sentences as $sentence) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($sentence) + 1 > self::STORY_PAGE_CHARS) {
                $chunks[] = $current;
                $current = $sentence;
            } else {
                $current = $current === '' ? $sentence : $current.' '.$sentence;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    // ---- Arbre de la famille -----------------------------------------------

    /** Arbre centré sur une personne (par défaut : soi), parcouru à la télécommande. */
    public function tree(Request $request, ?string $person = null)
    {
        $user = $request->user();
        abort_unless($this->familyMode($user), 404);

        $start = $person
            ? $this->familyQuery($user)->whereKey($person)->value('id')
            : ($user->person_id && $this->familyQuery($user)->whereKey($user->person_id)->exists()
                ? $user->person_id
                // Sans fiche à soi : la personne la plus photographiée de la famille.
                : $this->familyQuery($user)->withCount('media')->orderByDesc('media_count')->value('id'));
        abort_unless($start, 404);

        return Inertia::render('Tv/Tree', [
            ...$this->frame($request, 'tree'),
            'start' => $this->treeFamily($user, $start),
        ]);
    }

    /** Une personne, ses parents, son ou ses conjoints, ses frères et sœurs, ses enfants. */
    public function treeData(Request $request, string $person): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->familyMode($user), 404);

        return response()->json($this->treeFamily($user, $person));
    }

    private function familyQuery(User $user)
    {
        return Person::inFamilyOf($user);
    }

    private function treeFamily(User $user, string $personId): array
    {
        $q = fn () => $this->familyQuery($user)->with('avatar')->withMatchedFacesCount()
            ->withCount(['media as tv_photos' => fn ($m) => $m->inContext($user)->whereIn('type', ['photo', 'video'])]);
        $focus = $q()->findOrFail($personId);
        $byBirth = fn ($query) => $query->orderByRaw('birth_date IS NULL')->orderBy('birth_date')->orderBy('name');

        $parents = $byBirth($q()->whereIn('id', array_filter([$focus->father_id, $focus->mother_id])))->get()
            ->sortBy(fn ($p) => $p->id === $focus->father_id ? 0 : 1)->values();
        $children = $byBirth($q()->where(fn ($w) => $w->where('father_id', $focus->id)->orWhere('mother_id', $focus->id)))->get();
        $siblings = ($focus->father_id || $focus->mother_id)
            ? $byBirth($q()->where('id', '!=', $focus->id)->where(fn ($w) => $w
                ->when($focus->father_id, fn ($x) => $x->orWhere('father_id', $focus->father_id))
                ->when($focus->mother_id, fn ($x) => $x->orWhere('mother_id', $focus->mother_id))))->get()
            : collect();

        $unions = DB::table('person_relationships')
            ->where('person1_id', $focus->id)->orWhere('person2_id', $focus->id)
            ->get()->keyBy(fn ($r) => $r->person1_id === $focus->id ? $r->person2_id : $r->person1_id);
        $spouses = $q()->whereIn('id', $unions->keys())->get()
            ->sortBy(fn ($p) => [$unions[$p->id]->end_date ? 1 : 0, $unions[$p->id]->start_date ?? '9999'])->values();

        // Lien de parenté avec soi, pour chaque carte.
        $paths = $user->person_id ? $this->genealogy->pathsFrom($user->person_id, 8) : [];
        // Qui a encore de la famille au-delà (flèches sur les cartes).
        $ids = collect([$focus])->concat($parents)->concat($children)->concat($siblings)->concat($spouses)->pluck('id');
        // (parmi SA famille : pas de flèche vers des fiches qu'il ne voit pas)
        $withChildren = $this->familyQuery($user)->whereIn('father_id', $ids)->pluck('father_id')
            ->concat($this->familyQuery($user)->whereIn('mother_id', $ids)->pluck('mother_id'))->flip();
        $parentIds = $this->familyQuery($user)->select('people.id')
            ->whereIn('people.id', collect([$focus])->concat($parents)->concat($children)->concat($siblings)->concat($spouses)
                ->flatMap(fn ($p) => [$p->father_id, $p->mother_id])->filter()->unique()->values())
            ->pluck('people.id')->flip();

        $node = function (Person $p) use ($paths, $user, $withChildren, $parentIds) {
            $relation = $p->id === $user->person_id ? __('Vous')
                : (isset($paths[$p->id]) ? GenealogyService::relationLabel($paths[$p->id], $p->gender) : null);

            return [
                'id' => $p->id,
                'name' => $p->name,
                'first_name' => SimpleModeController::shortName($p),
                'life' => $this->lifeLabel($p),
                'relation' => $relation ? ucfirst($relation) : null,
                'avatar_url' => $this->avatarUrl($p),
                'gender' => $p->gender,
                'deceased' => $p->death_date !== null,
                'photos' => (int) $p->tv_photos,
                'has_parents' => isset($parentIds[$p->father_id ?? '']) || isset($parentIds[$p->mother_id ?? '']),
                'has_children' => isset($withChildren[$p->id]),
            ];
        };

        return [
            'focus' => $node($focus),
            'parents' => $parents->map($node)->values(),
            'spouses' => $spouses->map(fn ($p) => $node($p) + ['union' => $this->unionLabel($unions[$p->id], $p)])->values(),
            'siblings' => $siblings->map($node)->values(),
            'children' => $children->map($node)->values(),
        ];
    }

    /** « Mariés en 1955 », « En couple », « Séparés en 1990 ». */
    private function unionLabel(object $union, Person $spouse): string
    {
        $married = $union->type !== 'partner';
        if ($union->end_date) {
            $year = substr($union->end_date, 0, 4);

            return $married ? __('Divorcés en :year', ['year' => $year]) : __('Séparés en :year', ['year' => $year]);
        }
        if ($union->start_date) {
            $year = substr($union->start_date, 0, 4);

            return $married ? __('Mariés en :year', ['year' => $year]) : __('En couple depuis :year', ['year' => $year]);
        }

        return $married ? __('Mariés') : __('En couple');
    }

    private function familyMode(User $user): bool
    {
        return $user->mode() !== \App\Models\Household::KIND_FRIENDS && $user->canSeeFamilyDirectory();
    }

    // ---- Carte ---------------------------------------------------------------

    /**
     * Les albums du cercle sur la carte : un point par album, à l'endroit où
     * il a le plus de photos (grille d'environ 10 km) — un voyage filmé ou
     * un album étalé ne sème pas des dizaines de points. Du plus récent au
     * plus ancien.
     */
    public function map(Request $request)
    {
        $user = $request->user();
        $albums = $this->albumsInContext($user)->keyBy('id');
        $places = app(\App\Services\AlbumPlaces::class)->main($albums->keys()->all())->map(function ($place, $id) use ($albums) {
            $album = $albums[$id];
            $card = $this->albumCard($album);

            return [
                'id' => $album->id,
                'name' => $album->name,
                'place' => $place['place'],
                'meta' => $card['meta'],
                'lat' => $place['lat'],
                'lng' => $place['lng'],
                'previews' => $card['previews'],
                'sort' => $album->last_at ?? '0000',
            ];
        })->sortByDesc('sort')->map(fn ($p) => array_diff_key($p, ['sort' => true]))->values();

        return Inertia::render('Tv/Map', [
            ...$this->frame($request, 'map'),
            'places' => $places,
        ]);
    }

    /**
     * « La famille dans le temps » à la télécommande : la carte animée de la
     * famille (données : /map/heatmap/timeline, comme sur le site). Famille
     * seulement.
     */
    public function timeline(Request $request)
    {
        if (! $this->familyMode($request->user())) {
            return redirect()->route('tv.screen.map');
        }

        return Inertia::render('Tv/Timeline', $this->frame($request, 'map'));
    }

    // ---- Données communes -------------------------------------------------

    private function device(Request $request): ?TvDevice
    {
        $id = $request->session()->get('tv_device_id');

        return $id ? TvDevice::linked()->whereKey($id)->where('user_id', $request->user()->id)->first() : null;
    }

    /** En-tête de toutes les pages : onglet courant, cercle, compte. */
    private function frame(Request $request, string $tab): array
    {
        $user = $request->user();
        $current = $user->currentCircle();

        return [
            'tab' => $tab,
            'circle' => $current ? ['id' => $current->id, 'name' => $current->name] : null,
            'circles' => $user->circles()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'account' => [
                'name' => strtok($user->name, ' '),
                'device' => $this->device($request)?->name,
            ],
            // Onglet Arbre : cercle familial seulement.
            'family' => $this->familyMode($user),
        ];
    }

    /** Albums du cercle de la TV, avec couvertures vivantes et dates. */
    private function albumsInContext(User $user): Collection
    {
        $albums = Album::accessibleBy($user)
            ->withCount('media')
            ->with(['coverMedia.conversions', 'households:id'])
            ->orderByDesc('updated_at')
            ->get();

        $inContext = $this->discovery->inContextIds($user, $albums);
        $albums = $albums->filter(fn ($a) => isset($inContext[$a->id]) && $a->media_count > 0)->values();
        $albums->each(fn ($a) => $a->in_context = true);
        $this->discovery->attach($albums);

        return $albums->filter(fn ($a) => count($a->previews) > 0)->values();
    }

    private function albumCard(Album $album): array
    {
        $cover = $album->coverMedia ? $this->mediaService->thumbnailUrl($album->coverMedia, ['medium', 'small', 'thumbnail']) : null;
        $previews = collect($album->previews)->pluck('medium')->all();

        return [
            'id' => $album->id,
            'name' => $album->name,
            'meta' => trim(($album->first_at ? $this->periodLabel(Carbon::parse($album->first_at), Carbon::parse($album->last_at)).' · ' : '')
                .trans_choice(':count photo|:count photos', $album->media_count)),
            'cover' => $cover ?? ($previews[0] ?? null),
            'previews' => $previews,
            'backgrounds' => collect($album->previews)->pluck('large')->all(),
        ];
    }

    private function onThisDayQuery(User $user, Carbon $today)
    {
        return Media::inContext($user)
            ->whereIn('type', ['photo', 'video'])
            ->whereNotNull('taken_at')
            ->exactDate()
            ->whereRaw('EXTRACT(MONTH FROM taken_at) = ?', [$today->month])
            ->whereRaw('EXTRACT(DAY FROM taken_at) = ?', [$today->day])
            ->whereRaw('EXTRACT(YEAR FROM taken_at) < ?', [$today->year]);
    }

    /** Carte principale de l'accueil : « Ce jour-là » s'il y a des souvenirs du jour. */
    private function onThisDayHero(User $user): ?array
    {
        $today = today();
        $media = $this->onThisDayQuery($user, $today)->where('type', 'photo')
            // Un registre ou une lettre du jour se lit, il ne s'affiche pas en grand.
            ->where('is_document', false)
            ->where(fn ($q) => $q->whereNull('transcription')->orWhere('transcription', ''))
            ->with(['conversions', 'albums' => fn ($q) => $q->accessibleBy($user)])
            ->withCount(['detectedFaces as named_faces' => fn ($q) => $q->whereNotNull('person_id')])
            ->orderByDesc('taken_at')->limit(200)->get();
        if ($media->isEmpty()) {
            return null;
        }

        // L'année la plus récente, et sa plus belle photo (des proches dessus).
        $year = $media->first()->taken_at->year;
        $ofYear = $media->filter(fn ($m) => $m->taken_at->year === $year);
        $cover = $ofYear->sortByDesc('named_faces')->first();
        $years = $today->year - $year;
        $album = $ofYear->flatMap(fn ($m) => $m->albums)->countBy('name')->sortDesc()->keys()->first();

        return [
            'kicker' => $years === 1 ? __('Ce jour-là · il y a un an') : __('Ce jour-là · il y a :years ans', ['years' => $years]),
            'title' => $album ?: $today->copy()->year($year)->locale(app()->getLocale())->translatedFormat('j F Y'),
            'sub' => $today->copy()->year($year)->locale(app()->getLocale())->translatedFormat('j F Y').' · '.__(':photos de ce jour', ['photos' => $this->countLabel($media)]),
            'image' => $this->mediaService->thumbnailUrl($cover, ['large', 'medium']),
            'href' => route('tv.screen.memories', ['play' => 1]),
            'action' => __('Lancer le diaporama'),
        ];
    }

    /** Sinon : l'album à l'honneur de la page Albums. */
    private function featuredHero(Collection $albums, ?array $featured): ?array
    {
        $album = $featured ? $albums->firstWhere('id', $featured['id']) : null;
        if (! $album) {
            return null;
        }
        $card = $this->albumCard($album);

        return [
            'kicker' => $featured['reason'],
            'title' => $album->name,
            'sub' => $card['meta'],
            'image' => $album->coverMedia ? $this->mediaService->thumbnailUrl($album->coverMedia, ['large', 'medium']) : ($card['previews'][0] ?? null),
            'href' => route('tv.screen.album', $album),
            'action' => __('Voir l\'album'),
        ];
    }

    /** Un proche du cercle, tiré au sort pour la journée, parmi ceux qui ont des photos. */
    private function personOfTheDay(User $user): ?array
    {
        $ids = Person::inContext($user)
            ->whereHas('media', fn ($q) => $q->inContext($user))
            ->when($user->person_id, fn ($q) => $q->where('people.id', '!=', $user->person_id))
            ->orderBy('id')->pluck('id');
        if ($ids->isEmpty()) {
            return null;
        }

        $person = Person::with('avatar')->withMatchedFacesCount()
            ->find($ids[crc32(today()->toDateString()) % $ids->count()]);
        $count = $person->media()->inContext($user)->count();
        $years = $person->birth_date
            ? $person->birth_date->year.($person->death_date ? ' – '.$person->death_date->year : '')
            : null;

        return [
            'id' => $person->id,
            'name' => $person->name,
            'sub' => trim(($years ? $years.' · ' : '').trans_choice(':count photo|:count photos', $count)),
            'avatar_url' => $this->avatarUrl($person),
        ];
    }

    /** Un média de visionneuse : image ou vidéo, légende, personnes, souvenirs racontés. */
    private function item(Media $media, User $user): array
    {
        $video = $media->type === 'video';

        return [
            'id' => $media->id,
            'type' => $media->type,
            'thumb' => $this->mediaService->thumbnailUrl($media, ['medium', 'small', 'thumbnail']),
            'src' => $video ? $this->mediaService->fileUrl($media) : $this->mediaService->thumbnailUrl($media, ['large', 'medium']),
            'title' => SimpleModeController::caption($media),
            'when' => $media->taken_at ? self::dateLabel($media->taken_at) : null,
            'people' => $media->people
                ->map(fn (Person $p) => $p->id === $user->person_id ? __('Vous') : SimpleModeController::shortName($p))
                ->values()->all(),
            'voice_notes' => $media->voiceNotes->map(fn (VoiceNote $n) => [
                'url' => route('voice-notes.file', $n),
                'by' => $n->person ? SimpleModeController::shortName($n->person) : strtok((string) $n->user?->name, ' '),
                'seconds' => $n->duration_seconds,
            ])->values()->all(),
        ];
    }

    /** « samedi 20 juin 2020 » (ou « 1978 » pour un 1er janvier, souvent approximatif). */
    public static function dateLabel(Carbon $date): string
    {
        if ($date->month === 1 && $date->day === 1) {
            return (string) $date->year;
        }

        return $date->locale(app()->getLocale())->translatedFormat('l j F Y');
    }

    private function periodLabel(Carbon $from, Carbon $to): string
    {
        if ($from->year !== $to->year) {
            return $from->year.' → '.$to->year;
        }

        return $from->month === $to->month
            ? $from->locale(app()->getLocale())->translatedFormat('F Y')
            : (string) $from->year;
    }

    private function countLabelOf(int $n): string
    {
        return trans_choice(':count photo|:count photos', $n);
    }

    /** « 1932 – 2004 », « né en 1987 ». */
    private function lifeLabel(Person $person): ?string
    {
        if (! $person->birth_date) {
            return $person->death_date ? '† '.$person->death_date->year : null;
        }

        return $person->death_date
            ? $person->birth_date->year.' – '.$person->death_date->year
            : ($person->gender === 'F'
                ? __('Née en :year', ['year' => $person->birth_date->year])
                : __('Né en :year', ['year' => $person->birth_date->year]));
    }

    private function safe(callable $search): Collection
    {
        try {
            return collect($search());
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    private function countLabel(Collection $media): string
    {
        $n = $media->count();
        $videos = $media->where('type', 'video')->count();
        $photos = $n - $videos;
        $parts = [];
        if ($photos) {
            $parts[] = trans_choice(':count photo|:count photos', $photos);
        }
        if ($videos) {
            $parts[] = trans_choice(':count vidéo|:count vidéos', $videos);
        }

        return match (count($parts)) {
            2 => __(':photos et :videos', ['photos' => $parts[0], 'videos' => $parts[1]]),
            1 => $parts[0],
            default => __('aucune photo'),
        };
    }

    private function avatarUrl(Person $person): ?string
    {
        return $person->avatarUrl();
    }
}
