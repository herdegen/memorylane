<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use App\Services\GenealogyService;
use App\Support\PersonRanking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Une recherche de personne met le plus proche parent en tête dès que le texte correspond. */
class PersonRankingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Person $grandMother;

    protected function setUp(): void
    {
        parent::setUp();
        $person = fn (string $first, string $last, array $more = []) => Person::factory()->create([
            'first_name' => $first, 'last_name' => $last, 'name' => "$first $last", 'maiden_name' => null, ...$more,
        ]);

        // Les lointaines d'abord : l'ordre de création ne doit rien décider.
        $ancestor = $person('Marie Anne', 'KORMANN', ['birth_date' => '1800-01-01']);
        $person('Marie', 'NEU');
        $person('Marianne', 'DURAND');
        $grandFather = $person('René', 'KORMANN', ['mother_id' => $ancestor->id]);
        $this->grandMother = $person('Marie-Anne', 'KORMANN', ['maiden_name' => 'EISELE', 'birth_date' => '1931-01-22']);
        $mother = $person('Christine', 'HERDEGEN', ['mother_id' => $this->grandMother->id, 'father_id' => $grandFather->id]);
        $me = $person('Matthieu', 'HERDEGEN', ['mother_id' => $mother->id]);
        $this->user = User::factory()->create(['role' => 'admin', 'person_id' => $me->id]);
    }

    public function test_la_grand_mere_passe_devant_a_chaque_etape_de_la_frappe(): void
    {
        $closeness = app(GenealogyService::class)->closeness($this->user->person_id);
        foreach (['mar', 'marie', 'marie anne', 'Marie-Anne', 'marie anne kor', 'marie anne kormann', 'marie eisele'] as $q) {
            $first = PersonRanking::sort(Person::all(), $q, $closeness)->first();
            $this->assertSame($this->grandMother->id, $first->id, "« $q » donne {$first->name} ({$first->birth_date})");
        }
        // Le texte reste décisif : une proche ne double pas la seule vraie correspondance.
        $this->assertSame('Marie NEU', PersonRanking::sort(Person::all(), 'marie neu', $closeness)->first()->name);
    }

    public function test_la_recherche_generale_suit_la_proximite(): void
    {
        $this->actingAs($this->user)->getJson('/search?q=marie')->assertOk()
            ->assertJsonPath('people.0.id', $this->grandMother->id);
    }

    public function test_les_listes_des_selecteurs_portent_la_proximite(): void
    {
        $tree = collect($this->actingAs($this->user)->getJson(route('family-tree.data'))->assertOk()->json())->keyBy('id');
        $this->assertNotNull($tree[$this->grandMother->id]['data']['proximity']);
        $this->assertNull($tree->first(fn ($n) => $n['data']['name'] === 'Marie NEU')['data']['proximity']);

        $people = collect($this->getJson('/people')->assertOk()->json())->keyBy('id');
        $this->assertNotNull($people[$this->grandMother->id]['proximity']);
    }
}
