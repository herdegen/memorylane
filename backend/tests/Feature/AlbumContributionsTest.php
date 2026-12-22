<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\AlbumAccess;
use App\Models\Media;
use App\Models\MediaChange;
use App\Models\User;
use App\Notifications\Push\AlbumMediaContributed;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Album ouvert aux contributions : tous ceux qui le voient y ajoutent LEURS
 * photos, situent celles qui n'ont pas de lieu et ne retirent que leurs
 * ajouts ; le reste (nom, couverture, à la une, partage) reste au propriétaire.
 */
class AlbumContributionsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $contributor;
    private User $stranger;
    private Album $album;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 14:00', 'Europe/Paris'));
        $this->owner = User::factory()->create(['name' => 'Marie Dupont']);
        $this->contributor = User::factory()->create(['name' => 'Paul Herdegen']);
        $this->stranger = User::factory()->create();

        $this->album = Album::factory()->create(['user_id' => $this->owner->id, 'open_to_contributions' => true]);
        // Paul voit l'album (accès accordé).
        AlbumAccess::create(['album_id' => $this->album->id, 'user_id' => $this->contributor->id, 'granted_by' => $this->owner->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function photoOf(User $user): Media
    {
        return Media::factory()->photo()->create(['user_id' => $user->id]);
    }

    private function addedBy(Media $media): ?string
    {
        return DB::table('album_media')->where('album_id', $this->album->id)->where('media_id', $media->id)->value('added_by');
    }

    // ------------------------------------------------------------ réglage

    public function test_le_proprietaire_ouvre_et_ferme_l_album_aux_contributions(): void
    {
        $album = Album::factory()->create(['user_id' => $this->owner->id]);
        $this->assertFalse((bool) $album->fresh()->open_to_contributions, 'fermé par défaut');

        $this->actingAs($this->owner)
            ->putJson("/albums/{$album->id}/contributions", ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('open_to_contributions', true);
        $this->assertTrue($album->fresh()->open_to_contributions);

        $this->actingAs($this->owner)
            ->putJson("/albums/{$album->id}/contributions", ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('open_to_contributions', false);
        $this->assertFalse($album->fresh()->open_to_contributions);
    }

    public function test_un_autre_que_le_proprietaire_ne_change_pas_le_reglage(): void
    {
        $this->actingAs($this->contributor)
            ->putJson("/albums/{$this->album->id}/contributions", ['enabled' => false])
            ->assertForbidden();
        $this->assertTrue($this->album->fresh()->open_to_contributions);
    }

    // ------------------------------------------------------------ ajout

    public function test_le_contributeur_ajoute_ses_photos_et_le_proprietaire_est_prevenu(): void
    {
        Notification::fake();
        $this->owner->updatePushSubscription('https://push.example.org/marie', 'k', 't');
        $this->owner->setPreference('push', ['social' => true, 'birthdays' => true, 'digest' => true]);
        $mine = $this->photoOf($this->contributor);

        $this->actingAs($this->contributor)
            ->postJson("/albums/{$this->album->id}/media", ['media_ids' => [$mine->id]])
            ->assertOk()
            ->assertJsonPath('added', 1);

        $this->assertSame($this->contributor->id, $this->addedBy($mine));
        Notification::assertSentTo($this->owner, AlbumMediaContributed::class, fn (AlbumMediaContributed $n) => $n->count === 1 && $n->actorFirstName === 'Paul');
    }

    public function test_le_proprietaire_n_est_pas_prevenu_de_ses_propres_ajouts(): void
    {
        Notification::fake();
        $this->owner->updatePushSubscription('https://push.example.org/marie', 'k', 't');
        $this->owner->setPreference('push', ['social' => true, 'birthdays' => true, 'digest' => true]);
        $photo = $this->photoOf($this->owner);

        $this->actingAs($this->owner)
            ->postJson("/albums/{$this->album->id}/media", ['media_ids' => [$photo->id]])
            ->assertOk();

        $this->assertSame($this->owner->id, $this->addedBy($photo));
        Notification::assertNotSentTo($this->owner, AlbumMediaContributed::class);
    }

    public function test_le_contributeur_n_ajoute_pas_la_photo_d_un_autre(): void
    {
        $mine = $this->photoOf($this->contributor);
        // Une photo de Marie (même visible de Paul) n'est pas à lui.
        $hers = $this->photoOf($this->owner);
        $other = $this->photoOf($this->stranger);

        $this->actingAs($this->contributor)
            ->postJson("/albums/{$this->album->id}/media", ['media_ids' => [$mine->id, $other->id]])
            ->assertForbidden();
        $this->actingAs($this->contributor)
            ->postJson("/albums/{$this->album->id}/media", ['media_ids' => [$hers->id]])
            ->assertForbidden();

        $this->assertSame(0, $this->album->media()->count());
    }

    public function test_sans_acces_a_l_album_on_ne_contribue_pas(): void
    {
        $photo = $this->photoOf($this->stranger);

        $this->actingAs($this->stranger)
            ->postJson("/albums/{$this->album->id}/media", ['media_ids' => [$photo->id]])
            ->assertForbidden();

        $this->assertSame(0, $this->album->media()->count());
    }

    public function test_album_ferme_aux_contributions_ajout_refuse(): void
    {
        $this->album->forceFill(['open_to_contributions' => false])->save();
        $mine = $this->photoOf($this->contributor);

        $this->actingAs($this->contributor)
            ->postJson("/albums/{$this->album->id}/media", ['media_ids' => [$mine->id]])
            ->assertForbidden();

        $this->assertSame(0, $this->album->media()->count());
    }

    public function test_la_liste_des_albums_signale_ceux_ouverts_aux_contributions(): void
    {
        $closed = Album::factory()->create(['user_id' => $this->owner->id]);
        AlbumAccess::create(['album_id' => $closed->id, 'user_id' => $this->contributor->id, 'granted_by' => $this->owner->id]);

        $albums = collect($this->actingAs($this->contributor)->getJson('/albums')->assertOk()->json())->keyBy('id');

        $this->assertTrue($albums[$this->album->id]['can_contribute']);
        $this->assertFalse($albums[$closed->id]['can_contribute']);
    }

    public function test_la_page_de_l_album_dit_qui_a_ajoute(): void
    {
        $mine = $this->photoOf($this->contributor);
        $hers = $this->photoOf($this->owner);
        $this->album->media()->attach([
            $mine->id => ['order' => 0, 'added_by' => $this->contributor->id],
            $hers->id => ['order' => 1, 'added_by' => null],
        ]);

        $data = $this->actingAs($this->contributor)->getJson("/albums/{$this->album->id}")->assertOk()->json();

        $this->assertTrue($data['can_contribute']);
        $byId = collect($data['media'])->keyBy('id');
        $this->assertSame('Paul', $byId[$mine->id]['added_by_name']);
        $this->assertNull($byId[$hers->id]['added_by_name']);
    }

    // ------------------------------------------------------------ retrait

    public function test_le_contributeur_retire_ses_ajouts_mais_pas_ceux_des_autres(): void
    {
        $mine = $this->photoOf($this->contributor);
        $hers = $this->photoOf($this->owner);
        // Photo d'un tiers ajoutée par un autre contributeur.
        $third = $this->photoOf($this->stranger);
        $this->album->media()->attach([
            $mine->id => ['order' => 0, 'added_by' => $this->contributor->id],
            $hers->id => ['order' => 1, 'added_by' => null],
            $third->id => ['order' => 2, 'added_by' => $this->stranger->id],
        ]);

        $this->actingAs($this->contributor)
            ->deleteJson("/albums/{$this->album->id}/media", ['media_ids' => [$hers->id]])
            ->assertForbidden();
        $this->actingAs($this->contributor)
            ->deleteJson("/albums/{$this->album->id}/media", ['media_ids' => [$third->id]])
            ->assertForbidden();

        // Sélection mêlée : seul son ajout part.
        $this->actingAs($this->contributor)
            ->deleteJson("/albums/{$this->album->id}/media", ['media_ids' => [$mine->id, $hers->id, $third->id]])
            ->assertOk()
            ->assertJsonPath('removed', 1);

        $this->assertEqualsCanonicalizing([$hers->id, $third->id], $this->album->media()->pluck('media.id')->all());
    }

    public function test_le_proprietaire_retire_tout_y_compris_les_ajouts_des_contributeurs(): void
    {
        $theirs = $this->photoOf($this->contributor);
        $hers = $this->photoOf($this->owner);
        $this->album->media()->attach([
            $theirs->id => ['order' => 0, 'added_by' => $this->contributor->id],
            $hers->id => ['order' => 1, 'added_by' => null],
        ]);

        $this->actingAs($this->owner)
            ->deleteJson("/albums/{$this->album->id}/media", ['media_ids' => [$theirs->id, $hers->id]])
            ->assertOk()
            ->assertJsonPath('removed', 2);

        $this->assertSame(0, $this->album->media()->count());
    }

    public function test_sans_acces_on_ne_retire_rien(): void
    {
        $theirs = $this->photoOf($this->stranger);
        $this->album->media()->attach($theirs->id, ['order' => 0, 'added_by' => $this->stranger->id]);
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->deleteJson("/albums/{$this->album->id}/media", ['media_ids' => [$theirs->id]])
            ->assertForbidden();
        $this->assertSame(1, $this->album->media()->count());
    }

    // ------------------------------------------------------------ géolocalisation

    public function test_le_contributeur_ne_situe_que_les_elements_sans_lieu(): void
    {
        $located = $this->photoOf($this->owner);
        $located->metadata()->create(['latitude' => 48.85, 'longitude' => 2.35]);
        $bare = $this->photoOf($this->owner);
        $noCoords = $this->photoOf($this->owner);
        $noCoords->metadata()->create(['camera_make' => 'Canon']);
        $this->album->media()->attach([$located->id => ['order' => 0], $bare->id => ['order' => 1], $noCoords->id => ['order' => 2]]);

        $this->actingAs($this->contributor)
            ->postJson("/albums/{$this->album->id}/geolocate", ['latitude' => 45.76, 'longitude' => 4.84])
            ->assertOk()
            ->assertJsonPath('count', 2);

        $this->assertEqualsWithDelta(48.85, (float) $located->metadata()->first()->latitude, 0.0001, 'un lieu déjà posé ne bouge pas');
        $this->assertEqualsWithDelta(45.76, (float) $bare->metadata()->first()->latitude, 0.0001);
        $this->assertEqualsWithDelta(45.76, (float) $noCoords->metadata()->first()->latitude, 0.0001);
        // Noté dans l'historique de chaque photo (annulable par son auteur).
        $this->assertSame(2, MediaChange::where('user_id', $this->contributor->id)->where('action', 'geolocated')->count());
    }

    public function test_le_proprietaire_situe_tout_l_album(): void
    {
        $located = $this->photoOf($this->owner);
        $located->metadata()->create(['latitude' => 48.85, 'longitude' => 2.35]);
        $this->album->media()->attach($located->id, ['order' => 0]);

        $this->actingAs($this->owner)
            ->postJson("/albums/{$this->album->id}/geolocate", ['latitude' => 45.76, 'longitude' => 4.84])
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->assertEqualsWithDelta(45.76, (float) $located->metadata()->first()->latitude, 0.0001);
    }

    public function test_album_ferme_le_contributeur_ne_situe_rien(): void
    {
        $this->album->forceFill(['open_to_contributions' => false])->save();
        $bare = $this->photoOf($this->owner);
        $this->album->media()->attach($bare->id, ['order' => 0]);

        $this->actingAs($this->contributor)
            ->postJson("/albums/{$this->album->id}/geolocate", ['latitude' => 45.76, 'longitude' => 4.84])
            ->assertForbidden();
        $this->assertNull($bare->metadata()->first());
    }

    // ------------------------------------------------------------ reste au propriétaire

    public function test_nom_couverture_une_et_fond_restent_au_proprietaire(): void
    {
        $mine = $this->photoOf($this->contributor);
        $this->album->media()->attach($mine->id, ['order' => 0, 'added_by' => $this->contributor->id]);
        $this->actingAs($this->contributor);

        $this->putJson("/albums/{$this->album->id}", ['name' => 'Piraté'])->assertForbidden();
        $this->postJson("/albums/{$this->album->id}/cover", ['media_id' => $mine->id])->assertForbidden();
        $this->postJson("/albums/{$this->album->id}/pin", ['media_ids' => [$mine->id], 'pinned' => true])->assertForbidden();
        $this->postJson("/albums/{$this->album->id}/hero", ['media_id' => $mine->id])->assertForbidden();
        $this->postJson("/albums/{$this->album->id}/share")->assertForbidden();
        $this->deleteJson("/albums/{$this->album->id}")->assertForbidden();

        $this->assertNotSame('Piraté', $this->album->fresh()->name);
        $this->assertNull(DB::table('album_media')->where('album_id', $this->album->id)->value('pin_order'));
        $this->assertFalse($this->album->fresh()->trashed());
    }

    // ------------------------------------------------------------ imports Google

    public function test_les_imports_google_proposent_aussi_les_albums_ouverts(): void
    {
        $mine = Album::factory()->create(['user_id' => $this->contributor->id, 'name' => 'Mon album']);
        $closed = Album::factory()->create(['user_id' => $this->owner->id, 'open_to_contributions' => false]);
        AlbumAccess::create(['album_id' => $closed->id, 'user_id' => $this->contributor->id, 'granted_by' => $this->owner->id]);

        $ids = array_column(Album::importTargetsFor($this->contributor), 'id');
        $this->assertSame([$mine->id, $this->album->id], $ids, 'les siens d’abord, puis les albums ouverts qu’il voit');
        $this->assertStringContainsString('album de Marie', Album::importTargetsFor($this->contributor)[1]['name']);
        $this->assertNotContains($this->album->id, array_column(Album::importTargetsFor($this->stranger), 'id'));

        // Validation de l'import : album ouvert accepté (puis 409 : pas de sélection Google), fermé refusé.
        $this->actingAs($this->contributor)
            ->postJson('/google-photos/import', ['album_id' => $this->album->id])
            ->assertStatus(409);
        $this->actingAs($this->contributor)
            ->postJson('/google-photos/import', ['album_id' => $closed->id])
            ->assertStatus(422)->assertJsonValidationErrors('album_id');
        $this->actingAs($this->stranger)
            ->postJson('/google-photos/import', ['album_id' => $this->album->id])
            ->assertStatus(422);
    }

    /** Option du profil : les nouveaux albums de ce compte seulement sont ouverts. */
    public function test_option_du_profil_ouvre_les_nouveaux_albums(): void
    {
        $user = \App\Models\User::factory()->create(['preferences' => ['newsletter' => false]]);
        $create = function ($who, string $name) {
            $this->actingAs($who->fresh())->postJson('/albums', ['name' => $name])->assertCreated();

            return \App\Models\Album::where('name', $name)->sole()->open_to_contributions;
        };
        $this->assertFalse($create($user, 'Avant'));

        $this->actingAs($user)->put('/profile', ['name' => $user->name, 'email' => $user->email, 'open_new_albums' => true])->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->preferences['newsletter'], 'les autres préférences restent');
        $this->assertTrue($create($user, 'Après'));
        $this->assertFalse(\App\Models\Album::where('name', 'Avant')->sole()->open_to_contributions);
        $this->assertFalse($create(\App\Models\User::factory()->create(), 'Autre compte'));
    }
}
