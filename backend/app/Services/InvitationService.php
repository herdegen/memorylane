<?php

namespace App\Services;

use App\Support\Locales;

use App\Mail\InvitationMail;
use App\Models\Household;
use App\Models\Invitation;
use App\Models\Person;
use App\Models\User;
use App\Notifications\Push\InvitationAccepted;
use App\Notifications\Push\PushNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invitations à créer son accès : par l'admin (back-office, envoyées depuis
 * son Gmail) ou par un membre depuis la fiche d'un proche. Le lien mène à
 * /bienvenue/{jeton} où la personne choisit son mot de passe ; son compte
 * est alors relié à sa fiche et ajouté au foyer d'accueil.
 */
class InvitationService
{
    /** Au-delà, une fiche sans date de décès est un ancêtre, pas un vivant. */
    private const MAX_AGE_YEARS = 110;

    public function __construct(private PushNotifier $push) {}

    /**
     * Raison pour laquelle cette fiche ne peut pas recevoir d'invitation
     * (null si elle le peut).
     */
    public function personIneligibility(Person $person): ?string
    {
        if ($person->death_date !== null) {
            return __('Cette personne est décédée.');
        }

        if ($person->birth_date !== null && $person->birth_date->lt(now()->subYears(self::MAX_AGE_YEARS))) {
            return __('Cette personne est née il y a plus de :years ans.', ['years' => self::MAX_AGE_YEARS]);
        }

        if ($person->birth_date === null && $this->looksLikeAncestor($person)) {
            return __('Cette personne semble appartenir à une génération ancienne de l\'arbre.');
        }

        // Un compte jamais activé (créé d'avance, jamais utilisé) ne bloque
        // pas : l'invitation le lui fait reprendre.
        if (User::where('person_id', $person->id)->exists() && ! $this->dormantAccountOf($person)) {
            return __('Cette personne a déjà un compte.');
        }

        if (Invitation::open()->where('person_id', $person->id)->exists()) {
            return __('Une invitation est déjà en cours pour cette personne.');
        }

        return null;
    }

    /**
     * Compte relié à la fiche mais jamais activé : adresse jamais confirmée
     * et aucune trace d'utilisation (préférences vides). Une invitation
     * acceptée le reprend (nom, mot de passe), avec ses accès.
     */
    public function dormantAccountOf(Person $person): ?User
    {
        return User::realPeople()->where('person_id', $person->id)->get()
            ->first(fn (User $u) => self::isDormant($u));
    }

    public static function isDormant(User $user): bool
    {
        return $user->email_verified_at === null && empty($user->preferences)
            && ! $user->isGuest() && ! $user->simple_mode && $user->memorial_at === null;
    }

    /**
     * Reprendre un compte jamais activé donne ses accès à qui ouvre le lien :
     * sauf pour l'admin, seulement à l'adresse déjà enregistrée sur ce compte.
     */
    private function canTakeOver(User $dormant, ?User $inviter, string $email): bool
    {
        return $inviter?->isAdmin() || Str::lower($dormant->email) === Str::lower($email);
    }

    /**
     * Corriger, annuler ou renvoyer cette invitation : qui l'a envoyée, un
     * admin, ou le droit « gérer les invitations » pour une invitation vers
     * l'un de ses cercles (ou une fiche qu'il voit, sans cercle précisé).
     */
    public function canManage(User $user, Invitation $invitation): bool
    {
        if ($user->isAdmin() || $invitation->invited_by === $user->id) {
            return true;
        }
        if (! $user->hasPermission('invitations.manage')) {
            return false;
        }

        return $invitation->household_id
            ? in_array($invitation->household_id, $user->householdIds(), true)
            : (bool) $invitation->person?->isVisibleTo($user);
    }

    /**
     * Le compte peut-il inviter cette fiche ? L'admin toujours ; sinon le
     * cercle que rejoindrait l'invité doit être ouvert aux invitations de
     * ses membres (réglage par cercle), et TOUS les cercles de la fiche
     * aussi : l'invité en reprend l'identité (ses photos, son récit), il ne
     * suffit pas de la rattacher à un cercle à soi. Le créateur de la fiche
     * n'a besoin que du premier accord.
     */
    public function canInvite(User $inviter, Person $person): bool
    {
        if ($inviter->isAdmin()) {
            return true;
        }

        if ($person->user_id !== $inviter->id && $person->circles()->get()->contains(fn (Household $h) => ! $h->allowsInvitesFrom($inviter))) {
            return false;
        }

        $householdId = $this->householdFor($inviter, $person);
        if ($householdId === null) {
            return true;
        }

        return (bool) Household::find($householdId)?->allowsInvitesFrom($inviter);
    }

    /**
     * Cercle que rejoindra l'invité : le cercle d'amis commun à la fiche et
     * à la personne qui invite ; sinon la famille de la fiche dont elle fait
     * partie (plusieurs familles : jamais celle d'un autre), puis sa famille
     * courante ; installation sans cercle famille : le foyer d'accueil ;
     * sinon son cercle courant.
     */
    private function householdFor(User $inviter, Person $person): ?string
    {
        $sharedFriends = array_values(array_intersect(
            $person->circles()->pluck('households.id')->all(),
            $inviter->friendCircleIds(),
        ));
        if ($sharedFriends !== []) {
            return $sharedFriends[0];
        }

        if ($inviter->canSeeFamilyDirectory()) {
            $sharedFamilies = array_values(array_intersect(
                $person->circles()->where('kind', Household::KIND_FAMILY)->pluck('households.id')->all(),
                $inviter->familyCircleIds(),
            ));
            // Fiche commune à plusieurs de ses familles : celle où il navigue
            // (sélecteur de l'en-tête) — jamais une autre au hasard.
            $current = $inviter->currentFamilyCircle()?->id;
            if ($current && in_array($current, $sharedFamilies, true)) {
                return $current;
            }

            return $sharedFamilies[0]
                ?? $inviter->currentFamilyCircle()?->id
                ?? Household::welcome()?->id
                ?? $inviter->currentCircle()?->id;
        }

        return $inviter->currentCircle()?->id;
    }

    /**
     * Fiche sans date de naissance (fréquent dans un GEDCOM) : on la devine
     * ancienne si un parent, un conjoint ou un enfant l'est.
     */
    private function looksLikeAncestor(Person $person): bool
    {
        $born = fn (?Person $p, int $years) => $p?->birth_date !== null && $p->birth_date->lt(now()->subYears($years));

        if ($born($person->father, 130) || $born($person->mother, 130)) {
            return true;
        }

        foreach ($person->spouses as $spouse) {
            if ($born($spouse, self::MAX_AGE_YEARS)) {
                return true;
            }
        }

        foreach ($person->children as $child) {
            if ($born($child, 90)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Crée l'invitation puis l'envoie. Lève une ValidationException
     * (clés email / person_id) si elle n'est pas possible. Si l'envoi
     * échoue : l'invitation est gardée (le back-office peut la renvoyer)
     * ou supprimée ($keepOnFailure = false, pour qu'un membre réessaie).
     *
     * @param  array{formal?: bool, message?: ?string, household_id?: ?string}  $options
     */
    public function invite(User $inviter, string $email, Person $person, array $options = [], bool $keepOnFailure = true): Invitation
    {
        $invitation = $this->create($inviter, $email, $person, $options);

        try {
            $this->send($invitation);
        } catch (\Throwable $e) {
            if (! $keepOnFailure) {
                $invitation->delete();
            }
            throw $e;
        }

        return $invitation;
    }

    /**
     * Crée l'invitation sans l'envoyer (contrôles d'éligibilité compris).
     *
     * @param  array{formal?: bool, message?: ?string, household_id?: ?string}  $options
     */
    public function create(User $inviter, string $email, Person $person, array $options = []): Invitation
    {
        $email = Str::lower(trim($email));

        if ($reason = $this->personIneligibility($person)) {
            throw ValidationException::withMessages(['person_id' => $reason]);
        }

        $dormant = $this->dormantAccountOf($person);
        if ($dormant && ! $this->canTakeOver($dormant, $inviter, $email)) {
            throw ValidationException::withMessages(['person_id' => __('Cette personne a déjà un compte.')]);
        }
        if (User::whereRaw('lower(email) = ?', [$email])->where('id', '!=', $dormant?->id)->exists()) {
            throw ValidationException::withMessages(['email' => __('Un compte existe déjà avec cette adresse.')]);
        }

        if (Invitation::open()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => __('Une invitation est déjà en cours pour cette adresse.')]);
        }

        if (! $this->canInvite($inviter, $person)) {
            throw ValidationException::withMessages([
                'person_id' => __('Dans ce cercle, seul un administrateur peut inviter de nouvelles personnes.'),
            ]);
        }

        // Seul un admin choisit le foyer ; sinon il se déduit de la fiche et
        // de la personne qui invite (un ami n'invite pas dans la famille).
        $householdId = $inviter->isAdmin() && array_key_exists('household_id', $options)
            ? $options['household_id']
            : $this->householdFor($inviter, $person);

        return Invitation::create([
            'email' => $email,
            'person_id' => $person->id,
            'household_id' => $householdId,
            'invited_by' => $inviter->id,
            'formal' => (bool) ($options['formal'] ?? false),
            // Langue du mail, de la page d'arrivée et du compte (sinon celle du moment).
            'locale' => Locales::supports($options['locale'] ?? null) ? $options['locale'] : app()->getLocale(),
            'message' => filled($options['message'] ?? null) ? trim($options['message']) : null,
        ]);
    }

    /**
     * (Ré)envoie l'invitation avec un jeton neuf (l'ancien lien cesse de
     * fonctionner) et repousse l'échéance. En cas d'échec SMTP, l'erreur est
     * gardée sur l'invitation puis relancée.
     */
    public function send(Invitation $invitation): void
    {
        abort_if($invitation->accepted_at !== null, 422, __('Cette invitation a déjà été acceptée.'));

        $token = Str::random(48);
        $invitation->forceFill([
            'token_hash' => hash('sha256', $token),
            'token' => $token,
            'revoked_at' => null,
            'expires_at' => now()->addDays(Invitation::VALID_DAYS),
        ])->save();

        try {
            $this->mailerFor($invitation)
                ->to($invitation->email)
                ->send((new InvitationMail($invitation->fresh(), $invitation->url()))->locale($invitation->locale ?: app()->getLocale()));
        } catch (\Throwable $e) {
            $invitation->forceFill(['last_error' => Str::limit($e->getMessage(), 1000)])->save();
            throw $e;
        }

        $invitation->forceFill(['sent_at' => now(), 'last_error' => null])->save();
    }

    /**
     * Envoie à l'admin lui-même un exemplaire du mail (lien factice), pour
     * vérifier le rendu dans sa boîte.
     */
    public function sendPreviewTo(Invitation $invitation, string $email): void
    {
        $this->mailerFor($invitation)
            ->to($email)
            ->send((new InvitationMail($invitation, route('login')))->locale($invitation->locale ?: app()->getLocale()));
    }

    public function revoke(Invitation $invitation): void
    {
        $invitation->forceFill([
            'revoked_at' => now(),
            'token_hash' => null,
            'token' => null,
        ])->save();
    }

    /**
     * Crée le compte, le relie à la fiche, l'ajoute au foyer et clôt
     * l'invitation (lien à usage unique).
     *
     * @param  array{name: string, password: string}  $data
     */
    public function accept(Invitation $invitation, array $data): User
    {
        $user = DB::transaction(function () use ($invitation, $data) {
            $invitation = Invitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();

            abort_unless($invitation->isUsable(), 410, __('Cette invitation n\'est plus valable.'));

            // Compte jamais activé de la fiche : on le reprend (il garde ses
            // accès, albums partagés compris) au lieu d'en créer un second.
            $dormant = $invitation->person ? $this->dormantAccountOf($invitation->person) : null;
            if ($dormant && ! $this->canTakeOver($dormant, $invitation->inviter, $invitation->email)) {
                $dormant = null; // compte neuf, sans cette fiche (déjà prise)
            }

            if (User::whereRaw('lower(email) = ?', [Str::lower($invitation->email)])->where('id', '!=', $dormant?->id)->exists()) {
                throw ValidationException::withMessages(['email' => __('Un compte existe déjà avec cette adresse : connectez-vous plutôt.')]);
            }

            if ($dormant) {
                $dormant->forceFill([
                    'name' => $data['name'],
                    'email' => $invitation->email,
                    'password' => $data['password'],
                    'email_verified_at' => now(),
                ])->save();
                $user = $dormant;
            } else {
                $personTaken = User::where('person_id', $invitation->person_id)->exists();

                $user = User::create([
                    'name' => $data['name'],
                    'email' => $invitation->email,
                    'password' => $data['password'],
                    'role' => 'user',
                    'person_id' => $personTaken ? null : $invitation->person_id,
                ]);
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            if ($invitation->household_id) {
                $user->households()->syncWithoutDetaching([
                    $invitation->household_id => ['invited_by' => $invitation->invited_by],
                ]);
            }

            // Le compte parle la langue de l'invitation.
            if (Locales::supports($invitation->locale) && ! $user->localePreference()) {
                $user->setPreference('locale', $invitation->locale);
            }

            $invitation->forceFill([
                'accepted_at' => now(),
                'user_id' => $user->id,
                'token_hash' => null,
                'token' => null,
            ])->save();

            return $user;
        });

        if ($inviter = $invitation->inviter) {
            $this->push->social(
                $inviter,
                new InvitationAccepted(PushNotification::firstName($user->name), $invitation->person_id),
                $user,
            );
        }

        return $user;
    }

    /**
     * Invitations de l'admin : depuis son Gmail quand il est configuré
     * (le destinataire reconnaît l'expéditeur). Sinon, mailer par défaut.
     */
    private function mailerFor(Invitation $invitation): \Illuminate\Contracts\Mail\Mailer
    {
        $mailer = InvitationMail::sentFromAdminGmail($invitation)
            ? config('mail.invitations.admin_mailer')
            : null;

        return Mail::mailer($mailer);
    }
}
