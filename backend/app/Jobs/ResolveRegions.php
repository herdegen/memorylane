<?php

namespace App\Jobs;

use App\Services\GeocodeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Région de chaque lieu d'album (« Bretagne »), pour les récaps d'été : en
 * arrière-plan et en série (politesse Nominatim), puis gardée en cache.
 */
class ResolveRegions implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /** @param  list<array{0: float, 1: float}>  $points */
    public function __construct(public array $points) {}

    public function handle(GeocodeService $geocoder): void
    {
        foreach ($this->points as [$lat, $lng]) {
            $geocoder->regionFor((float) $lat, (float) $lng);
        }
        // Les récaps d'été attendaient ces noms : ils se recalculent.
        Cache::forever('recaps:regions', (string) now()->timestamp);
        Cache::forget('recaps:stamp');
    }

    public static function dispatchOnce(array $points): void
    {
        if ($points !== [] && Cache::add('regions:'.md5(json_encode($points)), 1, now()->addMinutes(30))) {
            static::dispatch($points);
        }
    }
}
