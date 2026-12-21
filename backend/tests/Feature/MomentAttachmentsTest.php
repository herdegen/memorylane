<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\MediaConversion;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rattacher des documents, une sélection ou un album entier à un moment de
 * la frise : choisir la personne puis son moment, mêmes droits que modifier
 * la frise, jamais un média ou un album qu'on ne voit pas. Et l'onglet
 * « Documents » du sélecteur des moments.
 */
class MomentAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private Person $person;

    private LifeEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = User::factory()->create();
        $this->person = Person::factory()->create(['user_id' => $this->me->id, 'name' => 'Annick Test', 'birth_date' => '1950-03-02']);
        $this->event = LifeEvent::create(['person_id' => $this->person->id, 'user_id' => $this->me->id, 'type' => 'mariage', 'title' => 'Mariage', 'event_date' => '1972-06-10']);
    }

    private function hiddenPerson(): Person
    {
        // Fiche d'un autre compte, hors répertoire familial : invisible.
        return Person::factory()->create(['user_id' => User::factory()->create()->id, 'in_family_directory' => false]);
    }

    public function test_les_moments_d_une_fiche_disent_ce_qui_y_est_deja(): void
    {
        $doc = Media::factory()->document()->create(['user_id' => $this->me->id]);
        $this->event->photos()->attach($doc->id, ['order' => 0]);
        $album = Album::factory()->create(['user_id' => $this->me->id]);
        $this->event->update(['album_id' => $album->id]);

        $moments = $this->actingAs($this->me)->getJson("/people/{$this->person->id}/moments?".http_build_query(['media_ids' => [$doc->id]]))
            ->assertOk()->assertJsonPath('person.name', 'Annick Test')->assertJsonPath('can_edit', true)->json('moments');
        $this->assertSame(['birth', 'mariage'], array_column($moments, 'kind'));
        $this->assertFalse($moments[0]['added']);
        $this->assertTrue($moments[1]['added']);
        $this->assertSame($album->id, $moments[1]['album']['id']);

        $moments = $this->actingAs($this->me)->getJson("/people/{$this->person->id}/moments?album_id={$album->id}")->json('moments');
        $this->assertTrue($moments[1]['added']);

        // Fiche invisible : 404.
        $this->actingAs($this->me)->getJson("/people/{$this->hiddenPerson()->id}/moments")->assertNotFound();
    }

    public function test_un_album_lie_que_le_compte_ne_voit_pas_reste_anonyme(): void
    {
        $foreign = Album::factory()->create(['user_id' => User::factory()->create()->id]);
        $this->event->update(['album_id' => $foreign->id]);

        $moment = $this->actingAs($this->me)->getJson("/people/{$this->person->id}/moments")->json('moments.1');
        $this->assertSame(['id' => null, 'name' => null], $moment['album']);
    }

    public function test_ranger_une_selection_dans_un_moment_ou_sur_la_naissance(): void
    {
        $doc = Media::factory()->document()->create(['user_id' => $this->me->id]);
        $photo = Media::factory()->photo()->create(['user_id' => $this->me->id]);
        $already = Media::factory()->photo()->create(['user_id' => $this->me->id]);
        $this->event->photos()->attach($already->id, ['order' => 0]);

        $this->actingAs($this->me)->postJson('/moments/media', ['media_ids' => [$doc->id, $photo->id, $already->id], 'life_event_id' => $this->event->id])
            ->assertOk()->assertJsonPath('message', 'Ajouté à « Mariage ».');
        $this->assertSame([$already->id, $doc->id, $photo->id], $this->event->photos()->orderBy('life_event_media.order')->pluck('media.id')->all());

        $this->actingAs($this->me)->postJson('/moments/media', ['media_ids' => [$doc->id], 'person_id' => $this->person->id, 'kind' => 'birth'])->assertOk();
        $this->assertSame([$doc->id], $this->person->eventMedia('birth')->pluck('media.id')->all());
    }

    public function test_ranger_une_selection_refuse_ce_qu_on_ne_voit_pas_ou_ne_peut_pas_modifier(): void
    {
        $mine = Media::factory()->photo()->create(['user_id' => $this->me->id]);
        $foreign = Media::factory()->photo()->create(['user_id' => User::factory()->create()->id]);

        // Un média invisible dans la sélection : rien n'est rangé.
        $this->actingAs($this->me)->postJson('/moments/media', ['media_ids' => [$mine->id, $foreign->id], 'life_event_id' => $this->event->id])->assertForbidden();
        $this->assertSame(0, $this->event->photos()->count());

        // Moment d'une fiche invisible : 404.
        $hiddenPerson = $this->hiddenPerson();
        $hidden = LifeEvent::create(['person_id' => $hiddenPerson->id, 'user_id' => $hiddenPerson->user_id, 'type' => 'moment', 'title' => 'Caché', 'event_date' => '2000-01-01']);
        $this->actingAs($this->me)->postJson('/moments/media', ['media_ids' => [$mine->id], 'life_event_id' => $hidden->id])->assertNotFound();

        // Tablette (mode grand-parent) : ne modifie pas la frise.
        $tablet = User::factory()->create(['simple_mode' => true]);
        $shared = Media::factory()->photo()->create(['user_id' => $tablet->id]);
        $this->actingAs($tablet)->postJson('/moments/media', ['media_ids' => [$shared->id], 'life_event_id' => $this->event->id])->assertForbidden();

        // Une vidéo n'entre pas dans la galerie d'un moment.
        $video = Media::factory()->video()->create(['user_id' => $this->me->id]);
        $this->actingAs($this->me)->postJson('/moments/media', ['media_ids' => [$video->id], 'life_event_id' => $this->event->id])->assertStatus(422);

        // Au-delà de 24 photos par moment : refusé.
        $many = Media::factory()->photo()->count(24)->create(['user_id' => $this->me->id]);
        $this->actingAs($this->me)->postJson('/moments/media', ['media_ids' => $many->pluck('id')->all(), 'life_event_id' => $this->event->id])->assertOk();
        $this->actingAs($this->me)->postJson('/moments/media', ['media_ids' => [$mine->id], 'life_event_id' => $this->event->id])->assertStatus(422);
    }

    public function test_rattacher_un_album_a_un_moment(): void
    {
        $album = Album::factory()->create(['user_id' => $this->me->id]);

        $this->actingAs($this->me)->putJson("/life-events/{$this->event->id}/album", ['album_id' => $album->id])->assertOk();
        $this->assertSame($album->id, $this->event->fresh()->album_id);

        // La page de l'album montre le moment (lien vers la frise).
        $this->withoutVite();
        $this->actingAs($this->me)->get("/albums/{$album->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('moments.0.id', $this->event->id)->where('moments.0.person.id', $this->person->id));
    }

    public function test_rattacher_un_album_respecte_les_droits(): void
    {
        $other = User::factory()->create();
        $foreignAlbum = Album::factory()->create(['user_id' => $other->id]);
        $mine = Album::factory()->create(['user_id' => $this->me->id]);

        // Album qu'on ne voit pas : 404, rien ne change.
        $this->actingAs($this->me)->putJson("/life-events/{$this->event->id}/album", ['album_id' => $foreignAlbum->id])->assertNotFound();
        $this->assertNull($this->event->fresh()->album_id);

        // Moment d'une fiche invisible : 404.
        $hiddenPerson = $this->hiddenPerson();
        $hidden = LifeEvent::create(['person_id' => $hiddenPerson->id, 'user_id' => $hiddenPerson->user_id, 'type' => 'moment', 'title' => 'Caché', 'event_date' => '2000-01-01']);
        $this->actingAs($this->me)->putJson("/life-events/{$hidden->id}/album", ['album_id' => $mine->id])->assertNotFound();

        // Tablette : 403.
        $tablet = User::factory()->create(['simple_mode' => true]);
        $tabletAlbum = Album::factory()->create(['user_id' => $tablet->id]);
        $this->actingAs($tablet)->putJson("/life-events/{$this->event->id}/album", ['album_id' => $tabletAlbum->id])->assertForbidden();

        // Un album déjà lié que le compte ne voit pas n'est pas remplacé.
        $this->event->update(['album_id' => $foreignAlbum->id]);
        $this->actingAs($this->me)->putJson("/life-events/{$this->event->id}/album", ['album_id' => $mine->id])->assertStatus(422);
        $this->assertSame($foreignAlbum->id, $this->event->fresh()->album_id);
    }

    public function test_modifier_un_moment_garde_l_album_que_l_editeur_ne_voit_pas(): void
    {
        $foreignAlbum = Album::factory()->create(['user_id' => User::factory()->create()->id]);
        $this->event->update(['album_id' => $foreignAlbum->id]);

        $this->actingAs($this->me)->putJson("/life-events/{$this->event->id}", ['type' => 'mariage', 'title' => 'Mariage à Metz', 'event_date' => '1972-06-10', 'album_id' => null])->assertOk();
        $this->assertSame($foreignAlbum->id, $this->event->fresh()->album_id);
    }

    public function test_onglet_documents_du_selecteur(): void
    {
        $tagged = Media::factory()->document()->create(['user_id' => $this->me->id, 'mime_type' => 'application/pdf', 'uploaded_at' => now()->subDays(5)]);
        $tagged->people()->attach($this->person->id);
        $noPreview = Media::factory()->document()->create(['user_id' => $this->me->id, 'mime_type' => 'application/pdf', 'original_name' => 'acte.pdf', 'uploaded_at' => now()]);
        $scan = Media::factory()->photo()->create(['user_id' => $this->me->id, 'is_document' => true, 'uploaded_at' => now()->subDay()]);
        MediaConversion::create(['media_id' => $scan->id, 'conversion_name' => 'small', 'file_path' => 'media/scan_small.jpg', 'width' => 300, 'height' => 400, 'size' => 1, 'mime_type' => 'image/jpeg']);
        Media::factory()->photo()->create(['user_id' => $this->me->id]); // une photo : pas dans l'onglet

        $data = $this->actingAs($this->me)->getJson("/media/pick?tab=documents&person_id={$this->person->id}")->assertOk()->json('data');
        // Ceux de la personne d'abord, puis les plus récents.
        $this->assertSame([$tagged->id, $noPreview->id, $scan->id], array_column($data, 'id'));
        $this->assertNull($data[1]['thumbnail_url']);
        $this->assertSame('acte', $data[1]['name']);
        $this->assertTrue($data[2]['is_document']);
        $this->assertNotNull($data[2]['thumbnail_url']);
    }

    public function test_la_frise_signale_les_documents(): void
    {
        $doc = Media::factory()->document()->create(['user_id' => $this->me->id]);
        $this->event->photos()->attach($doc->id, ['order' => 0]);

        $item = collect($this->actingAs($this->me)->getJson("/people/{$this->person->id}/timeline")->assertOk()->json())
            ->firstWhere('life_event_id', $this->event->id);
        $this->assertTrue($item['photos'][0]['is_document']);
        $this->assertNull($item['photos'][0]['medium_url']);
    }

    public function test_la_page_d_une_photo_lie_ses_moments_a_la_frise(): void
    {
        $photo = Media::factory()->photo()->create(['user_id' => $this->me->id]);
        $this->event->photos()->attach($photo->id, ['order' => 0]);

        $this->withoutVite();
        $this->actingAs($this->me)->get("/media/{$photo->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('moments.0.moment', $this->event->id));
    }
}
