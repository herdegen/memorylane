<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Person;
use App\Models\ResearchQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResearchQuestionAdminTest extends TestCase
{
    use RefreshDatabase;

    private function question(): ResearchQuestion
    {
        $q = ResearchQuestion::create(['question' => 'Qui est la fillette entourée sur la photo de communion ?', 'details' => 'Probablement Françoise.']);
        $q->people()->attach(Person::factory()->create(['name' => 'Françoise AYROLES'])->id);
        $q->media()->attach(Media::factory()->photo()->create(['title' => 'Communion'])->id);

        return $q;
    }

    public function test_l_admin_voit_les_questions_ouvertes_et_les_fiches_liees(): void
    {
        $q = $this->question();
        ResearchQuestion::create(['question' => 'Question déjà réglée', 'status' => 'answered', 'answer' => 'Oui']);

        $this->actingAs(User::factory()->admin()->create())
            ->get('/admin/research-questions')
            ->assertOk()
            ->assertSee('Qui est la fillette entourée')
            ->assertSee('Françoise AYROLES')
            ->assertDontSee('Question déjà réglée');

        $this->actingAs(User::factory()->admin()->create())->get("/admin/research-questions/{$q->id}/edit")->assertOk();
        $this->actingAs(User::factory()->admin()->create())->get('/admin/research-questions/create')->assertOk();
    }

    public function test_un_membre_n_y_a_pas_acces(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/research-questions')->assertForbidden();
    }

    public function test_resolue_garde_la_date_de_reponse(): void
    {
        $q = $this->question();
        $q->update(['status' => 'answered', 'answer' => 'C’est Françoise (confirmé par elle).']);
        $this->assertNotNull($q->fresh()->answered_at);
        $q->update(['status' => 'open']);
        $this->assertNull($q->fresh()->answered_at);
    }
}
