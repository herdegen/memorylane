<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\BranchShare;
use App\Models\CircleInvitation;
use App\Models\DetectedFace;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\PersonRelationship;
use App\Models\User;
use App\Services\SelfTags;
use App\Services\Vision\FaceMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Personne ne s'ouvre un accès tout seul : ni par l'arbre (se dire conjoint
 * ou enfant), ni en s'identifiant sur une photo, ni en prenant les fiches des
 * autres dans son cercle ; et on n'entre dans un cercle qu'en l'acceptant.
 *
 * Famille : Paul (album partagé avec sa branche), sa cousine Léa.
 * Amis : Paul et Xavier.
 */
class CircleConsentTest extends TestCase
{
    use RefreshDatabase;

    private User $paul;

    private User $lea;

    private User $xavier;

    private array $fiche = [];

    private Household $family;

    private Household $friends;

    private Album $branchAlbum;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        [$this->paul, $this->lea, $this->xavier] = collect(['Paul', 'Léa', 'Xavier'])->map(fn ($n) => User::factory()->create(['name' => $n]))->all();
        $this->family = Household::factory()->create(['name' => 'Famille', 'kind' => 'family', 'created_by' => $this->paul->id, 'invite_policy' => 'everyone']);
        $this->friends = Household::factory()->create(['name' => 'Amis', 'kind' => 'friends', 'created_by' => $this->paul->id, 'invite_policy' => 'admin']);
        $this->family->members()->attach([$this->paul->id, $this->lea->id]);
        $this->friends->members()->attach([$this->paul->id, $this->xavier->id]);
        foreach (['paul' => true, 'lea' => true, 'xavier' => false] as $key => $isFamily) {
            $this->fiche[$key] = $this->person($this->$key->name, $isFamily);
            $this->$key->forceFill(['person_id' => $this->fiche[$key]->id])->save();
        }
        $this->friends->people()->attach([$this->fiche['paul']->id, $this->fiche['xavier']->id]);

        $this->branchAlbum = Album::factory()->create(['user_id' => $this->paul->id, 'name' => 'Pour ma branche']);
        BranchShare::create(['shareable_type' => BranchShare::ALBUM, 'shareable_id' => $this->branchAlbum->id,
            'person_id' => $this->fiche['paul']->id, 'include_spouses' => true, 'created_by' => $this->paul->id]);
    }

    private function person(string $name, bool $family, ?User $by = null): Person
    {
        $person = Person::factory()->create(['user_id' => ($by ?? $this->paul)->id, 'name' => $name, 'birth_date' => '1985-01-01',
            'gender' => 'M', 'father_id' => null, 'mother_id' => null, 'death_date' => null, 'in_family_directory' => $family]);
        $family ? $person->circles()->syncWithoutDetaching([$this->family->id]) : $person->circles()->detach();

        return $person;
    }

    private function seesBranchAlbum(User $user): bool
    {
        $this->app->forgetScopedInstances();

        return Album::accessibleBy($user->fresh())->whereKey($this->branchAlbum->id)->exists();
    }

    // ── L'arbre ─────────────────────────────────────────────────────────

    public function test_se_declarer_conjoint_ou_enfant_est_refuse(): void
    {
        [$paul, $x] = [$this->fiche['paul']->id, $this->fiche['xavier']->id];
        $this->actingAs($this->xavier);
        $this->postJson("/people/{$x}/spouse", ['spouse_id' => $paul])->assertUnprocessable()->assertJsonValidationErrors('person_id');
        $this->postJson("/people/{$paul}/spouse", ['spouse_id' => $x])->assertUnprocessable();
        $this->postJson("/people/{$x}/parent", ['parent_id' => $paul, 'parent_type' => 'father'])->assertUnprocessable();
        $this->postJson("/people/{$paul}/child", ['child_id' => $x])->assertUnprocessable();
        $this->postJson("/people/{$x}/events", ['type' => 'mariage', 'title' => 'Mariage', 'event_date' => '2020-01-01', 'spouse_id' => $paul])->assertUnprocessable();

        $this->assertSame(0, PersonRelationship::count());
        $this->assertSame(0, \App\Models\LifeEvent::count(), 'le moment est annulé avec l’union');
        $this->assertNull($this->fiche['xavier']->fresh()->father_id);
        $this->assertFalse($this->seesBranchAlbum($this->xavier));
    }

    public function test_un_ascendant_intermediaire_ou_une_fiche_neuve_ne_contournent_pas(): void
    {
        $this->actingAs($this->xavier);
        $dad = $this->person('Papa de Xavier', false, $this->xavier);
        $dad->circles()->attach($this->friends->id);
        $this->postJson("/people/{$this->fiche['xavier']->id}/parent", ['parent_id' => $dad->id, 'parent_type' => 'father'])->assertOk();
        // Son père à lui → enfant de Paul : lui-même entrerait dans la branche.
        $this->postJson("/people/{$dad->id}/parent", ['parent_id' => $this->fiche['paul']->id, 'parent_type' => 'father'])->assertUnprocessable();

        // Une fiche neuve reliée à Paul, puis « C'est moi » : il n'est pas de la famille.
        $double = $this->person('Xavier bis', false, $this->xavier);
        $double->circles()->attach($this->friends->id);
        $this->postJson("/people/{$double->id}/spouse", ['spouse_id' => $this->fiche['paul']->id])->assertUnprocessable();
        // Même si le lien existait, la fiche ne se prend pas.
        PersonRelationship::withoutEvents(fn () => PersonRelationship::create(['person1_id' => $double->id, 'person2_id' => $this->fiche['paul']->id, 'type' => 'spouse']));
        $this->postJson("/people/{$double->id}/set-self")->assertUnprocessable();
        $this->assertFalse($this->seesBranchAlbum($this->xavier));
    }

    public function test_un_autre_membre_de_la_famille_ajoute_le_lien(): void
    {
        $this->family->members()->attach($this->xavier->id);
        $this->fiche['xavier']->forceFill(['in_family_directory' => true])->save();
        $this->fiche['xavier']->circles()->attach($this->family->id);

        $this->actingAs($this->lea)->postJson("/people/{$this->fiche['paul']->id}/spouse", ['spouse_id' => $this->fiche['xavier']->id])->assertOk();
        $this->assertTrue($this->seesBranchAlbum($this->xavier));

        // Union terminée : il ne la rouvre pas lui-même.
        PersonRelationship::first()->forceFill(['end_date' => '2024-01-01'])->saveQuietly();
        $this->assertFalse($this->seesBranchAlbum($this->xavier));
        $this->actingAs($this->xavier->fresh());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        PersonRelationship::first()->update(['end_date' => null]);
    }

    public function test_chacun_complete_encore_son_arbre_avec_ses_fiches(): void
    {
        $this->actingAs($this->lea);
        $mum = $this->person('Maman de Léa', true, $this->lea);
        $this->postJson("/people/{$this->fiche['lea']->id}/parent", ['parent_id' => $mum->id, 'parent_type' => 'mother'])->assertOk();
        // Relier deux autres personnes de sa famille reste possible.
        $this->postJson("/people/{$mum->id}/spouse", ['spouse_id' => $this->fiche['paul']->id])->assertOk();
    }

    // ── Les cercles ─────────────────────────────────────────────────────

    public function test_un_compte_existant_est_invite_et_choisit(): void
    {
        $mine = Household::factory()->create(['name' => 'Chez Xavier', 'kind' => 'family', 'created_by' => $this->xavier->id]);
        $mine->addMember($this->xavier, $this->xavier, Household::ROLE_MANAGER);
        $invite = fn () => $this->actingAs($this->xavier)->postJson("/households/{$mine->id}/members", ['user_id' => $this->paul->id]);

        $invite()->assertCreated();
        $this->assertFalse($mine->isMember($this->paul));
        $this->get("/households/{$mine->id}")->assertInertia(fn ($p) => $p
            ->where('invitations.0.name', 'Paul')->where('members.0.email', null));
        $invitation = CircleInvitation::sole();

        // Ni un autre compte ni l'invitant ne répondent à sa place.
        $this->postJson("/circle-invitations/{$invitation->id}/accept")->assertNotFound();
        $this->actingAs($this->paul)->get('/dashboard')->assertInertia(fn ($p) => $p->where('circleInvitations.0.circle', 'Chez Xavier'));
        $this->postJson("/circle-invitations/{$invitation->id}/decline")->assertOk();
        $this->assertFalse($mine->isMember($this->paul));
        $invite()->assertUnprocessable(); // refus récent : pas de relance

        $this->travel(CircleInvitation::RETRY_DAYS + 1)->days();
        $invite()->assertCreated();
        $this->actingAs($this->paul)->postJson("/circle-invitations/{$invitation->id}/accept")->assertOk();
        $this->assertTrue($mine->isMember($this->paul));
        $this->assertSame(0, CircleInvitation::count());
    }

    public function test_une_invitation_s_annule_et_une_tablette_est_ajoutee_par_l_admin_seul(): void
    {
        $admin = User::factory()->admin()->create();
        $tablet = User::factory()->create(['simple_mode' => true]);
        $this->family->members()->attach($tablet->id);
        $other = Household::factory()->create(['kind' => 'family', 'created_by' => $this->lea->id]);
        $other->addMember($this->lea, $this->lea, Household::ROLE_MANAGER);

        $this->actingAs($this->lea)->postJson("/households/{$other->id}/members", ['user_id' => $tablet->id])->assertUnprocessable();
        $this->actingAs($admin)->postJson("/households/{$other->id}/members", ['user_id' => $tablet->id])->assertCreated();
        $this->assertTrue($other->isMember($tablet));

        $this->actingAs($this->lea)->postJson("/households/{$other->id}/members", ['user_id' => $this->paul->id])->assertCreated();
        $id = CircleInvitation::sole()->id;
        $this->actingAs($this->xavier)->deleteJson("/households/{$other->id}/invitations/{$id}")->assertForbidden();
        $this->actingAs($this->lea)->deleteJson("/households/{$other->id}/invitations/{$id}")->assertOk();
        $this->assertSame(0, CircleInvitation::count());
    }

    public function test_on_ne_prend_pas_les_fiches_des_autres_dans_son_cercle(): void
    {
        $mine = Household::factory()->create(['kind' => 'friends', 'created_by' => $this->xavier->id]);
        $mine->addMember($this->xavier, $this->xavier, Household::ROLE_MANAGER);
        $paul = $this->fiche['paul'];

        $this->actingAs($this->xavier)->postJson("/people/{$paul->id}/circles", ['household_id' => $mine->id])->assertForbidden();
        $this->postJson("/households/{$mine->id}/people", ['person_id' => $paul->id])->assertForbidden();
        $this->assertFalse($mine->people()->whereKey($paul->id)->exists());

        // La personne elle-même, et le responsable d'un cercle où elle est déjà.
        $this->assertTrue($paul->attachableBy($this->paul));
        $this->friends->setRole($this->xavier, Household::ROLE_MANAGER);
        $this->assertTrue($paul->fresh()->attachableBy($this->xavier));
        $this->assertFalse($this->fiche['lea']->attachableBy($this->xavier));
    }

    // ── Les photos ──────────────────────────────────────────────────────

    /** Photo de Paul dans un album partagé avec les personnes identifiées ; elle seule est dans le cercle. */
    private function taggedAlbum(): array
    {
        $photo = Media::factory()->create(['user_id' => $this->paul->id, 'type' => 'photo', 'taken_at' => '2019-07-01']);
        $this->friends->media()->attach($photo->id, ['added_by' => $this->paul->id]);
        $album = Album::factory()->create(['user_id' => $this->paul->id, 'name' => 'Privé']);
        $album->forceFill(['share_with_tagged' => true])->save();
        $album->media()->attach($photo->id);
        $face = DetectedFace::create(['media_id' => $photo->id, 'status' => 'unmatched', 'bounding_box' => ['x' => 10, 'y' => 10, 'width' => 20, 'height' => 20]]);

        return [$photo, $album, $face];
    }

    public function test_s_identifier_soi_meme_n_ouvre_rien_sans_confirmation(): void
    {
        [$photo, $album, $face] = $this->taggedAlbum();
        $x = $this->fiche['xavier'];
        $sees = fn () => [Media::accessibleBy($this->xavier->fresh())->whereKey($photo->id)->exists(), $album->fresh()->isAccessibleBy($this->xavier->fresh())];

        $this->actingAs($this->xavier)->postJson("/vision/faces/{$face->id}/match", ['person_id' => $x->id])->assertOk();
        $this->assertSame([true, false], $sees());
        // Recommencer n'y change rien ; exclu du cercle, la photo se ferme aussi.
        $this->postJson("/vision/faces/{$face->id}/match", ['person_id' => $x->id])->assertOk();
        $this->friends->media()->detach($photo->id);
        $this->assertSame([false, false], $sees());
        $this->postJson("/media/{$photo->id}/self-tags/{$x->id}", ['confirm' => true])->assertForbidden();

        $this->actingAs($this->paul)->get('/dashboard')->assertInertia(fn ($p) => $p
            ->where('selfTags.0.name', 'Xavier')->where('selfTags.0.albums', ['Privé']));
        $this->postJson("/media/{$photo->id}/self-tags/{$x->id}", ['confirm' => true])->assertOk();
        $this->assertSame([true, true], $sees());
        $this->assertSame([], app(SelfTags::class)->pendingFor($this->paul));
    }

    public function test_le_proprietaire_refuse_ou_un_autre_identifie(): void
    {
        [$photo, $album, $face] = $this->taggedAlbum();
        $x = $this->fiche['xavier'];
        $match = fn (User $by) => $this->actingAs($by)->postJson("/vision/faces/{$face->id}/match", ['person_id' => $x->id])->assertOk();

        $match($this->xavier);
        $this->actingAs($this->paul)->postJson("/media/{$photo->id}/self-tags/{$x->id}", ['confirm' => false])->assertOk();
        $this->assertNull($face->fresh()->person_id);
        $this->assertFalse($photo->people()->whereKey($x->id)->exists());

        $match($this->paul);
        $this->assertTrue($album->isAccessibleBy($this->xavier));
        $match($this->xavier); // déjà validé par Paul : rien n'est retiré
        $this->assertTrue($album->isAccessibleBy($this->xavier));
    }

    public function test_confirmer_une_reconnaissance_automatique_garde_la_photo_pas_l_album(): void
    {
        [$photo, $album, $face] = $this->taggedAlbum();
        app(FaceMatcher::class)->applyMatch($face, $this->fiche['xavier']->id);
        $this->actingAs($this->xavier)->postJson("/vision/faces/{$face->id}/match", ['person_id' => $this->fiche['xavier']->id])->assertOk();

        $this->assertFalse($album->isAccessibleBy($this->xavier));
        $this->friends->media()->detach($photo->id);
        $this->assertTrue(Media::accessibleBy($this->xavier)->whereKey($photo->id)->exists());
    }

    // ── Divers ──────────────────────────────────────────────────────────

    public function test_une_television_d_admin_n_ouvre_pas_l_administration(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->actingAs($admin)->withSession(['tv_device_id' => 'x'])->get('/admin')->assertForbidden();
        $this->actingAs($admin)->withSession(['tv_device_id' => 'x'])->get('/horizon')->assertForbidden();
    }

    public function test_les_notifications_ne_partent_que_vers_les_navigateurs(): void
    {
        $send = fn (string $url) => $this->actingAs($this->paul)->postJson('/push/subscriptions', ['endpoint' => $url, 'keys' => ['p256dh' => 'a', 'auth' => 'b']]);
        foreach (['http://redis:6379/', 'https://meilisearch:7700/x', 'https://push.apple.com.pirate.example/x', 'https://fcm.googleapis.com@redis/x'] as $url) {
            $send($url)->assertUnprocessable();
        }
        $send('https://web.push.apple.com/abc')->assertCreated();
    }
}
