<?php

namespace App\Services;

use App\Jobs\ResolvePlaceNames;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lieu principal d'un album : la zone (≈ 10 km) où il a le plus de photos
 * situées, avec le nom de la ville. Partagé par la carte du site et celle de
 * la télévision, pour qu'un album soit au même endroit sur les deux.
 */
class AlbumPlaces
{
    public function __construct(private GeocodeService $geocoder) {}

    /**
     * Le nom vient du cache ; un lieu pas encore nommé est résolu en tâche de
     * fond (null en attendant). Un album sans photo située n'est pas rendu.
     *
     * @param  list<string>  $albumIds
     * @return Collection<string, array{lat: float, lng: float, place: ?string}> par id d'album
     */
    public function main(array $albumIds): Collection
    {
        if ($albumIds === []) {
            return collect();
        }

        $rows = collect(DB::select(
            'select album_id, lat, lng from (
                select am.album_id, avg(mm.latitude) as lat, avg(mm.longitude) as lng,
                       row_number() over (partition by am.album_id order by count(*) desc) as rn
                from album_media am
                join media m on m.id = am.media_id and m.deleted_at is null
                join media_metadata mm on mm.media_id = m.id
                where am.album_id in ('.implode(',', array_fill(0, count($albumIds), '?')).')
                  and mm.latitude is not null and mm.longitude is not null
                group by am.album_id, round(mm.latitude::numeric, 1), round(mm.longitude::numeric, 1)
            ) t where rn = 1',
            $albumIds
        ));

        $missing = [];
        $places = $rows->mapWithKeys(function ($row) use (&$missing) {
            $lat = (float) $row->lat;
            $lng = (float) $row->lng;
            $name = $this->geocoder->cachedPlaceName($lat, $lng);
            if (! $name && ! $this->geocoder->isPlaceNameResolved($lat, $lng)) {
                $missing[] = [round($lat, 4), round($lng, 4)];
            }

            return [$row->album_id => ['lat' => $lat, 'lng' => $lng, 'place' => $name]];
        });
        ResolvePlaceNames::dispatchOnce($missing);

        return $places;
    }
}
