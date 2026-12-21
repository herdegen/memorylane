<?php

namespace Tests\Feature;

use App\Http\Controllers\MediaController;
use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feuilleter un album depuis la fiche d'un média (?album=…) : précédent /
 * suivant dans l'ordre de la page de l'album, sans jamais montrer un média
 * (ni un album) que le visiteur ne peut pas ouvrir.
 */
class MediaAlbumNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_precedent_et_suivant_suivent_l_ordre_de_la_page_de_l_album(): void
    {
        $owner = User::factory()->create();
        $album = Album::factory()->create(['user_id' => $owner->id, 'name' => 'Recueil']);
        // Créés dans le désordre : l'ordre attendu vient de l'album (« à la
        // une » d'abord, puis date), pas de la création.
        $late = Media::factory()->document()->create(['user_id' => $owner->id, 'taken_at' => '1950-03-01']);
        $early = Media::factory()->document()->create(['user_id' => $owner->id, 'taken_at' => '1920-01-01']);
        $pinned = Media::factory()->photo()->create(['user_id' => $owner->id, 'taken_at' => '1990-01-01']);
        $middle = Media::factory()->photo()->create(['user_id' => $owner->id, 'taken_at' => '1935-06-01']);
        $album->media()->attach([
            $late->id => ['order' => 0, 'pin_order' => null],
            $early->id => ['order' => 1, 'pin_order' => null],
            $pinned->id => ['order' => 2, 'pin_order' => 0],
            $middle->id => ['order' => 3, 'pin_order' => null],
        ]);

        // Ordre affiché par la page de l'album.
        $shown = [];
        $this->actingAs($owner)->get("/albums/{$album->id}")
            ->assertInertia(function ($page) use (&$shown) {
                $shown = collect($page->toArray()['props']['album']['media'])->pluck('id')->all();
            });
        $this->assertSame([$pinned->id, $early->id, $middle->id, $late->id], $shown);

        $this->actingAs($owner)->get("/media/{$middle->id}?album={$album->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Media/Show', false)
                ->where('albumNav.album', ['id' => $album->id, 'name' => 'Recueil'])
                ->where('albumNav.position', 3)
                ->where('albumNav.total', 4)
                ->where('albumNav.prev.id', $early->id)
                ->where('albumNav.prev.type', 'document')
                ->where('albumNav.next.id', $late->id));

        // Aux extrémités : pas de voisin (pas de boucle).
        $this->actingAs($owner)->get("/media/{$pinned->id}?album={$album->id}")
            ->assertInertia(fn ($page) => $page->where('albumNav.position', 1)
                ->where('albumNav.prev', null)
                ->where('albumNav.next.id', $early->id));
        $this->actingAs($owner)->get("/media/{$late->id}?album={$album->id}")
            ->assertInertia(fn ($page) => $page->where('albumNav.position', 4)
                ->where('albumNav.next', null));
    }

    public function test_sans_album_ou_hors_de_l_album_pas_de_navigation(): void
    {
        $owner = User::factory()->create();
        $album = Album::factory()->create(['user_id' => $owner->id]);
        $inside = Media::factory()->photo()->create(['user_id' => $owner->id]);
        $outside = Media::factory()->photo()->create(['user_id' => $owner->id]);
        $album->media()->attach($inside->id, ['order' => 0]);

        $this->actingAs($owner)->get("/media/{$inside->id}")
            ->assertInertia(fn ($page) => $page->where('albumNav', null));
        $this->actingAs($owner)->get("/media/{$outside->id}?album={$album->id}")
            ->assertInertia(fn ($page) => $page->where('albumNav', null));
        $this->actingAs($owner)->get("/media/{$inside->id}?album=pas-un-uuid")
            ->assertInertia(fn ($page) => $page->where('albumNav', null));
    }

    public function test_un_album_que_le_visiteur_ne_peut_pas_ouvrir_ne_donne_rien(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        // Ma photo, rangée aussi dans l'album privé de quelqu'un d'autre.
        $mine = Media::factory()->photo()->create(['user_id' => $me->id]);
        $theirPhoto = Media::factory()->photo()->create(['user_id' => $other->id]);
        $private = Album::factory()->create(['user_id' => $other->id]);
        $private->media()->attach([$mine->id => ['order' => 0], $theirPhoto->id => ['order' => 1]]);

        $this->actingAs($me)->get("/media/{$mine->id}?album={$private->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('albumNav', null));
    }

    public function test_un_voisin_que_le_visiteur_ne_peut_pas_ouvrir_est_saute(): void
    {
        // Invité temporaire : il ouvre l'album où figure sa fiche, mais ne voit
        // que les médias où elle est identifiée. (Il n'a pas la page média,
        // d'où l'appel direct : c'est le filtre qu'on vérifie.)
        $owner = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $owner->id]);
        $guest = User::factory()->create(['guest_expires_at' => now()->addDay(), 'guest_person_id' => $person->id]);
        $album = Album::factory()->create(['user_id' => $owner->id]);
        $first = Media::factory()->photo()->create(['user_id' => $owner->id, 'taken_at' => '1950-01-01']);
        $hidden = Media::factory()->photo()->create(['user_id' => $owner->id, 'taken_at' => '1951-01-01']);
        $third = Media::factory()->photo()->create(['user_id' => $owner->id, 'taken_at' => '1952-01-01']);
        $album->media()->attach([$first->id => ['order' => 0], $hidden->id => ['order' => 1], $third->id => ['order' => 2]]);
        $person->media()->attach([$first->id, $third->id]);

        $this->assertTrue($guest->can('view', $album));
        $this->assertFalse($guest->can('view', $hidden));

        $nav = (new \ReflectionMethod(MediaController::class, 'albumNavigation'))
            ->invoke(app(MediaController::class), $album->id, $first, $guest);

        $this->assertSame(2, $nav['total']);
        $this->assertSame(1, $nav['position']);
        $this->assertSame($third->id, $nav['next']['id']);
    }
}
