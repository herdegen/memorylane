<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Person;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Page Histoires : une section par grand-parent du lecteur (nom de famille de
 * naissance), les autres « hors lignée directe » ; marqueur « lu » par compte.
 */
class StoryShelfTest extends TestCase
{
    use RefreshDatabase;

    private Household $family;

    private User $me;

    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->family = Household::create(['name' => 'Famille', 'kind' => Household::KIND_FAMILY, 'invite_policy' => 'everyone', 'created_by' => User::factory()->create()->id]);
        $mk = function (string $key, string $first, string $last, string $gender, array $extra = []) {
            $person = Person::factory()->create(['first_name' => $first, 'last_name' => $last, 'name' => "$first $last", 'gender' => $gender, 'in_family_directory' => true] + $extra);
            $this->family->people()->syncWithoutDetaching([$person->id]);

            return $this->p[$key] = $person;
        };
        // Arrière-grand-père Eiselé → grand-mère (née Eiselé, épouse Kormann) → mère → moi.
        $mk('eisele', 'François', 'EISELÉ', 'M');
        $mk('gm', 'Marie-Anne', 'KORMANN', 'F', ['maiden_name' => 'EISELE', 'father_id' => $this->p['eisele']->id]);
        $mk('gp', 'Roger', 'KORMANN', 'M');
        $mk('pgp', 'Jean', 'HERDEGEN', 'M');
        $mk('pgm', 'Marthe', 'HERDEGEN', 'F', ['maiden_name' => 'Delaporte']);
        $mk('mother', 'Christine', 'HERDEGEN', 'F', ['father_id' => $this->p['gp']->id, 'mother_id' => $this->p['gm']->id]);
        $mk('father', 'Vincent', 'HERDEGEN', 'M', ['father_id' => $this->p['pgp']->id, 'mother_id' => $this->p['pgm']->id]);
        $mk('me', 'Matthieu', 'HERDEGEN', 'M', ['father_id' => $this->p['father']->id, 'mother_id' => $this->p['mother']->id]);
        $mk('friend', 'Ami', 'DUPONT', 'M');
        $this->me = User::factory()->create(['name' => 'Matthieu', 'person_id' => $this->p['me']->id]);
        $this->family->addMember($this->me, $this->me);
    }

    private function story(string $title, Person $main, string $when): Story
    {
        $s = Story::create(['user_id' => $this->me->id, 'title' => $title, 'kind' => 'documented', 'published_at' => now()->subDay()]);
        $s->people()->attach($main->id, ['is_main' => true]);
        $s->chapters()->create(['position' => 0, 'title' => 'Un', 'when_label' => $when, 'blocks' => [['type' => 'text', 'text' => 'Il était une fois']]]);

        return $s;
    }

    public function test_sections_par_grand_parent_et_hors_lignee(): void
    {
        $eis = $this->story('Les deux guerres', $this->p['eisele'], '1893 – 1986');
        $ami = $this->story('Un ami', $this->p['friend'], '1950');

        $this->actingAs($this->me)->get('/stories')->assertInertia(function ($page) use ($eis, $ami) {
            $sections = collect($page->toArray()['props']['sections']);
            $stories = collect($page->toArray()['props']['stories'])->keyBy('id');
            // La grand-mère porte son nom de naissance ; sa section vient d'abord.
            $this->assertSame('Eiselé', $sections->first()['title']);
            $this->assertSame($this->p['gm']->id, $stories[$eis->id]['section']);
            $this->assertSame([1893, 1986], $stories[$eis->id]['years']);
            $this->assertSame('others', $stories[$ami->id]['section']);
            $this->assertSame('others', $sections->last()['key']);
            // Les grands-parents sans histoire : sections vides, nommées.
            $this->assertEqualsCanonicalizing(['Eiselé', 'Kormann', 'Herdegen', 'Delaporte', 'Hors de votre lignée directe'], $sections->pluck('title')->all());
            $this->assertTrue($sections->firstWhere('title', 'Delaporte')['empty']);
            return $page;
        });
    }

    public function test_lue_jusqu_en_bas(): void
    {
        $a = $this->story('Première', $this->p['eisele'], '1900');
        $b = $this->story('Seconde', $this->p['eisele'], '1910');

        $this->actingAs($this->me)->postJson("/stories/{$a->id}/read")->assertNoContent();
        $this->actingAs($this->me)->get('/stories')->assertInertia(function ($page) use ($a, $b) {
            $stories = collect($page->toArray()['props']['stories'])->keyBy('id');
            $this->assertTrue($stories[$a->id]['read']);
            $this->assertFalse($stories[$b->id]['read']);
            // À lire ensuite : la plus proche pas encore lue.
            $this->assertSame($b->id, $page->toArray()['props']['next']);
            return $page;
        });
        // Un autre compte ne voit pas ma lecture ; une histoire invisible ne se marque pas.
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->postJson("/stories/{$a->id}/read")->assertNotFound();
    }

    /** En fin de lecture : la plus proche de moi que je n'ai pas lue ; jamais celle que je viens de lire. */
    public function test_histoire_suivante_en_fin_de_lecture(): void
    {
        $current = $this->story('Celle-ci', $this->p['father'], '1958');
        $far = $this->story('Lointaine', $this->p['eisele'], '1893');
        $near = $this->story('Proche', $this->p['mother'], '1958');

        $next = fn () => $this->actingAs($this->me)->get("/stories/{$current->id}")->viewData('page')['props']['next'];
        $this->assertSame($near->id, $next()['id']);
        \Illuminate\Support\Facades\DB::table('story_reads')->insert(['user_id' => $this->me->id, 'story_id' => $near->id, 'read_at' => now()]);
        $this->assertSame($far->id, $next()['id']);
        $this->assertFalse($next()['read']);
    }
}
