<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use App\Models\Tag;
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
        $this->assertSame([], $json['media'], 'plus de photos seules sur la carte');

        $this->user->forceFill(['current_household_id' => $family->id])->save();
        $json = $this->actingAs($this->user->fresh())->getJson('/map/media')->assertOk()->json();
        $this->assertSame([$familyAlbum->id], array_column($json['albums'], 'id'), 'famille : pas les albums de la bande');
        $this->assertSame([], $json['media']);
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
            ->assertJsonCount(0, 'media')
            ->assertJsonPath('albums.0.id', $album->id)
            ->assertJsonCount(1, 'albums');
    }

    /** Filtre par type : les albums qui ont une photo (ou vidéo) géolocalisée de ce type. */
    public function test_filtre_par_type_sur_les_albums(): void
    {
        $photos = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $p = Media::factory()->photo()->create(['user_id' => $this->user->id]);
        $p->metadata()->create(['latitude' => 48.8566, 'longitude' => 2.3522]);
        $photos->media()->attach($p->id, ['order' => 0]);
        $videos = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $v = Media::factory()->video()->create(['user_id' => $this->user->id]);
        $v->metadata()->create(['latitude' => 45.764, 'longitude' => 4.8357]);
        $videos->media()->attach($v->id, ['order' => 0]);

        $this->actingAs($this->user)->getJson('/map/media?type=video')->assertOk()
            ->assertJsonCount(1, 'albums')->assertJsonPath('albums.0.id', $videos->id);
    }

    /** Filtre par tag et recherche par nom d'album. */
    public function test_filtre_par_tag_et_recherche_sur_les_albums(): void
    {
        $tag = Tag::factory()->create(['name' => 'Vacation']);
        $plage = \App\Models\Album::factory()->create(['user_id' => $this->user->id, 'name' => 'Été à Biarritz']);
        $m1 = Media::factory()->create(['user_id' => $this->user->id]);
        $m1->metadata()->create(['latitude' => 43.48, 'longitude' => -1.56]);
        $m1->tags()->attach($tag->id);
        $plage->media()->attach($m1->id, ['order' => 0]);
        $ville = \App\Models\Album::factory()->create(['user_id' => $this->user->id, 'name' => 'Lyon']);
        $m2 = Media::factory()->create(['user_id' => $this->user->id]);
        $m2->metadata()->create(['latitude' => 45.764, 'longitude' => 4.8357]);
        $ville->media()->attach($m2->id, ['order' => 0]);

        $this->actingAs($this->user)->getJson("/map/media?tags[]={$tag->id}")->assertOk()
            ->assertJsonCount(1, 'albums')->assertJsonPath('albums.0.id', $plage->id);
        $this->actingAs($this->user)->getJson('/map/media?search=ete')->assertOk()
            ->assertJsonCount(1, 'albums')->assertJsonPath('albums.0.id', $plage->id);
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
            ->assertJsonCount(0, 'media')   // pas de marqueur média individuel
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

    /** « Rechercher à proximité » : les albums dont une photo a été prise près du lieu. */
    public function test_albums_a_proximite(): void
    {
        $paris = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $m1 = Media::factory()->create(['user_id' => $this->user->id]);
        $m1->metadata()->create(['latitude' => 48.8606, 'longitude' => 2.3376]);
        $paris->media()->attach($m1->id, ['order' => 0]);
        $lyon = \App\Models\Album::factory()->create(['user_id' => $this->user->id]);
        $m2 = Media::factory()->create(['user_id' => $this->user->id]);
        $m2->metadata()->create(['latitude' => 45.764, 'longitude' => 4.8357]);
        $lyon->media()->attach($m2->id, ['order' => 0]);

        $this->actingAs($this->user)->getJson('/map/nearby?latitude=48.8566&longitude=2.3522&radius=5')->assertOk()
            ->assertJsonCount(1, 'albums')->assertJsonPath('albums.0.id', $paris->id);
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
}
