<?php

namespace App\Services;

use App\Models\Album;
use App\Models\Media;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Le récap du mois, envoyé en notification (façon « souvenirs » de Google
 * Photos) : UN seul, et seulement s'il y a quelque chose de bien à revoir.
 *
 * - janvier : l'année qui vient de s'écouler ;
 * - « Il y a 30 ans ce mois-ci » : un album, aux années rondes de préférence ;
 * - « Anne au fil des ans » : un proche dont l'anniversaire tombe ce mois-ci ;
 * - un thème : Noël en décembre, la région des étés en été, les mariages… ;
 * - un thème déjà regardé qui s'est enrichi depuis (« 6 nouvelles photos »).
 *
 * On alterne d'un mois à l'autre, sans jamais répéter.
 */
class MonthlyRecap
{
    /** Photos du mois minimum pour qu'un album mérite une notification. */
    public const MIN_PHOTOS = 8;

    /** Plus récent que ça, ce n'est pas encore un souvenir. */
    public const MIN_YEARS_AGO = 5;

    private const HISTORY = 36;

    public function __construct(
        private RecapService $recaps,
        private CelebrationService $celebrations,
        private ThemeRecaps $themes,
    ) {}

    /**
     * Rien que des scalaires : la notification part en file d'attente.
     *
     * @return array{type: string, key: string, url: string, name: string, count: int, years: int, from?: int, to?: int}|null
     */
    public function pick(User $user, CarbonInterface $today): ?array
    {
        $history = $user->preferences['recap_push']['sent'] ?? [];
        $fresh = fn (?array $r) => $r !== null && ! in_array($r['key'], $history, true);

        if ($today->month === 1 && $fresh($year = $this->year($user, $today))) {
            return $year;
        }

        // La saison d'abord : Noël en décembre, les étés en été.
        $seasonal = $this->themes->seasonal($user, $today);
        if ($seasonal && $fresh($recap = $this->theme($seasonal, $today))) {
            return $recap;
        }

        // Un récap déjà regardé, bien enrichi depuis.
        if ($enriched = $this->enriched($user, $today, $history)) {
            return $enriched;
        }

        // Sinon, le genre de récap reçu il y a le plus longtemps.
        $lastUse = [];
        foreach ($history as $i => $key) {
            $lastUse[explode(':', $key)[0]] = $i;
        }

        return collect([
            $this->album($user, $today, $history),
            $this->person($user, $today, $history),
            $this->anyTheme($user, $today, $history),
        ])->filter()->sortBy(fn ($r) => $lastUse[explode(':', $r['key'])[0]] ?? -1)->first();
    }

    /** Assez de nouvelles photos pour qu'il mérite d'être annoncé une seconde fois. */
    public const ENRICHED_MIN = 5;

    private function enriched(User $user, CarbonInterface $today, array $history): ?array
    {
        return collect($this->recaps->themeCards($user))
            ->map(fn ($c) => ['key' => substr($c['key'], 6)] + $c)
            ->filter(fn ($c) => $c['new'] >= self::ENRICHED_MIN && ! ThemeRecaps::isSeasonal($c['key']))
            ->sortByDesc('new')
            ->map(fn ($c) => ['key' => "theme:{$c['key']}:{$today->year}:plus", 'new' => $c['new']] + $this->theme($c, $today))
            ->first(fn ($r) => ! in_array($r['key'], $history, true));
    }

    /** Déjà un récap ce mois-ci ? */
    public function sentThisMonth(User $user, CarbonInterface $today): bool
    {
        return ($user->preferences['recap_push']['month'] ?? null) === $today->format('Y-m');
    }

    public function markSent(User $user, string $key, CarbonInterface $today): void
    {
        $sent = [...($user->preferences['recap_push']['sent'] ?? []), $key];
        $user->setPreference('recap_push', ['month' => $today->format('Y-m'), 'sent' => array_slice($sent, -self::HISTORY)]);
    }

    private function year(User $user, CarbonInterface $today): ?array
    {
        $card = $this->recaps->featuredYear($user, $today);

        return $card ? ['type' => 'year', 'key' => $card['key'], 'url' => '/recaps?voir='.urlencode($card['key']), 'name' => (string) $card['year'], 'count' => 0, 'years' => 0] : null;
    }

    /** Thèmes sans saison, une fois par an chacun au plus. */
    private function anyTheme(User $user, CarbonInterface $today, array $history): ?array
    {
        return collect($this->themes->available($user))
            ->reject(fn ($r) => ThemeRecaps::isSeasonal($r['key']))
            ->map(fn ($r) => $this->theme($r, $today))
            ->first(fn ($r) => ! in_array($r['key'], $history, true));
    }

    private function theme(array $r, CarbonInterface $today): array
    {
        return [
            'type' => 'theme', 'key' => "theme:{$r['key']}:{$today->year}", 'url' => '/recaps?voir='.urlencode("theme:{$r['key']}"),
            'name' => $r['title'], 'count' => $r['photos'], 'years' => 0, 'from' => $r['from'], 'to' => $r['to'],
        ];
    }

    private function album(User $user, CarbonInterface $today, array $history): ?array
    {
        $rows = DB::table('album_media as am')
            ->join('media as m', 'm.id', '=', 'am.media_id')
            ->whereIn('am.album_id', Album::query()->accessibleBy($user)->inContext($user)->select('albums.id'))
            // Dates sûres seulement (pas un scan daté « vers 1960 »).
            ->whereIn('m.id', Media::query()->exactDate()->select('media.id'))
            ->whereNull('m.deleted_at')
            ->whereRaw('extract(month from m.taken_at) = ?', [$today->month])
            ->whereRaw('extract(year from m.taken_at) <= ?', [$today->year - self::MIN_YEARS_AGO])
            ->groupBy('am.album_id', DB::raw('extract(year from m.taken_at)'))
            ->havingRaw('count(distinct m.id) >= ?', [self::MIN_PHOTOS])
            ->selectRaw('am.album_id, extract(year from m.taken_at)::int as y, count(distinct m.id)::int as n')
            ->get()
            ->map(fn ($r) => ['key' => "album:{$r->album_id}:{$today->year}", 'album_id' => $r->album_id, 'count' => $r->n, 'years' => $today->year - $r->y])
            ->reject(fn ($r) => in_array($r['key'], $history, true))
            // Dizaines, puis multiples de 5, puis les plus fournis.
            ->sortBy(fn ($r) => [$r['years'] % 10 === 0 ? 0 : ($r['years'] % 5 === 0 ? 1 : 2), -$r['count']])
            ->values();
        // Un même album l'an dernier : on en cherche un autre d'abord.
        $seen = collect($history)->map(fn ($k) => explode(':', $k))->where(0, 'album')->pluck(1)->all();
        $best = $rows->first(fn ($r) => ! in_array($r['album_id'], $seen, true)) ?? $rows->first();
        $name = $best ? Album::whereKey($best['album_id'])->value('name') : null;

        return $name === null ? null : [
            'type' => 'album', 'key' => $best['key'], 'url' => "/albums/{$best['album_id']}",
            'name' => $name, 'count' => $best['count'], 'years' => $best['years'],
        ];
    }

    private function person(User $user, CarbonInterface $today, array $history): ?array
    {
        if ($user->mode() === \App\Models\Household::KIND_FRIENDS) {
            return null;
        }
        $close = $this->celebrations->closeCircleQuery($user)
            ->whereNull('death_date')
            ->whereRaw('extract(month from birth_date) = ?', [$today->month])
            // Année seule (1er janvier) : le mois n'est pas connu.
            ->whereRaw("to_char(birth_date, 'MMDD') <> '0101'")
            ->when($user->person_id, fn ($q) => $q->where('people.id', '!=', $user->person_id))
            ->pluck('people.id')->flip();
        $row = $this->recaps->throughYearsPeople($user)
            ->filter(fn ($r) => isset($close[$r['person']->id]))
            ->reject(fn ($r) => in_array("years:{$r['person']->id}:{$today->year}", $history, true))
            ->first();
        if (! $row) {
            return null;
        }
        $p = $row['person'];

        return [
            'type' => 'years', 'key' => "years:{$p->id}:{$today->year}", 'url' => '/recaps?voir='.urlencode("years:{$p->id}"),
            'name' => $p->first_name ?: (strtok($p->name, ' ') ?: $p->name), 'count' => $row['years'], 'years' => 0,
        ];
    }
}
