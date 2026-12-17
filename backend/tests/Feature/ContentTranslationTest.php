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
        $person = Person::factory()->create(['user_id' => $user->id, 'notes' => "Née à Forbach.\n\nCommerçante."]);

        $this->actingAs($user)->getJson("/people/{$person->id}/translation?locale=de")
            ->assertOk()->assertJsonPath('texts', ['Née à Forbach.' => '[DE] Née à Forbach.', 'Commerçante.' => '[DE] Commerçante.']);
        $this->actingAs($user)->getJson("/people/{$person->id}/translation?locale=de")->assertOk();

        Http::assertSentCount(1);
        $this->assertSame(2, ContentTranslation::count());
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
        $story->people()->updateExistingPivot($person->id, ['role' => 'le fondateur']);

        $texts = $this->actingAs($user)->getJson("/stories/{$story->id}/translation?locale=de")->assertOk()->json('texts');

        foreach (['Le magasin', 'Cent dix ans.', 'Une date', 'Un lieu', 'Grambois', 'Le village.', 'Une citation', 'Ginette', 'Qui était là ?', 'le fondateur'] as $t) {
            $this->assertSame('[DE] '.$t, $texts[$t] ?? null, $t);
        }
    }

    public function test_reserve_a_qui_voit_le_contenu_et_sans_cle_seulement_le_deja_traduit(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $media = Media::factory()->create(['user_id' => $owner->id, 'title' => 'Privée']);

        $this->actingAs($stranger)->getJson("/media/{$media->id}/translation?locale=de")->assertForbidden();
        $this->actingAs($owner)->getJson("/media/{$media->id}/translation?locale=xx")->assertUnprocessable();

        config(['services.deepl.key' => null]);
        $this->actingAs($owner)->getJson("/media/{$media->id}/translation?locale=de")
            ->assertOk()->assertJsonPath('texts.Privée', 'Privée');
        ContentTranslation::create(['source_hash' => hash('sha256', 'Privée'), 'target_locale' => 'de', 'text' => 'Privat']);
        $this->actingAs($owner)->getJson("/media/{$media->id}/translation?locale=de")
            ->assertOk()->assertJsonPath('texts.Privée', 'Privat');
        Http::assertNothingSent();
    }

    public function test_une_histoire_enregistree_est_traduite_dans_toutes_les_langues_et_seuls_les_passages_modifies_repartent(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $story = Story::create(['user_id' => $user->id, 'title' => 'Le magasin de la famille', 'kind' => 'memory', 'summary' => 'Cent dix ans.']);
        $story->chapters()->create(['position' => 0, 'title' => 'Grambois', 'blocks' => [['type' => 'text', 'text' => 'Le village.']]]);

        \App\Jobs\TranslateStory::dispatchSync($story->id);
        // en, es, de (pas le français, langue de l'histoire) : 4 textes chacune.
        $this->assertSame(12, ContentTranslation::count());

        $story->chapters()->first()->update(['blocks' => [['type' => 'text', 'text' => 'Le village, en Provence.']]]);
        \App\Jobs\TranslateStory::dispatchSync($story->id);
        $this->assertSame(15, ContentTranslation::count());
        $last = collect(Http::recorded())->last()[0];
        $this->assertSame(['Le village, en Provence.'], $last['text']);
    }

    public function test_sans_cle_une_histoire_montre_ce_qui_est_deja_traduit(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $person = Person::factory()->create(['user_id' => $user->id]);
        $story = Story::create(['user_id' => $user->id, 'title' => 'Le magasin', 'kind' => 'memory', 'published_at' => now()]);
        $story->people()->attach($person->id, ['is_main' => true, 'position' => 0]);
        ContentTranslation::create(['source_hash' => hash('sha256', 'Le magasin'), 'target_locale' => 'de', 'text' => 'Das Geschäft']);

        config(['services.deepl.key' => null]);
        $this->actingAs($user)->getJson("/stories/{$story->id}/translation?locale=de")
            ->assertOk()->assertJsonPath('texts.Le magasin', 'Das Geschäft');
        Http::assertNothingSent();
    }

    public function test_la_langue_d_un_texte_est_reconnue(): void
    {
        $this->assertSame('fr', \App\Support\TextLanguage::detect('Il est né dans le village de Valff, avec sa sœur.'));
        $this->assertSame('de', \App\Support\TextLanguage::detect('Er wurde in dem Dorf geboren und ist mit der Familie nach Mannheim gezogen.'));
        $this->assertSame('en', \App\Support\TextLanguage::detect('He was born in the village and moved with his family to London.'));
        $this->assertSame('es', \App\Support\TextLanguage::detect('Nació en el pueblo y se fue con su familia a Madrid por el trabajo.'));
        $this->assertNull(\App\Support\TextLanguage::detect('Valff'));
    }

    public function test_les_moments_et_albums_ne_rendent_que_les_traductions_deja_faites(): void
    {
        $user = User::factory()->create();
        ContentTranslation::create(['source_hash' => hash('sha256', 'Mariage à Forbach'), 'target_locale' => 'de', 'text' => 'Hochzeit in Forbach']);

        $this->actingAs($user)->postJson('/translations/lookup', ['locale' => 'de', 'texts' => ['Mariage à Forbach', 'Vacances', null]])
            ->assertOk()->assertJsonPath('texts', ['Mariage à Forbach' => 'Hochzeit in Forbach', 'Vacances' => 'Vacances']);
        // Jamais DeepL ici, même avec une clé.
        Http::assertNothingSent();
        $this->app['auth']->forgetGuards();
        $this->postJson('/translations/lookup', ['locale' => 'de', 'texts' => ['x']])->assertUnauthorized();
    }
}
