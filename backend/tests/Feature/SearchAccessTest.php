<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\Story;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** La recherche trouve ce que l'on peut VOIR, pas seulement ce que l'on a envoyé. */
class SearchAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $member;

    private Household $family;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->family = Household::create(['name' => 'Famille', 'kind' => Household::KIND_FAMILY, 'invite_policy' => 'everyone', 'created_by' => $this->owner->id]);
        $this->family->addMember($this->owner, $this->owner);
        $this->family->addMember($this->member, $this->owner);
    }

    public function test_albums_et_photos_partages_avec_le_cercle(): void
    {
        $shared = Album::factory()->create(['user_id' => $this->owner->id, 'name' => 'Mariage de Reine']);
        $shared->households()->attach($this->family->id);
        $photo = Media::factory()->photo()->create(['user_id' => $this->owner->id, 'title' => 'Mariage à la mairie']);
        $shared->media()->attach($photo->id);
        Album::factory()->create(['user_id' => $this->owner->id, 'name' => 'Mariage privé']);
        Media::factory()->photo()->create(['user_id' => $this->owner->id, 'title' => 'Mariage secret']);

        $this->actingAs($this->member)->getJson('/search?q=mariage')->assertOk()
            ->assertJsonCount(1, 'albums')->assertJsonPath('albums.0.id', $shared->id)
            ->assertJsonCount(1, 'media')->assertJsonPath('media.0.id', $photo->id);
    }

    public function test_histoires_publiees_mais_pas_les_brouillons_des_autres(): void
    {
        $mk = fn (string $title, $published) => Story::create(['user_id' => $this->owner->id, 'household_id' => $this->family->id, 'title' => $title, 'kind' => 'memory', 'published_at' => $published]);
        $story = $mk('Le magasin de Reine', now());
        $draft = $mk('Le magasin, brouillon', null);

        $this->actingAs($this->member)->getJson('/search?q=magasin')->assertOk()
            ->assertJsonCount(1, 'stories')->assertJsonPath('stories.0.id', $story->id);
        $this->actingAs($this->owner)->getJson('/search?q=magasin')->assertOk()->assertJsonCount(2, 'stories');
        $this->assertNotNull($draft->id);
    }

    public function test_un_tag_n_est_propose_que_s_il_mene_a_des_photos(): void
    {
        $tag = Tag::create(['name' => 'Vacances', 'color' => '#0D9488']);
        Media::factory()->photo()->create(['user_id' => $this->owner->id])->tags()->attach($tag->id);

        $this->actingAs($this->owner)->getJson('/search?q=vacances')->assertOk()->assertJsonCount(1, 'tags');
        $this->actingAs($this->member)->getJson('/search?q=vacances')->assertOk()->assertJsonCount(0, 'tags');
    }

    public function test_les_annees_distinguent_les_homonymes(): void
    {
        Person::factory()->create(['user_id' => $this->owner->id, 'name' => 'Marie Melin', 'birth_date' => '1902-05-01', 'death_date' => '1980-01-02']);

        $this->actingAs($this->owner)->getJson('/search?q=melin')->assertOk()
            ->assertJsonPath('people.0.years', '1902 – 1980');
    }

    public function test_index_histoires_et_filtres_du_moteur(): void
    {
        $story = Story::create(['user_id' => $this->owner->id, 'title' => 'Titre', 'kind' => 'memory']);
        $story->people()->attach(Person::factory()->create(['name' => 'Gaspard KIEFFER'])->id, ['is_main' => true]);
        $story->chapters()->create(['position' => 0, 'title' => 'Un', 'blocks' => [['type' => 'text', 'text' => 'Le bagne de Guyane']]]);

        config(['scout.driver' => 'meilisearch']);
        $doc = $story->toSearchableArray();
        $this->assertContains('Gaspard KIEFFER', $doc['people']);
        $this->assertStringContainsString('Guyane', $doc['text']);
        foreach (['albums', 'media', 'stories', 'tags'] as $index) {
            $this->assertContains('id', config("scout.meilisearch.index-settings.$index.filterableAttributes"));
        }
    }

    /** « metz » : ce qui s'appelle Metz ou s'y trouve d'abord ; les simples mentions à part, avec le passage. */
    public function test_mentions_a_part_et_albums_situes_dans_le_lieu(): void
    {
        $metzger = Person::factory()->create(['user_id' => $this->owner->id, 'name' => 'Berta METZGER', 'first_name' => 'Berta', 'last_name' => 'METZGER']);
        $roger = Person::factory()->create(['user_id' => $this->owner->id, 'name' => 'Roger KORMANN', 'first_name' => 'Roger', 'last_name' => 'KORMANN', 'notes' => 'Décédé à Metz le 11 janvier 1981.']);
        $noel = Album::factory()->create(['user_id' => $this->owner->id, 'name' => 'Noël 1996']);
        $photo = Media::factory()->photo()->create(['user_id' => $this->owner->id]);
        $photo->metadata()->create(['latitude' => 49.1, 'longitude' => 6.15]);
        $noel->media()->attach($photo->id);
        $shop = Album::factory()->create(['user_id' => $this->owner->id, 'name' => 'Le magasin', 'description' => 'Un magasin à Forbach, livré depuis Metz.']);
        $this->mock(\App\Services\GeocodeService::class, function ($mock) {
            $mock->shouldReceive('cachedPlaceName')->andReturn('Montigny-lès-Metz, France');
        });

        $json = $this->actingAs($this->owner)->getJson('/search?q=metz')->assertOk()->json();
        $this->assertSame([$metzger->id], array_column($json['people'], 'id'));
        $this->assertSame([$noel->id], array_column($json['albums'], 'id'));
        $this->assertSame('Montigny-lès-Metz', $json['places'][0]['names']);
        $this->assertSame(1, $json['places'][0]['count']);
        $this->assertEqualsCanonicalizing(["/people/{$roger->id}", "/albums/{$shop->id}"], array_column($json['mentions'], 'url'));
        $this->assertStringContainsString('Décédé à Metz', $json['mentions'][0]['excerpt']);
    }
}
