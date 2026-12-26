<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Arbre au téléphone : une personne au centre, sa famille autour, ses ancêtres par génération. */
class TreeFamilyTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    /** @var array<string, Person> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = User::factory()->create();
        $make = fn (string $name, string $gender, array $extra = []) => $this->p[$name] = Person::factory()->create(
            ['user_id' => $this->me->id, 'name' => "$name Martin", 'first_name' => $name, 'gender' => $gender] + $extra);
        $make('Aïeul', 'M', ['birth_date' => '1880-01-02']);
        $make('Papi', 'M', ['father_id' => $this->p['Aïeul']->id]);
        $make('Mamie', 'F');
        $make('Papa', 'M', ['father_id' => $this->p['Papi']->id, 'mother_id' => $this->p['Mamie']->id]);
        $make('Maman', 'F');
        $make('Moi', 'M', ['father_id' => $this->p['Papa']->id, 'mother_id' => $this->p['Maman']->id]);
        $make('Sœur', 'F', ['father_id' => $this->p['Papa']->id, 'mother_id' => $this->p['Maman']->id]);
        $make('Bébé', 'F', ['father_id' => $this->p['Moi']->id]);
        $this->me->update(['person_id' => $this->p['Moi']->id]);
    }

    public function test_on_part_de_soi_avec_grands_parents_et_enfants(): void
    {
        $json = $this->actingAs($this->me)->getJson('/family-tree/famille')->assertOk()->json();

        $this->assertSame(['Moi', 'Vous'], [$json['focus']['first_name'], $json['focus']['relation']]);
        $this->assertSame(['Papa', 'Maman'], array_column($json['parents'], 'first_name'));
        $this->assertSame(['Sœur'], array_column($json['siblings'], 'first_name'));
        $this->assertSame(['Bébé'], array_column($json['children'], 'first_name'));
        $side = $json['grandparents'][$this->p['Papa']->id];
        $this->assertSame(['Papi', 'Mamie'], [$side['father']['first_name'], $side['mother']['first_name']]);
        $this->assertStringContainsStringIgnoringCase('grand-père', $side['father']['relation']);
        $this->assertNull($json['grandparents'][$this->p['Maman']->id]['father']);
    }

    public function test_ancetres_par_generation_et_par_cote(): void
    {
        $json = $this->actingAs($this->me)->getJson("/family-tree/ancetres/{$this->p['Bébé']->id}")->assertOk()->json('generations');

        $this->assertSame([1, 2, 3, 4], array_column($json, 'generation'));
        $this->assertSame([['Papa', 'father'], ['Maman', 'father']], array_map(fn ($p) => [$p['first_name'], $p['side']], $json[1]['people']));
        $this->assertSame('Aïeul', $json[3]['people'][0]['first_name']);
    }

    /** Un même ancêtre par deux branches : une seule fois. Une boucle de saisie ne tourne pas sans fin. */
    public function test_ancetre_commun_et_boucle(): void
    {
        $this->p['Maman']->update(['father_id' => $this->p['Aïeul']->id]);
        \DB::table('people')->where('id', $this->p['Aïeul']->id)->update(['father_id' => $this->p['Moi']->id]);
        $all = collect($this->actingAs($this->me)->getJson("/family-tree/ancetres/{$this->p['Moi']->id}")->assertOk()->json('generations'))->flatMap(fn ($g) => array_column($g['people'], 'first_name'));
        $this->assertSame($all->unique()->count(), $all->count());
        $this->assertSame(['Papa', 'Maman', 'Papi', 'Mamie', 'Aïeul'], $all->all());
    }

    public function test_reserve_a_la_famille(): void
    {
        $friend = User::factory()->create();
        $family = Household::factory()->create(['created_by' => $this->me->id]);
        $family->members()->attach($this->me->id);
        $circle = Household::factory()->friends()->create(['created_by' => $this->me->id]);
        $circle->members()->attach([$this->me->id, $friend->id]);

        $this->actingAs($friend)->getJson("/family-tree/famille/{$this->p['Moi']->id}")->assertNotFound();
        $this->actingAs($friend)->getJson("/family-tree/ancetres/{$this->p['Moi']->id}")->assertNotFound();
        $this->getJson('/family-tree/famille/pas-un-id')->assertNotFound();
    }
}
