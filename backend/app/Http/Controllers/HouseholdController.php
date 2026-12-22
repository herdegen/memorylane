<?php

namespace App\Http\Controllers;

use App\Models\CircleInvitation;
use App\Models\Household;
use App\Models\Person;
use App\Models\User;
use App\Notifications\Push\CircleInvitationReceived;
use App\Notifications\Push\PushNotification;
use App\Services\PushNotifier;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Cercles (foyers) famille ou amis : appartenance, galerie partagée (pivot
 * household_media) et cercle courant. Création et gestion des membres
 * réservées aux administrateurs.
 */
class HouseholdController extends Controller
{
    /** Photos du cercle affichées d'abord, puis ajoutées à chaque « Voir plus ». */
    private const GALLERY_PAGE = 60;

    public function __construct(protected MediaService $mediaService)
    {
    }

    /**
     * Cercles de l'utilisateur (l'admin les voit tous, pour les gérer).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $households = ($user->isAdmin() ? Household::query() : Household::forUser($user))
            ->withCount('members')
            ->with('creator:id,name')
            ->orderBy('name')
            ->get()
            ->map(fn (Household $h) => [
                'id' => $h->id,
                'name' => $h->name,
                'kind' => $h->kind,
                'invite_policy' => $h->invite_policy,
                'members_count' => $h->members_count,
                'is_member' => $h->isMember($user),
                'is_creator' => $h->created_by === $request->user()->id,
                'creator_name' => $h->creator?->name,
            ]);

        if ($request->wantsJson()) {
            return response()->json($households);
        }

        return Inertia::render('Households/Index', [
            'households' => $households,
            'canManage' => Gate::allows('create', Household::class),
            // Plusieurs familles par installation : chacun peut créer la sienne.
            'canCreateFamily' => true,
            'canSkipJoin' => $user->isAdmin(),
            'defaultKind' => config('memorylane.default_mode'),
        ]);
    }

    /**
     * Crée un cercle (admin) ; l'admin en fait partie sauf s'il le refuse.
     */
    public function store(Request $request)
    {
        Gate::authorize('create', Household::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['nullable', 'in:'.Household::KIND_FAMILY.','.Household::KIND_FRIENDS],
            'join' => ['nullable', 'boolean'],
        ]);

        $kind = $validated['kind'] ?? config('memorylane.default_mode');
        // Chacun crée sa famille ou son groupe d'amis, et en fait partie ;
        // l'admin peut créer un cercle sans y entrer.
        if (! $request->user()->isAdmin()) {
            $validated['join'] = true;
        }
        $household = Household::create([
            'name' => $validated['name'],
            'kind' => $kind,
            'invite_policy' => Household::defaultInvitePolicy($kind),
            'created_by' => $request->user()->id,
        ]);

        if ($validated['join'] ?? true) {
            // Le créateur en est le premier responsable.
            $household->addMember($request->user(), $request->user(), Household::ROLE_MANAGER);
        }

        if ($request->wantsJson()) {
            return response()->json(['id' => $household->id], 201);
        }

        return redirect()->route('households.show', $household->id);
    }

    /**
     * Détail d'un foyer : membres (et, en 2b, médias partagés).
     */
    public function show(Request $request, Household $household)
    {
        Gate::authorize('view', $household);

        $isCreator = $household->created_by === $request->user()->id;
        $canManage = Gate::allows('manageMembers', $household);

        $members = $household->members()->orderBy('name')->get()->map(fn (User $u) => [
            'user_id' => $u->id,
            'name' => $u->name,
            // E-mail des membres : visible de l'admin seul, comme ailleurs.
            'email' => $request->user()->isAdmin() ? $u->email : null,
            'is_creator' => $u->id === $household->created_by,
            'is_manager' => $u->pivot->role === Household::ROLE_MANAGER,
        ]);

        // Galerie du foyer : les médias partagés par les membres, plus
        // récents d'abord. Les URLs passent par les routes protégées
        // (MediaPolicy::view couvre la branche foyer de accessibleBy).
        // Par paquets : toute la galerie d'un coup (2 000 photos) mettait 8 s et
        // rendait la page interminable.
        $mediaTotal = $household->media()->count();
        $mediaShown = min(max((int) $request->query('photos', self::GALLERY_PAGE), self::GALLERY_PAGE), 1200);
        $media = $household->media()
            ->with(['conversions', 'user:id,name'])
            ->orderByRaw('taken_at DESC NULLS LAST')
            ->orderByDesc('uploaded_at')
            ->orderBy('media.id')
            ->limit($mediaShown)
            ->get();

        $this->mediaService->hydrateSignedUrls($media);

        $userId = $request->user()->id;
        $media->each(function ($m) use ($userId) {
            $m->is_mine = $m->user_id === $userId;
            $m->shared_by = $m->pivot?->added_by;
        });

        return Inertia::render('Households/Show', [
            'household' => [
                'id' => $household->id,
                'name' => $household->name,
                'kind' => $household->kind,
                'invite_policy' => $household->invite_policy,
                'can_invite' => Gate::allows('addMembers', $household),
                'is_creator' => $isCreator,
                'is_member' => $household->isMember($request->user()),
                'can_manage' => $canManage,
                'is_manager' => $household->isManager($request->user()),
                'is_current' => $request->user()->currentCircle()?->id === $household->id,
                // Famille : nombre de fiches (« Pour bien démarrer » tant qu'elle est presque vide).
                'family_people' => $household->isFamily() ? $household->people()->where('people.in_family_directory', true)->count() : null,
                // Fermeture demandée : date et auteur.
                'closes_on' => $household->closure_requested_at?->copy()->addDays(\App\Services\FamilyClosure::DAYS)->toDateString(),
                'closure_by' => $household->closure_requested_by ? User::find($household->closure_requested_by)?->name : null,
            ],
            'members' => $members,
            // Comptes invités qui n'ont pas encore répondu.
            'invitations' => Gate::allows('addMembers', $household)
                ? CircleInvitation::pending()->where('household_id', $household->id)->with('user:id,name')->oldest()->get()
                    ->map(fn (CircleInvitation $i) => ['id' => $i->id, 'name' => $i->user->name,
                        'can_cancel' => $canManage || $i->invited_by === $request->user()->id])
                : [],
            'media' => $media,
            'mediaTotal' => $mediaTotal,
            // Cercle d'amis : ses fiches (visibles de ses membres).
            'people' => $household->isFriends()
                ? $household->people()->orderBy('name')->get(['people.id', 'people.name'])
                    ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()
                : [],
        ]);
    }

    /**
     * Nomme un membre responsable du cercle, ou lui retire ce rôle. Le cercle
     * garde toujours au moins un responsable.
     */
    public function setRole(Request $request, Household $household, User $user)
    {
        Gate::authorize('manageMembers', $household);
        $validated = $request->validate(['role' => ['required', 'in:'.Household::ROLE_MANAGER.','.Household::ROLE_MEMBER]]);
        abort_unless($household->isMember($user), 404);

        if ($validated['role'] === Household::ROLE_MEMBER && $household->isManager($user)
            && $household->managers()->where('users.id', '!=', $user->id)->doesntExist()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'role' => __('Le cercle doit garder au moins un responsable : nommez-en un autre d’abord.'),
            ]);
        }

        $household->setRole($user, $validated['role']);

        return response()->json(['ok' => true]);
    }

    /** Demander la fermeture d'une famille (un responsable) : 30 jours pour la reprendre. */
    public function requestClosure(Request $request, Household $household, \App\Services\FamilyClosure $closure)
    {
        Gate::authorize('update', $household);
        abort_unless($household->isFamily() && ! $household->closure_requested_at, 422);
        $closure->request($household, $request->user());

        return response()->json(['closes_on' => $closure->closesOn($household)?->toDateString()]);
    }

    /** Annuler la fermeture (un responsable). */
    public function cancelClosure(Request $request, Household $household, \App\Services\FamilyClosure $closure)
    {
        Gate::authorize('update', $household);
        $closure->cancel($household);

        return response()->json(['ok' => true]);
    }

    /** Reprendre une famille qui allait fermer (un membre) : il en devient responsable. */
    public function takeOver(Request $request, Household $household, \App\Services\FamilyClosure $closure)
    {
        abort_unless($household->isFamily() && $household->closure_requested_at && $household->isMember($request->user()), 422);
        $closure->takeOver($household, $request->user());

        return response()->json(['ok' => true]);
    }

    /**
     * Personnes à reprendre dans une famille (« Pour bien démarrer » : partager
     * une branche de ses autres familles) : fiches de famille qu'il voit, pas
     * encore dans celle-ci, par nom.
     */
    public function branchCandidates(Request $request, Household $household)
    {
        abort_unless($household->isFamily() && $household->allowsInvitesFrom($request->user()), 403);
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        return response()->json(Person::visibleTo($request->user())
            ->where('people.in_family_directory', true)
            ->whereDoesntHave('circles', fn ($c) => $c->whereKey($household->id))
            ->whereUnaccentLike('people.name', $q)
            ->orderBy('people.name')
            ->limit(8)
            ->get(['people.id', 'people.name', 'people.birth_date', 'people.death_date'])
            ->map(fn (Person $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'years' => trim(($p->birth_date?->year ?? '').($p->death_date ? '–'.$p->death_date->year : ''), '–'),
            ]));
    }

    /**
     * Comptes candidats à l'invitation (recherche nom/email), hors membres.
     */
    public function inviteCandidates(Request $request, Household $household)
    {
        Gate::authorize('addMembers', $household);

        $q = trim((string) $request->query('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $excluded = $household->members()->pluck('users.id')
            ->merge(CircleInvitation::pending()->where('household_id', $household->id)->pluck('user_id'))->all();
        $viewer = $request->user();

        // Seulement des personnes qui partagent déjà un cercle avec moi
        // (tous pour l'admin) ; e-mail visible de l'admin seul.
        $users = User::realPeople()
            ->visibleTo($viewer)
            ->whereNotIn('id', $excluded)
            ->whereUnaccentLike($viewer->isAdmin() ? ['name', 'email'] : 'name', $q)
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'email'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $viewer->isAdmin() ? $u->email : null]);

        return response()->json($users);
    }

    /**
     * Invite un compte existant : il entre dans le cercle quand il accepte
     * (cf. CircleInvitationController). Une tablette ou un compte « en
     * mémoire » ne peut pas répondre : seul l'admin l'ajoute, directement.
     */
    public function invite(Request $request, Household $household, PushNotifier $push)
    {
        Gate::authorize('addMembers', $household);

        $validated = $request->validate([
            'user_id' => ['required', 'uuid', 'exists:users,id'],
        ]);

        $invitee = User::findOrFail($validated['user_id']);
        // Seulement un compte qu'on connaît déjà (un cercle en commun), comme
        // la recherche de candidats ; l'admin : tous.
        $viewer = $request->user();
        abort_unless($viewer->isAdmin() || User::visibleTo($viewer)->whereKey($invitee->id)->exists(), 404);
        if ($household->isMember($invitee)) {
            return response()->json(['message' => __('Déjà membre du cercle.')]);
        }
        if (! User::realPeople()->whereKey($invitee->id)->exists()) {
            abort_unless($viewer->isAdmin(), 422, __('Seul un administrateur peut ajouter ce compte.'));
            $household->addMember($invitee, $viewer);

            return response()->json(['message' => __('Membre ajouté.')], 201);
        }

        $invitation = CircleInvitation::firstOrNew(['household_id' => $household->id, 'user_id' => $invitee->id]);
        abort_if($invitation->declined_at?->gt(now()->subDays(CircleInvitation::RETRY_DAYS)) && ! $viewer->isAdmin(), 422,
            __('Cette personne a refusé l’invitation récemment.'));
        if (! $invitation->exists || $invitation->declined_at) {
            $invitation->fill(['invited_by' => $viewer->id, 'declined_at' => null])->save();
            $push->social(
                $invitee,
                new CircleInvitationReceived(PushNotification::firstName($request->user()->name), $household->name, $household->id),
                $request->user(),
            );
        }

        return response()->json(['message' => __('Invitation envoyée : :name doit accepter.', ['name' => $invitee->name])], 201);
    }

    /**
     * Retire un membre (admin).
     */
    /** Ce que le retrait de ce membre concerne (mêmes choix qu'un départ). */
    public function removalSummary(Request $request, Household $household, User $user)
    {
        Gate::authorize('manageMembers', $household);
        abort_unless($household->isMember($user), 404);

        return response()->json(app(\App\Services\DepartureService::class)->circleSummary($user, $household));
    }

    /**
     * Retirer un membre : comme un départ, mais c'est le responsable qui
     * choisit (ses photos restent au cercle ou en sont retirées, successeur
     * s'il avait créé le groupe) ; la personne est prévenue par mail.
     */
    public function removeMember(Request $request, Household $household, User $user)
    {
        Gate::authorize('manageMembers', $household);
        abort_unless($household->isMember($user), 404);
        abort_if($user->id === $request->user()->id, 422, __('Pour vous-même, utilisez « Quitter le cercle ».'));
        $data = $request->validate([
            'photos' => ['nullable', \Illuminate\Validation\Rule::in(['keep', 'withdraw'])],
            'successor_id' => ['nullable', 'uuid'],
        ]);
        $photos = $data['photos'] ?? 'keep';

        app(\App\Services\DepartureService::class)->leaveCircle($user, $household, $photos, $data['successor_id'] ?? null);

        if (! $user->isMemorial() && $user->email) {
            $user->notify(new \App\Notifications\RemovedFromCircle($household->name, $request->user()->name, $photos === 'withdraw'));
        }

        return response()->json(['message' => __('Membre retiré.')]);
    }

    /**
     * L'utilisateur quitte le foyer (le créateur doit plutôt le supprimer).
     */
    /** Ce que le départ de ce cercle concerne (écran de confirmation). */
    public function leaveSummary(Request $request, Household $household)
    {
        abort_unless($household->isMember($request->user()), 403);

        return response()->json(app(\App\Services\DepartureService::class)->circleSummary($request->user(), $household));
    }

    /**
     * Quitter le cercle : mes photos et albums partagés y restent (« keep »)
     * ou en sont retirés (« withdraw ») ; le créateur d'un groupe d'amis
     * désigne qui le reprend ; le dernier membre ferme le groupe.
     */
    public function leave(Request $request, Household $household)
    {
        abort_unless($household->isMember($request->user()), 403);
        $data = $request->validate([
            'photos' => ['nullable', \Illuminate\Validation\Rule::in(['keep', 'withdraw'])],
            'successor_id' => ['nullable', 'uuid'],
        ]);

        app(\App\Services\DepartureService::class)->leaveCircle(
            $request->user(), $household, $data['photos'] ?? 'keep', $data['successor_id'] ?? null,
        );

        return response()->json(['message' => __('Vous avez quitté le cercle.')]);
    }

    /**
     * Supprime le foyer (créateur uniquement).
     */
    public function destroy(Request $request, Household $household)
    {
        Gate::authorize('delete', $household);

        // Une famille ne s'efface pas d'un clic : elle se ferme en 30 jours
        // (ses membres peuvent la reprendre) ; l'admin la ferme tout de suite.
        if ($household->isFamily()) {
            abort_unless($request->user()->isAdmin(), 422, __('Une famille se ferme en 30 jours : utilisez « Fermer la famille ».'));
            app(\App\Services\FamilyClosure::class)->close($household);
        } else {
            $household->delete();
        }

        if ($request->wantsJson()) {
            return response()->json(['message' => __('Foyer supprimé.')]);
        }

        return redirect()->route('households.index');
    }

    /**
     * Réglages du cercle (admin) : nom, qui peut inviter.
     */
    public function update(Request $request, Household $household)
    {
        Gate::authorize('update', $household);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'invite_policy' => ['sometimes', 'in:'.Household::INVITE_EVERYONE.','.Household::INVITE_ADMIN],
        ]);

        $household->update($validated);

        return response()->json(['message' => __('Cercle mis à jour.')]);
    }

    /**
     * Choisit le cercle courant (sélecteur de l'en-tête) : le mode, la liste
     * des personnes, le réseau et les quêtes suivent ce cercle.
     */
    public function switchCurrent(Request $request)
    {
        $validated = $request->validate([
            'household_id' => ['required', 'uuid'],
        ]);

        $user = $request->user();
        abort_unless($user->circles()->contains('id', $validated['household_id']), 403);

        $user->forceFill(['current_household_id' => $validated['household_id']])->save();

        // Depuis la page d'un album (propre au cercle quitté) : la liste des
        // albums du nouveau cercle plutôt que cet album.
        $previous = (string) parse_url(url()->previous(), PHP_URL_PATH);
        if (preg_match('#^/albums/[^/]+/?$#', $previous)) {
            return redirect()->route('albums.index');
        }

        // Depuis la fiche d'une personne absente du nouveau cercle : retour à
        // la liste (Personnes / Amis) du cercle choisi.
        if (preg_match('#^/people/([0-9a-f-]{36})/?$#i', $previous, $m)) {
            $fresh = $user->fresh();
            if (! \App\Models\Person::inContext($fresh)->whereKey($m[1])->exists()) {
                return redirect()->route('people.index')
                    ->with('success', __('Cette personne ne fait pas partie de « :circle ».', ['circle' => $fresh->currentCircle()?->name]));
            }
        }

        return redirect()->back();
    }

    /**
     * Fiches existantes rattachables à un cercle d'amis (recherche par nom,
     * hors fiches déjà rattachées). Admin : il voit toutes les fiches.
     */
    public function personCandidates(Request $request, Household $household)
    {
        Gate::authorize('manageMembers', $household);
        abort_unless($household->isFriends(), 422, __('Seuls les cercles d\'amis ont des fiches rattachées.'));

        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $people = \App\Models\Person::visibleTo($request->user())
            ->whereNotIn('people.id', $household->people()->pluck('people.id'))
            ->whereUnaccentLike('name', $q)
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name']);

        return response()->json($people);
    }

    /**
     * Rattache une fiche existante à un cercle d'amis : ses membres la voient
     * désormais (elle reste dans le répertoire familial si elle y était).
     */
    public function addPerson(Request $request, Household $household)
    {
        Gate::authorize('manageMembers', $household);
        abort_unless($household->isFriends(), 422, __('Seuls les cercles d\'amis ont des fiches rattachées.'));

        $validated = $request->validate([
            'person_id' => ['required', 'uuid', new \App\Rules\VisiblePerson],
        ]);

        abort_unless(Person::findOrFail($validated['person_id'])->attachableBy($request->user()), 403, __('Vous ne pouvez pas ajouter cette fiche à ce cercle.'));

        $household->people()->syncWithoutDetaching([
            $validated['person_id'] => ['added_by' => $request->user()->id],
        ]);

        return response()->json(['message' => __('Fiche ajoutée au cercle.')], 201);
    }

    public function removePerson(Request $request, Household $household, string $personId)
    {
        Gate::authorize('manageMembers', $household);

        $household->people()->detach($personId);

        return response()->json(['message' => __('Fiche retirée du cercle.')]);
    }
}
