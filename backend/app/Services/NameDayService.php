<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fêtes des prénoms du calendrier français, via l'API Nominis (Église
 * catholique de France) : prénoms majeurs + dérivés du jour, mis en cache
 * localement (le calendrier ne varie pas d'une année à l'autre, mois+jour
 * suffisent comme clé). Rafraîchi par le cron `memorylane:refresh-namedays`
 * et, en secours, à la demande.
 */
class NameDayService
{
    private const ENDPOINT = 'https://nominis.cef.fr/json/nominis.php';
    private const CACHE_TTL_DAYS = 40;

    /**
     * Prénoms fêtés à cette date (majeurs + dérivés), en minuscules non
     * accentuées pour un matching direct. Vide si la source est injoignable.
     *
     * @return array<int, string>
     */
    public function namesFor(Carbon $date): array
    {
        $cached = Cache::get($this->cacheKey($date));
        if (is_array($cached)) {
            return $cached;
        }

        $names = $this->fetch($date);
        // Source injoignable : on ne retient le vide qu'une heure.
        Cache::put($this->cacheKey($date), $names ?? [], $names === null ? now()->addHour() : now()->addDays(self::CACHE_TTL_DAYS));

        return $names ?? [];
    }

    /**
     * Force le rafraîchissement du cache pour une date (cron).
     */
    public function refresh(Carbon $date): array
    {
        $names = $this->fetch($date);
        // Une panne ne doit pas écraser une liste valide déjà en cache.
        if ($names === null) {
            return $this->namesFor($date);
        }
        Cache::put($this->cacheKey($date), $names, now()->addDays(self::CACHE_TTL_DAYS));

        return $names;
    }

    /**
     * Normalisation partagée (minuscules, sans accents) pour comparer un
     * prénom de personne aux prénoms du calendrier.
     */
    public static function normalize(string $name): string
    {
        $lower = mb_strtolower(trim($name));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $lower);
        if ($ascii === false) {
            $ascii = $lower;
        }

        // La translittération peut produire des apostrophes (« é » → « 'e »
        // selon la locale) : on ne garde que lettres/chiffres/tiret pour que
        // « Régine » et « Regine » se rejoignent.
        return preg_replace('/[^a-z0-9-]/', '', $ascii) ?? $ascii;
    }

    /**
     * @return array<int, string>
     */
    private function fetch(Carbon $date): ?array
    {
        try {
            $response = Http::timeout(6)->get(self::ENDPOINT, [
                'jour' => $date->day,
                'mois' => $date->month,
            ]);

            if (! $response->ok()) {
                return null;
            }

            $prenoms = $response->json('response.prenoms') ?? [];
            // Lien vers la fiche de chaque prénom (« majeur » pour les
            // prénoms principaux, directement dans « derives » pour les autres).
            $links = [];
            foreach ($prenoms['majeurs'] ?? [] as $name => $info) {
                $links[$name] = $prenoms['majeur'][$name]['lien'] ?? null;
            }
            foreach ($prenoms['derives'] ?? [] as $name => $info) {
                $links[$name] = $info['lien'] ?? null;
            }

            // Un prénom peut revenir plusieurs fois dans l'année (Daniel le 11
            // et le 17 décembre) : on ne le fête qu'à sa date principale, celle
            // de sa fiche (« Fête le 11 décembre »). Date inconnue : on garde.
            $day = sprintf('%02d-%02d', $date->month, $date->day);
            $names = array_filter(array_keys($links), function ($name) use ($links, $day) {
                $main = $this->mainDate($name, $links[$name]);

                return $main === null || $main === $day;
            });

            return array_values(array_unique(array_map(
                fn ($name) => self::normalize($name),
                $names,
            )));
        } catch (\Throwable $e) {
            Log::warning('NameDayService: échec de récupération Nominis', [
                'date' => $date->toDateString(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private const MONTHS = ['janvier' => 1, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6,
        'juillet' => 7, 'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'decembre' => 12];

    /**
     * Date de fête principale d'un prénom (« MM-JJ »), lue une fois sur sa
     * fiche Nominis puis gardée : null si la fiche est injoignable ou muette.
     */
    public function mainDate(string $name, ?string $link): ?string
    {
        if (! $link) {
            return null;
        }
        $key = 'nameday-main:'.self::normalize($name);
        $known = Cache::get($key);
        if (is_string($known)) {
            return $known === '' ? null : $known;
        }
        $main = null;
        try {
            $url = preg_replace('#^http://nominis\.cef\.fr(:80)?#', 'https://nominis.cef.fr', $link);
            $html = Http::timeout(6)->get($url);
            if ($html->ok() && preg_match('/F[êe]te le (\d{1,2})(?:er)? ([[:alpha:]\x{00C0}-\x{017F}]+)/u', $html->body(), $m)) {
                $month = self::MONTHS[self::normalize($m[2])] ?? null;
                $main = $month ? sprintf('%02d-%02d', $month, (int) $m[1]) : null;
            }
            // Fiche lue : on garde la réponse (même sans date) pour de bon.
            Cache::forever($key, $main ?? '');
        } catch (\Throwable $e) {
            Log::warning('NameDayService: fiche prénom illisible', ['name' => $name, 'error' => $e->getMessage()]);
        }

        return $main;
    }

    private function cacheKey(Carbon $date): string
    {
        // Le calendrier est le même chaque année : clé mois-jour.
        return sprintf('namedays:%02d-%02d', $date->month, $date->day);
    }
}
