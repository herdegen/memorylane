<?php

namespace Tests\Feature;

use App\Models\ContentTranslation;
use App\Models\Media;
use App\Models\Person;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Traduction automatique des contenus de la famille (DeepL), à la demande et gardée. */
class ContentTranslationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.deepl.key' => 'cle-test:fx']);
        // Faux DeepL : « [DE] » devant chaque texte.
        Http::fake(['api-free.deepl.com/*' => fn (Request $r) => Http::response(['translations' => array_map(
            fn ($t) => ['detected_source_language' => 'FR', 'text' => '[DE] '.$t], $r->data()['text'],
        )])]);
    }

    public function test_les_notes_d_une_fiche_sont_traduites_une_seule_fois(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $person = Person::factory()->create(['user_id' => $user->id, 'notes' => 'Née à Forbach.']);

        $this->actingAs($user)->getJson("/people/{$person->id}/translation?locale=de")
            ->assertOk()->assertJsonPath('texts', ['Née à Forbach.' => '[DE] Née à Forbach.']);
        $this->actingAs($user)->getJson("/people/{$person->id}/translation?locale=de")->assertOk();

        Http::assertSentCount(1);
        $this->assertSame(1, ContentTranslation::count());
        Http::assertSent(fn (Request $r) => $r['target_lang'] === 'DE' && $r->hasHeader('Authorization', 'DeepL-Auth-Key cle-test:fx'));
    }

    public function test_une_histoire_est_traduite_bloc_par_bloc(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $person = Person::factory()->create(['user_id' => $user->id]);
        $story = Story::create(['user_id' => $user->id, 'title' => 'Le magasin', 'kind' => 'memory', 'summary' => 'Cent dix ans.', 'disagreements' => "- Une date\n- Un lieu", 'published_at' => now()]);
        $story->people()->attach($person->id, ['is_main' => true, 'position' => 0]);
        $story->chapters()->create(['position' => 0, 'title' => 'Grambois', 'blocks' => [['type' => 'text', 'text' => 'Le village.'], ['type' => 'quote', 'text' => 'Une citation', 'cite' => 'Ginette']]]);
        $story->questions()->create(['position' => 0, 'text' => 'Qui était là ?']);

        $texts = $this->actingAs($user)->getJson("/stories/{$story->id}/translation?locale=de")->assertOk()->json('texts');

        foreach (['Le magasin', 'Cent dix ans.', 'Une date', 'Un lieu', 'Grambois', 'Le village.', 'Une citation', 'Ginette', 'Qui était là ?'] as $t) {
            $this->assertSame('[DE] '.$t, $texts[$t] ?? null, $t);
        }
    }

    public function test_reserve_a_qui_voit_le_contenu_et_sans_cle_indisponible(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $media = Media::factory()->create(['user_id' => $owner->id, 'title' => 'Privée']);

        $this->actingAs($stranger)->getJson("/media/{$media->id}/translation?locale=de")->assertForbidden();
        $this->actingAs($owner)->getJson("/media/{$media->id}/translation?locale=xx")->assertUnprocessable();

        config(['services.deepl.key' => null]);
        $this->actingAs($owner)->getJson("/media/{$media->id}/translation?locale=de")->assertStatus(503);
        Http::assertNothingSent();
    }
}
