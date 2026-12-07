<?php

namespace Tests\Feature;

use App\Enums\QuestType;
use App\Models\Household;
use App\Models\Person;
use App\Models\ResearchQuestion;
use App\Models\User;
use App\Services\QuestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Questions de recherche montrées à la famille : bloc « Questions ouvertes »
 * de la fiche, quête « Qui sait ? » pour les plus proches, réponses signées.
 */
class ResearchQuestionFamilyTest extends TestCase
{
    use RefreshDatabase;

    private Household $family;
    private User $me;
    private Person $grandpa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->family = Household::create(['name' => 'Famille', 'kind' => Household::KIND_FAMILY, 'invite_policy' => 'everyone', 'created_by' => User::factory()->create()->id]);
        $this->me = $this->member('Matthieu');
        $this->grandpa = $this->person('Roger KORMANN');
        $dad = $this->person('Christine HERDEGEN', ['father_id' => $this->grandpa->id]);
        Person::find($this->me->person_id)->update(['mother_id' => $dad->id]);
    }

    private function member(string $first): User
    {
        $person = Person::factory()->create(['first_name' => $first, 'last_name' => 'Herdegen', 'in_family_directory' => true]);
        $user = User::factory()->create(['name' => "{$first} Herdegen", 'person_id' => $person->id]);
        $person->update(['user_id' => $user->id]);
        $this->family->addMember($user, $user);
        $this->family->people()->syncWithoutDetaching([$person->id]);

        return $user;
    }

    private function person(string $name, array $extra = []): Person
    {
        $p = Person::factory()->create(['name' => $name, 'user_id' => $this->me->id, 'in_family_directory' => true] + $extra);
        $this->family->people()->syncWithoutDetaching([$p->id]);

        return $p;
    }

    private function question(array $people, string $status = 'open'): ResearchQuestion
    {
        $q = ResearchQuestion::create(['question' => 'Le 10 ou le 11 janvier ?', 'details' => 'Deux sources se contredisent.', 'status' => $status]);
        $q->people()->attach(array_map(fn ($p) => $p->id, $people));

        return $q;
    }

    public function test_la_fiche_montre_les_questions_ouvertes_et_on_peut_repondre(): void
    {
        $q = $this->question([$this->grandpa]);
        $this->question([$this->grandpa], 'answered');

        $this->actingAs($this->me)->get("/people/{$this->grandpa->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->has('researchQuestions', 1)->where('researchQuestions.0.id', $q->id));

        $this->actingAs($this->me)->post("/research-questions/{$q->id}/replies", ['body' => ' Le 11, j’y étais. '])->assertRedirect();
        $this->assertSame('Le 11, j’y étais.', $q->replies()->value('body'));

        $this->actingAs($this->me)->get("/people/{$this->grandpa->id}")
            ->assertInertia(fn ($page) => $page->where('researchQuestions.0.replies.0.mine', true));
    }

    public function test_pas_de_question_qui_parle_d_une_fiche_invisible(): void
    {
        $other = Household::create(['name' => 'Autre', 'kind' => Household::KIND_FAMILY, 'invite_policy' => 'everyone', 'created_by' => User::factory()->create()->id]);
        $hidden = Person::factory()->create(['name' => 'Fiche d’une autre famille', 'in_family_directory' => true]);
        $hidden->circles()->sync([$other->id]);
        $q = $this->question([$this->grandpa, $hidden]);
        $this->me = $this->me->fresh(); // deux familles désormais : plus de répertoire commun

        $this->actingAs($this->me)->get("/people/{$this->grandpa->id}")
            ->assertInertia(fn ($page) => $page->has('researchQuestions', 0));
        $this->actingAs($this->me)->post("/research-questions/{$q->id}/replies", ['body' => 'x'])->assertNotFound();
    }

    public function test_on_ne_retire_que_ses_propres_reponses(): void
    {
        $q = $this->question([$this->grandpa]);
        $other = $this->member('Alexandre');
        $reply = $q->replies()->create(['user_id' => $other->id, 'body' => 'Je crois que…']);

        $this->actingAs($this->me)->delete("/research-question-replies/{$reply->id}")->assertForbidden();
        $this->actingAs($other)->delete("/research-question-replies/{$reply->id}")->assertRedirect();
        $this->assertSame(0, $q->replies()->count());
    }

    public function test_quete_qui_sait_pour_les_proches_seulement(): void
    {
        $q = $this->question([$this->grandpa]);
        $far = $this->question([$this->person('Lointain COUSIN')]);
        $quests = app(QuestService::class);

        $ids = collect($quests->candidates($this->me))->where('type', QuestType::ResearchQuestion->value)->pluck('subject_id')->all();
        $this->assertContains($q->id, $ids);
        $this->assertNotContains($far->id, $ids, 'hors du cercle proche : pas posée');

        $this->actingAs($this->me)->postJson('/quests/answer', [
            'question_type' => QuestType::ResearchQuestion->value,
            'subject_id' => $q->id,
            'answer_kind' => 'answered',
            'payload' => ['value' => 'Le 11, d’après maman.'],
        ])->assertSuccessful();

        $this->assertSame('Le 11, d’après maman.', $q->replies()->value('body'));
        $quests->forget($this->me);
        $this->assertFalse($quests->gapExists(QuestType::ResearchQuestion, $q->fresh(), $this->me));
    }
}
