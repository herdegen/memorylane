<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardOnThisDayTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        // Jour fixe : au 1er janvier, une date « il y a N ans » passerait pour
        // une année seule (jamais fêtée).
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-07 12:00', 'Europe/Paris'));

        $this->user = User::factory()->create();

        // Aucun appel réseau réel vers Nominis pendant les tests.
        Http::fake([
            'nominis.cef.fr/*' => Http::response(['response' => ['prenoms' => ['majeurs' => [], 'derives' => []]]]),
        ]);
    }

    /**
     * Les médias pris le même jour les années précédentes apparaissent,
     * groupés par année (plus récente d'abord).
     */
    public function test_dashboard_shows_memories_from_same_day_in_previous_years(): void
    {
        $threeYearsAgo = Media::factory()->photo()->create([
            'user_id'  => $this->user->id,
            'taken_at' => now()->subYears(3)->setTime(14, 30),
        ]);
        $oneYearAgo = Media::factory()->photo()->create([
            'user_id'  => $this->user->id,
            'taken_at' => now()->subYear()->setTime(10, 0),
        ]);

        $response = $this->actingAs($this->user)->get('/dashboard');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->has('onThisDay', 2)
            ->where('onThisDay.0.years_ago', 1)
            ->where('onThisDay.0.media.0.id', $oneYearAgo->id)
            ->where('onThisDay.1.years_ago', 3)
            ->where('onThisDay.1.media.0.id', $threeYearsAgo->id)
        );
    }

    /**
     * Un média pris un autre jour n'apparaît pas.
     */
    public function test_dashboard_excludes_media_from_other_days(): void
    {
        Media::factory()->photo()->create([
            'user_id'  => $this->user->id,
            'taken_at' => now()->subYear()->subDays(10),
        ]);

        $response = $this->actingAs($this->user)->get('/dashboard');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page->has('onThisDay', 0));
    }

    /**
     * Un média pris aujourd'hui (même année) n'apparaît pas : ce n'est pas
     * encore un souvenir.
     */
    public function test_dashboard_excludes_media_taken_today(): void
    {
        Media::factory()->photo()->create([
            'user_id'  => $this->user->id,
            'taken_at' => now(),
        ]);

        $response = $this->actingAs($this->user)->get('/dashboard');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page->has('onThisDay', 0));
    }

    /**
     * Les médias sans taken_at sont ignorés.
     */
    public function test_dashboard_ignores_media_without_taken_at(): void
    {
        Media::factory()->photo()->create([
            'user_id'  => $this->user->id,
            'taken_at' => null,
        ]);

        $response = $this->actingAs($this->user)->get('/dashboard');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page->has('onThisDay', 0));
    }

    /**
     * Fêtes & anniversaires : anniversaire du jour + à venir dans la fenêtre,
     * anniversaire de mariage inclus, hors fenêtre exclu.
     */
    public function test_dashboard_celebrations_anniversaires_et_mariages(): void
    {
        $birthdayToday = Person::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Julien',
            'birth_date' => now()->subYears(32)->toDateString(),
        ]);
        Person::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Trop Loin',
            'birth_date' => now()->addDays(40)->subYears(20)->toDateString(),
        ]);
        $spouse1 = Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Matthieu', 'birth_date' => null]);
        $spouse2 = Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Marion', 'birth_date' => null]);
        \Illuminate\Support\Facades\DB::table('person_relationships')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'person1_id' => $spouse1->id,
            'person2_id' => $spouse2->id,
            'type' => 'spouse',
            'start_date' => now()->subYears(6)->addDays(3)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->user)->get('/dashboard');

        $response->assertStatus(200);
        $celebrations = collect($response->viewData('page')['props']['celebrations']);

        $this->assertTrue($celebrations->contains(fn ($c) => $c['kind'] === 'birthday' && $c['title'] === 'Julien' && $c['days_until'] === 0));
        $this->assertTrue($celebrations->contains(fn ($c) => $c['kind'] === 'wedding' && str_contains($c['title'], 'Marion')));
        $this->assertFalse($celebrations->contains(fn ($c) => $c['title'] === 'Trop Loin'));
    }

    /** Dates connues à l'année seulement (1er janvier) : ni anniversaire ni noces. */
    public function test_les_dates_a_l_annee_seule_ne_sont_pas_fetees(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-01 12:00', 'Europe/Paris'));
        $make = fn (string $name, ?string $birth) => Person::factory()->create(['user_id' => $this->user->id, 'name' => $name, 'birth_date' => $birth]);
        $make('Année Seule', '1962-01-01');
        $make('Vrai Jour', '1962-01-02');
        \Illuminate\Support\Facades\DB::table('person_relationships')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'person1_id' => $make('Paul', null)->id,
            'person2_id' => $make('Virginie', null)->id,
            'type' => 'spouse',
            'start_date' => '1990-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $props = $this->actingAs($this->user)->get('/dashboard')->assertOk()->viewData('page')['props'];
        $titles = collect($props['celebrations'])->pluck('title');

        $this->assertTrue($titles->contains('Vrai Jour'));
        $this->assertFalse($titles->contains('Année Seule'));
        $this->assertFalse($titles->contains(fn ($t) => str_contains($t, 'Virginie')));
    }

    /**
     * La personne de la semaine n'apparaît QUE sans souvenir daté du jour.
     */
    public function test_personne_du_jour_est_le_repli_sans_souvenir(): void
    {
        $person = Person::factory()->create(['user_id' => $this->user->id]);
        $media = Media::factory()->photo()->create(['user_id' => $this->user->id, 'taken_at' => null]);
        $person->media()->attach($media->id);

        $response = $this->actingAs($this->user)->get('/dashboard');
        $response->assertInertia(fn ($page) => $page
            ->has('onThisDay', 0)
            ->where('personOfTheWeek.id', $person->id));

        // Avec un souvenir du jour : pas de personne de la semaine.
        Media::factory()->photo()->create([
            'user_id' => $this->user->id,
            'taken_at' => now()->subYears(2),
        ]);
        $response = $this->actingAs($this->user)->get('/dashboard');
        $response->assertInertia(fn ($page) => $page
            ->has('onThisDay', 1)
            ->where('personOfTheWeek', null));
    }

    /** Histoire pas encore lue : à la place de la personne, puis plus jamais. */
    public function test_histoire_non_lue_a_la_place_de_la_personne(): void
    {
        $person = Person::factory()->create(['user_id' => $this->user->id]);
        $person->media()->attach(Media::factory()->photo()->create(['user_id' => $this->user->id, 'taken_at' => null])->id);
        $story = \App\Models\Story::create(['user_id' => User::factory()->create()->id, 'title' => 'Le magasin', 'kind' => 'story', 'published_at' => now()->subDay()]);
        $story->people()->attach($person->id, ['is_main' => true]);

        $this->travelTo(now()->startOfWeek()->addDay());
        $visible = \App\Models\Story::inContext($this->user)->whereKey($story->id)->exists();
        $this->assertTrue($visible, 'histoire visible du lecteur');
        $this->actingAs($this->user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('story.id', $story->id)->where('personOfTheWeek', null));

        \Illuminate\Support\Facades\DB::table('story_reads')->insert(['user_id' => $this->user->id, 'story_id' => $story->id, 'read_at' => now()]);
        $this->actingAs($this->user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('story', null)->where('personOfTheWeek.id', $person->id));
    }

    /**
     * Le bloc « Bien démarrer » se masque PAR COMPTE, définitivement.
     */
    public function test_masquer_le_guide_est_persiste_par_compte(): void
    {
        $this->actingAs($this->user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('showGuide', true));

        $this->actingAs($this->user)->postJson('/dashboard/hide-guide')->assertOk();

        $this->actingAs($this->user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('showGuide', false));

        // Un autre compte n'est pas affecté.
        $other = User::factory()->create();
        $this->actingAs($other)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('showGuide', true));
    }

    /**
     * Fête des prénoms : une personne vivante dont le prénom est au
     * calendrier du jour (accents ignorés) est célébrée.
     */
    public function test_fete_des_prenoms_du_jour(): void
    {
        // Cache préchargé (comme le ferait le cron) : pas d'appel réseau.
        \Illuminate\Support\Facades\Cache::put(
            sprintf('namedays:%02d-%02d', now()->month, now()->day),
            ['jeremie'],
            now()->addDay(),
        );

        $make = fn (string $last, array $extra = []) => Person::factory()->create(['user_id' => $this->user->id, 'name' => "Jeremie $last", 'first_name' => 'Jeremie', 'last_name' => $last, 'death_date' => null] + $extra);
        $father = $make('Proche', ['birth_date' => now()->subYears(60)->toDateString()]);
        $grandfather = $make('Ancien', ['birth_date' => now()->subYears(130)->toDateString()]);
        $undated = $make('Sansdate', ['birth_date' => null]);
        $father->update(['father_id' => $grandfather->id, 'mother_id' => $undated->id]);
        $make('Lointain', ['birth_date' => now()->subYears(40)->toDateString()]);
        $me = Person::factory()->create(['user_id' => $this->user->id, 'first_name' => 'Moi', 'birth_date' => now()->subYears(30)->addMonths(3)->toDateString(), 'father_id' => $father->id]);
        $this->user->update(['person_id' => $me->id]);

        $response = $this->actingAs($this->user->fresh())->get('/dashboard');

        $names = collect($response->viewData('page')['props']['celebrations'])->where('kind', 'nameday')->pluck('title')->all();
        // Ni l'ancêtre de 130 ans, ni la fiche sans date, ni le parent éloigné.
        $this->assertSame(['Jeremie Proche'], $names);
    }

    /** Proches disparus : naissance et décès aux dizaines seulement ; les proches passent devant. */
    public function test_proches_disparus_aux_dizaines_et_proches_d_abord(): void
    {
        $day = fn (int $years, int $in) => now()->addDays($in)->subYears($years)->toDateString();
        if (now()->addDays(9)->year !== now()->year) {
            $this->travelTo(now()->startOfYear()->addMonths(4));
        }
        $father = Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Père Cent', 'birth_date' => $day(100, 4), 'death_date' => $day(13, 5)]);
        $mother = Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Mère Vingt', 'birth_date' => $day(97, 3), 'death_date' => $day(20, 6)]);
        $me = Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Moi', 'birth_date' => $day(60, 9), 'father_id' => $father->id, 'mother_id' => $mother->id]);
        Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Lointain', 'birth_date' => $day(40, 0)]);
        // Éloigné à plus de 3 jours : pas encore annoncé.
        Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Lointain Plus Tard', 'birth_date' => $day(50, 8)]);
        $this->user->update(['person_id' => $me->id]);

        $props = $this->actingAs($this->user->fresh())->get('/dashboard')->viewData('page')['props']['celebrations'];
        $this->assertSame(['Père Cent', 'Mère Vingt', 'Moi', 'Lointain'], collect($props)->pluck('title')->all());
        $this->assertSame('Aurait 100 ans dans 4 jours', collect($props)[0]['sub']);
    }

    /** Un document ou une page de texte photographiée n'est pas un « souvenir du jour ». */
    public function test_ni_document_ni_registre_dans_les_souvenirs_du_jour(): void
    {
        $day = ['user_id' => $this->user->id, 'taken_at' => now()->subYears(10)];
        Media::factory()->document()->create($day);
        Media::factory()->photo()->create($day + ['transcription' => 'L’an mil huit cent vingt-huit…']);

        $this->actingAs($this->user)->get('/dashboard')->assertInertia(fn ($page) => $page->has('onThisDay', 0));
    }
}
