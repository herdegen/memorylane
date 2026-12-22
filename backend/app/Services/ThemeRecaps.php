<?php

namespace App\Services;

use App\Jobs\ResolveRegions;
use App\Models\Album;
use App\Models\Media;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Récaps par thème : ce que la famille refait d'année en année.
 *
 * - Noël à travers le temps : photos des 23 au 26 décembre, et albums « Noël » ;
 * - une région où l'on revient chaque été (Bretagne 1993, 1996, 1998…) ;
 * - les mariages, les baptêmes et communions, les retrouvailles.
 *
 * Calculé pour chaque visiteur : seulement les photos qu'il peut voir dans son
 * cercle courant. Deux personnes n'ont donc pas forcément le même Noël.
 */
class ThemeRecaps
{
    /** En dessous, ce n'est pas encore « à travers le temps ». */
    public const MIN_YEARS = 3;

    public const MIN_PHOTOS = 6;

    /** Diapositives au plus : environ deux minutes. */
    public const MAX_PHOTOS = 28;

    /** Avant, ce sont des documents datés, pas des photos. */
    private const FIRST_YEAR = 1850;

    /** Part des années où l'on était dans la région surtout l'été. */
    private const SUMMER_SHARE = 0.75;

    /** clé => thèmes d'albums réunis. */
    private const ALBUM_THEMES = [
        'mariages' => ['mariage'],
        'baptemes' => ['bapteme'],
        'retrouvailles' => ['reunion'],
    ];

    public function __construct(
        private MediaService $mediaService,
        private AlbumPlaces $places,
        private GeocodeService $geocoder,
    ) {}

    /**
     * Récaps disponibles pour ce visiteur (cartes, sans les photos).
     *
     * @return list<array{key: string, title: string, photos: int, from: int, to: int, cover: ?string}>
     */
    public function available(User $user): array
    {
        return Cache::remember('recap-themes:'.$user->id.':'.($user->currentCircle()?->id ?? '-'), now()->addHours(3), function () use ($user) {
            $out = [];
            foreach ($this->definitions($user) as $key => $def) {
                $photos = $this->photos($user, $key, $def);
                $steps = $photos->pluck('step')->unique()->count();
                if ($steps < self::MIN_YEARS || $photos->count() < self::MIN_PHOTOS) {
                    continue;
                }
                $out[] = [
                    'key' => $key,
                    'title' => $def['title'],
                    'photos' => $photos->count(),
                    'from' => (int) $photos->min('year'),
                    'to' => (int) $photos->max('year'),
                    'cover' => $photos->sortByDesc('faces')->first()->id,
                ];
            }

            return $out;
        });
    }

    /** @return list<array<string,mixed>> cartes pour la page Récaps et l'accueil */
    public function cards(User $user, callable $seen): array
    {
        $list = $this->available($user);
        $covers = Media::with('conversions')->whereIn('id', array_column($list, 'cover'))->get()->keyBy('id');

        return array_map(fn ($r) => [
            'key' => 'theme:'.$r['key'],
            'type' => 'theme',
            'title' => $r['title'],
            'subtitle' => $r['from'].' → '.$r['to'],
            'photos' => $r['photos'],
            'avatar_url' => isset($covers[$r['cover']]) ? $this->mediaService->thumbnailUrl($covers[$r['cover']]) : null,
            'avatar_position' => null,
            'url' => route('recaps.theme', ['theme' => $r['key']]),
            'seen' => $seen('theme:'.$r['key']),
        ], $list);
    }

    /** Le thème de la saison : Noël en fin d'année, la région des étés en été. */
    public function seasonal(User $user, CarbonInterface $today): ?array
    {
        $day = $today->format('md');
        $list = collect($this->available($user));

        return match (true) {
            $day >= '1210' || $day <= '0106' => $list->firstWhere('key', 'noel'),
            $day >= '0615' && $day <= '0915' => $list->first(fn ($r) => str_starts_with($r['key'], 'ete-')),
            default => null,
        };
    }

    /**
     * Le diaporama d'un thème, ou null s'il n'existe pas pour ce visiteur.
     *
     * @return array{title: string, slides: list<array>, media: Collection}|null
     */
    public function recap(User $user, string $key): ?array
    {
        $card = collect($this->available($user))->firstWhere('key', $key);
        $def = $this->definitions($user)[$key] ?? null;
        if (! $card || ! $def) {
            return null;
        }
        $photos = $this->photos($user, $key, $def);
        $media = Media::with('conversions')->whereIn('id', $photos->pluck('id'))->get()->keyBy('id');
        $this->mediaService->hydrateSignedUrls($media->values());

        $slides = [['type' => 'card', 'card' => [
            'icon' => $def['icon'],
            'date' => $card['from'].' → '.$card['to'],
            'title' => $def['title'],
            'description' => trans_choice(':count photo|:count photos', $photos->count()),
        ]]];
        foreach ($photos as $p) {
            $slides[] = ['type' => 'photo', 'media_id' => $p->id, 'chapter' => (string) $p->year, 'label' => $def['by_album'] ? $p->album : null];
        }
        $slides[] = ['type' => 'card', 'card' => ['icon' => '✨', 'title' => $def['title'], 'description' => __('Et la suite reste à vivre.')]];

        return ['title' => $def['title'], 'slides' => $slides, 'media' => $media->values()];
    }

    /** @return array<string, array{title: string, icon: string, by_album: bool, albums?: list<string>}> */
    private function definitions(User $user): array
    {
        $defs = ['noel' => ['title' => __('Noël à travers le temps'), 'icon' => '🎄', 'by_album' => false]];
        foreach ($this->summerRegions($user) as $region => $albumIds) {
            $defs['ete-'.Str::slug($region)] = ['title' => __(':place, d’été en été', ['place' => $region]), 'icon' => '⛱️', 'by_album' => false, 'albums' => $albumIds];
        }

        return $defs + [
            'mariages' => ['title' => __('Les mariages de la famille'), 'icon' => '💍', 'by_album' => true],
            'baptemes' => ['title' => __('Baptêmes et communions'), 'icon' => '🕊️', 'by_album' => true],
            'retrouvailles' => ['title' => __('Toutes nos retrouvailles'), 'icon' => '🥂', 'by_album' => true],
        ];
    }

    /**
     * Photos retenues, dans l'ordre du temps : pour chaque étape (une année, ou
     * un album), celles où l'on reconnaît le plus de proches.
     */
    private function photos(User $user, string $key, array $def): Collection
    {
        $query = DB::table('media as m')
            ->whereIn('m.id', Media::query()->inContext($user)->select('media.id'))
            ->whereNull('m.deleted_at')
            ->where('m.type', 'photo')
            // Une page de texte photographiée n'est pas un souvenir à montrer.
            ->where(fn ($q) => $q->whereNull('m.transcription')->orWhere('m.transcription', ''))
            ->whereNotNull('m.taken_at')
            ->whereRaw('extract(year from m.taken_at) >= ?', [self::FIRST_YEAR]);

        $albums = Album::query()->accessibleBy($user)->inContext($user);
        if ($key === 'noel') {
            $named = (clone $albums)->whereUnaccentLike('albums.name', 'noel')->pluck('albums.id');
            $query->where(fn ($q) => $q
                ->where(fn ($d) => $d->whereRaw("to_char(m.taken_at, 'MMDD') between '1223' and '1226'")
                    ->where(fn ($p) => $p->whereNull('m.taken_at_precision')->orWhere('m.taken_at_precision', 'day')))
                ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('album_media as am')
                    ->whereColumn('am.media_id', 'm.id')->whereIn('am.album_id', $named)));
        } else {
            $ids = $def['albums'] ?? (clone $albums)->whereIn('theme', self::ALBUM_THEMES[$key])->pluck('albums.id')->all();
            $query->whereExists(fn ($a) => $a->selectRaw('1')->from('album_media as am')->whereColumn('am.media_id', 'm.id')->whereIn('am.album_id', $ids));
        }

        // Album de la photo (étape des mariages…) : le plus petit qui la contient.
        $albumIds = $def['by_album'] ? (clone $albums)->whereIn('theme', self::ALBUM_THEMES[$key])->pluck('albums.name', 'albums.id') : collect();
        $rows = $query->selectRaw("m.id, m.taken_at, extract(year from m.taken_at)::int as year,
                (select count(*) from detected_faces f where f.media_id = m.id and f.status = 'matched') as faces")
            ->get();
        if ($def['by_album']) {
            $of = DB::table('album_media')->whereIn('album_id', $albumIds->keys())->whereIn('media_id', $rows->pluck('id'))->pluck('album_id', 'media_id');
            $rows->each(function ($r) use ($of, $albumIds) {
                $r->step = $of[$r->id] ?? null;
                $r->album = $albumIds[$r->step] ?? null;
            });
            $rows = $rows->filter(fn ($r) => $r->step !== null);
        } else {
            $rows->each(function ($r) {
                $r->step = $r->year;
                $r->album = null;
            });
        }

        $steps = $rows->groupBy('step');
        $each = max(1, min(4, intdiv(self::MAX_PHOTOS, max(1, $steps->count()))));

        return $steps
            ->map(fn ($g) => $g->sortBy([['faces', 'desc'], ['taken_at', 'asc'], ['id', 'asc']])->take($each)->sortBy('taken_at'))
            ->sortBy(fn ($g) => $g->first()->taken_at)
            ->flatten(1)->take(self::MAX_PHOTOS)->values();
    }

    /**
     * Régions où l'on revient l'été : au moins MIN_YEARS années différentes, et
     * presque toujours en été (là où l'on vit, on a des photos toute l'année).
     *
     * @return array<string, list<string>> région → albums
     */
    private function summerRegions(User $user): array
    {
        $albums = Album::query()->accessibleBy($user)->inContext($user)
            // Un mariage ou un baptême à cet endroit n'est pas une habitude d'été.
            ->where(fn ($q) => $q->whereNull('theme')->orWhereNotIn('theme', ['archives', 'mariage', 'bapteme']))
            ->pluck('albums.id')->all();
        $missing = [];
        $byRegion = [];
        foreach ($this->places->main($albums) as $id => $p) {
            $region = $this->geocoder->cachedRegion($p['lat'], $p['lng']);
            if ($region === null) {
                $missing[] = [$p['lat'], $p['lng']];
            } elseif ($region !== '') {
                $byRegion[$region][] = $id;
            }
        }
        ResolveRegions::dispatchOnce($missing);

        $kept = [];
        foreach ($byRegion as $region => $ids) {
            $years = DB::table('album_media as am')->join('media as m', 'm.id', '=', 'am.media_id')
                ->whereIn('am.album_id', $ids)->whereNull('m.deleted_at')->whereNotNull('m.taken_at')
                ->selectRaw("extract(year from m.taken_at)::int as y, avg(case when extract(month from m.taken_at) between 6 and 9 then 1.0 else 0 end) as summer")
                ->groupBy('y')->get();
            $summers = $years->filter(fn ($r) => (float) $r->summer >= 0.5)->count();
            if ($summers >= self::MIN_YEARS && $summers / max(1, $years->count()) >= self::SUMMER_SHARE) {
                $kept[$region] = $ids;
            }
        }

        return $kept;
    }
}
