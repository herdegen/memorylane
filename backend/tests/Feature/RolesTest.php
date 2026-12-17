<?php

namespace Tests\Feature;

use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Models\Household;
use App\Models\Invitation;
use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\Person;
use App\Models\Role;
use App\Models\Story;
use App\Models\Tag;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Rôles paramétrables : des droits en plus, cochés par l'admin, valables sur
 * ce que le compte voit déjà. Annick (éditrice) dans la famille A ; Bruno,
 * simple membre de la même famille ; Zoé, d'une autre famille.
 */
class RolesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $annick;

    private User $bruno;

    private User $zoe;

    private Household $family;

    private Household $other;

    private Person $fiche;

    private Role $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        Mail::fake();
        $this->admin = User::factory()->admin()->create();
        $this->editor = Role::where('name', 'Éditeur')->sole();
        $this->annick = User::factory()->create(['name' => 'Annick', 'role_id' => $this->editor->id]);
        [$this->bruno, $this->zoe] = User::factory()->count(2)->create()->all();
        $this->family = Household::factory()->create(['kind' => 'family', 'created_by' => $this->admin->id, 'invite_policy' => 'admin']);
        $this->other = Household::factory()->create(['kind' => 'family', 'created_by' => $this->zoe->id]);
        $this->family->members()->attach([$this->annick->id, $this->bruno->id]);
        $this->other->members()->attach($this->zoe->id);
        $this->fiche = $this->person($this->family, $this->bruno, 'Geneviève Christ');
    }

    private function person(Household $h, User $by, string $name): Person
    {
        $p = Person::factory()->create(['user_id' => $by->id, 'name' => $name, 'birth_date' => '1950-01-01', 'death_date' => null]);
        $p->circles()->sync([$h->id]);

        return $p;
    }

    private function story(Person $main, User $author): Story
    {
        $story = Story::create(['user_id' => $author->id, 'title' => 'Le magasin', 'kind' => 'memory', 'published_at' => now()]);
        $story->people()->attach($main->id, ['is_main' => true]);

        return $story;
    }

    public function test_le_role_editeur_prepare_a_tous_les_droits(): void
    {
        $this->assertEqualsCanonicalizing(Permissions::all(), $this->editor->permissions);
        $this->assertSame(Permissions::all(), $this->annick->permissions());
        $this->assertSame([], $this->bruno->permissions());
        $this->assertSame(Permissions::all(), $this->admin->permissions());
    }

    public function test_histoires_de_tout_le_monde_mais_seulement_celles_qu_elle_voit(): void
    {
        $story = $this->story($this->fiche, $this->bruno);
        $elsewhere = $this->story($this->person($this->other, $this->zoe, 'Chez Zoé'), $this->zoe);

        $this->actingAs($this->annick)->get("/stories/{$story->id}/edit")->assertOk();
        $this->assertTrue($story->canEdit($this->annick) && $story->canManageEditors($this->annick) && $story->canDelete($this->annick));
        $this->assertFalse($elsewhere->canEdit($this->annick));
        $this->actingAs($this->bruno);
        $other = $this->story($this->fiche, $this->admin);
        $this->get("/stories/{$other->id}/edit")->assertForbidden();

        // Seulement « modifier » : elle ne supprime pas.
        $this->editor->update(['permissions' => ['stories.edit']]);
        $annick = $this->annick->fresh();
        $this->assertTrue($story->canEdit($annick));
        $this->assertFalse($story->canDelete($annick));
        $this->actingAs($annick)->delete("/stories/{$story->id}")->assertForbidden();
    }

    public function test_fiches_moments_tags(): void
    {
        $event = LifeEvent::create(['person_id' => $this->fiche->id, 'user_id' => $this->bruno->id, 'type' => 'job', 'title' => 'Commerçante', 'event_date' => '1980-01-01']);
        $tag = Tag::create(['name' => 'magasin']);

        $this->actingAs($this->annick)->deleteJson("/life-events/{$event->id}")->assertOk();
        $this->actingAs($this->annick)->putJson("/tags/{$tag->id}", ['name' => 'boutique'])->assertOk();
        $this->actingAs($this->annick)->deleteJson("/people/{$this->fiche->id}")->assertOk();
        $this->assertSoftDeleted($this->fiche);

        $fiche = $this->person($this->family, $this->admin, 'Autre');
        $this->actingAs($this->bruno)->deleteJson("/people/{$fiche->id}")->assertForbidden();
        $this->actingAs($this->bruno)->putJson("/tags/{$tag->id}", ['name' => 'x'])->assertForbidden();
    }

    public function test_invitation_d_un_autre_corrigee_ou_annulee(): void
    {
        $brother = $this->person($this->family, $this->admin, 'Frère');
        $invitation = Invitation::create(['email' => 'mauvais@example.fr', 'person_id' => $brother->id, 'household_id' => $this->family->id, 'invited_by' => $this->admin->id]);
        $invitation->forceFill(['token_hash' => 'x', 'expires_at' => now()->addDays(3)])->save();

        $this->actingAs($this->bruno)->get("/people/{$brother->id}")->assertInertia(fn ($p) => $p->missing('account.pendingInvitation.can_cancel'));
        $this->actingAs($this->bruno)->deleteJson("/people/{$brother->id}/invite")->assertForbidden();

        $this->actingAs($this->annick)->get("/people/{$brother->id}")->assertInertia(fn ($p) => $p
            ->where('account.pendingInvitation.can_cancel', true)->where('account.pendingInvitation.email', 'mauvais@example.fr'));
        $this->actingAs($this->annick)->patchJson("/people/{$brother->id}/invite", ['email' => 'bon@example.fr'])->assertOk();
        $this->actingAs($this->annick)->deleteJson("/people/{$brother->id}/invite")->assertOk();
        $this->assertNotNull($invitation->fresh()->revoked_at);

        // Cercle « admin seulement » : elle invite quand même dans sa famille, Bruno non.
        $cousin = $this->person($this->family, $this->admin, 'Cousine');
        $this->actingAs($this->bruno)->postJson("/people/{$cousin->id}/invite", ['email' => 'c@example.fr'])->assertUnprocessable();
        $this->actingAs($this->annick)->postJson("/people/{$cousin->id}/invite", ['email' => 'c@example.fr'])->assertCreated();
    }

    public function test_administration_seulement_ses_outils_et_ce_qu_elle_voit(): void
    {
        $this->actingAs($this->bruno)->get('/admin')->assertForbidden();

        $this->actingAs($this->annick);
        foreach (['/admin', '/admin/duplicates', '/admin/similar-media', '/admin/disputed-faces', '/admin/duplicate-faces', '/admin/person-faces', '/admin/research-questions', '/admin/person-changes', '/admin/invitations',
            \App\Filament\Resources\AlbumResource::getUrl(), \App\Filament\Resources\MediaResource::getUrl(), \App\Filament\Resources\FaceRecognitionResource::getUrl(), '/admin/tags', '/admin/users'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/admin')->assertDontSee('Importer un GEDCOM');
        $this->actingAs($this->admin)->get('/admin')->assertSee('Importer un GEDCOM');
        $this->actingAs($this->annick);
        foreach (['/admin/roles', '/admin/'.\App\Filament\Pages\SiteSettingsPage::getSlug(), '/admin/invitations/create', '/admin/users/create', \App\Filament\Resources\PersonResource::getUrl(), \App\Filament\Resources\HouseholdResource::getUrl(), '/horizon'] as $url) {
            $this->get($url)->assertForbidden();
        }

        // Doublons : ceux d'une autre famille n'apparaissent pas.
        $twin = fn (User $u) => Media::factory()->count(2)->create(['user_id' => $u->id, 'type' => 'photo', 'content_hash' => str_repeat($u->id[0], 64)]);
        $mine = $twin($this->annick);
        $theirs = $twin($this->zoe);
        Livewire::test(\App\Filament\Resources\DuplicateResource\Pages\ListDuplicates::class)
            ->assertCanSeeTableRecords($mine)->assertCanNotSeeTableRecords($theirs)
            ->assertTableBulkActionHidden('forceDelete');
    }

    public function test_un_role_partiel_ne_donne_que_ses_droits(): void
    {
        $role = Role::create(['name' => 'Histoires', 'permissions' => ['stories.edit', 'inconnu']]);
        $this->assertSame(['stories.edit'], $role->permissions);
        $this->bruno->update(['role_id' => $role->id]);
        $bruno = $this->bruno->fresh();

        $this->assertTrue($bruno->hasPermission('stories.edit'));
        $this->assertFalse($bruno->hasPermission('people.delete'));
        $this->actingAs($bruno)->get('/admin')->assertForbidden();
        // Tablette ou compte invité : jamais de droits en plus.
        $bruno->forceFill(['simple_mode' => true])->save();
        $this->assertFalse($bruno->fresh()->hasPermission('stories.edit'));
    }

    public function test_l_admin_coche_les_droits_d_un_role(): void
    {
        $this->actingAs($this->admin);
        $group = 'perm_'.md5('Contenus');
        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Correcteur', $group => ['stories.edit', 'tags.manage']])
            ->call('create')->assertHasNoFormErrors();
        $role = Role::where('name', 'Correcteur')->sole();
        $this->assertEqualsCanonicalizing(['stories.edit', 'tags.manage'], $role->permissions);

        Livewire::test(EditRole::class, ['record' => $role->id])
            ->assertFormSet([$group => ['stories.edit', 'tags.manage']])
            ->fillForm([$group => ['tags.manage']])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['tags.manage'], $role->fresh()->permissions);
    }

    public function test_nettoyage_et_vision_sans_les_photos_privees_de_l_admin(): void
    {
        $this->actingAs($this->annick);
        $hash = fn (string $c) => str_repeat($c, 64);
        $private = Media::factory()->count(2)->create(['user_id' => $this->admin->id, 'type' => 'photo', 'content_hash' => $hash('a')]);
        $shared = Media::factory()->count(2)->create(['user_id' => $this->admin->id, 'type' => 'photo', 'content_hash' => $hash('b')]);
        $this->family->media()->attach($shared->pluck('id'), ['added_by' => $this->admin->id]);

        Livewire::test(\App\Filament\Resources\DuplicateResource\Pages\ListDuplicates::class)
            ->assertCanSeeTableRecords($shared)->assertCanNotSeeTableRecords($private);
        Livewire::test(\App\Filament\Resources\FaceRecognitionResource\Pages\ListFaceRecognition::class)
            ->assertCanSeeTableRecords($shared)->assertCanNotSeeTableRecords($private);
        // Relancer (efface les visages) : pas sur une photo déjà analysée.
        $shared[0]->metadata()->create(['vision_status' => 'completed']);
        Livewire::test(\App\Filament\Resources\FaceRecognitionResource\Pages\ListFaceRecognition::class)
            ->assertTableActionHidden('reanalyzeDetection', $shared[0]->fresh())
            ->assertTableActionVisible('reanalyzeDetection', $shared[1])
            ->assertTableBulkActionHidden('reanalyzeDetection');
    }

    public function test_ses_albums_ses_medias_ses_invites_ses_invitations(): void
    {
        $this->actingAs($this->annick);
        $mine = \App\Models\Album::factory()->create(['user_id' => $this->annick->id]);
        $theirs = \App\Models\Album::factory()->create(['user_id' => $this->admin->id]);
        Livewire::test(\App\Filament\Resources\AlbumResource\Pages\ListAlbums::class)
            ->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
        $this->get(\App\Filament\Resources\AlbumResource::getUrl('edit', ['record' => $mine]))->assertOk()->assertDontSee('Propriétaire');
        $this->get(\App\Filament\Resources\AlbumResource::getUrl('edit', ['record' => $theirs]))->assertNotFound();

        $photo = Media::factory()->create(['user_id' => $this->annick->id]);
        $other = Media::factory()->create(['user_id' => $this->admin->id]);
        $this->family->media()->attach($other->id, ['added_by' => $this->admin->id]);
        Livewire::test(\App\Filament\Resources\MediaResource\Pages\ListMedia::class)
            ->assertCanSeeTableRecords([$photo])->assertCanNotSeeTableRecords([$other])
            ->assertTableBulkActionHidden('forceDelete');

        // Comptes : ceux qu'elle a fait entrer, en consultation.
        $brother = User::factory()->create(['name' => 'Son frère']);
        Invitation::create(['email' => 'frere@example.fr', 'person_id' => $this->fiche->id, 'household_id' => $this->family->id, 'invited_by' => $this->annick->id, 'user_id' => $brother->id]);
        Invitation::create(['email' => 'autre@example.fr', 'person_id' => $this->fiche->id, 'household_id' => $this->family->id, 'invited_by' => $this->admin->id, 'user_id' => $this->bruno->id]);
        Livewire::test(\App\Filament\Resources\UserResource\Pages\ListUsers::class)
            ->assertCanSeeTableRecords([$brother])->assertCanNotSeeTableRecords([$this->bruno, $this->admin, $this->zoe])
            ->assertTableActionHidden('impersonate', $brother)->assertTableActionHidden('removeAccount', $brother);
        $this->get(\App\Filament\Resources\UserResource::getUrl('edit', ['record' => $brother]))->assertForbidden();

        Livewire::test(\App\Filament\Resources\InvitationResource\Pages\ListInvitations::class)
            ->assertCanSeeTableRecords(Invitation::where('invited_by', $this->annick->id)->get())
            ->assertCanNotSeeTableRecords(Invitation::where('invited_by', $this->admin->id)->get());
    }

    // ── Audit de sécurité des rôles (2026-12-17) ────────────────────────

    public function test_corriger_l_invitation_d_un_admin_ne_permet_pas_de_prendre_le_compte(): void
    {
        $this->family->update(['invite_policy' => 'everyone']);
        $target = $this->person($this->family, $this->admin, 'Élodie');
        $dormant = User::factory()->create(['email' => 'elodie@example.fr', 'person_id' => $target->id, 'email_verified_at' => null, 'preferences' => null]);
        $this->family->members()->attach($dormant->id);
        $invitation = Invitation::create(['email' => 'elodie@example.fr', 'person_id' => $target->id, 'household_id' => $this->family->id, 'invited_by' => $this->admin->id]);
        $invitation->forceFill(['token_hash' => 'x', 'expires_at' => now()->addDays(3)])->save();

        $this->actingAs($this->annick)->patchJson("/people/{$target->id}/invite", ['email' => 'pirate@example.fr'])->assertOk();
        $invitation->refresh();
        $this->assertSame($this->annick->id, $invitation->invited_by, 'corrigée : elle devient la sienne');

        $new = app(\App\Services\InvitationService::class)->accept($invitation, ['name' => 'Pirate', 'password' => 'un-mot-de-passe']);
        $this->assertNotSame($dormant->id, $new->id);
        $this->assertSame('elodie@example.fr', $dormant->fresh()->email);
    }

    public function test_reglages_et_suppressions_definitives_restent_a_l_admin(): void
    {
        $this->actingAs($this->annick);
        Livewire::test(\App\Filament\Resources\InvitationResource\Pages\ListInvitations::class)->assertActionHidden('welcomeHousehold');
        Livewire::test(\App\Filament\Resources\SimilarMediaResource\Pages\ListSimilarMedia::class)->assertActionHidden('recluster');
        Livewire::test(\App\Filament\Resources\DuplicateFaceResource\Pages\ListDuplicateFaces::class)->assertActionHidden('applyClear');
        $photo = Media::factory()->create(['user_id' => $this->annick->id]);
        $photo->delete();
        Livewire::test(\App\Filament\Resources\MediaResource\Pages\EditMedia::class, ['record' => $photo->id])->assertActionHidden('forceDelete');
        $album = \App\Models\Album::factory()->create(['user_id' => $this->annick->id]);
        Livewire::test(\App\Filament\Resources\AlbumResource\Pages\EditAlbum::class, ['record' => $album->id])->assertActionHidden('forceDelete');
    }

    public function test_corbeille_des_doublons_seulement_sur_ses_photos(): void
    {
        $shared = Media::factory()->count(2)->create(['user_id' => $this->admin->id, 'type' => 'photo', 'content_hash' => str_repeat('c', 64)]);
        $this->family->media()->attach($shared->pluck('id'), ['added_by' => $this->admin->id]);

        $this->actingAs($this->annick);
        Livewire::test(\App\Filament\Resources\DuplicateResource\Pages\ListDuplicates::class)
            ->callTableBulkAction('trash', $shared)->callTableBulkAction('keepBest', $shared);
        $this->assertSame(0, Media::onlyTrashed()->count());
    }

    public function test_visages_jamais_une_fiche_invisible(): void
    {
        $hidden = $this->person($this->other, $this->zoe, 'Inconnu de Zoé');
        $this->actingAs($this->annick);
        $page = Livewire::withQueryParams(['filters' => ['person' => ['value' => $hidden->id]]])
            ->test(\App\Filament\Resources\PersonFaceResource\Pages\ListPersonFaces::class);
        $page->assertDontSee('Inconnu de Zoé');
    }

    public function test_droits_de_suppression_limites_a_ses_familles_et_a_ce_qu_elle_voit(): void
    {
        // Fiche d'une autre famille, vue par un cercle d'amis commun.
        $friends = Household::factory()->create(['kind' => 'friends', 'created_by' => $this->zoe->id]);
        $friends->members()->attach([$this->zoe->id, $this->annick->id]);
        $zoeFiche = $this->person($this->other, $this->zoe, 'Zoé');
        $zoeFiche->circles()->attach($friends->id);
        $this->actingAs($this->annick)->get("/people/{$zoeFiche->id}")->assertOk();
        $this->deleteJson("/people/{$zoeFiche->id}")->assertForbidden();
        $event = LifeEvent::create(['person_id' => $zoeFiche->id, 'user_id' => $this->zoe->id, 'type' => 'job', 'title' => 'Métier', 'event_date' => '1990-01-01']);
        $this->deleteJson("/life-events/{$event->id}")->assertForbidden();

        // Tag posé seulement sur une photo privée d'un autre compte.
        $tag = Tag::create(['name' => 'secret']);
        $tag->media()->attach(Media::factory()->create(['user_id' => $this->zoe->id])->id);
        $this->putJson("/tags/{$tag->id}", ['name' => 'x'])->assertForbidden();
        $this->deleteJson("/tags/{$tag->id}")->assertForbidden();
    }

    public function test_elle_choisit_les_co_auteurs_mais_ne_s_ajoute_pas_elle_meme(): void
    {
        $story = $this->story($this->fiche, $this->bruno);
        $request = new \Illuminate\Http\Request;
        $method = new \ReflectionMethod(\App\Http\Controllers\StoryController::class, 'syncEditors');
        $this->actingAs($this->annick);
        $method->invoke(app(\App\Http\Controllers\StoryController::class), $story, [$this->annick->id], $this->annick);
        $this->assertFalse($story->editors()->whereKey($this->annick->id)->exists());
    }
}
