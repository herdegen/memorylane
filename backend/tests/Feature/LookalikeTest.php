<?php

namespace Tests\Feature;

use App\Models\DetectedFace;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Services\LookalikeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * « Qui ressemble à qui ? » : centres des visages, seuil, tirage du jour,
 * visibilité et réglage — sur des empreintes synthétiques (vecteurs 512
 * construits pour être proches ou éloignés).
 */
class LookalikeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Household $family;

    /** Axe de bruit propre à chaque visage (pour qu'aucun ne soit identique). */
    private int $noiseAxis = 300;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'memorylane.faces.engine' => 'insightface',
            'memorylane.lookalike.enabled' => true,
            'memorylane.lookalike.max_distance' => 1.18,
            'memorylane.lookalike.min_faces' => 3,
        ]);
        Storage::fake(config('filesystems.default'));
        Queue::fake();
        Http::fake(['nominis.cef.fr/*' => Http::response(['response' => ['prenoms' => ['majeurs' => [], 'derives' => []]]])]);

        $this->user = User::factory()->create(['name' => 'Lecteur']);
        $this->family = Household::factory()->create(['name' => 'Famille', 'kind' => 'family', 'created_by' => $this->user->id]);
        $this->family->members()->attach($this->user->id);
    }

    private function service(): LookalikeService
    {
        return app(LookalikeService::class);
    }

    /** Vecteur 512 normé à partir de composantes [axe => valeur]. */
    private function vec(array $components): array
    {
        $v = array_fill(0, 512, 0.0);
        foreach ($components as $axis => $value) {
            $v[$axis] = $value;
        }
        $n = sqrt(array_sum(array_map(fn ($x) => $x * $x, $v)));

        return array_map(fn ($x) => $x / $n, $v);
    }

    /** Direction à la distance $d de l'axe 0, dans le plan (axe 0, axe $axis). */
    private function near(float $d, int $axis): array
    {
        $cos = 1 - $d * $d / 2;

        return [0 => $cos, $axis => sqrt(1 - $cos * $cos)];
    }

    private function person(string $name, array $extra = [], ?Household $circle = null, ?User $owner = null): Person
    {
        $person = Person::factory()->create(['user_id' => ($owner ?? $this->user)->id, 'name' => $name, 'birth_date' => null, ...$extra]);
        $person->circles()->syncWithoutDetaching([($circle ?? $this->family)->id]);

        return $person;
    }

    private function photo(?User $owner = null): Media
    {
        return Media::factory()->create([
            'user_id' => ($owner ?? $this->user)->id, 'type' => 'photo', 'mime_type' => 'image/jpeg',
            'taken_at' => '2015-06-01', 'width' => 1000, 'height' => 800,
        ]);
    }

    /** $count visages de la personne autour de la direction $base. */
    private function faces(Person $person, array $base, int $count = 3, bool $verified = true, ?User $owner = null, array $box = ['x' => 40, 'y' => 20, 'width' => 15, 'height' => 20], ?float $confidence = null): array
    {
        $faces = [];
        for ($i = 0; $i < $count; $i++) {
            $faces[] = DetectedFace::create([
                'media_id' => $this->photo($owner)->id, 'person_id' => $person->id, 'status' => 'matched',
                'bounding_box' => $box, 'provider' => 'insightface', 'confidence' => $confidence,
                'embedding_v2' => $this->vec($base + [$this->noiseAxis++ => 0.08]),
                'verified_at' => $verified ? now() : null,
            ]);
        }

        return $faces;
    }

    public function test_le_centre_est_la_moyenne_normee_des_empreintes(): void
    {
        $anne = $this->person('Anne Martin');
        foreach ([[0 => 1.0], [1 => 1.0], [2 => 1.0]] as $v) {
            DetectedFace::create([
                'media_id' => $this->photo()->id, 'person_id' => $anne->id, 'status' => 'matched',
                'bounding_box' => ['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10], 'provider' => 'insightface',
                'embedding_v2' => $this->vec($v), 'verified_at' => now(),
            ]);
        }

        $centre = $this->service()->centres($this->user)[$anne->id];

        $this->assertSame(3, $centre['faces']);
        $this->assertTrue($centre['verified_only']);
        foreach ([0, 1, 2] as $axis) {
            $this->assertEqualsWithDelta(1 / sqrt(3), $centre['vector'][$axis], 1e-6);
        }
        $this->assertEqualsWithDelta(0.0, $centre['vector'][3], 1e-9);
    }

    public function test_les_visages_verifies_passent_avant_les_identifications_automatiques(): void
    {
        $anne = $this->person('Anne');
        $this->faces($anne, [0 => 1.0], 3, verified: true);
        $this->faces($anne, [5 => 1.0], 4, verified: false);

        $bruno = $this->person('Bruno');
        $this->faces($bruno, [7 => 1.0], 1, verified: true);
        $this->faces($bruno, [7 => 1.0], 2, verified: false);

        $chloe = $this->person('Chloé');
        $this->faces($chloe, [9 => 1.0], 2, verified: false);

        $centres = $this->service()->centres($this->user);

        // Anne : ses 3 vérifiés seuls (les automatiques, ailleurs, sont ignorés).
        $this->assertTrue($centres[$anne->id]['verified_only']);
        $this->assertSame(3, $centres[$anne->id]['faces']);
        $this->assertGreaterThan(0.99, $centres[$anne->id]['vector'][0]);
        $this->assertEqualsWithDelta(0.0, $centres[$anne->id]['vector'][5], 1e-9);
        // Bruno : trop peu de vérifiés → tous ses visages identifiés.
        $this->assertFalse($centres[$bruno->id]['verified_only']);
        $this->assertSame(3, $centres[$bruno->id]['faces']);
        // Chloé : 2 visages, pas de centre.
        $this->assertArrayNotHasKey($chloe->id, $centres);
    }

    public function test_un_visage_sur_une_photo_a_la_corbeille_ne_compte_pas(): void
    {
        $anne = $this->person('Anne');
        $faces = $this->faces($anne, [0 => 1.0], 3);
        $faces[0]->media->delete();

        $this->assertArrayNotHasKey($anne->id, $this->service()->centres($this->user));
    }

    public function test_seuls_les_sosies_sous_le_seuil_sont_candidats(): void
    {
        $anne = $this->person('Anne', ['gender' => 'F']);
        $bruno = $this->person('Bruno', ['gender' => 'M']);
        $inconnu = $this->person('Sans Lien', ['gender' => 'M']);
        $this->faces($anne, [0 => 1.0]);
        $this->faces($bruno, $this->near(1.05, 1));
        $this->faces($inconnu, [2 => 1.0]); // ≈ 1,41 de tout le monde

        $model = $this->service()->model($this->user);

        $this->assertEqualsCanonicalizing([$anne->id, $bruno->id], array_keys($model['neighbours']));
        $this->assertEqualsWithDelta(1.05, $model['best'], 0.02);
        $this->assertSame($bruno->id, $model['neighbours'][$anne->id][0][0]);

        for ($i = 0; $i < 20; $i++) {
            $plan = $this->service()->plan($this->user, Carbon::parse('2026-12-01')->addDays($i), $model);
            $this->assertContains($plan['person_id'], [$anne->id, $bruno->id]);
            $this->assertNotContains($inconnu->id, array_column($plan['lookalikes'], 'id'));
            // Meilleure paire de la famille = note maximale (échelle relative).
            $this->assertSame(1.0, $plan['lookalikes'][0]['note']);
        }

        // Seuil plus strict : plus aucun candidat, pas de carte.
        config(['memorylane.lookalike.max_distance' => 1.0]);
        $this->assertNull($this->service()->plan($this->user, now()));
        $this->actingAs($this->user)->getJson('/dashboard/lookalike')->assertOk()->assertJsonPath('lookalike', null);
    }

    public function test_note_relative_a_la_meilleure_paire_de_la_famille(): void
    {
        $service = $this->service();

        $this->assertSame(1.0, $service->note(1.04, 1.04));
        $this->assertSame(0.25, $service->note(1.18, 1.04));
        $this->assertSame(0.71, $service->note(1.095, 1.04));
        $this->assertSame(__('Très ressemblant'), $service->noteLabel(1.0));
        $this->assertSame(__('Un air de famille'), $service->noteLabel(0.25));
    }

    public function test_tirage_deterministe_qui_fait_le_tour(): void
    {
        $service = $this->service();
        $ids = ['a', 'b', 'c', 'd', 'e'];
        // Premier jour d'un cycle (n° de jour multiple de 5).
        $start = Carbon::createFromTimestampUTC(intdiv(strtotime('2026-12-01 UTC'), 86400 * 5) * 86400 * 5);

        $picks = [];
        for ($i = 0; $i < 50; $i++) {
            $day = $start->copy()->addDays($i);
            $picks[] = $service->pick($ids, 'cercle-1', $day);
            // Même jour, même cercle : même personne, quel que soit l'ordre reçu.
            $this->assertSame(end($picks), $service->pick(array_reverse($ids), 'cercle-1', $day));
        }

        foreach (array_chunk($picks, 5) as $cycle) {
            $this->assertEqualsCanonicalizing($ids, $cycle, 'chacun passe une fois par tour');
        }
        for ($i = 1; $i < count($picks); $i++) {
            $this->assertNotSame($picks[$i - 1], $picks[$i], 'jamais deux jours de suite');
        }
        $this->assertNull($service->pick([], 'cercle-1', $start));
    }

    public function test_une_fiche_invisible_n_apparait_jamais(): void
    {
        $anne = $this->person('Anne', ['gender' => 'F']);
        $bruno = $this->person('Bruno', ['gender' => 'M']);
        $this->faces($anne, [0 => 1.0]);
        $this->faces($bruno, $this->near(1.10, 1));

        // Une autre famille : sa fiche est le sosie parfait d'Anne, ses
        // visages sont même sur les photos du lecteur.
        $other = User::factory()->create();
        $otherFamily = Household::factory()->create(['name' => 'Autre', 'kind' => 'family', 'created_by' => $other->id]);
        $otherFamily->members()->attach($other->id);
        $secret = $this->person('Fiche Secrète', [], $otherFamily, $other);
        $this->faces($secret, $this->near(0.9, 2));
        // Une fiche visible, mais dont les visages sont sur des photos privées d'un autre.
        $cachee = $this->person('Photos Privées');
        $this->faces($cachee, $this->near(0.95, 3), owner: $other);

        $model = $this->service()->model($this->user);
        $this->assertArrayNotHasKey($secret->id, $model['centres']);
        $this->assertArrayNotHasKey($cachee->id, $model['centres']);

        for ($i = 0; $i < 10; $i++) {
            $card = $this->service()->forDashboard($this->user, Carbon::parse('2026-12-01')->addDays($i));
            $json = json_encode($card, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('Secrète', $json);
            $this->assertStringNotContainsString('Privées', $json);
            $this->assertStringNotContainsString($secret->id, $json);
        }
    }

    public function test_carte_de_l_accueil_avec_lien_de_parente_et_paire_de_photos(): void
    {
        $pere = $this->person('Paul Martin', ['gender' => 'M']);
        $anne = $this->person('Anne Martin', ['gender' => 'F', 'first_name' => 'Anne', 'father_id' => $pere->id]);
        $bruno = $this->person('Bruno Martin', ['gender' => 'M', 'first_name' => 'Bruno', 'father_id' => $pere->id]);
        $facesA = $this->faces($anne, [0 => 1.0]);
        $facesB = $this->faces($bruno, $this->near(1.05, 1));

        $this->actingAs($this->user)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('lookalikeEnabled', true));

        $card = $this->actingAs($this->user)->getJson('/dashboard/lookalike')->assertOk()->json('lookalike');

        $this->assertContains($card['person']['id'], [$anne->id, $bruno->id]);
        $this->assertCount(1, $card['lookalikes']);
        $sosie = $card['lookalikes'][0];
        $this->assertSame(5, $sosie['level']);
        $this->assertSame('Très ressemblant', $sosie['label']);
        $this->assertSame(
            $card['person']['id'] === $anne->id ? 'frère d’Anne' : 'sœur de Bruno',
            $sosie['relation'],
        );
        $this->assertArrayNotHasKey('distance', $sosie, 'jamais le score de reconnaissance');

        // Paire de photos : un visage de chacun, cadrage en %.
        $this->assertCount(2, $card['pair']);
        $this->assertSame($card['person']['id'], $card['pair'][0]['person_id']);
        $this->assertSame($sosie['id'], $card['pair'][1]['person_id']);
        $allMedia = collect([...$facesA, ...$facesB])->pluck('media_id')->all();
        $this->assertContains($card['pair'][0]['media_id'], $allMedia);
        $this->assertNotSame($card['pair'][0]['media_id'], $card['pair'][1]['media_id']);
        $this->assertSame(['x' => 40, 'y' => 20, 'width' => 15, 'height' => 20], $card['pair'][0]['box']);
        $this->assertSame(0.8, $card['pair'][0]['aspect']);

        // En anglais, le lien se dit autrement.
        app()->setLocale('en');
        $en = $this->service()->forDashboard($this->user);
        $this->assertSame($card['person']['id'] === $anne->id ? "Anne's brother" : "Bruno's sister", $en['lookalikes'][0]['relation']);
    }

    public function test_reglage_coupe_pas_de_carte(): void
    {
        config(['memorylane.lookalike.enabled' => false]);
        $anne = $this->person('Anne');
        $bruno = $this->person('Bruno');
        $this->faces($anne, [0 => 1.0]);
        $this->faces($bruno, $this->near(1.05, 1));

        $this->actingAs($this->user)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('lookalikeEnabled', false));
        $this->actingAs($this->user)->getJson('/dashboard/lookalike')->assertOk()->assertJsonPath('lookalike', null);

        // Autre moteur que InsightFace : seuils non calibrés, coupé aussi.
        config(['memorylane.lookalike.enabled' => true, 'memorylane.faces.engine' => 'faceapi']);
        $this->assertFalse($this->service()->availableFor($this->user));
    }

    public function test_pas_de_carte_dans_un_cercle_d_amis(): void
    {
        $friends = Household::factory()->create(['name' => 'Amis', 'kind' => 'friends', 'created_by' => $this->user->id]);
        $friends->members()->attach($this->user->id);
        $this->user->forceFill(['current_household_id' => $friends->id])->save();

        $this->assertFalse($this->service()->availableFor($this->user->fresh()));
    }

    public function test_commande_d_apercu(): void
    {
        $anne = $this->person('Anne Martin', ['gender' => 'F']);
        $bruno = $this->person('Bruno Martin', ['gender' => 'M']);
        $this->faces($anne, [0 => 1.0]);
        $this->faces($bruno, $this->near(1.05, 1));

        $this->artisan('faces:lookalike-preview', ['--user' => $this->user->email, '--days' => 3, '--from' => '2026-12-01'])
            ->expectsOutputToContain('2026-12-01')
            ->expectsOutputToContain('Bruno Martin')
            ->assertSuccessful();

        $this->artisan('faces:lookalike-preview', ['--user' => 'personne@exemple.test'])->assertFailed();
    }

    public function test_visages_trop_petits_ou_flous_ignores(): void
    {
        $anne = $this->person('Anne');
        $this->faces($anne, [0 => 1.0], 3);
        // 3 % de 1 000 px = 30 px : trop petit pour compter.
        $this->faces($anne, [5 => 1.0], 3, box: ['x' => 1, 'y' => 1, 'width' => 3, 'height' => 4]);
        // Détection douteuse.
        $this->faces($anne, [6 => 1.0], 3, confidence: 0.4);

        $centre = $this->service()->centres($this->user)[$anne->id];

        $this->assertSame(3, $centre['faces']);
        $this->assertGreaterThan(0.99, $centre['vector'][0]);
    }

    public function test_un_visage_mal_identifie_ne_rapproche_pas_deux_personnes(): void
    {
        $julien = $this->person('Julien');
        $bastien = $this->person('Bastien');
        $this->faces($julien, [0 => 1.0], 7);
        $this->faces($bastien, [1 => 1.0], 7);
        // Deux visages de Bastien étiquetés Julien (souvent sur les mêmes photos).
        $intrus = $this->faces($julien, [1 => 1.0], 2);

        $centre = $this->service()->centres($this->user)[$julien->id];

        $this->assertLessThan(0.01, $centre['vector'][1], 'les intrus sont écartés du centre');
        $this->assertEmpty(array_intersect(array_column($intrus, 'id'), $centre['kept']));
        $this->assertArrayNotHasKey($julien->id, $this->service()->model($this->user)['neighbours']);
    }

    public function test_la_paire_de_photos_evite_profils_et_petits_visages(): void
    {
        $anne = $this->person('Anne', ['birth_date' => '1980-01-01']);
        $bruno = $this->person('Bruno', ['birth_date' => '1982-01-01']);
        $this->faces($anne, [0 => 1.0], 4);
        $this->faces($bruno, $this->near(1.05, 1), 4);
        // Le visage de Bruno le plus proche d'Anne… mais de profil (étroit).
        [$profil] = $this->faces($bruno, $this->near(0.9, 1), 1, box: ['x' => 40, 'y' => 20, 'width' => 8, 'height' => 20]);

        $model = $this->service()->model($this->user);
        $pair = $this->service()->closestFaces($this->user, $anne->id, $bruno->id, $model['centres']);

        $this->assertNotNull($pair);
        $this->assertNotSame($profil->id, $pair[1]);
        $this->assertSame($bruno->id, DetectedFace::find($pair[1])->person_id);
    }

    public function test_sans_photo_montrable_pas_dans_le_jeu(): void
    {
        $anne = $this->person('Anne');
        $bruno = $this->person('Bruno');
        $this->faces($anne, [0 => 1.0]);
        // Bruno : visages corrects pour le centre (70 px) mais trop petits pour être montrés.
        $this->faces($bruno, $this->near(1.05, 1), 3, box: ['x' => 1, 'y' => 1, 'width' => 7, 'height' => 9]);

        $model = $this->service()->model($this->user);

        $this->assertArrayHasKey($bruno->id, $model['centres']);
        $this->assertSame([], $model['neighbours']);
    }
}
