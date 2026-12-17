<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Une photo dit dans quels albums elle est ; « Mes photos » filtre celles sans album. */
class MediaAlbumsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_la_page_d_une_photo_liste_ses_albums_visibles(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $photo = Media::factory()->photo()->create(['user_id' => $me->id]);
        $mine = Album::factory()->create(['user_id' => $me->id, 'name' => 'Vacances']);
        $theirs = Album::factory()->create(['user_id' => $other->id, 'name' => 'Privé de l’autre']);
        $mine->media()->attach($photo->id, ['order' => 1]);
        $theirs->media()->attach($photo->id, ['order' => 1]);

        $this->actingAs($me)->get("/media/{$photo->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Media/Show', false)
                ->where('albums', [['id' => $mine->id, 'name' => 'Vacances']]));
    }

    public function test_mes_photos_filtre_les_photos_sans_album(): void
    {
        $me = User::factory()->create();
        $rangee = Media::factory()->photo()->create(['user_id' => $me->id]);
        $seule = Media::factory()->photo()->create(['user_id' => $me->id]);
        Album::factory()->create(['user_id' => $me->id])->media()->attach($rangee->id, ['order' => 1]);

        $this->actingAs($me)->get('/media?no_album=1')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Media/Index', false)
                ->where('counts.no_album', 1)
                ->where('media.data', fn ($data) => collect($data)->pluck('id')->all() === [$seule->id]));
    }
}
