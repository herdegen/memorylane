<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Une femme se cherche aussi par son nom de jeune fille (« Marie Hofe »). */
class MaidenNameSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_nom_de_naissance_est_indexe(): void
    {
        $marie = Person::factory()->create(['first_name' => 'Marie', 'last_name' => 'CHRIST', 'maiden_name' => 'HOFE']);
        $this->assertSame('Marie HOFE', $marie->birthName());
        $this->assertNull(Person::factory()->create(['first_name' => 'Paul', 'maiden_name' => null])->birthName());

        config(['scout.driver' => 'meilisearch']);
        $doc = $marie->toSearchableArray();
        $this->assertSame('Marie HOFE', $doc['birth_name']);
        $this->assertSame('HOFE', $doc['maiden_name']);
        $this->assertContains('birth_name', config('scout.meilisearch.index-settings.people.searchableAttributes'));
    }

    public function test_le_nom_de_jeune_fille_compte_dans_le_classement(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        // « Hofe » : la femme née Hofe passe avant un homonyme approchant.
        $marie = Person::factory()->create(['user_id' => $user->id, 'first_name' => 'Marie', 'last_name' => 'CHRIST', 'maiden_name' => 'Hofe']);
        Person::factory()->create(['user_id' => $user->id, 'first_name' => 'Hofer', 'last_name' => 'Hoferbach', 'name' => 'Hofer Hoferbach']);

        $this->actingAs($user)->getJson('/search?q=Hofe')->assertOk()
            ->assertJsonPath('people.0.id', $marie->id);
    }
}
