<?php

namespace App\Http\Controllers;


use App\Models\Album;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;
use App\Services\GeocodeService;
use App\Services\MediaService;
use App\Support\ExternalHttp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;

class MapController extends Controller
{
    protected MediaService $mediaService;

    public function __construct(MediaService $mediaService)
    {
        $this->mediaService = $mediaService;
    }

    /**
     * Display the map view with geolocated media.
     */
    public function index(Request $request)
    {
        $filters = $request->only(['type', 'search', 'tags']);

        return Inertia::render('Map/Index', [
            'filters' => $filters,
        ]);
    }

    /**
     * Carte des photos : seulement les ALBUMS géolocalisés (choix 17/12/2026 :
     * les photos seules ne s'affichent plus). Les filtres (type, recherche,
     * tags) gardent les albums dont une photo géolocalisée correspond.
     */
    public function getGeolocatedMedia(Request $request)
    {
        $filters = $request->only(['type', 'search', 'tags']);

        return response()->json([
            'media' => [],
            'albums' => $this->geolocatedAlbums($filters),
        ]);
    }

    /**
     * Albums du cercle courant ayant au moins une photo géolocalisée (qui
     * correspond aux filtres, et proche du point donné s'il y en a un) : un
     * marqueur par album, sur sa photo géolocalisée la plus récente.
     */
    private function geolocatedAlbums(array $filters, ?array $near = null)
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $tagIds = isset($filters['tags']) ? (array) $filters['tags'] : [];
        $geo = function ($q) use ($filters, $search, $tagIds, $near) {
            $q->whereHas('metadata', function ($m) use ($near) {
                $m->whereNotNull('latitude')->whereNotNull('longitude');
                if ($near) {
                    $m->whereRaw('(6371 * acos(least(1, cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude))))) <= ?',
                        [$near[0], $near[1], $near[0], $near[2]]);
                }
            });
            if (! empty($filters['type'])) {
                $q->where('type', $filters['type']);
            }
            if ($tagIds) {
                $q->whereHas('tags', fn ($t) => $t->whereIn('tags.id', $tagIds));
            }
        };

        return Album::query()
            ->accessibleBy(auth()->user())
            ->inContext(auth()->user())
            ->whereHas('media', $geo)
            // Recherche : nom de l'album, ou titre / nom de fichier d'une de ses photos.
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->whereUnaccentLike('albums.name', $search)
                ->orWhereHas('media', fn ($m) => $m->whereUnaccentLike(['media.original_name', 'media.title'], $search))))
            ->with(['media' => fn ($q) => $q->where($geo)->with(['metadata', 'conversions'])->orderBy('taken_at', 'desc')])
            ->get()
            ->map(function ($album) {
                $first = $album->media->first();
                if (! $first || ! $first->metadata) {
                    return null;
                }

                return [
                    'id' => $album->id,
                    'name' => $album->name,
                    'latitude' => $first->metadata->latitude,
                    'longitude' => $first->metadata->longitude,
                    'media_count' => $album->media->count(),
                    'thumbnail_url' => $this->thumbnailUrl($first),
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Couche « où vit la famille » : heatmap volontairement grossière des
     * adresses de résidence. Coordonnées arrondies à 0,01° (~1 km) CÔTÉ
     * SERVEUR — les coordonnées précises ne quittent jamais le backend — et
     * agrégées par point arrondi (le poids = nombre de foyers), sans
     * aucun identifiant. Toutes les adresses comptent, opt-in ou non :
     * l'opt-in ne gouverne que l'affichage de l'adresse précise sur la fiche.
     */
    public function heatmap()
    {
        // Fiches du cercle courant : « Où vit la famille » (répertoire
        // familial) ou « Où vivent mes amis » (fiches du cercle d'amis).
        // Toujours agrégé à ~1 km, sans nom ni identifiant.
        $user = auth()->user();
        $friends = $user->mode() === Household::KIND_FRIENDS;
        if (! $friends && ! $user->canSeeFamilyDirectory()) {
            return response()->json(['points' => []]);
        }

        $points = ($friends ? Person::inContext($user) : $this->familyPeople($user))
            ->whereNotNull('address_latitude')
            ->whereNotNull('address_longitude')
            ->get(['address_latitude', 'address_longitude'])
            ->groupBy(fn ($p) => round((float) $p->address_latitude, 2) . ',' . round((float) $p->address_longitude, 2))
            ->map(function ($group, $key) {
                [$lat, $lng] = explode(',', $key);

                // Poids = nombre de FOYERS, pas de personnes : une famille de
                // 4 sous le même toit pèse autant qu'une personne seule.
                return [(float) $lat, (float) $lng, self::householdCount($group)];
            })
            ->values();

        return response()->json(['points' => $points]);
    }

    /**
     * « La famille dans le temps » : trajectoires anonymes (naissance, lieux
     * de vie datés, unions, naissances des enfants, décès, adresse actuelle,
     * sorties photo) pour la heatmap animée de la carte — voir
     * FamilyTimelineService. Même portée et mêmes droits que
     * « Où vit la famille » : sa famille seulement, rien en mode amis ni
     * sans fiche « moi ». Les lieux en texte ne sont lus que dans le cache
     * du géocodage (people:geocode-places les résout chaque nuit).
     *
     * `proches` (« moi » ou une fiche de sa famille) : seulement les proches
     * de sang de cette personne (GenealogyService::closeOf). `voyages=0` :
     * sans les sorties (photos, voyages, photographe).
     */
    public function heatmapTimeline(Request $request, FamilyTimelineService $timeline)
    {
        $request->validate([
            'proches' => ['nullable', 'regex:/^(moi|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i'],
            'voyages' => ['nullable', 'in:0,1'],
        ]);
        $user = auth()->user();
        if ($user->mode() === Household::KIND_FRIENDS || ! $user->canSeeFamilyDirectory() || ! $user->person_id) {
            return response()->json(['tracks' => [], 'range' => null, 'pending_places' => 0, 'focus' => null, 'origin' => null]);
        }

        $people = $this->familyPeople($user);
        $focus = null;
        if ($request->filled('proches')) {
            $focusId = $request->query('proches') === 'moi' ? $user->person_id : $request->query('proches');
            // Une fiche de sa famille seulement ; sinon, personne à montrer.
            $focus = (clone $people)->where('people.id', $focusId)->first(['people.id', 'people.name', 'people.first_name']);
            $people->whereIn('people.id', $focus ? app(GenealogyService::class)->closeOf($focus->id) : []);
        }

        $people = $people
            // Tous les moments datés : lieux de vie, séjours (emploi, études)
            // et sorties (voyages, fiançailles, mariage…).
            ->with(['lifeEvents' => fn ($q) => $q->whereNotNull('event_date')
                ->select(['id', 'person_id', 'type', 'place', 'latitude', 'longitude', 'event_date', 'end_date', 'date_precision', 'media_id'])])
            ->get(['people.id', 'father_id', 'mother_id', 'birth_date', 'birth_place', 'death_date', 'death_place', 'address_latitude', 'address_longitude']);

        // Région d'origine du visiteur : le pays de sa naissance, sinon de son
        // dernier lieu de vie connu.
        $self = Person::with(['lifeEvents' => fn ($q) => $q->where('type', 'residence')->whereNotNull('place')->orderByDesc('event_date')])
            ->find($user->person_id, ['id', 'birth_place']);
        $origin = FamilyTimelineService::countryOf($self?->birth_place)
            ?? $self?->lifeEvents->map(fn ($e) => FamilyTimelineService::countryOf($e->place))->filter()->first();

        return response()->json($timeline->build($people, $request->query('voyages') === '0' ? null : $user, null, $origin) + [
            'focus' => $focus ? [
                'id' => $focus->id,
                'name' => $focus->first_name ?: $focus->name,
                'self' => $focus->id === $user->person_id,
            ] : null,
        ]);
    }

    /**
     * « Mes origines » : mes ancêtres (père, mère, et ainsi de suite en
     * remontant) avec leur lieu de naissance, d'après le cache de géocodage
     * seul (les lieux encore inconnus sont mis en file et comptés). Chaque
     * fiche donne ses parents présents dans la liste : le navigateur trace les
     * fils de l'enfant vers ses parents et les branches jusqu'aux plus anciens.
     */
    public function origins(GeocodeService $geocoder)
    {
        $user = auth()->user();
        if ($user->mode() === Household::KIND_FRIENDS || ! $user->canSeeFamilyDirectory() || ! $user->person_id) {
            return response()->json(['me' => null, 'people' => [], 'pending_places' => 0]);
        }

        $visible = Person::inContext($user)->where('in_family_directory', true);
        $byId = [];
        $generation = [$user->person_id => 0];
        $frontier = [$user->person_id];
        // Génération par génération (12 au plus : au-delà, l'arbre s'étiole).
        for ($g = 0; $frontier !== [] && $g <= self::ORIGINS_MAX_GENERATIONS; $g++) {
            $rows = (clone $visible)->whereIn('people.id', $frontier)
                ->get(['people.id', 'people.name', 'first_name', 'last_name', 'maiden_name', 'gender', 'father_id', 'mother_id', 'birth_date', 'death_date', 'birth_place']);
            $frontier = [];
            foreach ($rows as $p) {
                $byId[$p->id] = $p;
                foreach ([$p->father_id, $p->mother_id] as $parent) {
                    if ($parent && ! isset($generation[$parent])) {
                        $generation[$parent] = $g + 1;
                        $frontier[] = $parent;
                    }
                }
            }
        }

        $coords = $geocoder->cachedCoordinatesMany(collect($byId)->pluck('birth_place')->filter(), $pending);
        if ($pending) {
            \App\Jobs\GeocodePendingPlaces::enqueue($pending);
        }

        $people = collect($byId)->map(function (Person $p) use ($byId, $generation, $coords) {
            $place = trim((string) $p->birth_place);
            $c = $place !== '' ? ($coords[$place] ?? null) : null;

            return [
                'id' => $p->id,
                'name' => $p->name,
                'first_name' => $p->first_name,
                // Nom de famille de naissance : celui de la lignée (nom de jeune fille d'une femme).
                'surname' => trim((string) ($p->maiden_name ?: $p->last_name)) ?: null,
                'gender' => $p->gender,
                'generation' => $generation[$p->id] ?? 0,
                'birth_year' => $p->birth_date?->year,
                'death_year' => $p->death_date?->year,
                'birth_place' => $place !== '' ? $place : null,
                'latitude' => $c['latitude'] ?? null,
                'longitude' => $c['longitude'] ?? null,
                'father_id' => isset($byId[$p->father_id]) ? $p->father_id : null,
                'mother_id' => isset($byId[$p->mother_id]) ? $p->mother_id : null,
            ];
        })->values();

        return response()->json([
            'me' => $user->person_id,
            'people' => $people,
            'pending_places' => count($pending ?? []),
        ]);
    }

    /** « Mes origines » : générations remontées au plus. */
    public const ORIGINS_MAX_GENERATIONS = 14;

    /**
     * Fiches de SA famille (parents par le sang et leurs conjoints, plus sa
     * propre belle-famille, cf. GenealogyService::familyOf — pas la
     * belle-famille des autres), dans le répertoire familial. Sans fiche
     * « moi », pas de famille définie : aucune fiche.
     */
    private function familyPeople(User $user)
    {
        $familyIds = $user->person_id
            ? app(GenealogyService::class)->familyOf($user->person_id)
            : [];

        return Person::inContext($user)
            ->where('in_family_directory', true)
            ->whereIn('people.id', $familyIds);
    }

    /** Adresses à moins de cette distance : un même foyer (même adresse saisie avec ou sans numéro). */
    public const HOUSEHOLD_RADIUS_METERS = 200;

    /**
     * Nombre de foyers parmi des fiches géocodées : regroupement glouton des
     * positions à moins de HOUSEHOLD_RADIUS_METERS les unes des autres.
     */
    private static function householdCount($people): int
    {
        $centers = [];
        foreach ($people as $p) {
            $lat = (float) $p->address_latitude;
            $lng = (float) $p->address_longitude;
            $found = false;
            foreach ($centers as [$clat, $clng]) {
                $dy = ($lat - $clat) * 111_320;
                $dx = ($lng - $clng) * 111_320 * cos(deg2rad($lat));
                if (sqrt($dx * $dx + $dy * $dy) < self::HOUSEHOLD_RADIUS_METERS) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                $centers[] = [$lat, $lng];
            }
        }

        return count($centers);
    }

    /**
     * URL signée de la miniature (conversion thumbnail, sinon l'original).
     */
    private function thumbnailUrl(Media $item): string
    {
        return $this->mediaService->thumbnailUrl($item, ['thumbnail']);
    }

    /**
     * Update geolocation for a media item.
     */
    public function updateGeolocation(Request $request, Media $media)
    {
        Gate::authorize('editDetails', $media);

        $validated = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'altitude' => 'nullable|numeric',
        ]);

        $history = app(\App\Services\MediaHistory::class);
        $before = $history->position($media);
        $media->metadata()->updateOrCreate(
            ['media_id' => $media->id],
            [
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
                'altitude' => $validated['altitude'] ?? null,
            ]
        );
        $history->log($media, 'geolocated', ['before' => $before, 'after' => $history->position($media)]);

        return response()->json([
            'message' => 'Geolocation updated successfully',
            'metadata' => $media->fresh()->metadata,
        ]);
    }

    /**
     * Remove geolocation from a media item.
     */
    public function removeGeolocation(Media $media)
    {
        Gate::authorize('editDetails', $media);

        $history = app(\App\Services\MediaHistory::class);
        $before = $history->position($media);
        if ($before) {
            $history->log($media, 'geolocation_removed', ['before' => $before]);
        }
        $media->metadata()->update([
            'latitude' => null,
            'longitude' => null,
            'altitude' => null,
        ]);

        return response()->json([
            'message' => 'Geolocation removed successfully',
        ]);
    }

    /**
     * Search for a location using Nominatim (OpenStreetMap).
     */
    public function searchLocation(Request $request)
    {
        $validated = $request->validate([
            'query' => 'required|string|min:3',
        ]);

        try {
            $response = Http::withHeaders([
                'User-Agent' => ExternalHttp::userAgent(),
            ])->get('https://nominatim.openstreetmap.org/search', [
                'q' => $validated['query'],
                'format' => 'json',
                'limit' => 10,
                'addressdetails' => 1,
            ]);

            if ($response->successful()) {
                return response()->json($response->json());
            }

            return response()->json([
                'error' => 'Failed to search location'
            ], 500);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Location search failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Albums dont une photo a été prise près d'un lieu (« Rechercher à proximité »).
     */
    public function getNearbyMedia(Request $request)
    {
        $validated = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'radius' => 'nullable|numeric|min:0.1|max:100', // en kilomètres
        ]);

        return response()->json(['albums' => $this->geolocatedAlbums([], [
            (float) $validated['latitude'], (float) $validated['longitude'], (float) ($validated['radius'] ?? 5),
        ])]);
    }
}
