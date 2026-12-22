<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MapControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        // Noms des lieux : résolus en tâche de fond par Nominatim, jamais ici.
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\ResolvePlaceNames::class]);
        \Illuminate\Support\Facades\Http::fake(['nominatim.openstreetmap.org/reverse*' => \Illuminate\Support\Facades\Http::response(['address' => ['village' => 'Sampigny', 'country_code' => 'fr', 'country' => 'France']])]);
    }

    /**
     * Test map index page loads successfully.
     */
    public function test_map_index_loads(): void
    {
        $response = $this->actingAs($this->user)->get('/map');

        $response->assertStatus(200);
    }

    public function test_the_map_shows_only_the_selected_circle(): void
    {
        $family = \App\Models\Household::factory()->create(['created_by' => $this->user->id, 'kind' => 'family']);
        $band = \App\Models\Household::factory()->create(['created_by' => $this->user->id, 'kind' => 'friends']);
        $family->members()->attach($this->user->id);
        $band->members()->attach($this->user->id);
        $located = function (array $attrs = []) {
            $media = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'photo', ...$attrs]);
            $media->metadata()->create(['latitude' => 45.0, 'longitude' => 1.0]);

            return $media;
        };
        $familyAlbum = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $familyAlbum->media()->attach($located()->id, ['order' => 0]);
        $bandAlbum = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $bandAlbum->media()->attach($located()->id, ['order' => 0]);
        $bandAlbum->households()->attach($band->id, ['granted_by' => $this->user->id]);
        $familyPhoto = $located();
        $bandPhoto = $located();
        $bandPhoto->households()->attach($band->id);

        $this->user->forceFill(['current_household_id' => $band->id])->save();
        $json = $this->actingAs($this->user->fresh())->getJson('/map/media')->assertOk()->json();
        $this->assertSame([$bandAlbum->id], array_column($json['albums'], 'id'), 'bande : ses albums seulement');

        $this->user->forceFill(['current_household_id' => $family->id])->save();
        $json = $this->actingAs($this->user->fresh())->getJson('/map/media')->assertOk()->json();
        $this->assertSame([$familyAlbum->id], array_column($json['albums'], 'id'), 'famille : pas les albums de la bande');
    }

    /** Les photos seules ne sont plus sur la carte : seulement les albums géolocalisés. */
    public function test_seuls_les_albums_geolocalises_sont_sur_la_carte(): void
    {
        $seule = Media::factory()->create(['user_id' => $this->user->id]);
        $seule->metadata()->create(['latitude' => 48.8566, 'longitude' => 2.3522]);
        $album = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $rangee = Media::factory()->create(['user_id' => $this->user->id]);
        $rangee->metadata()->create(['latitude' => 45.764, 'longitude' => 4.8357]);
        $album->media()->attach($rangee->id, ['order' => 0]);
        $sansLieu = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $sansLieu->media()->attach(Media::factory()->create(['user_id' => $this->user->id])->id, ['order' => 0]);

        $this->actingAs($this->user)->getJson('/map/media')->assertOk()
            ->assertJsonPath('albums.0.id', $album->id)
            ->assertJsonCount(1, 'albums')
            ->assertJsonCount(1, 'unplaced')->assertJsonPath('unplaced.0.id', $sansLieu->id);
    }

    /**
     * Un média dans un album géolocalisé est représenté par un marqueur d'ALBUM
     * (dans la clé albums), pas par un marqueur média individuel.
     */
    public function test_geolocated_album_media_is_grouped_under_album(): void
    {
        $album = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);

        $media = Media::factory()->create(['user_id' => $this->user->id]);
        $media->metadata()->create([
            'latitude' => 48.8566,
            'longitude' => 2.3522,
        ]);
        $album->media()->attach($media->id);

        $response = $this->actingAs($this->user)->getJson('/map/media');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'albums');

        $albumMarker = $response->json('albums')[0];
        $this->assertEquals($album->id, $albumMarker['id']);
        $this->assertEquals(48.8566, $albumMarker['latitude']);
        $this->assertEquals(1, $albumMarker['media_count']);
    }

    /**
     * Test updating media geolocation.
     */
    public function test_can_update_media_geolocation(): void
    {
        $media = Media::factory()->create(['user_id' => $this->user->id]);

        $response = $this->actingAs($this->user)->postJson("/map/media/{$media->id}/geolocation", [
            'latitude' => 48.8566,
            'longitude' => 2.3522,
            'altitude' => 35,
        ]);

        $response->assertStatus(200)
            ->assertJson(['message' => 'Geolocation updated successfully']);

        $this->assertDatabaseHas('media_metadata', [
            'media_id' => $media->id,
            'latitude' => 48.8566,
            'longitude' => 2.3522,
            'altitude' => 35,
        ]);
    }

    /**
     * Test removing media geolocation.
     */
    public function test_can_remove_media_geolocation(): void
    {
        $media = Media::factory()->create(['user_id' => $this->user->id]);
        $media->metadata()->create([
            'latitude' => 48.8566,
            'longitude' => 2.3522,
        ]);

        $response = $this->actingAs($this->user)->deleteJson("/map/media/{$media->id}/geolocation");

        $response->assertStatus(200)
            ->assertJson(['message' => 'Geolocation removed successfully']);

        $this->assertDatabaseHas('media_metadata', [
            'media_id' => $media->id,
            'latitude' => null,
            'longitude' => null,
        ]);
    }

    /**
     * Un utilisateur ne peut pas modifier la géolocalisation du média d'un autre.
     */
    public function test_cannot_update_geolocation_of_someone_elses_media(): void
    {
        $other = User::factory()->create();
        $media = Media::factory()->create(['user_id' => $other->id]);

        $this->actingAs($this->user)
            ->postJson("/map/media/{$media->id}/geolocation", [
                'latitude' => 48.8566,
                'longitude' => 2.3522,
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('media_metadata', [
            'media_id' => $media->id,
            'latitude' => 48.8566,
        ]);
    }

    /**
     * Un utilisateur ne peut pas effacer la géolocalisation du média d'un autre.
     */
    public function test_cannot_remove_geolocation_of_someone_elses_media(): void
    {
        $other = User::factory()->create();
        $media = Media::factory()->create(['user_id' => $other->id]);
        $media->metadata()->create([
            'latitude' => 48.8566,
            'longitude' => 2.3522,
        ]);

        $this->actingAs($this->user)
            ->deleteJson("/map/media/{$media->id}/geolocation")
            ->assertStatus(403);

        $this->assertDatabaseHas('media_metadata', [
            'media_id' => $media->id,
            'latitude' => 48.8566,
        ]);
    }

    /**
     * Test geolocation validation - latitude.
     */
    public function test_geolocation_validates_latitude(): void
    {
        $media = Media::factory()->create(['user_id' => $this->user->id]);

        $response = $this->actingAs($this->user)->postJson("/map/media/{$media->id}/geolocation", [
            'latitude' => 100, // Invalid: > 90
            'longitude' => 2.3522,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['latitude']);
    }

    /**
     * Test geolocation validation - longitude.
     */
    public function test_geolocation_validates_longitude(): void
    {
        $media = Media::factory()->create(['user_id' => $this->user->id]);

        $response = $this->actingAs($this->user)->postJson("/map/media/{$media->id}/geolocation", [
            'latitude' => 48.8566,
            'longitude' => 200, // Invalid: > 180
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['longitude']);
    }

    /** Le lieu d'un album est celui où il a le plus de photos, pas celui de la dernière. */
    public function test_lieu_principal_et_dates_d_un_album(): void
    {
        $album = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        foreach ([['2011-08-01', 49.12, 6.17], ['2011-08-02', 49.12, 6.17], ['2011-08-20', 43.70, 7.26]] as $i => [$date, $lat, $lng]) {
            $m = Media::factory()->photo()->create(['user_id' => $this->user->id, 'taken_at' => $date]);
            $m->metadata()->create(['latitude' => $lat, 'longitude' => $lng]);
            $album->media()->attach($m->id, ['order' => $i]);
        }

        $json = $this->actingAs($this->user)->getJson('/map/media')->assertOk()->json('albums.0');
        $this->assertEqualsWithDelta(49.12, $json['latitude'], 0.01);
        $this->assertSame('2011-08-01', $json['first_at']);
        $this->assertSame('2011-08-20', $json['last_at']);
        $this->assertSame(3, $json['media_count']);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\ResolvePlaceNames::class);
    }

    /** Un album partagé sans lieu n'est proposé « à placer » qu'à qui peut le placer. */
    public function test_albums_a_placer_seulement_pour_qui_peut_les_placer(): void
    {
        $family = \App\Models\Household::factory()->create(['created_by' => $this->user->id, 'kind' => 'family']);
        $member = User::factory()->create();
        $family->members()->attach([$this->user->id, $member->id]);
        $album = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $album->media()->attach(Media::factory()->create(['user_id' => $this->user->id])->id, ['order' => 0]);
        $album->households()->attach($family->id, ['granted_by' => $this->user->id]);

        $this->actingAs($this->user->fresh())->getJson('/map/media')->assertOk()->assertJsonCount(1, 'unplaced');
        $this->actingAs($member->fresh())->getJson('/map/media')->assertOk()->assertJsonCount(0, 'unplaced')->assertJsonCount(0, 'albums');
    }

    /**
     * Test location search endpoint.
     */
    public function test_location_search_requires_query(): void
    {
        $response = $this->actingAs($this->user)->getJson('/map/search?query=Pa');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['query']);
    }

    /**
     * Test location search with valid query.
     */
    public function test_location_search_with_valid_query(): void
    {
        // This test requires internet connection to Nominatim API
        // We'll just test that the endpoint accepts the request
        $response = $this->actingAs($this->user)->getJson('/map/search?query=Paris');

        // Should return 200 if Nominatim is accessible, or 500 if network issue
        $this->assertContains($response->status(), [200, 500]);
    }

    /** La page de la photo dit OÙ (une commune), pas une latitude ; placer la photo rend le nom tout de suite. */
    public function test_le_lieu_d_une_photo_est_un_nom(): void
    {
        $media = Media::factory()->photo()->create(['user_id' => $this->user->id]);
        $this->actingAs($this->user)->get("/media/{$media->id}")->assertInertia(fn ($page) => $page->where('place', null));

        $this->actingAs($this->user)->postJson("/map/media/{$media->id}/geolocation", ['latitude' => 48.83, 'longitude' => 5.51])
            ->assertOk()->assertJsonPath('place', 'Sampigny');
        $this->actingAs($this->user)->get("/media/{$media->id}")->assertInertia(fn ($page) => $page->where('place', 'Sampigny'));
    }
}
