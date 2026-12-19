<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\AlbumShareRequest;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Membre de deux familles : photos, albums et histoires suivent la famille
 * choisie, comme les fiches. Un album passe d'une famille à l'autre par son
 * propriétaire, ou sur demande acceptée par lui.
 */
class FamilySeparationTest extends TestCase
{
    use RefreshDatabase;

    private User $matthieu;   // membre de A et de B

    private User $henri;      // membre de B, propriétaire d'albums

    private Household $A;

    private Household $B;

    protected function setUp(): void
    {
        parent::setUp();

        $this->matthieu = User::factory()->create(['name' => 'Matthieu M']);
        $this->henri = User::factory()->create(['name' => 'Henri H']);
        $this->A = Household::factory()->create(['name' => 'Famille A']);
        $this->B = Household::factory()->create(['name' => 'Famille B']);
        $this->A->members()->attach($this->matthieu->id);
        $this->B->members()->attach([$this->matthieu->id, $this->henri->id]);
    }

    private function in(User $user, Household $circle): User
    {
        $user->forceFill(['current_household_id' => $circle->id])->save();

        return $user->fresh();
    }

    private function albumIn(Household $circle, User $owner, string $name): Album
    {
        $album = Album::factory()->create(['user_id' => $owner->id, 'name' => $name]);
        $album->households()->attach($circle->id, ['granted_by' => $owner->id]);
        $photo = Media::factory()->create(['user_id' => $owner->id, 'type' => 'photo']);
        $album->media()->attach($photo->id);

        return $album;
    }

    public function test_albums_et_photos_suivent_la_famille_choisie(): void
    {
        $albumA = $this->albumIn($this->A, $this->matthieu, 'Noël A');
        $albumB = $this->albumIn($this->B, $this->henri, 'Pâques B');
        $both = $this->albumIn($this->A, $this->matthieu, 'Mariage');
        $both->households()->attach($this->B->id, ['granted_by' => $this->matthieu->id]);
        $private = Album::factory()->create(['user_id' => $this->matthieu->id, 'name' => 'Privé']);
        $direct = Media::factory()->create(['user_id' => $this->henri->id, 'type' => 'photo']);
        $direct->households()->attach($this->B->id);

        $inA = $this->in($this->matthieu, $this->A);
        $this->assertEqualsCanonicalizing(
            [$albumA->id, $both->id, $private->id],
            Album::accessibleBy($inA)->inContext($inA)->pluck('id')->all(),
        );
        $mediaA = Media::query()->inContext($inA)->pluck('id');
        $this->assertTrue($mediaA->contains($albumA->media()->first()->id));
        $this->assertFalse($mediaA->contains($albumB->media()->first()->id));
        $this->assertFalse($mediaA->contains($direct->id));

        $inB = $this->in($this->matthieu, $this->B);
        $this->assertEqualsCanonicalizing(
            [$albumB->id, $both->id, $private->id],
            Album::accessibleBy($inB)->inContext($inB)->pluck('id')->all(),
        );
        $mediaB = Media::query()->inContext($inB)->pluck('id');
        $this->assertTrue($mediaB->contains($direct->id));
        $this->assertFalse($mediaB->contains($albumA->media()->first()->id));

        // Page Albums : celui de l'autre famille est rangé à part.
        $albums = collect($this->actingAs($inA)->getJson('/albums')->assertOk()->json())->keyBy('id');
        $this->assertTrue($albums[$albumA->id]['in_context']);
        $this->assertFalse($albums[$albumB->id]['in_context']);
    }

    public function test_une_seule_famille_rien_ne_change(): void
    {
        $other = Household::factory()->create(['name' => 'Famille C']);
        $henriAlbum = $this->albumIn($other, $this->henri, 'Chez C');
        // Henri n'est membre que de B ; l'album de C lui est accessible par un accès direct.
        \App\Models\AlbumAccess::create(['album_id' => $henriAlbum->id, 'user_id' => $this->henri->id, 'granted_by' => $this->henri->id]);
        $henri = $this->in($this->henri, $this->B);

        $this->assertSame([], $henri->otherFamilyCircleIds());
        $this->assertContains($henriAlbum->id, Album::accessibleBy($henri)->inContext($henri)->pluck('id')->all());
    }

    public function test_le_proprietaire_ajoute_son_album_a_l_autre_famille(): void
    {
        $album = $this->albumIn($this->A, $this->matthieu, 'Noël A');
        $this->actingAs($this->matthieu)->postJson("/albums/{$album->id}/circles", ['household_id' => $this->B->id])->assertOk();

        $this->assertTrue($album->households()->whereKey($this->B->id)->exists());
        $this->assertSame(0, AlbumShareRequest::count());
    }

    public function test_un_membre_demande_au_proprietaire_qui_accepte(): void
    {
        $album = $this->albumIn($this->B, $this->henri, 'Pâques B');
        // Henri le rend visible à Matthieu… dans B ; Matthieu voudrait l'avoir dans A.
        $this->actingAs($this->matthieu)->postJson("/albums/{$album->id}/circles", ['household_id' => $this->A->id])
            ->assertStatus(202)->assertJsonPath('request_sent', true)->assertJsonCount(1, 'requested');

        $this->assertFalse($album->households()->whereKey($this->A->id)->exists());
        $request = AlbumShareRequest::sole();

        // Page Albums de Matthieu dans A : « Demande envoyée ».
        $albums = collect($this->actingAs($this->in($this->matthieu, $this->A))->getJson('/albums')->json())->keyBy('id');
        $this->assertSame($request->id, $albums[$album->id]['share_request_id']);

        // Henri voit la demande ; seul lui peut décider.
        $this->actingAs($this->henri)->get('/albums')->assertInertia(fn ($p) => $p->has('shareRequests', 1));
        $this->actingAs($this->matthieu)->postJson("/album-share-requests/{$request->id}/accept")->assertForbidden();
        $this->actingAs($this->henri)->postJson("/album-share-requests/{$request->id}/accept")->assertOk();

        $this->assertTrue($album->households()->whereKey($this->A->id)->exists());
        $this->assertSame(0, AlbumShareRequest::count());
        // Le demandeur peut le retirer de sa famille.
        $this->actingAs($this->matthieu)->deleteJson("/albums/{$album->id}/circles/{$this->A->id}")->assertOk();
    }

    public function test_refuser_ou_annuler_une_demande(): void
    {
        $album = $this->albumIn($this->B, $this->henri, 'Pâques B');
        $this->actingAs($this->matthieu)->postJson("/albums/{$album->id}/circles", ['household_id' => $this->A->id])->assertStatus(202);
        $request = AlbumShareRequest::sole();

        $this->actingAs($this->henri)->deleteJson("/album-share-requests/{$request->id}")->assertForbidden();
        $this->actingAs($this->matthieu)->deleteJson("/album-share-requests/{$request->id}")->assertOk();
        $this->assertSame(0, AlbumShareRequest::count());

        $this->actingAs($this->matthieu)->postJson("/albums/{$album->id}/circles", ['household_id' => $this->A->id])->assertStatus(202);
        $this->actingAs($this->henri)->postJson('/album-share-requests/'.AlbumShareRequest::sole()->id.'/refuse')->assertOk();
        $this->assertSame(0, AlbumShareRequest::count());
        $this->assertFalse($album->households()->whereKey($this->A->id)->exists());
    }

    public function test_histoire_reste_dans_sa_famille_sauf_si_l_auteur_la_partage(): void
    {
        // Fiche commune aux deux familles, héroïne d'une histoire écrite dans A.
        $this->actingAs($this->in($this->matthieu, $this->A));
        $josephine = Person::factory()->create(['user_id' => $this->matthieu->id, 'name' => 'Joséphine J']);
        $this->B->people()->attach($josephine->id, ['added_by' => $this->matthieu->id]);
        $story = Story::create(['user_id' => $this->matthieu->id, 'household_id' => $this->A->id, 'title' => 'Joséphine', 'kind' => 'memory', 'published_at' => now()]);
        $story->people()->attach($josephine->id, ['is_main' => true, 'position' => 0]);

        $henri = $this->in($this->henri, $this->B);
        $inA = $this->in($this->matthieu, $this->A);
        $this->assertTrue(Story::inContext($inA)->whereKey($story->id)->exists());
        $this->assertFalse(Story::inContext($henri)->whereKey($story->id)->exists());

        $story->update(['share_with_families' => true]);
        $this->assertTrue(Story::inContext($henri)->whereKey($story->id)->exists());
        $this->assertTrue($story->isVisibleTo($henri));
    }

    public function test_une_nouvelle_histoire_prend_la_famille_courante(): void
    {
        $inB = $this->in($this->matthieu, $this->B);
        $this->actingAs($inB);
        $person = Person::factory()->create(['user_id' => $this->matthieu->id, 'name' => 'Paul P']);

        $this->post('/stories', [
            'title' => 'Souvenir', 'kind' => 'memory', 'share_with_families' => true,
            'people' => [['id' => $person->id, 'is_main' => true]],
            'chapters' => [['title' => 'Un', 'blocks' => [['type' => 'text', 'text' => 'Il était une fois']]]],
        ])->assertRedirect();

        $story = Story::sole();
        $this->assertSame($this->B->id, $story->household_id);
        $this->assertTrue($story->share_with_families);
    }
}
