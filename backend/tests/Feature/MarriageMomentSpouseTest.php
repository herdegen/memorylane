<?php

namespace Tests\Feature;

use App\Models\LifeEvent;
use App\Models\Person;
use App\Models\PersonRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Moment « Mariage » avec un conjoint : le couple entre dans l'arbre (union
 * datée et située) et la frise n'affiche qu'une carte.
 */
class MarriageMomentSpouseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([]),
            'www.wikidata.org/*' => Http::response(['entities' => []]),
            'commons.wikimedia.org/*' => Http::response([]),
            'fr.wikipedia.org/*' => Http::response([], 404),
        ]);
        config(['memorylane.nominatim_interval' => 0]);
    }

    public function test_le_mariage_cree_l_union_et_une_seule_carte(): void
    {
        $user = User::factory()->create();
        $georges = Person::factory()->create(['user_id' => $user->id, 'first_name' => 'Georges', 'last_name' => 'KIEFFER']);
        $madeleine = Person::factory()->create(['user_id' => $user->id, 'first_name' => 'Madeleine', 'last_name' => 'KUNTZLER']);

        $this->actingAs($user)->postJson("/people/{$georges->id}/events", [
            'type' => 'mariage', 'title' => 'Mariage avec Madeleine KUNTZLER',
            'event_date' => '1911-03-15', 'place' => 'Merten', 'spouse_id' => $madeleine->id,
        ])->assertCreated();

        $union = PersonRelationship::where('type', 'spouse')->sole();
        $this->assertEqualsCanonicalizing([$georges->id, $madeleine->id], [$union->person1_id, $union->person2_id]);
        $this->assertSame('1911-03-15', $union->start_date->format('Y-m-d'));
        $this->assertSame('Merten', $union->start_place);

        // Une seule carte de mariage sur la frise de Georges : le moment, avec le conjoint.
        $timeline = collect($this->actingAs($user)->getJson("/people/{$georges->id}/timeline")->json());
        $mariages = $timeline->filter(fn ($i) => in_array($i['kind'], ['mariage', 'marriage'], true))->values();
        $this->assertCount(1, $mariages);
        $this->assertSame('mariage', $mariages[0]['kind']);
        $this->assertSame($madeleine->id, $mariages[0]['related']['id']);

        // Madeleine voit la carte d'union automatique.
        $hers = collect($this->actingAs($user)->getJson("/people/{$madeleine->id}/timeline")->json());
        $this->assertSame(1, $hers->where('kind', 'marriage')->count());

        // Date corrigée sur le moment : l'union suit, toujours une seule carte.
        $event = LifeEvent::sole();
        $this->actingAs($user)->putJson("/life-events/{$event->id}", [
            'type' => 'mariage', 'title' => 'Mariage avec Madeleine KUNTZLER',
            'event_date' => '1911-03-16', 'place' => 'Merten', 'spouse_id' => $madeleine->id,
        ])->assertOk();
        $this->assertSame('1911-03-16', $union->fresh()->start_date->format('Y-m-d'));
        $timeline = collect($this->actingAs($user)->getJson("/people/{$georges->id}/timeline")->json());
        $this->assertCount(1, $timeline->filter(fn ($i) => in_array($i['kind'], ['mariage', 'marriage'], true)));
    }

    public function test_une_union_existante_garde_sa_date(): void
    {
        $user = User::factory()->create();
        $a = Person::factory()->create(['user_id' => $user->id]);
        $b = Person::factory()->create(['user_id' => $user->id]);
        PersonRelationship::create(['person1_id' => $a->id, 'person2_id' => $b->id, 'type' => 'spouse', 'start_date' => '1950-06-01', 'start_place' => 'Metz']);

        $this->actingAs($user)->postJson("/people/{$a->id}/events", [
            'type' => 'mariage', 'title' => 'Mariage religieux… ou noces', 'event_date' => '1950-06-03', 'spouse_id' => $b->id,
        ])->assertCreated();

        $union = PersonRelationship::sole();
        $this->assertSame('1950-06-01', $union->start_date->format('Y-m-d'));
        $this->assertSame('Metz', $union->start_place);
    }

    public function test_pas_son_propre_conjoint_ni_hors_mariage(): void
    {
        $user = User::factory()->create();
        $a = Person::factory()->create(['user_id' => $user->id]);
        $b = Person::factory()->create(['user_id' => $user->id]);

        $this->actingAs($user)->postJson("/people/{$a->id}/events", [
            'type' => 'mariage', 'title' => 'x', 'event_date' => '2000-01-01', 'spouse_id' => $a->id,
        ])->assertStatus(422);

        // Un autre type de moment ignore le conjoint.
        $this->actingAs($user)->postJson("/people/{$a->id}/events", [
            'type' => 'voyage', 'title' => 'x', 'event_date' => '2000-01-01', 'spouse_id' => $b->id,
        ])->assertCreated();
        $this->assertSame(0, PersonRelationship::count());
    }
}
