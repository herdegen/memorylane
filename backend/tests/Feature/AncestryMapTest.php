<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Person;
use App\Models\User;
use App\Services\GeocodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Carte « Mes origines » : mes ancêtres et leurs lieux de naissance. */
class AncestryMapTest extends TestCase
{
    use RefreshDatabase;

    private function place(string $name, float $lat, float $lng): void
    {
        Cache::put(GeocodeService::placeKey($name), ['latitude' => $lat, 'longitude' => $lng], now()->addDay());
    }

    public function test_mes_ancetres_avec_leurs_lieux_de_naissance(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->place('Metz', 49.1193, 6.1757);
        $this->place('Bitche', 49.0522, 7.4286);

        $user = User::factory()->create();
        $family = Household::factory()->create(['created_by' => $user->id]);
        $family->members()->attach($user->id);
        $mk = fn (array $a) => tap(Person::factory()->create(['user_id' => $user->id] + $a), fn ($p) => $family->people()->syncWithoutDetaching([$p->id]));

        $gpa = $mk(['first_name' => 'François', 'last_name' => 'EISELÉ', 'birth_place' => 'Saint-Avold', 'birth_date' => '1893-09-07']);
        $mom = $mk(['first_name' => 'Marie-Anne', 'last_name' => 'KORMANN', 'maiden_name' => 'EISELÉ', 'gender' => 'F', 'birth_place' => 'Bitche', 'father_id' => $gpa->id]);
        $dad = $mk(['first_name' => 'Roger', 'last_name' => 'KORMANN', 'birth_place' => 'Metz']);
        $me = $mk(['first_name' => 'Moi', 'last_name' => 'KORMANN', 'birth_place' => 'Metz', 'father_id' => $dad->id, 'mother_id' => $mom->id]);
        $cousin = $mk(['first_name' => 'Cousin', 'last_name' => 'X', 'father_id' => $gpa->id]);
        $user->update(['person_id' => $me->id]);

        $data = $this->actingAs($user->fresh())->getJson('/map/origins')->assertOk()->json();
        $this->assertSame($me->id, $data['me']);
        $people = collect($data['people'])->keyBy('id');
        $this->assertEqualsCanonicalizing([$me->id, $dad->id, $mom->id, $gpa->id], $people->keys()->all(), 'ancêtres seulement, pas les cousins');
        $this->assertSame(2, $people[$gpa->id]['generation']);
        $this->assertSame('EISELÉ', $people[$mom->id]['surname'], 'nom de naissance de la mère');
        $this->assertSame($gpa->id, $people[$mom->id]['father_id']);
        $this->assertNull($people[$mom->id]['mother_id']);
        $this->assertEquals(49.0522, $people[$mom->id]['latitude']);
        $this->assertNull($people[$gpa->id]['latitude'], 'Saint-Avold pas encore géocodé');
        $this->assertSame(1, $data['pending_places']);
    }

    public function test_sans_fiche_moi_rien(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/map/origins')->assertOk()
            ->assertJson(['me' => null, 'people' => []]);
    }
}
