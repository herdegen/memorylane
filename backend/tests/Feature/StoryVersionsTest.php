<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Person;
use App\Models\Story;
use App\Models\StoryVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Histoires à plusieurs sans rien perdre : une version par enregistrement,
 * version d'origine gardée pour les histoires d'avant, retour à une version,
 * co-auteurs choisis par l'auteur.
 */
class StoryVersionsTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;   // autrice
    private User $bob;     // même famille
    private User $carol;   // autre famille
    private Person $gaspard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->alice = User::factory()->create(['name' => 'Alice']);
        $this->bob = User::factory()->create(['name' => 'Bob']);
        $this->carol = User::factory()->create(['name' => 'Carole']);
        $family = Household::factory()->create(['created_by' => $this->alice->id]);
        $family->members()->attach([$this->alice->id, $this->bob->id]);
        Household::factory()->create(['created_by' => $this->carol->id])->members()->attach($this->carol->id);
        $this->gaspard = Person::factory()->create(['user_id' => $this->alice->id, 'name' => 'Gaspard KIEFFER']);
        $family->people()->syncWithoutDetaching([$this->gaspard->id]);
    }

    private function payload(string $title, string $text, array $extra = []): array
    {
        return array_merge([
            'title' => $title, 'summary' => null, 'kind' => 'documented', 'publish' => true,
            'people' => [['id' => $this->gaspard->id, 'is_main' => true, 'role' => null]],
            'chapters' => [['title' => 'Le procès', 'when_label' => '1890', 'blocks' => [['type' => 'text', 'text' => $text]]]],
            'questions' => [],
        ], $extra);
    }

    /** Histoire écrite avant l'historique (comme celles importées). */
    private function oldStory(): Story
    {
        $story = Story::create(['user_id' => $this->alice->id, 'title' => 'Avant', 'kind' => 'documented', 'published_at' => now()]);
        $story->people()->attach($this->gaspard->id, ['is_main' => true, 'position' => 0]);
        $story->chapters()->create(['position' => 0, 'title' => 'Le procès', 'blocks' => [['type' => 'text', 'text' => 'Texte d’origine.']]]);

        return $story;
    }

    public function test_la_version_d_origine_est_gardee_puis_chaque_enregistrement(): void
    {
        $story = $this->oldStory();
        $this->actingAs($this->alice)->put("/stories/{$story->id}", $this->payload('Après', 'Texte corrigé.'))->assertRedirect();

        $versions = $story->versions()->get();
        $this->assertCount(2, $versions);
        $this->assertSame('edit', $versions[0]->reason);
        $this->assertSame('Après', $versions[0]->snapshot['title']);
        $this->assertSame('initial', $versions[1]->reason);
        $this->assertSame('Texte d’origine.', $versions[1]->snapshot['chapters'][0]['blocks'][0]['text']);

        // Enregistrer sans rien changer : pas de nouvelle version.
        $this->actingAs($this->alice)->put("/stories/{$story->id}", $this->payload('Après', 'Texte corrigé.'));
        $this->assertSame(2, $story->versions()->count());

        $this->actingAs($this->alice)->get("/stories/{$story->id}/history")->assertOk()
            ->assertInertia(fn ($page) => $page->component('Stories/History', false)
                ->has('versions', 2)
                ->where('versions.0.current', true)
                ->where('versions.0.changes', ['Titre modifié', 'Chapitre modifié : Le procès'])
                ->where('versions.1.reason', 'initial'));
    }

    public function test_revenir_a_une_version_ne_perd_rien(): void
    {
        $story = $this->oldStory();
        $this->actingAs($this->alice)->put("/stories/{$story->id}", $this->payload('Après', 'Texte abîmé.'));
        $initial = $story->versions()->where('reason', 'initial')->sole();

        $this->actingAs($this->alice)->post("/stories/{$story->id}/versions/{$initial->id}/restore")->assertRedirect();

        $story->refresh()->load('chapters');
        $this->assertSame('Avant', $story->title);
        $this->assertSame('Texte d’origine.', $story->chapters[0]->blocks[0]['text']);
        $this->assertNotNull($story->published_at, 'la publication ne change pas');
        $versions = $story->versions()->get();
        $this->assertCount(3, $versions, 'la version abîmée reste dans l’historique');
        $this->assertSame('restore', $versions[0]->reason);
        $this->assertSame($initial->id, $versions[0]->restored_from_id);
        $this->assertSame('Texte abîmé.', $versions[1]->snapshot['chapters'][0]['blocks'][0]['text']);
    }

    public function test_co_auteur_choisi_par_l_autrice(): void
    {
        $story = $this->oldStory();
        $story->update(['published_at' => null]); // brouillon
        $this->actingAs($this->bob)->get("/stories/{$story->id}/edit")->assertForbidden();

        // Carole (autre famille) ne voit pas Gaspard : ignorée.
        $this->actingAs($this->alice)->put("/stories/{$story->id}", $this->payload('Avant', 'Texte d’origine.', [
            'publish' => false, 'editors' => [$this->bob->id, $this->carol->id],
        ]))->assertRedirect();
        $this->assertSame([$this->bob->id], $story->editors()->pluck('users.id')->all());

        // Bob voit le brouillon, le modifie ; sa version est signée.
        $this->actingAs($this->bob)->get("/stories/{$story->id}")->assertOk();
        $this->actingAs($this->bob)->get("/stories/{$story->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page->where('canManageEditors', false));
        $this->actingAs($this->bob)->put("/stories/{$story->id}", $this->payload('Avant', 'Ajout de Bob.', [
            'publish' => false, 'editors' => [],
        ]))->assertRedirect();
        $this->assertSame($this->bob->id, $story->versions()->first()->user_id);
        $this->assertSame([$this->bob->id], $story->editors()->pluck('users.id')->all(), 'un co-auteur ne change pas les co-auteurs');

        // Carole : ni historique ni restauration.
        $v = $story->versions()->first();
        $this->actingAs($this->carol)->get("/stories/{$story->id}/history")->assertForbidden();
        $this->actingAs($this->carol)->post("/stories/{$story->id}/versions/{$v->id}/restore")->assertForbidden();
    }

    public function test_une_version_d_une_autre_histoire_est_refusee(): void
    {
        $a = $this->oldStory();
        $b = $this->oldStory();
        $this->actingAs($this->alice)->put("/stories/{$b->id}", $this->payload('B', 'x'));
        $vb = StoryVersion::where('story_id', $b->id)->first();
        $this->actingAs($this->alice)->post("/stories/{$a->id}/versions/{$vb->id}/restore")->assertForbidden();
    }
}
