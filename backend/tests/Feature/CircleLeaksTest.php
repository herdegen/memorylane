<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\DetectedFace;
use App\Models\Household;
use App\Models\Invitation;
use App\Models\Media;
use App\Models\Person;
use App\Models\PersonRelationship;
use App\Models\Story;
use App\Models\User;
use App\Services\InvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Ce qu'un membre d'un cercle d'amis (Xavier) ne doit ni lire ni obtenir de
 * la famille de son ami Paul : sa femme, sa fille, ses albums, les comptes de
 * sa famille, son identité.
 */
class CircleLeaksTest extends TestCase
{
    use RefreshDatabase;

    private User $paul;

    private User $cousin;

    private User $xavier;

    private Person $fiche;

    private Household $family;

    private Household $friends;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        Mail::fake();
        [$this->paul, $this->cousin, $this->xavier] = collect(['Paul', 'Cousin Léon', 'Xavier'])
            ->map(fn ($name) => User::factory()->create(['name' => $name]))->all();
        $this->family = Household::factory()->create(['name' => 'Famille', 'kind' => 'family', 'created_by' => $this->paul->id, 'invite_policy' => 'everyone']);
        $this->friends = Household::factory()->create(['name' => 'Amis', 'kind' => 'friends', 'created_by' => $this->paul->id, 'invite_policy' => 'admin']);
        $this->family->members()->attach([$this->paul->id, $this->cousin->id]);
        $this->friends->members()->attach([$this->paul->id, $this->xavier->id]);

        $this->fiche = $this->person('Paul Martin');
        $this->friends->people()->attach($this->fiche->id);
        $this->paul->forceFill(['person_id' => $this->fiche->id])->save();
    }

    private function person(string $name, array $extra = []): Person
    {
        $person = Person::factory()->create(['user_id' => $this->paul->id, 'name' => $name, 'birth_date' => '1985-01-01', ...$extra]);
        $person->circles()->syncWithoutDetaching([$this->family->id]);

        return $person;
    }

    public function test_le_recit_de_vie_ne_revele_ni_conjoint_ni_enfant_d_un_autre_cercle(): void
    {
        $wife = $this->person('Claire Secrète');
        $this->person('Zoé Secrète', ['father_id' => $this->fiche->id, 'birth_date' => '2015-05-05']);
        PersonRelationship::create(['person1_id' => $this->fiche->id, 'person2_id' => $wife->id, 'type' => 'spouse']);
        $facts = fn (User $user) => json_encode(collect($this->actingAs($user)->get("/people/{$this->fiche->id}/recit")->assertOk()
            ->viewData('page')['props']['chapters'])->pluck('facts'), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('Secrète', $facts($this->xavier));
        $this->assertStringContainsString('Claire Secrète', $facts($this->paul));
        $this->assertStringContainsString('Zoé Secrète', $facts($this->paul));
    }

    public function test_le_titre_d_un_album_ferme_ne_fuite_pas(): void
    {
        $photo = Media::factory()->create(['user_id' => $this->paul->id, 'type' => 'photo', 'title' => null, 'taken_at' => '2019-07-01']);
        $photo->people()->attach($this->fiche->id);
        $this->friends->media()->attach($photo->id, ['added_by' => $this->paul->id]);
        $album = Album::factory()->create(['user_id' => $this->paul->id, 'name' => 'Hôpital de Paul']);
        $album->media()->attach($photo->id);

        $seen = $this->actingAs($this->xavier)->getJson("/people/{$this->fiche->id}/together")->assertOk();
        $this->assertSame(1, $seen->json('total'));
        $this->assertStringNotContainsString('pital', $seen->getContent());
        $this->assertStringNotContainsString('pital', $this->getJson('/tv/ecran/cadre')->assertOk()->getContent());
        $this->paul->forceFill(['current_household_id' => $this->friends->id])->save();
        $this->assertStringContainsString('pital', $this->actingAs($this->paul)->getJson("/people/{$this->fiche->id}/together")->getContent());
    }

    public function test_les_empreintes_faciales_ne_sortent_jamais(): void
    {
        $face = new DetectedFace(['embedding' => [0.1], 'embedding_v2' => [0.2], 'status' => 'unmatched']);

        $this->assertSame(['status' => 'unmatched'], $face->toArray());
    }

    public function test_les_co_auteurs_proposes_sont_des_comptes_deja_connus(): void
    {
        $story = Story::create(['user_id' => $this->xavier->id, 'title' => 'Brouillon', 'kind' => 'portrait']);
        $story->people()->attach($this->fiche->id, ['is_main' => true]);

        $names = collect($this->actingAs($this->xavier)->get("/stories/{$story->id}/edit")->assertOk()
            ->viewData('page')['props']['editorCandidates'])->pluck('name')->all();

        $this->assertSame(['Paul'], $names);
    }

    public function test_rattacher_une_fiche_a_son_cercle_ne_permet_pas_de_l_inviter(): void
    {
        $target = $this->person('Anna Martin');
        $this->friends->people()->attach($target->id);
        $mine = Household::factory()->create(['kind' => 'friends', 'created_by' => $this->xavier->id, 'invite_policy' => 'admin']);
        $mine->addMember($this->xavier, $this->xavier, Household::ROLE_MANAGER);
        $mine->people()->attach($target->id);
        $service = app(InvitationService::class);

        $this->assertFalse($service->canInvite($this->xavier, $target));
        $this->expectException(ValidationException::class);
        $service->create($this->xavier, 'autre-adresse@example.fr', $target);
    }

    public function test_un_compte_jamais_active_ne_se_reprend_qu_a_son_adresse(): void
    {
        $target = $this->person('Élodie Martin');
        $dormant = User::factory()->create(['email' => 'elodie@example.fr', 'person_id' => $target->id, 'email_verified_at' => null, 'preferences' => null]);
        $service = app(InvitationService::class);

        try {
            $service->create($this->cousin, 'pirate@example.fr', $target);
            $this->fail('invitation refusée attendue');
        } catch (ValidationException) {
        }
        // Une invitation antérieure vers une autre adresse ne le reprend pas non plus.
        $old = Invitation::create(['email' => 'pirate@example.fr', 'person_id' => $target->id, 'household_id' => $this->family->id, 'invited_by' => $this->cousin->id]);
        $old->forceFill(['token_hash' => hash('sha256', 'x'), 'token' => 'x', 'expires_at' => now()->addDay()])->save();
        $new = $service->accept($old, ['name' => 'Pirate', 'password' => 'un-mot-de-passe']);
        $this->assertNotSame($dormant->id, $new->id);
        $this->assertNull($new->person_id);
        $this->assertSame('elodie@example.fr', $dormant->fresh()->email);

        $this->assertNotNull($service->create($this->cousin, 'elodie@example.fr', $target));
    }

    public function test_l_adresse_d_une_fiche_suit_le_choix_de_la_personne(): void
    {
        $this->assertFalse($this->fiche->addressVisibleTo($this->xavier));
        $this->assertFalse($this->fiche->addressVisibleTo($this->cousin));
        $this->assertTrue($this->fiche->addressVisibleTo($this->paul));
    }
}
