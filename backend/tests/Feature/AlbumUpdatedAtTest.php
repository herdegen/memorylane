<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * « Mis à jour le… » d'un album (albums.content_updated_at) : la plus récente
 * entre la modification de ses infos et l'ajout ou le retrait d'une photo,
 * quel que soit le chemin (déclencheurs sur album_media).
 */
class AlbumUpdatedAtTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Album $album;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->album = Album::factory()->create(['user_id' => $this->owner->id]);
    }

    /** Recule la date pour voir si l'opération suivante l'avance. */
    private function backdate(): void
    {
        DB::table('albums')->where('id', $this->album->id)->update(['content_updated_at' => '2020-01-01 00:00:00']);
    }

    private function contentUpdatedAt(): ?Carbon
    {
        return $this->album->fresh()->content_updated_at;
    }

    public function test_nouvelles_photos_depuis_ma_derniere_visite(): void
    {
        $reader = User::factory()->create();
        $this->album->accesses()->create(['user_id' => $reader->id]);
        $old = Media::factory()->photo()->create(['user_id' => $this->owner->id]);
        $this->album->media()->attach($old->id);
        $count = fn (User $u) => Album::newPhotosFor($u, [$this->album->id])[$this->album->id] ?? 0;

        $this->assertSame(0, $count($reader), 'jamais ouvert : rien à signaler');
        $this->withoutVite()->actingAs($reader)->get("/albums/{$this->album->id}")->assertOk();
        $this->actingAs($this->owner)->get("/albums/{$this->album->id}")->assertOk();

        $this->travel(1)->hours();
        $this->album->media()->attach(Media::factory()->photo()->create(['user_id' => $this->owner->id])->id);
        $this->assertSame(1, $count($reader));
        $this->assertSame(0, $count($this->owner), 'mes propres ajouts ne sont pas des nouveautés');

        $this->actingAs($reader)->get("/albums/{$this->album->id}")->assertOk();
        $this->assertSame(0, $count($reader));
    }

    public function test_un_album_cree_a_une_date_de_mise_a_jour(): void
    {
        $this->assertNotNull($this->contentUpdatedAt());
    }

    public function test_ajout_et_retrait_de_photo_par_n_importe_quel_chemin(): void
    {
        $media = Media::factory()->create(['user_id' => $this->owner->id]);

        $this->backdate();
        $this->actingAs($this->owner)->postJson("/albums/{$this->album->id}/media", ['media_ids' => [$media->id]])->assertOk();
        $this->assertTrue($this->contentUpdatedAt()->isAfter('2021-01-01'));

        $this->backdate();
        $this->actingAs($this->owner)->deleteJson("/albums/{$this->album->id}/media", ['media_ids' => [$media->id]])->assertOk();
        $this->assertTrue($this->contentUpdatedAt()->isAfter('2021-01-01'));

        // Écriture directe dans le pivot (imports, commandes) : captée aussi.
        $this->backdate();
        DB::table('album_media')->insert(['album_id' => $this->album->id, 'media_id' => $media->id, 'order' => 1]);
        $this->assertTrue($this->contentUpdatedAt()->isAfter('2021-01-01'));

        // Suppression définitive de la photo : elle quitte l'album.
        $this->backdate();
        $media->forceDelete();
        $this->assertTrue($this->contentUpdatedAt()->isAfter('2021-01-01'));
    }

    public function test_mettre_a_la_une_ne_compte_pas(): void
    {
        $media = Media::factory()->create(['user_id' => $this->owner->id]);
        $this->album->media()->attach($media->id);

        $this->backdate();
        DB::table('album_media')->where('album_id', $this->album->id)->update(['pin_order' => 1]);
        $this->album->update(['share_with_tagged' => true]);

        $this->assertSame('2020-01-01', $this->contentUpdatedAt()->toDateString());
    }

    public function test_modifier_les_infos_de_l_album(): void
    {
        $this->backdate();
        $this->actingAs($this->owner)->putJson("/albums/{$this->album->id}", ['name' => 'Noël 2026'])->assertOk();

        $this->assertTrue($this->contentUpdatedAt()->isAfter('2021-01-01'));
    }

    public function test_la_date_est_envoyee_a_la_liste_et_a_la_page(): void
    {
        $this->actingAs($this->owner)->getJson('/albums')
            ->assertOk()
            ->assertJsonPath('0.id', $this->album->id)
            ->assertJsonPath('0.content_updated_at', fn ($v) => is_string($v) && $v !== '');

        $this->actingAs($this->owner)->getJson("/albums/{$this->album->id}")
            ->assertOk()
            ->assertJsonPath('content_updated_at', fn ($v) => is_string($v) && $v !== '');
    }

    public function test_supprimer_definitivement_un_album_plein(): void
    {
        $this->album->media()->attach(Media::factory()->create(['user_id' => $this->owner->id])->id);

        $this->album->forceDelete();

        $this->assertDatabaseMissing('albums', ['id' => $this->album->id]);
        $this->assertSame(0, DB::table('album_media')->where('album_id', $this->album->id)->count());
    }
}
