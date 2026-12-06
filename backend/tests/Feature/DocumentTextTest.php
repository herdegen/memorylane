<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Media;
use App\Models\MediaChange;
use App\Models\MediaTextNote;
use App\Models\User;
use App\Services\DocumentText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Liseuse des documents : texte découpé en pages et langues, tout membre qui
 * voit le document corrige un paragraphe (versions gardées et rétablissables),
 * signale un doute, marque un texte lu automatiquement comme relu.
 */
class DocumentTextTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = "Chronique de la famille.\n\nPage 01\n\nTagebuchblätter aus den Jahren.\n\nIm Jenner war es warm.\n\nTraduction\n\nFeuillets de journal.\n\nEn janvier il faisait chaud.\n\nPage 02\n\nAnfangs Mai war es schön.\n\nTraduction\n\nDébut mai il faisait beau.";

    private User $owner;

    private User $member;

    private Media $media;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->media = Media::factory()->create([
            'user_id' => $this->owner->id,
            'is_document' => true,
            'transcription' => self::TEXT,
            'transcription_source' => 'manual',
        ]);
        $household = Household::factory()->create(['created_by' => $this->owner->id]);
        $household->members()->attach([$this->owner->id, $this->member->id]);
        $household->media()->attach($this->media->id, ['added_by' => $this->owner->id]);
    }

    public function test_le_texte_est_decoupe_en_pages_et_en_langues(): void
    {
        $parsed = DocumentText::parse(self::TEXT);

        $this->assertSame([1, 2], $parsed['pages']);
        $this->assertTrue($parsed['bilingual']);
        $this->assertSame(
            [[null, 'original'], [1, 'original'], [1, 'original'], [1, 'translation'], [1, 'translation'], [2, 'original'], [2, 'translation']],
            array_map(fn ($p) => [$p['page'], $p['lang']], $parsed['paragraphs']),
        );
        $this->assertSame('Im Jenner war es warm.', $parsed['paragraphs'][2]['text']);
    }

    public function test_marqueurs_en_debut_de_ligne(): void
    {
        $parsed = DocumentText::parse("Page 6 – Saarbrücken, den 24. März 1868.\n\nTraduction : Sarrebruck, le 24 mars 1868.");

        $this->assertSame([6], $parsed['pages']);
        $this->assertSame(['Saarbrücken, den 24. März 1868.', 'Sarrebruck, le 24 mars 1868.'], array_column($parsed['paragraphs'], 'text'));
        $this->assertSame(['original', 'translation'], array_column($parsed['paragraphs'], 'lang'));

        // Un texte sans repère : un seul bloc, sans page.
        $plain = DocumentText::parse("Une lettre.\n\nSigné : Marie");
        $this->assertSame([], $plain['pages']);
        $this->assertFalse($plain['bilingual']);
        $this->assertCount(2, $plain['paragraphs']);
    }

    public function test_un_membre_corrige_un_paragraphe_sans_toucher_au_reste(): void
    {
        $this->actingAs($this->member)
            ->putJson("/media/{$this->media->id}/text/paragraphs/4", [
                'before' => 'En janvier il faisait chaud.',
                'after' => "En janvier il faisait doux.\n\n\n(mot « warm »)",
            ])
            ->assertOk()
            ->assertJsonPath('paragraph.text', "En janvier il faisait doux.\n(mot « warm »)")
            ->assertJsonPath('change.by', strtok($this->member->name, ' '));

        $text = $this->media->fresh()->transcription;
        $this->assertSame(str_replace('En janvier il faisait chaud.', "En janvier il faisait doux.\n(mot « warm »)", self::TEXT), $text);
        $change = MediaChange::where('media_id', $this->media->id)->sole();
        $this->assertSame('text_edited', $change->action);
        $this->assertSame(['index' => 4, 'page' => 1, 'lang' => 'translation'], array_intersect_key($change->diff, array_flip(['index', 'page', 'lang'])));
    }

    public function test_conflit_si_le_paragraphe_a_change_entre_temps(): void
    {
        $this->actingAs($this->member)
            ->putJson("/media/{$this->media->id}/text/paragraphs/4", ['before' => 'Autre chose.', 'after' => 'Ma version.'])
            ->assertStatus(409)
            ->assertJsonPath('paragraph.text', 'En janvier il faisait chaud.');

        $this->assertSame(self::TEXT, $this->media->fresh()->transcription);
    }

    public function test_une_saisie_ne_peut_pas_casser_le_decoupage(): void
    {
        $this->actingAs($this->member)
            ->putJson("/media/{$this->media->id}/text/paragraphs/4", ['before' => 'En janvier il faisait chaud.', 'after' => 'Page 12'])
            ->assertStatus(422);
        $this->actingAs($this->member)
            ->putJson("/media/{$this->media->id}/text/paragraphs/4", ['before' => 'En janvier il faisait chaud.', 'after' => '   '])
            ->assertStatus(422);
    }

    public function test_une_correction_s_annule_depuis_l_historique(): void
    {
        $this->actingAs($this->member)->putJson("/media/{$this->media->id}/text/paragraphs/2", [
            'before' => 'Im Jenner war es warm.', 'after' => 'Im Jänner war es warm.',
        ])->assertOk();
        $change = MediaChange::where('media_id', $this->media->id)->sole();

        $this->actingAs($this->owner)->postJson("/media/changes/{$change->id}/revert")->assertOk();
        $this->assertSame(self::TEXT, $this->media->fresh()->transcription);
    }

    public function test_un_inconnu_ne_corrige_ni_ne_signale(): void
    {
        $stranger = User::factory()->create();
        $this->actingAs($stranger)
            ->putJson("/media/{$this->media->id}/text/paragraphs/2", ['before' => 'Im Jenner war es warm.', 'after' => 'x'])
            ->assertForbidden();
        $this->actingAs($stranger)->postJson("/media/{$this->media->id}/text/notes", ['paragraph' => 2, 'kind' => 'misread'])->assertForbidden();
        $this->actingAs($stranger)->postJson("/media/{$this->media->id}/text/review", ['reviewed' => true])->assertForbidden();
    }

    public function test_signaler_un_doute_puis_le_lever(): void
    {
        $id = $this->actingAs($this->member)
            ->postJson("/media/{$this->media->id}/text/notes", ['paragraph' => 2, 'kind' => 'misread', 'body' => '« Jenner » ou « Jänner » ?'])
            ->assertCreated()
            ->assertJsonPath('note.excerpt', 'Im Jenner war es warm.')
            ->json('note.id');

        $this->actingAs($this->member)->postJson("/media/{$this->media->id}/text/notes", ['kind' => 'other'])->assertStatus(422);

        $this->actingAs($this->owner)->patchJson("/media/text-notes/{$id}", ['resolved' => true])
            ->assertOk()->assertJsonPath('note.resolved', true);
        $this->assertNotNull(MediaTextNote::find($id)->resolved_at);

        // Une correction du paragraphe met à jour l'extrait du doute.
        $this->actingAs($this->member)->putJson("/media/{$this->media->id}/text/paragraphs/2", [
            'before' => 'Im Jenner war es warm.', 'after' => 'Im Jänner war es warm.',
        ])->assertOk();
        $this->assertSame('Im Jänner war es warm.', MediaTextNote::find($id)->excerpt);

        // Suppression : l'auteur du doute, l'admin ou le propriétaire du document.
        $other = User::factory()->create();
        $this->actingAs($other)->deleteJson("/media/text-notes/{$id}")->assertForbidden();
        $this->actingAs($this->owner)->deleteJson("/media/text-notes/{$id}")->assertOk();
        $this->assertNull(MediaTextNote::find($id));
    }

    public function test_marquer_relu_et_le_garder_apres_une_correction(): void
    {
        $this->media->update(['transcription_source' => 'ocr']);
        $this->actingAs($this->member)->postJson("/media/{$this->media->id}/text/review", ['reviewed' => true])
            ->assertOk()->assertJsonPath('reviewed.by', strtok($this->member->name, ' '));

        $this->actingAs($this->owner)->putJson("/media/{$this->media->id}/text/paragraphs/2", [
            'before' => 'Im Jenner war es warm.', 'after' => 'Im Jänner war es warm.',
        ])->assertOk();

        $media = $this->media->fresh();
        $this->assertNotNull($media->text_reviewed_at);
        $this->assertSame($this->member->id, $media->text_reviewed_by);
    }

    public function test_la_page_du_document_porte_la_liseuse(): void
    {
        $this->actingAs($this->member)->putJson("/media/{$this->media->id}/text/paragraphs/2", [
            'before' => 'Im Jenner war es warm.', 'after' => 'Im Jänner war es warm.',
        ])->assertOk();

        $this->withoutVite()->actingAs($this->member)->get("/media/{$this->media->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('reader.pages', [1, 2])
                ->where('reader.bilingual', true)
                ->where('reader.paragraphs.2.text', 'Im Jänner war es warm.')
                ->where('reader.versions.2.0.before', 'Im Jenner war es warm.')
                ->where('stories', []));
    }
}
