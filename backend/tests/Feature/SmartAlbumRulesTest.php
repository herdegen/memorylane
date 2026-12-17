<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\AlbumAccess;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Services\SmartAlbumService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Albums intelligents : au moins un critère, aperçu, ajouts à la main
 * conservés, photos retirées pour de bon, sortie du mode intelligent,
 * confidentialité d'un album partagé, plusieurs personnes et période.
 */
class SmartAlbumRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Person $alice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->alice = Person::factory()->create(['user_id' => $this->owner->id, 'name' => 'Alice']);
    }

    private function photoOf(array $people = [], array $attributes = []): Media
    {
        $media = Media::factory()->photo()->create(['user_id' => $this->owner->id, ...$attributes]);
        foreach ($people as $person) {
            $media->people()->attach($person->id);
        }

        return $media;
    }

    private function smartAlbum(array $rules, array $attributes = []): Album
    {
        return Album::factory()->create([
            'user_id' => $this->owner->id,
            'is_smart' => true,
            'smart_rules' => $rules,
            ...$attributes,
        ]);
    }

    private function contentOf(Album $album): array
    {
        return DB::table('album_media')->where('album_id', $album->id)->pluck('media_id')->sort()->values()->all();
    }

    // ---- 1. Au moins un critère --------------------------------------------

    public function test_album_intelligent_sans_aucun_critere_est_refuse(): void
    {
        $this->photoOf();

        // Le formulaire envoie toutes les clés, vides (cas constaté en prod).
        $this->actingAs($this->owner)->post('/albums', [
            'name' => 'Tout',
            'is_smart' => true,
            'smart_rules' => ['person_id' => null, 'person_ids' => [], 'tag_id' => null, 'year' => null, 'type' => null],
        ])->assertSessionHasErrors('smart_rules');

        $this->assertSame(0, Album::count());
        $this->assertSame(0, DB::table('album_media')->count());
    }

    public function test_passer_un_album_en_intelligent_sans_critere_est_refuse(): void
    {
        $album = Album::factory()->create(['user_id' => $this->owner->id]);

        $this->actingAs($this->owner)->putJson("/albums/{$album->id}", [
            'name' => $album->name,
            'is_smart' => true,
            'smart_rules' => ['person_id' => null, 'tag_id' => null, 'year' => null, 'type' => null],
        ])->assertStatus(422)->assertJsonValidationErrors('smart_rules');

        $this->assertFalse($album->fresh()->is_smart);
    }

    public function test_le_recalcul_ne_fait_rien_sans_critere(): void
    {
        $this->photoOf();
        $album = $this->smartAlbum(['person_id' => null, 'tag_id' => null, 'year' => null, 'type' => null]);

        app(SmartAlbumService::class)->refresh($album);

        $this->assertSame([], $this->contentOf($album));
    }

    // ---- 2. Aperçu ------------------------------------------------------------

    public function test_apercu_du_nombre_de_medias(): void
    {
        $this->photoOf([$this->alice]);
        $this->photoOf([$this->alice]);
        $this->photoOf();

        $this->actingAs($this->owner)
            ->getJson('/albums/smart-preview?'.http_build_query(['smart_rules' => ['person_ids' => [$this->alice->id]]]))
            ->assertOk()
            ->assertJson(['count' => 2, 'audience' => 'private']);

        // Aucun critère : rien (et surtout pas toutes les photos).
        $this->actingAs($this->owner)->getJson('/albums/smart-preview')
            ->assertOk()->assertJson(['count' => 0]);
    }

    public function test_apercu_d_un_album_existant_tient_compte_des_retraits_et_ajouts(): void
    {
        [$a, $b] = [$this->photoOf([$this->alice]), $this->photoOf([$this->alice])];
        $manual = $this->photoOf();
        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);

        $this->actingAs($this->owner)->postJson("/albums/{$album->id}/media", ['media_ids' => [$manual->id]])->assertOk();
        $this->actingAs($this->owner)->deleteJson("/albums/{$album->id}/media", ['media_ids' => [$b->id]])->assertOk();

        $this->actingAs($this->owner)
            ->getJson('/albums/smart-preview?'.http_build_query(['album_id' => $album->id, 'smart_rules' => ['person_ids' => [$this->alice->id]]]))
            ->assertOk()
            ->assertJson(['count' => 2]); // $a (règles) + $manual, sans $b retirée

        // Pas l'aperçu de l'album d'un autre.
        $this->actingAs(User::factory()->create())
            ->getJson('/albums/smart-preview?'.http_build_query(['album_id' => $album->id, 'smart_rules' => ['type' => 'photo']]))
            ->assertForbidden();
    }

    // ---- 3. Ajouts à la main conservés -------------------------------------

    public function test_un_ajout_a_la_main_reste_au_recalcul(): void
    {
        $byRules = $this->photoOf([$this->alice]);
        $manual = $this->photoOf(); // ne correspond pas aux règles
        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);

        $this->actingAs($this->owner)->postJson("/albums/{$album->id}/media", ['media_ids' => [$manual->id]])->assertOk();
        $this->actingAs($this->owner)->get("/albums/{$album->id}")->assertOk(); // recalcul à l'affichage

        $this->assertEqualsCanonicalizing([$byRules->id, $manual->id], $this->contentOf($album));
        $this->assertDatabaseHas('album_media', ['album_id' => $album->id, 'media_id' => $byRules->id, 'added_by_rules' => true]);
        $this->assertDatabaseHas('album_media', ['album_id' => $album->id, 'media_id' => $manual->id, 'added_by_rules' => false]);

        // Les règles changent : la photo des anciennes règles s'en va, l'ajout à la main reste.
        $bob = Person::factory()->create(['user_id' => $this->owner->id]);
        $this->actingAs($this->owner)->putJson("/albums/{$album->id}", [
            'name' => $album->name,
            'is_smart' => true,
            'smart_rules' => ['person_ids' => [$bob->id]],
        ])->assertOk();

        $this->assertSame([$manual->id], $this->contentOf($album));
    }

    // ---- 4. Photo retirée pour de bon ------------------------------------------

    public function test_une_photo_retiree_ne_revient_pas_puis_peut_etre_remise(): void
    {
        $kept = $this->photoOf([$this->alice]);
        $removed = $this->photoOf([$this->alice]);
        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);

        $this->actingAs($this->owner)->deleteJson("/albums/{$album->id}/media", ['media_ids' => [$removed->id]])->assertOk();
        $this->actingAs($this->owner)->get("/albums/{$album->id}")->assertOk();
        $this->artisan('memorylane:refresh-smart-albums')->assertSuccessful();

        $this->assertSame([$kept->id], $this->contentOf($album));
        $this->assertDatabaseHas('album_smart_exclusions', ['album_id' => $album->id, 'media_id' => $removed->id]);

        // Ré-ajout à la main : l'exclusion tombe, la photo reste.
        $this->actingAs($this->owner)->postJson("/albums/{$album->id}/media", ['media_ids' => [$removed->id]])->assertOk();
        app(SmartAlbumService::class)->refresh($album->fresh());

        $this->assertEqualsCanonicalizing([$kept->id, $removed->id], $this->contentOf($album));
        $this->assertDatabaseMissing('album_smart_exclusions', ['album_id' => $album->id, 'media_id' => $removed->id]);
    }

    public function test_laisser_revenir_les_photos_retirees(): void
    {
        $photo = $this->photoOf([$this->alice]);
        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);
        $this->actingAs($this->owner)->deleteJson("/albums/{$album->id}/media", ['media_ids' => [$photo->id]])->assertOk();
        $this->assertSame([], $this->contentOf($album));

        $this->actingAs(User::factory()->create())->deleteJson("/albums/{$album->id}/smart-exclusions")->assertForbidden();
        $this->actingAs($this->owner)->deleteJson("/albums/{$album->id}/smart-exclusions")
            ->assertOk()->assertJson(['count' => 1]);

        $this->assertSame([$photo->id], $this->contentOf($album));
    }

    // ---- 5. Sortie du mode intelligent ---------------------------------------

    public function test_desactiver_en_retirant_les_photos_ajoutees_automatiquement(): void
    {
        $auto = $this->photoOf([$this->alice]);
        $manual = $this->photoOf();
        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);
        $this->actingAs($this->owner)->postJson("/albums/{$album->id}/media", ['media_ids' => [$manual->id]])->assertOk();

        $this->actingAs($this->owner)->putJson("/albums/{$album->id}", [
            'name' => $album->name,
            'is_smart' => false,
            'smart_rules' => ['person_id' => null, 'tag_id' => null, 'year' => null, 'type' => null],
            'smart_removal' => 'remove',
        ])->assertOk();

        $album->refresh();
        $this->assertFalse($album->is_smart);
        $this->assertNull($album->smart_rules);
        $this->assertSame([$manual->id], $this->contentOf($album));
        $this->assertNotSame($auto->id, $album->cover_media_id);
    }

    public function test_desactiver_en_gardant_les_photos_par_defaut(): void
    {
        $auto = $this->photoOf([$this->alice]);
        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);

        $this->actingAs($this->owner)->putJson("/albums/{$album->id}", [
            'name' => $album->name,
            'is_smart' => false,
        ])->assertOk();

        $this->assertSame([$auto->id], $this->contentOf($album));
        // Devenue une photo ordinaire : un futur passage en intelligent ne la retirera pas.
        $this->assertDatabaseHas('album_media', ['album_id' => $album->id, 'media_id' => $auto->id, 'added_by_rules' => false]);
    }

    // ---- 6. Confidentialité d'un album partagé ---------------------------

    public function test_album_partage_avec_un_cercle_ne_prend_pas_une_photo_privee(): void
    {
        $cousin = User::factory()->create();
        $family = Household::factory()->create();
        $family->members()->attach([$this->owner->id, $cousin->id]);

        $shared = $this->photoOf([$this->alice]);
        $private = $this->photoOf([$this->alice]);
        $family->media()->attach($shared->id, ['added_by' => $this->owner->id]);

        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        $album->households()->attach($family->id, ['granted_by' => $this->owner->id]);

        app(SmartAlbumService::class)->refresh($album);
        $this->assertSame([$shared->id], $this->contentOf($album));

        // Le cousin ne voit pas la photo privée par l'album.
        $this->actingAs($cousin)->get("/media/{$private->id}")->assertForbidden();

        // Ne plus partager la photo avec le cercle la fait sortir de l'album.
        $family->media()->detach($shared->id);
        app(SmartAlbumService::class)->refresh($album);
        $this->assertSame([], $this->contentOf($album));
    }

    public function test_album_partage_avec_deux_cercles_exige_les_deux(): void
    {
        $family = Household::factory()->create();
        $friends = Household::factory()->friends()->create();
        $family->members()->attach($this->owner->id);
        $friends->members()->attach($this->owner->id);

        $both = $this->photoOf([$this->alice]);
        $familyOnly = $this->photoOf([$this->alice]);
        $family->media()->attach([$both->id, $familyOnly->id], ['added_by' => $this->owner->id]);
        $friends->media()->attach($both->id, ['added_by' => $this->owner->id]);

        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        $album->households()->attach([$family->id, $friends->id], ['granted_by' => $this->owner->id]);
        app(SmartAlbumService::class)->refresh($album);

        $this->assertSame([$both->id], $this->contentOf($album));
    }

    public function test_album_partage_avec_un_compte_ne_prend_que_ce_qu_il_voit_deja(): void
    {
        $guest = User::factory()->create();
        $circle = Household::factory()->create();
        $circle->members()->attach([$this->owner->id, $guest->id]);

        $seen = $this->photoOf([$this->alice]);
        $private = $this->photoOf([$this->alice]);
        $circle->media()->attach($seen->id, ['added_by' => $this->owner->id]);

        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        AlbumAccess::create(['album_id' => $album->id, 'user_id' => $guest->id, 'granted_by' => $this->owner->id]);
        app(SmartAlbumService::class)->refresh($album);

        $this->assertSame([$seen->id], $this->contentOf($album));
    }

    public function test_album_partage_par_lien_ne_prend_plus_de_nouvelle_photo(): void
    {
        $before = $this->photoOf([$this->alice]);
        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);
        $album->generateShareToken();

        $after = $this->photoOf([$this->alice]);
        app(SmartAlbumService::class)->refresh($album->fresh());

        $this->assertSame([$before->id], $this->contentOf($album));
        $this->assertNotContains($after->id, $this->contentOf($album));

        $this->actingAs($this->owner)
            ->getJson('/albums/smart-preview?'.http_build_query(['album_id' => $album->id, 'smart_rules' => ['person_ids' => [$this->alice->id]]]))
            ->assertJson(['count' => 1, 'audience' => 'frozen']);
    }

    public function test_album_prive_prend_toutes_les_photos_du_proprietaire(): void
    {
        $family = Household::factory()->create();
        $family->members()->attach($this->owner->id);
        $shared = $this->photoOf([$this->alice]);
        $private = $this->photoOf([$this->alice]);
        $family->media()->attach($shared->id, ['added_by' => $this->owner->id]);
        // La photo d'un autre ne vient jamais, même s'il montre la même personne.
        Media::factory()->photo()->create(['user_id' => User::factory()->create()->id])->people()->attach($this->alice->id);

        $album = $this->smartAlbum(['person_ids' => [$this->alice->id]]);
        app(SmartAlbumService::class)->refresh($album);

        $this->assertEqualsCanonicalizing([$shared->id, $private->id], $this->contentOf($album));
    }

    // ---- 7. Plusieurs personnes, période --------------------------------------

    public function test_plusieurs_personnes_ensemble_sur_la_photo(): void
    {
        $bob = Person::factory()->create(['user_id' => $this->owner->id, 'name' => 'Bob']);
        $together = $this->photoOf([$this->alice, $bob]);
        $this->photoOf([$this->alice]);
        $this->photoOf([$bob]);

        $this->actingAs($this->owner)->post('/albums', [
            'name' => 'Alice et Bob',
            'is_smart' => true,
            'smart_rules' => ['person_ids' => [$this->alice->id, $bob->id]],
        ])->assertRedirect();

        $album = Album::where('name', 'Alice et Bob')->firstOrFail();
        $this->assertSame(['person_ids' => [$this->alice->id, $bob->id]], $album->smart_rules);
        $this->assertSame([$together->id], $this->contentOf($album));
    }

    public function test_ancienne_regle_une_personne_reste_comprise(): void
    {
        $photo = $this->photoOf([$this->alice]);
        $this->photoOf();
        $album = $this->smartAlbum(['person_id' => $this->alice->id, 'tag_id' => null, 'year' => null, 'type' => null]);

        app(SmartAlbumService::class)->refresh($album);

        $this->assertSame([$photo->id], $this->contentOf($album));
    }

    public function test_periode_de_debut_et_de_fin(): void
    {
        $this->photoOf([], ['taken_at' => '2009-12-31 12:00:00']);
        $start = $this->photoOf([], ['taken_at' => '2010-01-01 12:00:00']);
        $end = $this->photoOf([], ['taken_at' => '2015-06-01 12:00:00']);
        $this->photoOf([], ['taken_at' => '2016-01-01 12:00:00']);

        $this->actingAs($this->owner)->post('/albums', [
            'name' => 'Années 2010',
            'is_smart' => true,
            'smart_rules' => ['year_from' => 2010, 'year_to' => 2015],
        ])->assertRedirect();

        $album = Album::where('name', 'Années 2010')->firstOrFail();
        $this->assertEqualsCanonicalizing([$start->id, $end->id], $this->contentOf($album));

        // Depuis une année seulement.
        $since = $this->smartAlbum(['year_from' => 2015]);
        app(SmartAlbumService::class)->refresh($since);
        $this->assertCount(2, $this->contentOf($since));
    }

    public function test_une_periode_a_l_envers_est_refusee(): void
    {
        $this->actingAs($this->owner)->post('/albums', [
            'name' => 'Envers',
            'is_smart' => true,
            'smart_rules' => ['year_from' => 2015, 'year_to' => 2010],
        ])->assertSessionHasErrors('smart_rules.year_to');
    }
}
