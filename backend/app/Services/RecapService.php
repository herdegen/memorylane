<?php

namespace App\Services;

use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Récaps : courts diaporamas qui racontent le passé de la famille.
 *
 * « Prénom au fil des ans » : une photo par année, de la plus ancienne à la
 * plus récente, avec l'âge ; mis à l'honneur autour de son anniversaire.
 *
 * Tout est calculé pour le visiteur : seules les photos qu'il peut voir, des
 * personnes de son cercle courant ; une photo que la personne a gardée hors
 * de sa fiche (fiche_status « private ») n'y figure pas.
 */
class RecapService
{
    /** Années de photos minimum pour un récap « au fil des ans ». */
    public const MIN_YEARS = 5;

    /** Un anniversaire reste à la une ce nombre de jours (le jour J compris). */
    public const BIRTHDAY_DAYS = 4;

    /** Nouvelles photos à partir desquelles un récap déjà vu revient à la une. */
    public const ENRICHED_MIN = 3;

    /** Même chose pour « l'année 2026 », qui reçoit des photos toutes les semaines. */
    public const YEAR_NEW_MIN = 10;

    public function __construct(
        private CelebrationService $celebrations,
        private MediaService $mediaService,
        private ThemeRecaps $themes,
    ) {}

    /**
     * Personnes qui ont un récap « au fil des ans » : au moins 5 années de
     * photos que le visiteur peut voir. Les plus riches d'abord.
     *
     * @return Collection<int, array{person: Person, years: int, photos: int, first: int, last: int}>
     */
    public function throughYearsPeople(User $user): Collection
    {
        // Mis en cache une heure (Accueil) : le décompte parcourt toutes les photos.
        $rows = collect(Cache::remember($this->cacheKey('people', $user), now()->addHour(), fn () => $this->taggedPhotos($user)
            ->whereIn('mp.person_id', Person::inContext($user)->select('people.id'))
            ->groupBy('mp.person_id')
            ->selectRaw('mp.person_id, count(distinct extract(year from m.taken_at)) as years, count(distinct m.id) as photos,
                min(extract(year from m.taken_at)) as first, max(extract(year from m.taken_at)) as last')
            ->havingRaw('count(distinct extract(year from m.taken_at)) >= ?', [self::MIN_YEARS])
            ->get()->map(fn ($r) => (array) $r)->all()))
            ->map(fn ($r) => (object) $r)->keyBy('person_id');
        if ($rows->isEmpty()) {
            return collect();
        }

        return Person::whereIn('id', $rows->keys())
            ->withCount(['detectedFaces as matched_faces_count' => fn ($q) => $q->where('status', 'matched')])
            ->get()
            ->map(fn (Person $p) => [
                'person' => $p,
                'years' => (int) $rows[$p->id]->years,
                'photos' => (int) $rows[$p->id]->photos,
                'first' => (int) $rows[$p->id]->first,
                'last' => (int) $rows[$p->id]->last,
            ])
            ->sortByDesc(fn ($r) => [$r['years'], $r['photos']])
            ->values();
    }

    /**
     * Récaps à la une : les anniversaires des derniers jours (aujourd'hui
     * compris) des personnes qui ont un récap « au fil des ans ».
     *
     * @return list<array<string,mixed>>
     */
    public function featured(User $user, ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $out = [];
        if ($yearCard = $this->featuredYear($user, $today)) {
            $out['year'] = $yearCard;
        }
        $themes = collect($this->themeCards($user));
        if ($season = $this->themes->seasonal($user, $today)) {
            $out['theme'] = $themes->firstWhere('key', 'theme:'.$season['key']);
            if ($out['theme']['new'] > 0) {
                $out['theme']['subtitle'] = trans_choice(':count nouvelle photo|:count nouvelles photos', $out['theme']['new']);
            }
        }
        $eligible = $this->throughYearsPeople($user)->keyBy(fn ($r) => $r['person']->id);
        // Un récap déjà regardé, enrichi depuis : un seul, le plus enrichi.
        $enriched = $themes->merge($eligible->map(fn ($r) => $this->card($r, $user))->values())
            ->reject(fn ($c) => $c['key'] === ($out['theme']['key'] ?? null))
            // Une année de plus pour quelqu'un vaut bien quelques photos.
            ->filter(fn ($c) => $c['new'] >= ($c['type'] === 'years' ? 1 : self::ENRICHED_MIN))
            ->sortByDesc('new')->first();
        if ($enriched) {
            $out['enriched'] = [...$enriched, 'subtitle' => $enriched['type'] === 'years'
                ? trans_choice(':count année de plus|:count années de plus', $enriched['new'])
                : trans_choice(':count nouvelle photo|:count nouvelles photos', $enriched['new'])];
        }
        if ($eligible->isEmpty()) {
            return array_values($out);
        }

        for ($i = 0; $i < self::BIRTHDAY_DAYS; $i++) {
            $day = $today->copy()->subDays($i);
            foreach ($this->celebrations->birthdaysFor($user, $day) as $b) {
                $id = $b['person']->id;
                if (! isset($eligible[$id]) || isset($out[$id])) {
                    continue;
                }
                if (($out['enriched']['person_id'] ?? null) === $id) {
                    unset($out['enriched']);
                }
                $out[$id] = $this->card($eligible[$id], $user, $day->year, $i === 0);
            }
        }

        return array_values($out);
    }

    /** Récaps par thème (Noël, une région l'été, les mariages…). */
    public function themeCards(User $user): array
    {
        return $this->themes->cards($user, fn (string $key, array $ids) => $this->newSince($user, $key, $ids));
    }

    /** Résumé d'un récap « au fil des ans » (Accueil, page Récaps). */
    public function card(array $row, User $user, ?int $birthdayYear = null, bool $today = false): array
    {
        $p = $row['person'];
        $key = 'years:'.$p->id.($birthdayYear ? ':'.$birthdayYear : '');
        // Années de photos apparues depuis la dernière fois.
        $known = $this->view($user, 'years:'.$p->id)?->known;
        $new = $known === null ? 0 : max(0, $row['years'] - (int) $known);

        return [
            'key' => $key,
            'type' => 'years',
            'person_id' => $p->id,
            'title' => __(':name au fil des ans', ['name' => $this->firstName($p)]),
            'subtitle' => $birthdayYear
                ? ($today ? __('Anniversaire aujourd’hui') : __('Anniversaire'))
                : $row['first'].' → '.$row['last'],
            'years' => $row['years'],
            'photos' => $row['photos'],
            'avatar_url' => $p->avatarUrl(),
            'avatar_position' => $p->avatar_position ?? null,
            'url' => route('recaps.years', $p),
            'seen' => $birthdayYear ? $this->seen($user, $key) : $new === 0,
            'new' => $new,
        ];
    }

    /**
     * Le récap « au fil des ans » d'une personne : une carte d'ouverture, une
     * photo par année (la plus belle de l'année pour elle), une carte de fin.
     *
     * @return array{title: string, slides: list<array>, media: Collection}|null
     */
    public function throughYears(User $user, Person $person, ?CarbonInterface $today = null): ?array
    {
        $today ??= now();
        $rows = $this->taggedPhotos($user)
            ->where('mp.person_id', $person->id)
            ->leftJoin('detected_faces as mine', fn ($j) => $j->on('mine.media_id', '=', 'm.id')
                ->where('mine.person_id', $person->id)->where('mine.status', 'matched'))
            ->selectRaw("m.id, m.taken_at,
                max(coalesce((mine.bounding_box->>'width')::float * (mine.bounding_box->>'height')::float, 0)) as area,
                (select count(*) from detected_faces f where f.media_id = m.id) as faces")
            ->groupBy('m.id', 'm.taken_at')
            ->get();

        // La plus belle photo de chaque année : son visage grand, peu d'autres
        // visages (un portrait plutôt qu'une photo de groupe).
        $best = $rows->groupBy(fn ($r) => substr((string) $r->taken_at, 0, 4))
            ->map(fn ($g) => $g->sortByDesc(fn ($r) => (max((float) $r->area, 0.5)) / (1 + 0.25 * max(0, (int) $r->faces - 1)))->first())
            ->sortKeys();
        if ($best->count() < self::MIN_YEARS) {
            return null;
        }

        $media = Media::with('conversions')->whereIn('id', $best->pluck('id'))->get()->keyBy('id');
        $this->mediaService->hydrateSignedUrls($media->values());

        $name = $this->firstName($person);
        $born = $person->birth_date;
        $first = (int) $best->keys()->first();
        $last = (int) $best->keys()->last();
        $isBirthday = $born && $born->format('m-d') === $today->format('m-d') && ! $person->death_date;

        $slides = [[
            'type' => 'card',
            'card' => [
                'icon' => null,
                'date' => "{$first} → {$last}",
                'title' => __(':name au fil des ans', ['name' => $name]),
                'description' => trans_choice(':count année de photos|:count années de photos', $best->count()),
                'avatarUrl' => $person->avatarUrl(),
            ],
        ]];
        foreach ($best as $year => $r) {
            $takenAt = Carbon::parse($r->taken_at);
            $age = $born && $takenAt->greaterThan($born) ? (int) $born->diffInYears($takenAt) : null;
            $slides[] = [
                'type' => 'photo',
                'media_id' => $r->id,
                'chapter' => (string) $year,
                'label' => $age !== null ? trans_choice(':count an|:count ans', $age) : null,
            ];
        }
        $slides[] = ['type' => 'card', 'card' => $isBirthday
            ? ['icon' => '🎂', 'title' => __('Joyeux anniversaire, :name !', ['name' => $name]),
                'description' => trans_choice(':count an aujourd’hui|:count ans aujourd’hui', (int) $born->diffInYears($today))]
            : ['icon' => '✨', 'title' => $name,
                'description' => trans_choice(':count année de souvenirs|:count années de souvenirs', $last - $first + 1)],
        ];

        return ['title' => __(':name au fil des ans', ['name' => $name]), 'slides' => $slides, 'media' => $media->values()];
    }

    // ---- L'année de la famille --------------------------------------------------

    /** Ajouts minimum pour qu'une année ait son récap. */
    public const YEAR_MIN_MEDIA = 30;

    /** Le récap de l'année est à la une du 15 décembre au 31 janvier. */
    public function featuredYear(User $user, CarbonInterface $today): ?array
    {
        $year = match (true) {
            $today->month === 12 && $today->day >= 15 => $today->year,
            $today->month === 1 => $today->year - 1,
            default => null,
        };
        if (! $year) {
            return null;
        }

        return collect($this->yearCards($user, $today))->firstWhere('year', $year);
    }

    /**
     * Années qui ont un récap : au moins 30 photos ou vidéos AJOUTÉES cette
     * année-là (ce qui est entré dans l'archive, pas ce qui a été photographié).
     *
     * @return list<array<string,mixed>>
     */
    public function yearCards(User $user, ?CarbonInterface $today = null): array
    {
        $today ??= now();
        // Mis en cache six heures : les années et leur couverture changent peu.
        $years = Cache::remember($this->cacheKey('years', $user), now()->addHours(6), function () use ($user) {
            $counts = $this->addedMedia($user)
                ->selectRaw('extract(year from media.created_at)::int as y, count(*) as n')
                ->groupBy('y')->havingRaw('count(*) >= ?', [self::YEAR_MIN_MEDIA])
                ->orderByDesc('y')->pluck('n', 'y');

            return $counts->map(function ($n, $y) use ($user) {
                // L'id seulement : l'adresse de la vignette dépend du domaine
                // de la requête, elle se calcule à chaque fois.
                $cover = $this->addedMedia($user, (int) $y)->where('media.type', 'photo')
                    ->withCount(['detectedFaces as matched' => fn ($q) => $q->where('status', 'matched')])
                    ->orderByDesc('matched')->value('media.id');

                return ['n' => (int) $n, 'cover' => $cover];
            })->all();
        });

        $covers = Media::with('conversions')->whereIn('id', collect($years)->pluck('cover')->filter())->get()->keyBy('id');

        return collect($years)->map(function ($info, $y) use ($user, $today, $covers) {
            $n = $info['n'];
            $key = "year:{$y}";
            $seenAt = $this->view($user, $key)?->seen_at;
            $new = $seenAt ? $this->addedMedia($user, (int) $y)->where('media.created_at', '>', $seenAt)->count() : 0;
            $ongoing = (int) $y === $today->year && ! ($today->month === 12 && $today->day >= 15);

            return [
                'key' => $key,
                'type' => 'year',
                'year' => (int) $y,
                'title' => __('L’année :year', ['year' => $y]),
                'subtitle' => $ongoing ? __('en cours') : trans_choice(':count ajout|:count ajouts', (int) $n),
                'avatar_url' => isset($covers[$info['cover']]) ? $this->mediaService->thumbnailUrl($covers[$info['cover']]) : null,
                'avatar_position' => null,
                'url' => route('recaps.year', ['year' => $y]),
                'seen' => $seenAt !== null && $new < self::YEAR_NEW_MIN,
                'new' => $new >= self::YEAR_NEW_MIN ? $new : 0,
            ];
        })->values()->all();
    }

    /**
     * « L'année 2026 » : ce qui est entré dans l'archive cette année-là —
     * les chiffres, les plus vieilles photos redécouvertes, les voyages, un
     * moment par décennie, les plus présents, et merci aux contributeurs.
     */
    public function year(User $user, int $year): ?array
    {
        $added = $this->addedMedia($user, $year);
        $total = (clone $added)->count();
        if ($total < self::YEAR_MIN_MEDIA) {
            return null;
        }

        $photos = (clone $added)->where('media.type', 'photo')->whereNotNull('media.taken_at')
            ->withCount(['detectedFaces as matched' => fn ($q) => $q->where('status', 'matched')])
            ->get(['media.id', 'media.taken_at', 'media.user_id']);
        $ids = $photos->pluck('id');
        $albums = \App\Models\Album::accessibleBy($user)->inContext($user)->whereYear('albums.created_at', $year)->count();
        $faces = DB::table('detected_faces')->whereIn('media_id', (clone $added)->select('media.id'))
            ->where('status', 'matched')->count();
        $people = Person::inContext($user)->whereYear('people.created_at', $year)->count();
        $contributors = \App\Models\User::whereIn('id', (clone $added)->select('media.user_id'))->pluck('name')
            ->map(fn ($n) => explode(' ', (string) $n)[0])->sort()->values();

        $picked = collect();
        $slides = [['type' => 'card', 'card' => [
            'icon' => '📖', 'date' => (string) $year,
            'title' => __('L’année :year dans la mémoire familiale', ['year' => $year]),
            'description' => implode("\n", array_filter([
                trans_choice(':count photo ou vidéo ajoutée|:count photos et vidéos ajoutées', $total),
                $albums ? trans_choice(':count album créé|:count albums créés', $albums) : null,
                $faces ? trans_choice(':count visage reconnu|:count visages reconnus', $faces) : null,
                $people ? trans_choice(':count fiche créée|:count fiches créées', $people) : null,
            ])),
        ]]];

        // Les plus vieilles photos entrées cette année
        $oldest = $photos->sortBy('taken_at')->take(3);
        if ($oldest->isNotEmpty() && $oldest->first()->taken_at->year < $year - 30) {
            $slides[] = ['type' => 'card', 'card' => ['icon' => '🕰️', 'title' => __('Redécouvertes'),
                'description' => __('Les plus anciennes photos entrées cette année')]];
            foreach ($oldest as $m) {
                $slides[] = ['type' => 'photo', 'media_id' => $m->id, 'chapter' => __('Redécouvert'), 'label' => (string) $m->taken_at->year];
                $picked->push($m->id);
            }
        }

        // Les voyages : un album « Voyage » qui a reçu des photos cette année
        $trips = \App\Models\Album::accessibleBy($user)->inContext($user)->where('theme', 'voyage')
            ->whereHas('media', fn ($q) => $q->whereIn('media.id', $ids))
            ->withCount('media')->orderByDesc('media_count')->take(4)->get();
        foreach ($trips as $album) {
            $best = $photos->whereIn('id', DB::table('album_media')->where('album_id', $album->id)->pluck('media_id'))
                ->reject(fn ($m) => $picked->contains($m->id))->sortByDesc('matched')->first();
            if ($best) {
                $slides[] = ['type' => 'photo', 'media_id' => $best->id, 'chapter' => __('Voyage'), 'label' => $album->name];
                $picked->push($best->id);
            }
        }

        // Un moment par décennie (la photo où l'on reconnaît le plus de proches)
        $shownDecades = $photos->whereIn('id', $picked)->map(fn ($m) => intdiv($m->taken_at->year, 10) * 10)->unique();
        foreach ($photos->reject(fn ($m) => $picked->contains($m->id))
            ->groupBy(fn ($m) => intdiv($m->taken_at->year, 10) * 10)->sortKeys()
            ->reject(fn ($g, $decade) => $shownDecades->contains($decade)) as $decade => $group) {
            $best = $group->sortByDesc('matched')->first();
            $slides[] = ['type' => 'photo', 'media_id' => $best->id, 'chapter' => self::decade((int) $decade), 'label' => (string) $best->taken_at->year];
            $picked->push($best->id);
        }

        // Les plus présents
        $top = DB::table('media_person')->whereIn('media_id', $ids)
            ->whereIn('person_id', Person::inContext($user)->select('people.id'))
            ->groupBy('person_id')->selectRaw('person_id, count(*) as n')->orderByDesc('n')->limit(3)->get();
        $topPeople = Person::whereIn('id', $top->pluck('person_id'))
            ->withCount(['detectedFaces as matched_faces_count' => fn ($q) => $q->where('status', 'matched')])->get()->keyBy('id');
        foreach ($top as $i => $row) {
            $p = $topPeople[$row->person_id] ?? null;
            if (! $p) {
                continue;
            }
            $slides[] = ['type' => 'card', 'card' => [
                'icon' => null, 'date' => $i === 0 ? __('Les plus présents') : null,
                'title' => $this->firstName($p),
                'description' => trans_choice('sur :count photo ajoutée cette année|sur :count photos ajoutées cette année', (int) $row->n),
                'avatarUrl' => $p->avatarUrl(),
            ]];
        }

        $slides[] = ['type' => 'card', 'card' => [
            'icon' => '✨', 'title' => __('Merci !'),
            'description' => $contributors->isEmpty() ? null
                : __('Merci à :names d’avoir enrichi la mémoire de la famille.', ['names' => $this->listNames($contributors)]),
        ]];

        $media = Media::with('conversions')->whereIn('id', $picked)->get()->keyBy('id');
        $this->mediaService->hydrateSignedUrls($media->values());

        return ['title' => __('L’année :year', ['year' => $year]), 'slides' => $slides, 'media' => $media->values()];
    }

    /** Cache propre au visiteur ET à son cercle courant (les photos visibles en dépendent). */
    private function cacheKey(string $what, User $user): string
    {
        return "recaps:v3:{$what}:{$user->id}:".($user->currentCircle()?->id ?? 'none').':'.ThemeRecaps::stamp();
    }

    /** Médias ajoutés (cette année-là) que le visiteur voit, dans son cercle courant. */
    private function addedMedia(User $user, ?int $year = null)
    {
        return Media::query()->inContext($user)
            ->when($year, fn ($q) => $q->whereYear('media.created_at', $year));
    }

    private static function decade(int $decade): string
    {
        return app()->getLocale() === 'en'
            ? "{$decade}s"
            : __('Années :decade', ['decade' => $decade < 2000 ? substr((string) $decade, 2) : (string) $decade]);
    }

    /** « Paul », « Paul et Marie », « Paul, Marie et Jean ». */
    private function listNames(Collection $names): string
    {
        return $names->count() > 1
            ? $names->slice(0, -1)->implode(', ').' '.__('et').' '.$names->last()
            : (string) $names->first();
    }

    /** Regardé : on retient aussi ce qu'il contenait, pour repérer la suite. */
    public function markSeen(User $user, string $key): void
    {
        $rows = [$key => null];
        if (str_starts_with($key, 'theme:')) {
            $rows[$key] = collect($this->themes->available($user))->firstWhere('key', substr($key, 6))['ids'] ?? null;
        } elseif (preg_match('/^years:([0-9a-f-]{36})/', $key, $m)) {
            // Le récap d'anniversaire est le même que celui de la page Récaps.
            $rows["years:{$m[1]}"] = $this->throughYearsPeople($user)->first(fn ($r) => $r['person']->id === $m[1])['years'] ?? null;
        }
        DB::table('recap_views')->upsert(
            collect($rows)->map(fn ($known, $k) => ['user_id' => $user->id, 'recap_key' => $k, 'seen_at' => now(),
                'known' => $known === null ? null : json_encode($known)])->values()->all(),
            ['user_id', 'recap_key'], ['seen_at', 'known']
        );
        request()->attributes->remove('recap_views:'.$user->id);
    }

    /** Ce que ce récap contenait la dernière fois, ou null (jamais regardé). */
    public function known(User $user, string $key): ?array
    {
        $known = $this->view($user, $key)?->known;

        return is_array($known) ? $known : null;
    }

    /** Nombre de photos arrivées depuis la dernière fois ; null : jamais regardé. */
    private function newSince(User $user, string $key, array $ids): ?int
    {
        $view = $this->view($user, $key);
        if (! $view) {
            return null;
        }

        return is_array($view->known)
            ? count(array_diff($ids, $view->known))
            // Regardé avant qu'on retienne le contenu : la date d'arrivée suffit.
            : Media::whereIn('id', $ids)->where('created_at', '>', $view->seen_at)->count();
    }

    private function view(User $user, string $key): ?object
    {
        // Une seule lecture par requête, pour toutes les cartes de la page.
        $memo = 'recap_views:'.$user->id;
        $views = request()->attributes->get($memo);
        if ($views === null) {
            $views = DB::table('recap_views')->where('user_id', $user->id)->get()
                ->each(fn ($v) => $v->known = $v->known === null ? null : json_decode($v->known, true))->keyBy('recap_key');
            request()->attributes->set($memo, $views);
        }

        return $views[$key] ?? null;
    }

    private function seen(User $user, string $key): bool
    {
        return $this->view($user, $key) !== null;
    }

    /**
     * Photos datées que le visiteur peut voir, où l'on VOIT la personne : son
     * visage y est reconnu. Une simple mention (document, coupure de presse,
     * capture d'un livre identifiée sur sa fiche) ne compte pas.
     */
    private function taggedPhotos(User $user)
    {
        return DB::table('media_person as mp')
            ->join('media as m', 'm.id', '=', 'mp.media_id')
            ->whereNull('m.deleted_at')
            ->whereNotNull('m.taken_at')
            ->where('m.type', 'photo')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('detected_faces as seen')
                ->whereColumn('seen.media_id', 'm.id')->whereColumn('seen.person_id', 'mp.person_id')
                ->where('seen.status', 'matched'))
            ->where(fn ($q) => $q->whereNull('mp.fiche_status')->orWhere('mp.fiche_status', '!=', FichePublisher::PRIVATE))
            ->whereIn('m.id', Media::query()->inContext($user)->select('media.id'));
    }

    private function firstName(Person $p): string
    {
        return $p->first_name ?: explode(' ', (string) $p->name)[0];
    }
}
