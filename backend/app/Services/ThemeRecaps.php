<?php

namespace App\Services;

use App\Jobs\ResolveRegions;
use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Récaps par thème : ce que la famille refait d'année en année.
 *
 * - Noël à travers le temps : photos des 23 au 26 décembre, et albums « Noël » ;
 * - les autres rendez-vous : nouvel an, Pâques, Halloween, anniversaires ;
 * - une région où l'on revient chaque été, ou chaque hiver (Bretagne 1993, 1996…) ;
 * - les mariages, les baptêmes et communions, les retrouvailles ;
 * - une série d'albums (« Disney 2007 », « Disney 2008 »…), trouvée par son nom.
 *
 * Rien n'est figé : un album « Noël 2026 » rejoint les autres dès qu'il existe,
 * et un nouveau thème apparaît de lui-même à sa troisième année.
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

    /** Part des années où l'on était dans la région surtout à cette saison. */
    private const SEASON_SHARE = 0.75;

    /** Deux photos plus proches que ça (secondes) : la même scène. */
    private const BURST = 120;

    /** Premiers mots de noms d'albums qui ne désignent pas une série. */
    private const NOT_A_SERIES = [
        'album', 'archive', 'photo', 'portrait', 'document', 'dossier', 'famille', 'souvenir', 'acte', 'scan', 'divers',
        'mariage', 'bapteme', 'communion', 'profession', 'anniversaire', 'noel', 'nouvel', 'paque', 'halloween',
        'vacance', 'voyage', 'sortie', 'soiree', 'weekend', 'week', 'fete', 'ete', 'hiver', 'printemps', 'automne', 'annee', 'an', 'jour', 'journee',
        'janvier', 'fevrier', 'mar', 'avril', 'mai', 'juin', 'juillet', 'aout', 'septembre', 'octobre', 'novembre', 'decembre',
        'le', 'la', 'les', 'l', 'un', 'une', 'de', 'du', 'des', 'd', 'a', 'au', 'aux', 'en', 'chez', 'nos', 'notre', 'mes', 'mon', 'ma', 'the', 'my', 'our',
    ];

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
     * Récaps disponibles pour ce visiteur (cartes, sans les photos). `ids` :
     * tout ce qui entre dans le thème, pas seulement ce qui sera montré.
     *
     * @return list<array{key: string, title: string, photos: int, from: int, to: int, cover: ?string, ids: list<string>}>
     */
    public function available(User $user): array
    {
        $key = 'recap-themes:v2:'.$user->id.':'.($user->currentCircle()?->id ?? '-').':'.app()->getLocale().':'.self::stamp();

        return Cache::remember($key, now()->addHours(3), function () use ($user) {
            $out = [];
            foreach ($this->definitions($user) as $key => $def) {
                $pool = $this->pool($user, $key, $def);
                if ($pool->pluck('step')->unique()->count() < self::MIN_YEARS || $pool->count() < self::MIN_PHOTOS) {
                    continue;
                }
                $photos = $this->select($pool);
                $out[] = [
                    'key' => $key,
                    'title' => $def['title'],
                    'photos' => $photos->count(),
                    'from' => (int) $pool->min('year'),
                    'to' => (int) $pool->max('year'),
                    'cover' => $photos->sortByDesc('faces')->first()->id,
                    'ids' => $pool->pluck('id')->values()->all(),
                ];
            }

            return $out;
        });
    }

    /**
     * Empreinte de la photothèque : elle change dès qu'une photo, un album, un
     * partage ou un visage bouge, et les récaps se recalculent. Relue une fois
     * par minute au plus.
     */
    public static function stamp(): string
    {
        return Cache::remember('recaps:stamp', now()->addMinute(), fn () => md5(json_encode(DB::selectOne(
            "select (select concat(count(*), max(updated_at)) from media where deleted_at is null) as m,
                (select concat(count(*), max(updated_at)) from albums) as a,
                (select concat(count(*), max(updated_at)) from album_media) as am,
                (select count(*) from album_household) as ah,
                (select count(*) from album_access) as aa,
                (select count(*) from household_media) as hm,
                (select count(*) from detected_faces where status = 'matched') as f"
        )).Cache::get('recaps:regions', '')));
    }

    /** @return list<array<string,mixed>> cartes pour la page Récaps et l'accueil */
    public function cards(User $user, callable $newSince): array
    {
        $list = $this->available($user);
        $covers = Media::with('conversions')->whereIn('id', array_column($list, 'cover'))->get()->keyBy('id');

        return array_map(function ($r) use ($covers, $newSince) {
            // null : jamais regardé ; sinon ce qui est arrivé depuis.
            $new = $newSince('theme:'.$r['key'], $r['ids']);

            return [
                'key' => 'theme:'.$r['key'],
                'type' => 'theme',
                'title' => $r['title'],
                'subtitle' => $r['from'].' → '.$r['to'],
                'photos' => $r['photos'],
                'avatar_url' => isset($covers[$r['cover']]) ? $this->mediaService->thumbnailUrl($covers[$r['cover']]) : null,
                'avatar_position' => null,
                'url' => route('recaps.theme', ['theme' => $r['key']]),
                'from' => $r['from'],
                'to' => $r['to'],
                'seen' => $new === 0,
                'new' => (int) $new,
            ];
        }, $list);
    }

    /** Le thème du moment : Noël en fin d'année, la région des étés en été… */
    public function seasonal(User $user, CarbonInterface $today): ?array
    {
        $day = $today->format('md');
        $list = collect($this->available($user));
        $toEaster = $today->copy()->startOfDay()->diffInDays(self::easter($today->year), false);

        return match (true) {
            $day >= '1229' || $day <= '0106' => $list->firstWhere('key', 'nouvel-an') ?? $list->firstWhere('key', 'noel'),
            // Dès la notification du premier samedi de décembre.
            $day >= '1201' => $list->firstWhere('key', 'noel'),
            $toEaster >= -2 && $toEaster <= 7 => $list->firstWhere('key', 'paques'),
            $day >= '0201' && $day <= '0315' => $list->first(fn ($r) => str_starts_with($r['key'], 'hiver-')),
            $day >= '0615' && $day <= '0915' => $list->first(fn ($r) => str_starts_with($r['key'], 'ete-')),
            $day >= '1025' && $day <= '1102' => $list->firstWhere('key', 'halloween'),
            default => null,
        };
    }

    /** Thème lié à une saison : pas proposé en notification hors de celle-ci. */
    public static function isSeasonal(string $key): bool
    {
        return in_array($key, ['noel', 'nouvel-an', 'paques', 'halloween'], true) || preg_match('/^(ete|hiver)-/', $key) === 1;
    }

    /** Dimanche de Pâques (calendrier grégorien, algorithme de Butcher). */
    private static function easter(int $y): Carbon
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $n = $h + $l - 7 * intdiv($a + 11 * $h + 22 * $l, 451) + 114;

        return Carbon::create($y, intdiv($n, 31), $n % 31 + 1)->startOfDay();
    }

    /**
     * Le diaporama d'un thème, ou null s'il n'existe pas pour ce visiteur.
     * `$known` : ce qu'il contenait la dernière fois (null : jamais regardé) ;
     * ce qui est arrivé depuis passe devant et porte la mention « Nouveau ».
     *
     * @param  list<string>|null  $known
     * @return array{title: string, slides: list<array>, media: Collection}|null
     */
    public function recap(User $user, string $key, ?array $known = null): ?array
    {
        $card = collect($this->available($user))->firstWhere('key', $key);
        $def = $this->definitions($user)[$key] ?? null;
        if (! $card || ! $def) {
            return null;
        }
        $new = $known === null ? [] : array_flip(array_diff($card['ids'], $known));
        $photos = $this->select($this->pool($user, $key, $def), $new);
        $media = Media::with('conversions')->whereIn('id', $photos->pluck('id'))->get()->keyBy('id');
        $this->mediaService->hydrateSignedUrls($media->values());

        $slides = [['type' => 'card', 'card' => [
            'icon' => $def['icon'],
            'date' => $card['from'].' → '.$card['to'],
            'title' => $def['title'],
            'description' => trans_choice(':count photo|:count photos', $photos->count())
                .($new ? "\n".trans_choice(':count nouvelle depuis la dernière fois|:count nouvelles depuis la dernière fois', count($new)) : ''),
        ]]];
        foreach ($photos as $p) {
            $slides[] = ['type' => 'photo', 'media_id' => $p->id, 'chapter' => (string) $p->year, 'label' => implode(' · ', array_filter([$def['by_album'] ? $p->album : null, isset($new[$p->id]) ? __('Nouveau') : null])) ?: null];
        }
        $slides[] = ['type' => 'card', 'card' => ['icon' => '✨', 'title' => $def['title'], 'description' => __('Et la suite reste à vivre.')]];

        return ['title' => $def['title'], 'slides' => $slides, 'media' => $media->values()];
    }

    /** @return array<string, array{title: string, icon: string, by_album: bool, albums?: list<string>, named?: string, days?: string}> */
    private function definitions(User $user): array
    {
        $easter = collect(range(1900, (int) now()->year))->map(fn ($y) => self::easter($y))
            ->flatMap(fn ($d) => [$d->format('Ymd'), $d->copy()->addDay()->format('Ymd')])->implode("','");
        $defs = [
            'noel' => ['title' => __('Noël à travers le temps'), 'icon' => '🎄', 'by_album' => false,
                'named' => 'noel', 'days' => "to_char(m.taken_at, 'MMDD') between '1223' and '1226'"],
            // Le 1er janvier à minuit pile est une date par défaut, pas un réveillon.
            'nouvel-an' => ['title' => __('Le nouvel an, d’année en année'), 'icon' => '🎆', 'by_album' => false,
                'named' => 'nouvel an', 'days' => "(to_char(m.taken_at, 'MMDD') = '1231' or (to_char(m.taken_at, 'MMDD') = '0101' and m.taken_at::time <> '00:00:00'))"],
            'paques' => ['title' => __('Pâques à travers le temps'), 'icon' => '🥚', 'by_album' => false,
                'named' => 'paques', 'days' => "to_char(m.taken_at, 'YYYYMMDD') in ('{$easter}')"],
            'halloween' => ['title' => __('Halloween, d’année en année'), 'icon' => '🎃', 'by_album' => false,
                'named' => 'halloween', 'days' => "to_char(m.taken_at, 'MMDD') = '1031'"],
            'anniversaires' => ['title' => __('Les anniversaires en famille'), 'icon' => '🎂', 'by_album' => false],
        ];
        // Albums déjà réunis par un thème : ils ne forment pas une série de plus.
        $taken = [];
        foreach ($this->seasonRegions($user) as $season => $regions) {
            foreach ($regions as $region => $ids) {
                $defs[$season.'-'.Str::slug($region)] = $season === 'ete'
                    ? ['title' => __(':place, d’été en été', ['place' => $region]), 'icon' => '⛱️', 'by_album' => false, 'albums' => $ids]
                    : ['title' => __(':place, d’hiver en hiver', ['place' => $region]), 'icon' => '❄️', 'by_album' => false, 'albums' => $ids];
                array_push($taken, ...$ids);
            }
        }
        $defs += [
            'mariages' => ['title' => __('Les mariages de la famille'), 'icon' => '💍', 'by_album' => true],
            'baptemes' => ['title' => __('Baptêmes et communions'), 'icon' => '🕊️', 'by_album' => true],
            'retrouvailles' => ['title' => __('Toutes nos retrouvailles'), 'icon' => '🥂', 'by_album' => true],
        ];

        return $defs + $this->series($user, $taken);
    }

    /**
     * Séries d'albums reconnues à leur nom : « Disney 2007 », « Disney Décembre
     * 2008 », « Disney 2010 ». Le premier mot qui compte, au moins trois fois.
     */
    private function series(User $user, array $taken): array
    {
        $groups = [];
        $albums = Album::query()->accessibleBy($user)->inContext($user)
            ->where(fn ($q) => $q->whereNull('theme')->orWhereNotIn('theme', ['archives', ...array_merge(...array_values(self::ALBUM_THEMES))]))
            ->whereNotIn('albums.id', $taken)->orderBy('albums.created_at')->pluck('albums.name', 'albums.id');
        foreach ($albums as $id => $name) {
            foreach (preg_split('/[^\p{L}]+/u', (string) $name, -1, PREG_SPLIT_NO_EMPTY) as $i => $word) {
                $stem = rtrim(Str::lower(Str::ascii($word)), 's');
                if ($stem === '' || in_array($stem, ['le', 'la', 'l', 'the'], true)) {
                    continue; // « La Palmyre » : l'article ne compte pas.
                }
                // « Saint-Malo » : le premier mot seul ne dit rien.
                if (mb_strlen($stem) >= 3 && ! in_array($stem, [...self::NOT_A_SERIES, 'saint', 'sainte', 'st', 'ste'], true)) {
                    $groups[$stem]['ids'][] = $id;
                    $groups[$stem]['names'][] = $word;
                }
                break;
            }
        }

        $out = [];
        foreach ($groups as $stem => $g) {
            if (count($g['ids']) >= self::MIN_YEARS) {
                $word = collect($g['names'])->countBy()->sortDesc()->keys()->first();
                $out['serie-'.Str::slug($stem)] = ['title' => __(':name, d’année en année', ['name' => Str::ucfirst($word)]), 'icon' => '🗓️', 'by_album' => false, 'albums' => $g['ids']];
            }
        }

        return $out;
    }

    /** Tout ce qui entre dans un thème : photos visibles, datées, avec leur étape (année ou album). */
    private function pool(User $user, string $key, array $def): Collection
    {
        $query = DB::table('media as m')
            ->whereIn('m.id', Media::query()->inContext($user)->select('media.id'))
            ->whereNull('m.deleted_at')
            ->where('m.type', 'photo')
            // Une page de texte photographiée n'est pas un souvenir à montrer.
            ->where(fn ($q) => $q->whereNull('m.transcription')->orWhere('m.transcription', ''))
            ->whereNotNull('m.taken_at')
            ->whereRaw('extract(year from m.taken_at) >= ?', [self::FIRST_YEAR]);
        $exactDay = fn ($q) => $q->whereNull('m.taken_at_precision')->orWhere('m.taken_at_precision', 'day');

        $albums = Album::query()->accessibleBy($user)->inContext($user);
        $stepAlbums = collect();
        if (isset($def['days'])) {
            $named = (clone $albums)->whereUnaccentLike('albums.name', $def['named'])->pluck('albums.id');
            $query->where(fn ($q) => $q
                ->where(fn ($d) => $d->whereRaw($def['days'])->where($exactDay))
                ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('album_media as am')
                    ->whereColumn('am.media_id', 'm.id')->whereIn('am.album_id', $named)));
        } elseif ($key === 'anniversaires') {
            // Le jour même, et la personne fêtée est sur la photo.
            $query->where($exactDay)->whereExists(fn ($f) => $f->selectRaw('1')->from('detected_faces as df')
                ->join('people as p', 'p.id', '=', 'df.person_id')
                ->whereColumn('df.media_id', 'm.id')->where('df.status', 'matched')
                ->whereIn('p.id', Person::inContext($user)->select('people.id'))
                ->whereRaw("to_char(p.birth_date, 'MMDD') = to_char(m.taken_at, 'MMDD') and to_char(p.birth_date, 'MMDD') <> '0101'")
                ->whereRaw('extract(year from p.birth_date) < extract(year from m.taken_at)'));
        } else {
            if ($def['by_album']) {
                $stepAlbums = (clone $albums)->whereIn('theme', self::ALBUM_THEMES[$key])->pluck('albums.name', 'albums.id');
            }
            $ids = $def['albums'] ?? $stepAlbums->keys()->all();
            $query->whereExists(fn ($a) => $a->selectRaw('1')->from('album_media as am')->whereColumn('am.media_id', 'm.id')->whereIn('am.album_id', $ids));
        }

        // Le 31 décembre compte pour l'année qui commence.
        $year = $key === 'nouvel-an' ? "extract(year from m.taken_at + interval '1 day')::int" : 'extract(year from m.taken_at)::int';
        $rows = $query->orderBy('m.taken_at')->orderBy('m.id')->selectRaw("m.id, m.taken_at, m.similar_group_id, {$year} as year")->get();
        $people = DB::table('detected_faces')->whereIn('media_id', $rows->pluck('id'))->where('status', 'matched')->whereNotNull('person_id')
            ->get(['media_id', 'person_id'])->groupBy('media_id');
        $of = $def['by_album']
            ? DB::table('album_media')->whereIn('album_id', $stepAlbums->keys())->whereIn('media_id', $rows->pluck('id'))->orderBy('album_id')->pluck('album_id', 'media_id')
            : collect();

        return $rows->each(function ($r) use ($def, $people, $of, $stepAlbums) {
            $r->people = ($people[$r->id] ?? collect())->pluck('person_id')->unique()->values()->all();
            $r->faces = count($r->people);
            $r->step = $def['by_album'] ? ($of[$r->id] ?? null) : $r->year;
            $r->album = $stepAlbums[$r->step] ?? null;
        })->filter(fn ($r) => $r->step !== null)->values();
    }

    /**
     * Photos montrées, dans l'ordre du temps. Pour chaque étape : ce qui vient
     * d'arriver, puis les photos où l'on reconnaît le plus de proches, en
     * préférant ceux qu'on n'a pas encore vus, et jamais deux fois la même scène.
     *
     * @param  array<string, mixed>  $new  id => … (nouveautés depuis la dernière fois)
     */
    private function select(Collection $pool, array $new = []): Collection
    {
        $steps = $pool->groupBy('step')->sortBy(fn ($g) => $g->first()->taken_at)->values();
        if ($steps->count() > self::MAX_PHOTOS) {
            // Trop d'années : on en saute régulièrement, sans perdre ni la
            // première, ni la dernière, ni celles qui viennent de s'enrichir.
            $keep = $steps->keys()->filter(fn ($i) => $steps[$i]->contains(fn ($r) => isset($new[$r->id])))
                ->sortDesc()->take(intdiv(self::MAX_PHOTOS, 2))->flip()->all();
            $keep += [0 => 1, $steps->count() - 1 => 1];
            $others = array_values(array_diff($steps->keys()->all(), array_keys($keep)));
            $room = self::MAX_PHOTOS - count($keep);
            for ($i = 0; $i < $room; $i++) {
                $keep[$others[intdiv($i * count($others), $room)]] = 1;
            }
            $steps = $steps->only(array_keys($keep))->values();
        }
        $each = max(1, min(4, intdiv(self::MAX_PHOTOS, max(1, $steps->count()))));

        $shown = [];
        $out = collect();
        foreach ($steps as $step) {
            $picked = [];
            $left = $step->all();
            while (count($picked) < $each && $left !== []) {
                $best = null;
                $bestScore = -1;
                foreach ($left as $i => $r) {
                    $unseen = count(array_diff($r->people, array_keys($shown)));
                    $score = (isset($new[$r->id]) ? 100 : 0) + min(6, $r->faces) + 1.5 * min(4, $unseen);
                    if ($score > $bestScore) {
                        [$best, $bestScore] = [$i, $score];
                    }
                }
                $r = $left[$best];
                $picked[] = $r;
                $shown += array_fill_keys($r->people, true);
                unset($left[$best]);
                $left = array_filter($left, fn ($o) => ! $this->sameScene($r, $o));
            }
            $out->push(...collect($picked)->sortBy('taken_at'));
        }

        return $out->values();
    }

    private function sameScene(object $a, object $b): bool
    {
        if ($a->similar_group_id !== null && $a->similar_group_id === $b->similar_group_id) {
            return true;
        }
        // Même instant exact : des scans datés ensemble, pas une rafale.
        $gap = abs(strtotime($a->taken_at) - strtotime($b->taken_at));

        return $gap > 0 && $gap <= self::BURST;
    }

    /**
     * Régions où l'on revient à la même saison : au moins MIN_YEARS années, et
     * presque toujours l'été (ou l'hiver) — là où l'on vit, on a des photos
     * toute l'année.
     *
     * @return array{ete: array<string, list<string>>, hiver: array<string, list<string>>} saison → région → albums
     */
    private function seasonRegions(User $user): array
    {
        $albums = Album::query()->accessibleBy($user)->inContext($user)
            // Un mariage ou un baptême à cet endroit n'est pas une habitude.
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

        $kept = ['ete' => [], 'hiver' => []];
        foreach ($byRegion as $region => $ids) {
            $years = DB::table('album_media as am')->join('media as m', 'm.id', '=', 'am.media_id')
                ->whereIn('am.album_id', $ids)->whereNull('m.deleted_at')->whereNotNull('m.taken_at')
                ->selectRaw('extract(year from m.taken_at)::int as y,
                    avg(case when extract(month from m.taken_at) between 6 and 9 then 1.0 else 0 end) as ete,
                    avg(case when extract(month from m.taken_at) in (12, 1, 2, 3)
                        and (m.taken_at_precision is null or m.taken_at_precision in (\'day\', \'month\')) then 1.0 else 0 end) as hiver')
                ->groupBy('y')->get();
            foreach (['ete', 'hiver'] as $season) {
                $n = $years->filter(fn ($r) => (float) $r->$season >= 0.5)->count();
                if ($n >= self::MIN_YEARS && $n / max(1, $years->count()) >= self::SEASON_SHARE) {
                    $kept[$season][$region] = $ids;
                }
            }
        }

        return $kept;
    }
}
