<?php

namespace App\Services;

use App\Models\BranchShare;
use App\Models\Person;
use App\Models\PersonChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Les liens de l'arbre ouvrent des droits : être conjoint ou descendant de
 * quelqu'un donne accès à ce qui est partagé avec sa branche (BranchAccess).
 * On ne s'ouvre donc pas cet accès soi-même :
 *
 * 1. personne ne se relie LUI-MÊME (ni un de ses ascendants, ni sa fiche au
 *    moment de « C'est moi ») à une fiche existante : un autre membre de la
 *    famille s'en charge ;
 * 2. relier quelqu'un d'autre à une fiche de famille demande d'être de cette
 *    famille (un ami n'ajoute pas un conjoint à la fiche d'un ami).
 *
 * Les fiches qu'on vient de créer restent libres. L'admin et les commandes
 * console ne sont pas concernés. Appliqué par les observateurs de Person et
 * de PersonRelationship, donc quel que soit le chemin (fiche, quête, moment,
 * proposition acceptée, annulation).
 */
class BranchGuard
{
    /** $child va recevoir $parentId comme père ou mère. */
    public function parentLink(Person $child, string $parentId): void
    {
        if (! $user = $this->actor()) {
            return;
        }
        $access = new BranchAccess;
        $mine = $user->person_id ? $access->rootsOf($user->person_id) : ['direct' => [], 'spouse' => []];
        $mine = array_merge($mine['direct'], $mine['spouse']);

        if (in_array($child->id, $mine, true)) {
            $this->refuseForeign($user, $access->rootsOf($parentId)['direct'], $mine);
        }
        $this->ensureFamily($user, [$parentId]);
    }

    /** Union entre deux fiches. */
    public function spouseLink(string $a, string $b): void
    {
        if (! $user = $this->actor()) {
            return;
        }
        if ($user->person_id === $a || $user->person_id === $b) {
            $access = new BranchAccess;
            $mine = $access->rootsOf($user->person_id);
            $this->refuseForeign($user, $access->rootsOf($a === $user->person_id ? $b : $a)['direct'],
                array_merge($mine['direct'], $mine['spouse']));
        }
        $this->ensureFamily($user, [$a, $b]);
    }

    /** « C'est moi » : la fiche ne doit pas déjà être reliée à celles des autres. */
    public function selfLink(User $user, Person $person): void
    {
        if ($user->isAdmin()) {
            return;
        }
        $roots = (new BranchAccess)->rootsOf($person->id);
        $this->refuseForeign($user, array_merge($roots['direct'], $roots['spouse']), []);
    }

    /** Compte soumis aux règles, ou null (admin, console). */
    private function actor(): ?User
    {
        $user = auth()->user();
        if (! $user instanceof User || $user->isAdmin()) {
            return null;
        }
        // Il accepte la proposition d'un autre membre : c'est bien quelqu'un
        // d'autre qui ajoute le lien (et sa famille a la main sur la fiche).
        $proposal = PersonChange::currentProposal();

        return $proposal && $proposal->origin !== 'dispute' && $proposal->user_id !== $user->id ? null : $user;
    }

    /**
     * @param  list<string>  $gained  branches que le compte obtiendrait
     * @param  list<string>  $known  celles dont il fait déjà partie
     */
    private function refuseForeign(User $user, array $gained, array $known): void
    {
        $gained = array_values(array_diff($gained, $known));
        if ($gained === []) {
            return;
        }
        $foreign = Person::withTrashed()->whereIn('id', $gained)->where('user_id', '!=', $user->id)->exists()
            // Même créée par lui : quelqu'un y a partagé des choses.
            || BranchShare::whereIn('person_id', $gained)
                ->where(fn ($q) => $q->whereNull('created_by')->orWhere('created_by', '!=', $user->id))->exists();
        if ($foreign) {
            throw ValidationException::withMessages([
                'person_id' => __('Vous ne pouvez pas relier vous-même votre fiche à cette personne : demandez à un autre membre de la famille de le faire.'),
            ]);
        }
    }

    /** @param  list<string>  $ids fiches dont la branche s'agrandit */
    private function ensureFamily(User $user, array $ids): void
    {
        $foreign = Person::query()->whereIn('id', $ids)
            ->where('in_family_directory', true)
            ->where('user_id', '!=', $user->id)
            ->when($user->person_id, fn ($q, $self) => $q->where('id', '!=', $self));
        if ($user->canSeeFamilyDirectory() && $user->usesSharedFamilyDirectory()) {
            return; // une seule famille, sans cercle : répertoire commun
        }
        $foreign->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('household_person as hp')
            ->whereColumn('hp.person_id', 'people.id')
            ->whereIn('hp.household_id', $user->familyCircleIds()));
        if ($foreign->exists()) {
            throw ValidationException::withMessages([
                'person_id' => __('Seul un membre de sa famille peut relier cette personne dans l’arbre.'),
            ]);
        }
    }
}
