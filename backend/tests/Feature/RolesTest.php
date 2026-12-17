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
        foreach (['/admin', '/admin/duplicates', '/admin/similar-media', '/admin/disputed-faces', '/admin/duplicate-faces', '/admin/person-faces', '/admin/research-questions', '/admin/person-changes', '/admin/invitations'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/admin')->assertDontSee('Importer un GEDCOM');
        $this->actingAs($this->admin)->get('/admin')->assertSee('Importer un GEDCOM');
        $this->actingAs($this->annick);
        foreach (['/admin/users', '/admin/roles', '/admin/'.\App\Filament\Pages\SiteSettingsPage::getSlug(), '/admin/tags', '/admin/invitations/create', '/horizon'] as $url) {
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
}
