<?php

namespace App\Services;

use App\Enums\QuestType;
use App\Exceptions\StaleQuestException;
use App\Models\DetectedFace;
use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\Person;
use App\Models\PersonLink;
use App\Models\PersonRelationship;
use App\Models\User;
use App\Services\Vision\FaceMatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Applique la réponse d'une quête directement dans les données (canal
 * d'écriture collaboratif, comme l'identification de visages) : write-once —
 * on ne remplit que du vide, jamais d'écrasement. Re-vérifie l'autorisation
 * et l'existence du manque au moment d'écrire (anti-course entre comptes).
 */
class QuestAnswerApplier
{
    public function __construct(
        private QuestService $quests,
        private FaceMatcher $faceMatcher,
    ) {
    }

    /**
     * Matrice d'autorisations : ne pas répondre à une question qu'on ne peut
     * pas appliquer. Fiches personnes : tout compte connecté (fiches globales
     * à l'instance, journalisé). Visages : quiconque peut VOIR le média
     * (aligné VisionController::matchFace). Date/géoloc média : tout compte qui
     * peut corriger la photo (MediaPolicy::editDetails), journalisé.
     */
    public function authorize(User $user, QuestType $type, Model $subject): void
    {
        if ($subject instanceof DetectedFace) {
            Gate::forUser($user)->authorize('view', $subject->media);
        } elseif ($subject instanceof Media) {
            Gate::forUser($user)->authorize('editDetails', $subject);
        } elseif ($type === QuestType::Address) {
            // L'adresse est sensible : réservée au propriétaire de la fiche,
            // aux admins, et au foyer de la personne (miroir de la génération
            // dans QuestService::detectHouseholdAddressGaps).
            abort_unless($this->canFillAddress($user, $subject), 403);
        } elseif ($type === QuestType::HowMet) {
            abort_unless($user->person_id, 422, __("Reliez d'abord votre compte à votre fiche (« C'est moi »)."));
        }
        // Autres questions Person : fiches lisibles par tout compte connecté ;
        // le remplissage de champs vides est ouvert à tous, tracé dans
        // quest_answers.
    }

    private function canFillAddress(User $user, Person $person): bool
    {
        if ($user->isAdmin() || $person->user_id === $user->id || $user->person_id === $person->id) {
            return true;
        }

        $linkedUser = User::where('person_id', $person->id)->first();

        return $linkedUser !== null && $linkedUser->sharesHouseholdWith($user);
    }

    /**
     * Applique une réponse « answered ». Lève StaleQuestException si le
     * manque a été comblé entre-temps (→ 409 côté contrôleur).
     */
    public function apply(User $user, QuestType $type, Model $subject, array $payload): void
    {
        $this->authorize($user, $type, $subject);

        if (! $this->quests->gapExists($type, $subject, $user)) {
            throw new StaleQuestException(__('Cette information a déjà été complétée.'));
        }

        match ($type) {
            QuestType::BirthDate => $subject->update(['birth_date' => $payload['value']]),
            QuestType::BirthPlace => $subject->update(['birth_place' => $payload['value']]),
            QuestType::DeathDateOld => $subject->update(['death_date' => $payload['value']]),
            // « Décédé » : la date est optionnelle (on peut savoir que la
            // personne est morte sans connaître la date).
            QuestType::DeathStatus => empty($payload['death_date'])
                ? null
                : $subject->update(['death_date' => $payload['death_date']]),
            QuestType::DeathPlace => $subject->update(['death_place' => $payload['value']]),
            QuestType::Gender => $subject->update(['gender' => $payload['value']]),
            QuestType::MaidenName => $subject->update(['maiden_name' => \App\Support\Surname::format($payload['value'])]),
            // Le hook saving de Person géocode l'adresse (BAN) au passage.
            QuestType::Address => $subject->update(['address' => $payload['value']]),
            QuestType::ParentFather => $this->applyParent($user, $subject, $payload['parent_id'], 'father'),
            QuestType::ParentMother => $this->applyParent($user, $subject, $payload['parent_id'], 'mother'),
            QuestType::MaritalStatus => $this->applyMarital($subject, $payload),
            QuestType::Job => $this->applyLifeEvent($user, $subject, 'job', $payload['title'], (int) $payload['year']),
            QuestType::Education => $this->applyLifeEvent($user, $subject, 'education', $payload['title'], (int) $payload['year']),
            QuestType::Residence => $this->applyLifeEvent($user, $subject, 'residence', $payload['place'], (int) $payload['year'], $payload['place']),
            QuestType::FaceIdentify => $this->applyFace($subject, $payload['person_id']),
            QuestType::MediaDate => $this->applyMediaDate($subject, $payload['value'], $payload['precision'] ?? null),
            QuestType::MediaGeo => $this->applyMediaGeo($subject, $payload['latitude'], $payload['longitude']),
            QuestType::HowMet => $this->applyHowMet($user, $subject, $payload),
            // « Je sais quelque chose » : un ajout signé sous la question de l'histoire.
            // « Tu sais ? » : une réponse signée sous la question de recherche.
            QuestType::ResearchQuestion => $subject->replies()->create(['user_id' => $user->id, 'body' => trim($payload['value'])]),
            QuestType::StoryQuestion => $subject->story->notes()->create([
                'user_id' => $user->id, 'question_id' => $subject->id, 'body' => trim($payload['value']),
            ]),
        };
    }

    /** Visage nommé depuis l'accueil : noté dans l'historique de la photo. */
    private function applyFace(DetectedFace $face, string $personId): void
    {
        $history = app(MediaHistory::class);
        $before = $history->faceState($face);
        $this->faceMatcher->applyMatch($face, $personId, verified: true);
        if ($before['person_id'] !== $personId) {
            $history->log($face->media, 'face_identified', ['before' => $before, 'after' => $history->faceState($face->fresh())]);
        }
    }

    private function applyMediaDate(Media $media, ?string $value, ?string $precision = null): void
    {
        $history = app(MediaHistory::class);
        $before = $history->snapshot($media);
        $takenAt = Media::normalizeTakenAt($value, $precision);
        $media->update(['taken_at' => $takenAt, 'taken_at_precision' => $takenAt && $precision !== 'day' ? $precision : null]);
        $history->logUpdate($media, $before);
    }

    private function applyMediaGeo(Media $media, $latitude, $longitude): void
    {
        $history = app(MediaHistory::class);
        $before = $history->position($media);
        $media->metadata()->updateOrCreate([], ['latitude' => $latitude, 'longitude' => $longitude]);
        $history->log($media, 'geolocated', ['before' => $before, 'after' => $history->position($media)]);
    }

    /**
     * Effets de bord d'un « non » : la plupart n'écrivent rien (journal seul).
     * Visage : « personne inconnue / hors famille » le laisse visible sur la
     * photo mais hors quêtes et hors association automatique (rejected) ;
     * « ce n'est pas un visage » le masque (dismissed).
     */
    public function applyNo(User $user, QuestType $type, Model $subject, ?string $reason = null): void
    {
        $this->authorize($user, $type, $subject);

        if ($type === QuestType::FaceIdentify && $subject->status === 'unmatched') {
            // « Personne inconnue / pas du groupe » depuis un cercle : vaut pour
            // ce cercle seulement (journal quest_answers.household_id) — le
            // visage reste à identifier pour les autres familles et groupes.
            // « Pas un visage », ou sans cercle : pour tout le monde.
            if ($reason === 'stranger' && $user->currentCircle()) {
                return;
            }
            $this->faceMatcher->disassociate($subject, $reason === 'stranger' ? FaceMatcher::REJECTED_STATUS : 'dismissed');
        }
    }

    private function applyParent(User $user, Person $person, string $parentId, string $slot): void
    {
        abort_if($parentId === $person->id, 422, __('Une personne ne peut pas être son propre parent.'));

        // Fiche commune à plusieurs familles : un parent se propose à la
        // famille qui tranche (cf. SharedFiches).
        $shared = app(SharedFiches::class);
        [$direct, $proposed] = $shared->split($user, $person, [$slot.'_id' => $parentId]);
        if ($proposed !== []) {
            $shared->propose($user, $person, $proposed, __('Réponse à une quête'));

            return;
        }
        $person->update($direct);
    }

    /**
     * Union : mêmes règles que PersonController::addSpouse (ids triés,
     * firstOrCreate). L'année seule ne remplit PAS start_date (les
     * célébrations du Dashboard fêteraient un faux 1ᵉʳ janvier) — elle reste
     * dans le payload journalisé.
     */
    private function applyMarital(Person $person, array $payload): void
    {
        abort_if($payload['spouse_id'] === $person->id, 422, __('Une personne ne peut pas être son propre conjoint.'));

        $ids = [$person->id, $payload['spouse_id']];
        sort($ids);

        PersonRelationship::firstOrCreate([
            'person1_id' => $ids[0],
            'person2_id' => $ids[1],
            'type' => $payload['type'] ?? 'spouse',
        ]);
    }

    private function applyLifeEvent(User $user, Person $person, string $type, string $title, int $year, ?string $place = null): void
    {
        LifeEvent::create([
            'person_id' => $person->id,
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'place' => $place,
            'event_date' => sprintf('%04d-01-01', $year),
        ]);
    }

    /** Version du compte du récit de rencontre (lui ↔ l'ami). */
    private function applyHowMet(User $user, Person $friend, array $payload): void
    {
        abort_if($friend->id === $user->person_id, 422, __('C\'est votre propre fiche.'));

        [$p1, $p2] = PersonLink::pairKey($user->person_id, $friend->id);

        PersonLink::updateOrCreate(
            ['person1_id' => $p1, 'person2_id' => $p2, 'created_by' => $user->id],
            [
                'context' => $payload['context'],
                'via_person_id' => $payload['via_person_id'] ?? null,
                'story' => $payload['story'] ?? null,
                'met_year' => $payload['year'] ?? null,
            ],
        );
    }
}
