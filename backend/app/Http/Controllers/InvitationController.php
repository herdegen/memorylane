<?php

namespace App\Http\Controllers;

use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\Person;
use App\Models\User;
use App\Services\InvitationService;
use App\Services\PersonPortraitService;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Invitations : page d'arrivée publique « Créer mon accès » (/bienvenue/…)
 * et envoi d'une invitation par un membre depuis la fiche d'un proche.
 */
class InvitationController extends Controller
{
    /** Invitations qu'un membre peut envoyer par jour. */
    private const MEMBER_DAILY_LIMIT = 10;

    /** Droit « gérer les invitations » : une limite plus haute, mais une limite. */
    private const MANAGER_DAILY_LIMIT = 40;

    public function __construct(private InvitationService $invitations) {}

    /**
     * Page d'arrivée du lien reçu par mail.
     */
    public function show(Request $request, string $token, PersonPortraitService $portraits)
    {
        $invitation = Invitation::findByToken($token);

        if (! $invitation || ! $invitation->isUsable()) {
            return Inertia::render('Auth/Welcome', [
                'state' => $invitation?->status() ?? 'invalid',
            ]);
        }

        // Première visite : la page s'ouvre dans la langue de l'invitation
        // (le sélecteur de langue reste là pour en changer).
        if (Locales::supports($invitation->locale) && ! $request->user() && ! $request->session()->has('locale')
            && app()->getLocale() !== $invitation->locale) {
            $request->session()->put('locale', $invitation->locale);

            return redirect()->route('invitations.show', $token);
        }

        $person = $invitation->person;
        $firstName = InvitationMail::firstName($person->first_name ?: $person->name);
        $lastName = $person->last_name ? mb_convert_case(mb_strtolower($person->last_name), MB_CASE_TITLE) : null;

        return Inertia::render('Auth/Welcome', [
            'state' => 'ok',
            'token' => $token,
            'formal' => $invitation->formal,
            'email' => $invitation->email,
            'inviter' => $invitation->inviter ? InvitationMail::firstName($invitation->inviter->name) : null,
            'person' => [
                'first_name' => $firstName,
                'name' => InvitationMail::prettyName($person),
                'birth_year' => $person->birth_date?->year,
                'portrait' => $portraits->dataUri($person, 200),
            ],
            'suggestedName' => trim($firstName.' '.$lastName),
            // Invitation dans un cercle d'amis : on parle du cercle, pas de l'arbre.
            'friendsCircle' => $invitation->household?->isFriends() ? $invitation->household->name : null,
            'loggedInAs' => $request->user()?->name,
        ]);
    }

    /**
     * Crée le compte et connecte la personne.
     */
    public function accept(Request $request, string $token)
    {
        $invitation = Invitation::findByToken($token);
        abort_unless($invitation && $invitation->isUsable(), 410, __('Cette invitation n\'est plus valable.'));

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], [
            'name.required' => __('Indiquez votre prénom et votre nom.'),
            'password.required' => __('Choisissez un mot de passe.'),
            'password.confirmed' => __('Les deux mots de passe ne correspondent pas.'),
            'password.min' => __('Le mot de passe doit faire au moins 8 caractères.'),
        ]);

        $user = $this->invitations->accept($invitation, $data);

        // Un autre compte ouvert sur cet appareil (ex. l'admin qui teste).
        if (Auth::check()) {
            Auth::logout();
        }
        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with(
            'success',
            __('Bienvenue sur MemoryLane, :name !', ['name' => InvitationMail::firstName($user->name)])
        );
    }

    /**
     * Un membre invite un proche depuis sa fiche.
     */
    public function store(Request $request, Person $person)
    {
        $user = $request->user();
        abort_unless($user->canEditFamilyTree(), 403);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'message' => ['nullable', 'string', 'max:1000'],
            'formal' => ['boolean'],
            'locale' => ['nullable', 'string', 'in:'.implode(',', array_keys(Locales::SUPPORTED))],
        ], [
            'email.required' => __('Indiquez son adresse e-mail.'),
            'email.email' => __('Cette adresse e-mail n\'est pas valide.'),
        ]);

        $key = 'member-invitations:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, $this->dailyLimit($user))) {
            throw ValidationException::withMessages([
                'email' => __('Vous avez envoyé beaucoup d\'invitations aujourd\'hui : réessayez demain.'),
            ]);
        }

        try {
            $this->invitations->invite($user, $data['email'], $person, [
                'formal' => $data['formal'] ?? false,
                'message' => $data['message'] ?? null,
                'locale' => $data['locale'] ?? null,
            ], keepOnFailure: false);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => __('Le mail n\'a pas pu partir. Réessayez dans un moment, ou prévenez :name.', [
                    'name' => InvitationMail::firstName(config('mail.invitations.admin_from_name')),
                ]),
            ], 502);
        }

        RateLimiter::hit($key, 86400);

        return response()->json(['message' => __('Invitation envoyée.')], 201);
    }

    /**
     * Mauvaise adresse : qui a invité (ou un admin) la corrige ; l'invitation
     * repart avec un lien neuf, l'ancien (envoyé à la mauvaise adresse) ne
     * marche plus.
     */
    public function correct(Request $request, Person $person)
    {
        $user = $request->user();
        $invitation = Invitation::open()->where('person_id', $person->id)->latest()->firstOrFail();
        abort_unless($this->invitations->canManage($user, $invitation), 403);

        $email = Str::lower(trim((string) $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ], [
            'email.required' => __('Indiquez son adresse e-mail.'),
            'email.email' => __('Cette adresse e-mail n\'est pas valide.'),
        ])['email']));

        if ($email === $invitation->email) {
            throw ValidationException::withMessages(['email' => __('C\'est déjà l\'adresse de l\'invitation.')]);
        }
        if (User::whereRaw('lower(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => __('Un compte existe déjà avec cette adresse.')]);
        }
        if (Invitation::open()->where('email', $email)->whereKeyNot($invitation->id)->exists()) {
            throw ValidationException::withMessages(['email' => __('Une invitation est déjà en cours pour cette adresse.')]);
        }

        $key = 'member-invitations:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, $this->dailyLimit($user))) {
            throw ValidationException::withMessages([
                'email' => __('Vous avez envoyé beaucoup d\'invitations aujourd\'hui : réessayez demain.'),
            ]);
        }

        // Corrigée par quelqu'un d'autre que son auteur (droit « gérer les
        // invitations ») : elle devient la sienne, avec ses propres règles —
        // sinon on pourrait détourner l'invitation d'un admin vers soi.
        $previous = $invitation->email;
        $previousInviter = $invitation->invited_by;
        if (! $user->isAdmin() && $invitation->invited_by !== $user->id) {
            abort_unless($invitation->person && $this->invitations->canInvite($user, $invitation->person), 403);
            $invitation->forceFill(['invited_by' => $user->id]);
        }
        $invitation->forceFill(['email' => $email])->save();
        try {
            $this->invitations->send($invitation);
        } catch (\Throwable $e) {
            report($e);
            $invitation->forceFill(['email' => $previous, 'invited_by' => $previousInviter])->save();

            return response()->json([
                'message' => __('Le mail n\'a pas pu partir. Réessayez dans un moment, ou prévenez :name.', [
                    'name' => InvitationMail::firstName(config('mail.invitations.admin_from_name')),
                ]),
            ], 502);
        }
        RateLimiter::hit($key, 86400);

        return response()->json(['message' => __('Invitation renvoyée à la nouvelle adresse.')]);
    }

    /**
     * Invitation envoyée à la mauvaise personne ou par erreur : on l'annule
     * (le lien ne marche plus), on peut ensuite inviter la bonne fiche.
     */
    public function cancel(Request $request, Person $person)
    {
        $invitation = Invitation::open()->where('person_id', $person->id)->latest()->firstOrFail();
        abort_unless($this->invitations->canManage($request->user(), $invitation), 403);
        $this->invitations->revoke($invitation);

        return response()->json(['message' => __('Invitation annulée : le lien envoyé ne fonctionne plus.')]);
    }

    /** Invitations par jour : sans limite pour l'admin. */
    private function dailyLimit(User $user): int
    {
        return match (true) {
            $user->isAdmin() => PHP_INT_MAX,
            $user->hasPermission('invitations.manage') => self::MANAGER_DAILY_LIMIT,
            default => self::MEMBER_DAILY_LIMIT,
        };
    }
}
