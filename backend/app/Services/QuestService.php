<?php

namespace App\Services;

use App\Enums\QuestType;
use App\Models\Album;
use App\Models\DetectedFace;
use App\Models\Media;
use App\Models\Person;
use App\Models\PersonLink;
use App\Models\QuestAnswer;
use App\Models\User;
use App\Services\Vision\FaceMatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Gamification « quêtes » : génère la prochaine question de complétion de
 * données pour un utilisateur, en ciblant les personnes de son cercle proche
 * (GenealogyService::proximity) et ses propres médias. Ne propose jamais une
 * question que l'utilisateur ne pourrait pas appliquer (cf. matrice
 * d'autorisations dans QuestAnswerApplier).
 */
class QuestService
{
    /** Distance de parenté maximale du « cercle proche ». */
    private const CIRCLE_MAX_DISTANCE = 4;

    /** Taille maximale du cercle (et du repli par degré). */
    private const CIRCLE_MAX_SIZE = 40;

    /** TTL du lot de candidats en cache (secondes). */
    private const BATCH_TTL = 300;

    /** « Je ne sais pas » masque la question pour CE user pendant N jours. */
    private const DONT_KNOW_TTL_DAYS = 180;

    /** « Passer » masque la question pour CE user pendant N jours. */
    private const SKIPPED_TTL_DAYS = 7;

    /** Limite de candidats par détecteur média/visage. */
    private const DETECTOR_LIMIT = 10;

    /**
     * Poids des types À L'INTÉRIEUR de leur catégorie (les plus gratifiants
     * d'abord, 2 par défaut). Les visages, photos et amis sont seuls dans la
     * leur : leur place vient du rythme de l'accueil (cf. order).
     */
    private const WEIGHTS = [
        'birth_date' => 4,
        'gender' => 4,
        'death_status' => 3,
        'marital_status' => 3,
        'address' => 3,
    ];

    /**
     * Pénalité par degré de parenté, volontairement faible : un parent ou un
     * grand-parent passe encore devant (poids / (1 + 0,3 × distance)).
     */
    private const DISTANCE_PENALTY = 0.3;

    /** Rythme de l'accueil : 4 visages, puis 1 question d'une autre catégorie. */
    private const FACES_PER_BLOCK = 4;

    /** Questions hors visages retenues pour la rotation (réponses récentes comprises). */
    private const RECENT_OTHERS = 6;

    /**
     * Préférence entre catégories « autres » à fatigue égale : la famille
     * d'abord (les amis en mode amis), les photos en dernier.
     */
    private const CATEGORY_WEIGHTS = [
        'friends' => 1.0,
        'family' => 0.95,
        'life' => 0.9,
        'photos' => 0.7,
    ];

    public function __construct(
        private GenealogyService $genealogy,
        private FaceMatcher $faceMatcher,
        private NetworkService $network,
    ) {
    }

    /**
     * Prochaine question présentée (hydratée pour le front), ou null si le
     * lot est épuisé. Re-vérifie que le manque existe toujours au moment de
     * présenter (une réponse d'un autre compte a pu le combler).
     */
    public function next(User $user): ?array
    {
        foreach ($this->candidates($user) as $candidate) {
            $type = QuestType::from($candidate['type']);
            $subject = $type->subjectClass()::find($candidate['subject_id']);

            if ($subject && $this->gapExists($type, $subject, $user)) {
                return $this->present($user, $type, $subject);
            }
        }

        return null;
    }

    /** Compteur affiché : nombre de réponses réellement apportées. */
    public function completedCount(User $user): int
    {
        return QuestAnswer::where('user_id', $user->id)
            ->where('answer_kind', 'answered')
            ->count();
    }

    /** Invalide le lot en cache (après chaque réponse). */
    public function forget(User $user): void
    {
        Cache::forget($this->cacheKey($user));
    }

    /**
     * Le manque visé par la question existe-t-il toujours ? Partagé entre la
     * présentation (next) et l'application (QuestAnswerApplier, anti-course).
     */
    public function gapExists(QuestType $type, Model $subject, ?User $user = null): bool
    {
        return match ($type) {
            // Propre au compte : sa version du récit manque encore.
            QuestType::HowMet => $user?->person_id !== null
                && $user->person_id !== $subject->id
                && ! PersonLink::forPair($user->person_id, $subject->id)->where('created_by', $user->id)->exists(),
            QuestType::BirthDate => $subject->birth_date === null,
            QuestType::BirthPlace => $subject->birth_place === null,
            QuestType::DeathStatus, QuestType::DeathDateOld => $subject->death_date === null,
            QuestType::DeathPlace => $subject->death_date !== null && $subject->death_place === null,
            QuestType::Gender => $subject->gender === 'U',
            QuestType::ParentFather => $subject->father_id === null,
            QuestType::ParentMother => $subject->mother_id === null,
            QuestType::MaritalStatus => ! $this->hasRelationship($subject->id),
            QuestType::MaidenName => $subject->maiden_name === null,
            QuestType::Job => ! $subject->lifeEvents()->where('type', 'job')->exists(),
            QuestType::Education => ! $subject->lifeEvents()->whereIn('type', ['education', 'diplome'])->exists(),
            QuestType::Residence => ! $subject->lifeEvents()->where('type', 'residence')->exists(),
            QuestType::Address => $subject->address === null,
            QuestType::FaceIdentify => $subject->status === 'unmatched' && $subject->media !== null
                && ! $this->strangerInCircle($subject, $user),
            QuestType::MediaDate => $subject->taken_at === null,
            QuestType::MediaGeo => $subject->metadata()->whereNotNull('latitude')->doesntExist(),
            // Histoire lisible, pas la sienne, et pas encore d'ajout de sa part sur cette question.
            // Question encore ouverte, visible, et pas encore de réponse de sa part.
            QuestType::ResearchQuestion => $user !== null
                && $subject->isOpenFor($user)
                && ! $subject->replies()->where('user_id', $user->id)->exists(),
            QuestType::StoryQuestion => $user !== null
                && $subject->story !== null
                && $subject->story->published_at !== null
                && $subject->story->user_id !== $user->id
                && $subject->story->isVisibleTo($user)
                && ! $subject->notes()->where('user_id', $user->id)->exists(),
        };
    }

    /**
     * Lot ordonné de candidats [{type, subject_id, distance}], en cache court
     * par utilisateur. Seuls des ids y sont stockés — l'hydratation et la
     * re-vérification du manque se font à la présentation. Public : les tests
     * s'appuient sur le contenu du lot et sur son rythme (cf. order).
     */
    public function candidates(User $user): array
    {
        return Cache::remember($this->cacheKey($user), self::BATCH_TTL, function () use ($user) {
            // Cercle de parenté restreint aux fiches du contexte courant (pas
            // de question sur une fiche d'un autre cercle).
            $circle = $this->innerCircle($user);
            $inContext = Person::inContext($user)->whereIn('people.id', array_keys($circle))->pluck('people.id')->flip();
            $circle = array_intersect_key($circle, $inContext->all());

            if ($user->mode() === \App\Models\Household::KIND_FRIENDS) {
                // Mode amis : pas de généalogie (parents, unions, décès…) ni
                // d'adresse ; on garde la date de naissance (anniversaires),
                // visages, photos, et « comment as-tu connu X ? ».
                $personGaps = array_values(array_filter(
                    $this->detectPersonGaps($this->friendsCircle($user)),
                    fn ($c) => ! QuestType::from($c['type'])->genealogical(),
                ));
                $candidates = array_merge(
                    $personGaps,
                    $this->detectHowMetGaps($user),
                    $this->detectFaceGaps($user),
                    $this->detectMediaGaps($user),
                );
            } else {
                $candidates = array_merge(
                    $this->detectPersonGaps($circle),
                    $this->detectHouseholdAddressGaps($user),
                    $this->detectFaceGaps($user),
                    $this->detectMediaGaps($user),
                    $this->detectStoryQuestionGaps($user),
                    $this->detectResearchQuestionGaps($user, $circle),
                );
            }

            $candidates = $this->filterExcluded($user, $candidates);
            $self = $this->filterExcluded($user, $this->detectSelfGaps($user));
            $selfKeys = array_map(fn ($c) => $c['type'].':'.$c['subject_id'], $self);
            $candidates = array_values(array_filter(
                $candidates,
                fn ($c) => ! in_array($c['type'].':'.$c['subject_id'], $selfKeys, true),
            ));

            // Les questions sur soi d'abord : rapides, et utiles à tout le cercle.
            return array_merge($self, $this->order($user, $candidates, $self));
        });
    }

    private function cacheKey(User $user): string
    {
        // Le lot dépend du cercle courant (fiches du contexte) et des
        // identifications (« comment as-tu connu X ? » dès que X est tagué).
        return "quests:batch:{$user->id}:".($user->currentCircle()?->id ?? 'none').':'.NetworkService::dataFingerprint();
    }

    /**
     * Cercle proche : distance de parenté ≤ 4 depuis la fiche « moi ».
     * Repli sans fiche « moi » : les personnes les plus connectées (degré),
     * avec une distance neutre pour la pondération.
     *
     * @return array<string,int> person_id => distance
     */
    private function innerCircle(User $user): array
    {
        ['distance' => $distance, 'degree' => $degree] = $this->genealogy->proximity($user->person_id);

        if ($distance !== []) {
            $circle = array_filter($distance, fn ($d) => $d <= self::CIRCLE_MAX_DISTANCE);
            asort($circle);

            return array_slice($circle, 0, self::CIRCLE_MAX_SIZE, true);
        }

        arsort($degree);

        return array_map(fn () => 2, array_slice($degree, 0, self::CIRCLE_MAX_SIZE, true));
    }

    /**
     * Manques sur les fiches du cercle : UNE requête people + une par table
     * annexe (life_events groupés, relations), puis analyse en mémoire.
     */
    private function detectPersonGaps(array $circle): array
    {
        if ($circle === []) {
            return [];
        }

        $ids = array_keys($circle);

        $people = Person::whereIn('id', $ids)->get([
            'id', 'gender', 'birth_date', 'birth_place', 'death_date',
            'death_place', 'maiden_name', 'father_id', 'mother_id',
        ]);

        // Personnes ayant au moins une union (statut marital + nom de naissance).
        $related = DB::table('person_relationships')
            ->whereIn('person1_id', $ids)
            ->orWhereIn('person2_id', $ids)
            ->get(['person1_id', 'person2_id']);
        $hasRelationship = [];
        foreach ($related as $rel) {
            $hasRelationship[$rel->person1_id] = true;
            $hasRelationship[$rel->person2_id] = true;
        }

        // Types de moments déjà renseignés par personne.
        $eventTypes = [];
        $events = DB::table('life_events')
            ->whereIn('person_id', $ids)
            ->whereIn('type', ['job', 'education', 'diplome', 'residence'])
            ->get(['person_id', 'type']);
        foreach ($events as $ev) {
            $eventTypes[$ev->person_id][$ev->type === 'diplome' ? 'education' : $ev->type] = true;
        }

        $candidates = [];
        $push = function (QuestType $type, string $personId) use (&$candidates, $circle) {
            $candidates[] = [
                'type' => $type->value,
                'subject_id' => $personId,
                'distance' => $circle[$personId] ?? 2,
            ];
        };

        foreach ($people as $p) {
            $age = $p->birth_date?->diffInYears(now());

            if ($p->birth_date === null) {
                $push(QuestType::BirthDate, $p->id);
            }
            if ($p->birth_place === null) {
                $push(QuestType::BirthPlace, $p->id);
            }
            if ($p->death_date === null && $age !== null) {
                // « Encore en vie ? » seulement quand la question a du sens ;
                // au-delà de 120 ans (GEDCOM) on demande directement la date.
                if ($age >= 70 && $age <= 120) {
                    $push(QuestType::DeathStatus, $p->id);
                } elseif ($age > 120) {
                    $push(QuestType::DeathDateOld, $p->id);
                }
            }
            if ($p->death_date !== null && $p->death_place === null) {
                $push(QuestType::DeathPlace, $p->id);
            }
            if ($p->gender === 'U') {
                $push(QuestType::Gender, $p->id);
            }
            if ($p->father_id === null) {
                $push(QuestType::ParentFather, $p->id);
            }
            if ($p->mother_id === null) {
                $push(QuestType::ParentMother, $p->id);
            }
            if (! isset($hasRelationship[$p->id]) && ($age === null || $age >= 18)) {
                $push(QuestType::MaritalStatus, $p->id);
            }
            if ($p->gender === 'F' && $p->maiden_name === null && isset($hasRelationship[$p->id])) {
                $push(QuestType::MaidenName, $p->id);
            }
            if ($age === null || $age >= 16) {
                foreach (['job' => QuestType::Job, 'education' => QuestType::Education, 'residence' => QuestType::Residence] as $kind => $type) {
                    if (! isset($eventTypes[$p->id][$kind])) {
                        $push($type, $p->id);
                    }
                }
            }
        }

        return $candidates;
    }

    /**
     * Questions de base posées au membre SUR LUI-MÊME, quel que soit le
     * cercle (famille ou amis) : sa date de naissance et sa ville.
     */
    private function detectSelfGaps(User $user): array
    {
        $me = $user->person_id ? Person::find($user->person_id, ['id', 'birth_date', 'address']) : null;
        if (! $me) {
            return [];
        }

        $gaps = [];
        if ($me->birth_date === null) {
            $gaps[] = ['type' => QuestType::BirthDate->value, 'subject_id' => $me->id, 'distance' => 0];
        }
        if ($me->address === null) {
            $gaps[] = ['type' => QuestType::Address->value, 'subject_id' => $me->id, 'distance' => 0];
        }

        return $gaps;
    }

    /**
     * Adresses manquantes DANS LE FOYER uniquement : sa propre fiche et
     * celles liées aux co-membres de ses foyers (users.person_id). Pas le
     * cercle généalogique entier — l'adresse est une donnée sensible, on ne
     * la demande qu'aux proches qui la connaissent (miroir de la matrice
     * d'autorisations de QuestAnswerApplier).
     */
    private function detectHouseholdAddressGaps(User $user): array
    {
        $memberUserIds = DB::table('household_user')
            // Cercles familiaux seulement : l'adresse ne se demande pas entre amis.
            ->whereIn('household_id', $user->circles()->where('kind', \App\Models\Household::KIND_FAMILY)->pluck('id'))
            ->pluck('user_id')
            ->push($user->id)
            ->unique();

        $personIds = User::whereIn('id', $memberUserIds)
            ->whereNotNull('person_id')
            ->pluck('person_id');

        return Person::visibleTo($user)->whereIn('people.id', $personIds)
            ->whereNull('address')
            ->pluck('id')
            ->map(fn ($id) => ['type' => QuestType::Address->value, 'subject_id' => $id, 'distance' => 1])
            ->all();
    }

    /**
     * Cercle d'amis courant : ses fiches (sauf la sienne), distance 1.
     *
     * @return array<string,int>
     */
    /** Questions ouvertes des histoires de famille lisibles (pas les siennes), quelques-unes. */
    private function detectStoryQuestionGaps(User $user): array
    {
        $stories = \App\Models\Story::inContext($user)
            ->whereNotNull('published_at')
            ->where('user_id', '!=', $user->id)
            ->pluck('id');
        if ($stories->isEmpty()) {
            return [];
        }

        return \App\Models\StoryQuestion::whereIn('story_id', $stories)
            ->whereDoesntHave('notes', fn ($q) => $q->where('user_id', $user->id))
            ->orderBy('position')
            ->limit(6)
            ->pluck('id')
            ->map(fn ($id) => ['type' => QuestType::StoryQuestion->value, 'subject_id' => $id, 'distance' => 2])
            ->all();
    }

    /**
     * « Tu sais ? » : les questions de recherche ouvertes qui touchent son
     * cercle proche. Peu de gens peuvent répondre : on les pose d'abord à
     * ceux qui sont le plus près des fiches concernées (distance = la plus
     * courte vers l'une d'elles), jamais au-delà du cercle proche.
     *
     * @param  array<string,int>  $circle  fiche → distance de parenté
     */
    private function detectResearchQuestionGaps(User $user, array $circle): array
    {
        if ($circle === []) {
            return [];
        }

        return \App\Models\ResearchQuestion::openFor($user)
            ->whereHas('people', fn ($p) => $p->whereIn('people.id', array_keys($circle)))
            ->whereDoesntHave('replies', fn ($r) => $r->where('user_id', $user->id))
            ->with('people:id')
            ->get()
            ->map(fn ($q) => ['type' => QuestType::ResearchQuestion->value, 'subject_id' => $q->id,
                'distance' => $q->people->map(fn ($p) => $circle[$p->id] ?? PHP_INT_MAX)->min()])
            ->sortBy('distance')
            ->take(4)
            ->values()
            ->all();
    }

    private function friendsCircle(User $user): array
    {
        return Person::inContext($user)
            ->when($user->person_id, fn ($q) => $q->where('people.id', '!=', $user->person_id))
            ->limit(self::CIRCLE_MAX_SIZE)
            ->pluck('people.id')
            ->mapWithKeys(fn ($id) => [$id => 1])
            ->all();
    }

    /**
     * « Comment as-tu connu X ? » : les amis du cercle courant avec qui le
     * compte apparaît sur des photos, sans récit de SA part.
     */
    private function detectHowMetGaps(User $user): array
    {
        if (! $user->person_id) {
            return [];
        }

        $together = $this->network->coTagged($user, $user->person_id);
        if ($together === []) {
            return [];
        }

        $inContext = Person::inContext($user)->whereIn('people.id', array_keys($together))->pluck('people.id')->flip();

        $told = PersonLink::where('created_by', $user->id)
            ->where(fn ($q) => $q->where('person1_id', $user->person_id)->orWhere('person2_id', $user->person_id))
            ->get(['person1_id', 'person2_id'])
            ->map(fn ($l) => $l->person1_id === $user->person_id ? $l->person2_id : $l->person1_id)
            ->flip();

        $candidates = [];
        foreach ($together as $id => [$n]) {
            if (isset($inContext[$id]) && ! isset($told[$id])) {
                // Les amis les plus photographiés avec soi d'abord.
                $candidates[] = ['type' => QuestType::HowMet->value, 'subject_id' => $id, 'distance' => $n >= 10 ? 0 : 1];
            }
            if (count($candidates) >= self::DETECTOR_LIMIT) {
                break;
            }
        }

        return $candidates;
    }

    /**
     * Jeu « Qui est-ce ? » (téléphone) : visages à identifier, hydratés,
     * en dehors du lot mélangé du Dashboard. Limité à un album si demandé,
     * sans ceux déjà vus dans la partie ($exclude). Renvoie les questions et
     * le nombre total de visages qu'il reste à nommer (barre de progression).
     *
     * @param  list<string>  $exclude  ids de visages déjà passés dans la partie
     * @return array{questions: list<array>, total: int}
     */
    public function faceQuestions(User $user, ?Album $album, array $exclude, int $limit = 3): array
    {
        $candidates = $this->filterExcluded($user, $this->detectFaceGaps($user, $album, self::GAME_SCAN_LIMIT));
        $seen = array_flip($exclude);
        $candidates = array_values(array_filter($candidates, fn ($c) => ! isset($seen[$c['subject_id']])));

        $questions = [];
        foreach ($candidates as $candidate) {
            if (count($questions) >= $limit) {
                break;
            }
            $face = DetectedFace::find($candidate['subject_id']);
            if ($face && $this->gapExists(QuestType::FaceIdentify, $face, $user)) {
                $questions[] = $this->present($user, QuestType::FaceIdentify, $face);
            }
        }

        return ['questions' => $questions, 'total' => count($candidates)];
    }

    /** Visages parcourus pour une partie (au-delà, le total est « 200+ »). */
    public const GAME_SCAN_LIMIT = 200;

    /** Visages non identifiés sur des photos que l'utilisateur peut voir. */
    private function detectFaceGaps(User $user, ?Album $album = null, ?int $take = null): array
    {
        // Photos du contexte : en mode amis, seulement les photos du cercle.
        $faces = DetectedFace::where('status', 'unmatched')
            ->whereNull('person_id')
            ->whereHas('media', fn ($q) => $q->inContext($user)->askable()->where('type', 'photo')
                ->when($album, fn ($q) => $q->whereHas('albums', fn ($a) => $a->where('albums.id', $album->id))))
            // Écartés AVANT la limite (sinon quelques « inconnu » ou « passer »
            // sur les plus récents suffisaient à tarir les questions) :
            // inconnus du cercle courant, et mes « passer » / « je ne sais pas »
            // encore valables. Le reste du journal est filtré ensuite.
            ->whereNotIn(DB::raw('detected_faces.id::text'), fn ($q) => $this->answeredFacesFor($q, $user))
            ->latest()
            ->limit(($take ?? self::DETECTOR_LIMIT) * 8)
            ->get(['id', 'media_id', 'bounding_box']);

        // Arrière-plan (passants, foules devant un monument) : pas proposé
        // dans les quêtes — reste identifiable sur la page de la photo.
        $largest = DetectedFace::whereIn('media_id', $faces->pluck('media_id')->unique())
            ->whereNotIn('status', ['dismissed'])
            ->get(['media_id', 'bounding_box'])
            ->groupBy('media_id')
            ->map(fn ($g) => $g->max(fn ($f) => (float) ($f->bounding_box['width'] ?? 0)));

        return $faces
            ->reject(fn ($f) => self::isBackgroundFace((float) ($f->bounding_box['width'] ?? 0), (float) ($largest[$f->media_id] ?? 0)))
            ->take($take ?? self::DETECTOR_LIMIT)
            ->map(fn ($f) => ['type' => QuestType::FaceIdentify->value, 'subject_id' => $f->id, 'distance' => 1])
            ->values()
            ->all();
    }

    /**
     * Sous-requête : réponses du journal qui écartent ce visage pour le compte
     * (inconnu dans son cercle courant, ses passer / je ne sais pas récents).
     */
    private function answeredFacesFor($q, User $user): void
    {
        $circleId = $user->currentCircle()?->id;
        // Liste des visages (« face_identify:<id> » → id), calculée une fois :
        // comparer chaque visage à chaque réponse coûtait plus d'un million
        // de comparaisons, et grandissait à chaque réponse.
        $prefix = QuestType::FaceIdentify->value.':';
        $q->selectRaw('substr(qa.question_key, ?)', [strlen($prefix) + 1])->from('quest_answers as qa')
            ->where('qa.question_key', 'like', $prefix.'%')
            ->where(function ($w) use ($user, $circleId) {
                if ($circleId) {
                    $w->orWhere(fn ($x) => $x->where('qa.household_id', $circleId)
                        ->where('qa.answer_kind', 'no')
                        ->whereRaw("qa.payload->>'reason' = 'stranger'"));
                }
                $w->orWhere(fn ($x) => $x->where('qa.user_id', $user->id)->where(fn ($k) => $k
                    ->where(fn ($d) => $d->where('qa.answer_kind', 'dont_know')->where('qa.created_at', '>', now()->subDays(self::DONT_KNOW_TTL_DAYS)))
                    ->orWhere(fn ($d) => $d->where('qa.answer_kind', 'skipped')->where('qa.created_at', '>', now()->subDays(self::SKIPPED_TTL_DAYS)))));
            });
    }

    /**
     * Visages à identifier par photo d'un album, tels que le jeu les proposera
     * (contexte, arrière-plans et réponses du journal écartés) : [media_id => n].
     *
     * @return array<string, int>
     */
    public function pendingFacesByMedia(User $user, Album $album): array
    {
        return $this->pendingFaces($user, $album)->countBy('media_id')->all();
    }

    /** Les mêmes, visage par visage (id, media_id, bounding_box). */
    public function pendingFaces(User $user, Album $album): \Illuminate\Support\Collection
    {
        $ids = array_column($this->filterExcluded($user, $this->detectFaceGaps($user, $album, 2000)), 'subject_id');

        return $ids === [] ? collect() : DetectedFace::whereIn('id', $ids)->get(['id', 'media_id', 'bounding_box']);
    }

    /** Ce visage a-t-il été dit « inconnu » dans le cercle courant du compte ? */
    private function strangerInCircle(DetectedFace $face, ?User $user): bool
    {
        $circleId = $user?->currentCircle()?->id;

        return $circleId !== null && QuestAnswer::where('household_id', $circleId)
            ->where('question_key', QuestType::FaceIdentify->key($face->id))
            ->where('answer_kind', 'no')
            ->whereRaw("payload->>'reason' = 'stranger'")
            ->exists();
    }

    /** Réponse « personne inconnue » donnée depuis un cercle (vaut pour lui seul). */
    private static function isCircleStranger(QuestAnswer $a): bool
    {
        return $a->question_type === QuestType::FaceIdentify->value
            && $a->answer_kind === 'no'
            && $a->household_id !== null
            && ($a->payload['reason'] ?? null) === 'stranger';
    }

    /**
     * Parmi ces visages, ceux dits « inconnus » dans le cercle courant du
     * compte (à ne plus compter comme « à identifier » pour lui).
     *
     * @param  iterable<string>  $faceIds
     * @return array<string, true>
     */
    public function circleStrangerFaceIds(User $user, iterable $faceIds): array
    {
        $circleId = $user->currentCircle()?->id;
        $keys = collect($faceIds)->map(fn ($id) => QuestType::FaceIdentify->key($id))->all();
        if (! $circleId || $keys === []) {
            return [];
        }

        return QuestAnswer::where('household_id', $circleId)
            ->whereIn('question_key', $keys)
            ->where('answer_kind', 'no')
            ->get(['subject_id', 'household_id', 'question_type', 'answer_kind', 'payload'])
            ->filter(fn ($a) => self::isCircleStranger($a))
            ->mapWithKeys(fn ($a) => [$a->subject_id => true])
            ->all();
    }

    /** Visage d'arrière-plan : minuscule, ou bien plus petit que le plus grand de la photo. */
    public const BACKGROUND_MIN_WIDTH = 1.5;    // % de la largeur de la photo

    public const BACKGROUND_MAX_RATIO = 0.33;   // vs le plus grand visage de la photo

    public static function isBackgroundFace(float $width, float $largestOnPhoto): bool
    {
        return $width < self::BACKGROUND_MIN_WIDTH
            || ($largestOnPhoto > 0 && $width < self::BACKGROUND_MAX_RATIO * $largestOnPhoto);
    }

    /** Photos du user sans date ou sans géolocalisation (owner-only : seules
     * ses propres photos sont modifiables, cf. MediaController::update). */
    private function detectMediaGaps(User $user): array
    {
        $undated = Media::inContext($user)->where('user_id', $user->id)
            ->where('type', 'photo')
            ->askable()
            ->whereNull('taken_at')
            ->latest()
            ->limit(self::DETECTOR_LIMIT)
            ->pluck('id')
            ->map(fn ($id) => ['type' => QuestType::MediaDate->value, 'subject_id' => $id, 'distance' => 1]);

        $unlocated = Media::inContext($user)->where('user_id', $user->id)
            // Où a-t-on photographié une lettre ou un article ? Sans intérêt.
            ->notAText()
            ->askable()
            ->whereDoesntHave('metadata', fn ($q) => $q->whereNotNull('latitude'))
            ->latest()
            ->limit(self::DETECTOR_LIMIT)
            ->pluck('id')
            ->map(fn ($id) => ['type' => QuestType::MediaGeo->value, 'subject_id' => $id, 'distance' => 1]);

        return $undated->concat($unlocated)->all();
    }

    /**
     * Retire les questions éteintes par le journal : « answered » et « non »
     * éteignent pour tout le monde (TTL éventuel sur « non »), « je ne sais
     * pas » et « passer » pour ce seul utilisateur (avec expiration).
     */
    private function filterExcluded(User $user, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $keys = array_map(
            fn ($c) => QuestType::from($c['type'])->key($c['subject_id']),
            $candidates,
        );

        $answers = QuestAnswer::whereIn('question_key', array_unique($keys))
            ->get(['question_key', 'user_id', 'household_id', 'answer_kind', 'question_type', 'payload', 'created_at']);

        $circleId = $user->currentCircle()?->id;
        $excluded = [];
        foreach ($answers as $a) {
            // Visage « inconnu / pas du groupe » : éteint seulement dans le
            // cercle où on l'a dit.
            if (self::isCircleStranger($a)) {
                if ($a->household_id === $circleId) {
                    $excluded[$a->question_key] = true;
                }

                continue;
            }

            $perUser = QuestType::from($a->question_type)->perUser();

            $globallyExcluded = ! $perUser && match ($a->answer_kind) {
                'answered' => true,
                'no' => ($ttl = QuestType::from($a->question_type)->noAnswerTtlDays()) === null
                    || $a->created_at->gt(now()->subDays($ttl)),
                default => false,
            };

            $mineExcluded = $a->user_id === $user->id && match ($a->answer_kind) {
                'answered' => $perUser,
                'dont_know' => $a->created_at->gt(now()->subDays(self::DONT_KNOW_TTL_DAYS)),
                'skipped' => $a->created_at->gt(now()->subDays(self::SKIPPED_TTL_DAYS)),
                default => false,
            };

            if ($globallyExcluded || $mineExcluded) {
                $excluded[$a->question_key] = true;
            }
        }

        return array_values(array_filter(
            $candidates,
            fn ($c, $i) => ! isset($excluded[$keys[$i]]),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * Rythme de l'accueil, par blocs de 5 : 4 visages, puis 1 question d'une
     * autre catégorie (photos, famille, vie ; amis en mode amis) qui tourne
     * d'un bloc à l'autre. Sans visage, les autres catégories se succèdent.
     *
     * Seule la tête du lot est présentée, et le lot est recalculé après
     * chaque réponse : la suite reprend donc où en est l'utilisateur (ses
     * réponses récentes, puis les questions sur soi placées en tête). Stable
     * sur la journée (graine jour + compte), comme la « personne du jour ».
     */
    private function order(User $user, array $candidates, array $self): array
    {
        $buckets = $this->buckets($candidates, now()->toDateString().$user->id);
        $sequence = array_merge($this->recentSequence($user), array_map(fn ($c) => $this->step($c), $self));

        $ordered = [];
        while ($buckets !== []) {
            $category = $this->nextCategory(array_keys($buckets), $sequence);
            $picked = $this->pickFrom($buckets[$category], $sequence[array_key_last($sequence)]['subject_id'] ?? null);
            if ($buckets[$category] === []) {
                unset($buckets[$category]);
            }
            $ordered[] = $picked;
            $sequence[] = $this->step($picked);
        }

        return $ordered;
    }

    /**
     * Candidats rangés par catégorie, chacune triée par intérêt : poids du
     * type / (1 + 0,3 × distance de parenté), avec un bruit du jour (± 25 %)
     * propre à chaque question.
     *
     * @return array<string, list<array>>
     */
    private function buckets(array $candidates, string $seed): array
    {
        $scored = [];
        foreach ($candidates as $c) {
            $key = $c['type'].':'.$c['subject_id'];
            $score = (self::WEIGHTS[$c['type']] ?? 2) / (1 + self::DISTANCE_PENALTY * $c['distance'])
                * (0.75 + (crc32($seed.$key) % 1001) / 2000);
            $scored[QuestType::from($c['type'])->category()][] = [$score, $c];
        }

        return array_map(function ($bucket) {
            usort($bucket, fn ($a, $b) => $b[0] <=> $a[0]);

            return array_column($bucket, 1);
        }, $scored);
    }

    /**
     * Visage tant que le bloc en cours n'en compte pas 4 (ou s'il ne reste
     * qu'eux), sinon une question d'une autre catégorie.
     */
    private function nextCategory(array $available, array $sequence): string
    {
        $others = array_values(array_diff($available, ['faces']));
        $facesDue = in_array('faces', $available, true)
            && ($others === [] || $this->faceRun($sequence) < self::FACES_PER_BLOCK);

        return $facesDue ? 'faces' : $this->nextOtherCategory($others, $sequence);
    }

    /** Nombre de visages enchaînés en fin de séquence. */
    private function faceRun(array $sequence): int
    {
        $run = 0;
        for ($i = count($sequence) - 1; $i >= 0 && $sequence[$i]['category'] === 'faces'; $i--) {
            $run++;
        }

        return $run;
    }

    /**
     * Catégorie de la prochaine question « autre » : jamais celle de la
     * précédente s'il en reste une autre, puis la moins présente parmi les
     * dernières questions hors visages (réponses récentes comprises) ; à
     * égalité, la préférée (CATEGORY_WEIGHTS).
     */
    private function nextOtherCategory(array $others, array $sequence): string
    {
        $recent = array_slice(array_values(array_filter(
            array_column($sequence, 'category'),
            fn ($category) => $category !== 'faces',
        )), -self::RECENT_OTHERS);

        if (count($others) > 1 && $recent !== []) {
            $others = array_values(array_diff($others, [$recent[array_key_last($recent)]]));
        }

        $fatigue = array_count_values($recent);
        $priority = fn ($category) => self::CATEGORY_WEIGHTS[$category] / (1 + ($fatigue[$category] ?? 0));
        usort($others, fn ($a, $b) => $priority($b) <=> $priority($a));

        return $others[0];
    }

    /**
     * Retire et renvoie la meilleure question de la catégorie — pas sur le
     * même sujet que la précédente quand c'est possible.
     */
    private function pickFrom(array &$bucket, ?string $previousSubject): array
    {
        $index = 0;
        foreach ($bucket as $i => $c) {
            if ($c['subject_id'] !== $previousSubject) {
                $index = $i;
                break;
            }
        }

        return array_splice($bucket, $index, 1)[0];
    }

    /**
     * Où en est l'utilisateur, d'après son journal : ses dernières réponses
     * hors visages (rotation des catégories), puis les visages enchaînés
     * depuis (rythme 4 + 1, y compris ceux du jeu « Qui est-ce ? »). Les
     * visages ne sont jamais repoussés par la mémoire, seulement comptés.
     *
     * @return list<array{category: string, subject_id: ?string}>
     */
    private function recentSequence(User $user): array
    {
        $face = QuestType::FaceIdentify->value;
        $others = QuestAnswer::where('user_id', $user->id)
            ->where('question_type', '!=', $face)
            ->latest()
            ->limit(self::RECENT_OTHERS)
            ->get(['question_type', 'subject_id', 'created_at']);

        $facesSince = QuestAnswer::where('user_id', $user->id)
            ->where('question_type', $face)
            ->when($others->first(), fn ($q, $last) => $q->where('created_at', '>', $last->created_at))
            ->count();

        return array_merge(
            $others->reverse()
                ->map(fn ($a) => ['category' => QuestType::from($a->question_type)->category(), 'subject_id' => $a->subject_id])
                ->values()
                ->all(),
            array_fill(0, min($facesSince, self::FACES_PER_BLOCK), ['category' => 'faces', 'subject_id' => null]),
        );
    }

    /** Trace d'une question dans la séquence (catégorie, sujet). */
    private function step(array $candidate): array
    {
        return ['category' => QuestType::from($candidate['type'])->category(), 'subject_id' => $candidate['subject_id']];
    }

    /** Hydrate la question pour le front (libellé, sujet, données d'UI). */
    private function present(User $user, QuestType $type, Model $subject): array
    {
        $question = [
            'type' => $type->value,
            'subject_id' => $subject->id,
            'key' => $type->key($subject->id),
            'allows_no' => $type->allowsNo(),
        ];

        if ($subject instanceof Person) {
            $question['self'] = $subject->id === $user->person_id;
            $question['prompt'] = $question['self']
                ? $this->selfPrompt($type) ?? $this->personPrompt($type, $subject)
                : $this->personPrompt($type, $subject);
            $question['person'] = $this->personPayload($subject);
            if ($type === QuestType::HowMet) {
                $question['how_met'] = $this->howMetPayload($user, $subject);
            }
        } elseif ($subject instanceof Media) {
            $question['prompt'] = $type === QuestType::MediaDate
                ? __('Quand cette photo a-t-elle été prise ?')
                : __('Où cette photo a-t-elle été prise ?');
            $question['media'] = [
                'id' => $subject->id,
                'image_url' => url("/vision/media/{$subject->id}/image?conversion=medium"),
                'full_url' => url("/vision/media/{$subject->id}/image?conversion=large"),
                'title' => $subject->title,
                'origin' => $this->photoOrigin($user, $subject),
            ];
        } elseif ($subject instanceof \App\Models\ResearchQuestion) {
            $question['prompt'] = $subject->question;
            $question['research'] = [
                'details' => \Illuminate\Support\Str::limit((string) $subject->details, 400),
                'documents' => $subject->payloadFor($user)['documents']->take(3),
            ];
            // La fiche la plus proche de soi parmi celles concernées.
            $dist = app(GenealogyService::class)->closeness($user->person_id);
            $main = $subject->people()->visibleTo($user)->get()->sortBy(fn ($p) => $dist[$p->id] ?? PHP_INT_MAX)->first();
            if ($main) {
                $question['person'] = $this->personPayload($main);
            }
        } elseif ($subject instanceof \App\Models\StoryQuestion) {
            $story = $subject->story;
            $main = $story->load('people')->mainPerson();
            $question['prompt'] = $subject->text;
            $question['story'] = [
                'id' => $story->id,
                'title' => $story->title,
                'summary' => \Illuminate\Support\Str::limit((string) $story->summary, 180),
                'url' => url("/stories/{$story->id}#doutes"),
            ];
            // Le personnage principal : son portrait et sa fiche, comme les autres questions.
            if ($main && $main->isVisibleTo($user)) {
                $question['person'] = $this->personPayload($main);
            }
        } elseif ($subject instanceof DetectedFace) {
            $question['prompt'] = __('Qui est cette personne ?');
            $question['face'] = [
                'id' => $subject->id,
                'crop_url' => url("/vision/faces/{$subject->id}/crop"),
                'media_id' => $subject->media_id,
                // Photo entière + cadre (%) pour situer le visage dans son contexte.
                'image_url' => url("/vision/media/{$subject->media_id}/image?conversion=large"),
                'bounding_box' => $subject->bounding_box,
                // Années de la photo et âge du visage : classement de « Quelqu'un d'autre ».
                'photo' => app(\App\Services\Vision\FacePlausibility::class)->photoContext($subject->media, $subject),
                'origin' => $this->photoOrigin($user, $subject->media),
                // « Sur cette photo avec Antoine et Pauline » : les personnes
                // déjà identifiées (visibles) aident à reconnaître la suivante.
                'with' => $subject->media->people()->visibleTo($user)->orderBy('name')->limit(4)->pluck('people.name'),
                'suggestions' => $this->contextSuggestions($user, $this->faceMatcher->rankedCandidates(
                    $subject,
                    $this->faceMatcher->matchThreshold(),
                    $subject->media->user_id,
                    $user,
                )),
            ];
        }

        return $question;
    }

    /**
     * Suggestions d'un « Qui est-ce ? » limitées aux fiches du cercle courant :
     * on ne propose pas, à l'aveugle, les noms d'une autre famille ou d'un
     * autre groupe (même présents à l'événement, même pour un admin). Les 4
     * meilleures.
     */
    private function contextSuggestions(User $user, array $ranked): array
    {
        if ($ranked === []) {
            return [];
        }
        $allowed = Person::inContext($user)
            ->whereIn('people.id', array_map(fn ($s) => $s['person']['id'], $ranked))
            ->pluck('people.id')
            ->flip();

        return array_slice(array_values(array_filter($ranked, fn ($s) => isset($allowed[$s['person']['id']]))), 0, 4);
    }

    /**
     * D'où vient la photo d'une question : ses albums visibles du compte (du
     * cercle courant d'abord), sa date, et qui l'a envoyée si ce n'est pas lui.
     *
     * @return array{albums: list<array{id: string, name: string}>, date: ?string, owner: ?string}
     */
    private function photoOrigin(User $user, Media $media): array
    {
        $albums = $media->albums()
            ->accessibleBy($user)
            ->orderBy('name')
            ->get(['albums.id', 'albums.name'])
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name])
            ->values()
            ->all();

        return [
            'albums' => $albums,
            'date' => $media->taken_at?->toDateString(),
            // Vieilles photos : « années 1970 » plutôt qu'un faux 1er janvier.
            'date_precision' => $media->taken_at_precision,
            'owner' => $media->user_id !== $user->id ? $media->user?->name : null,
        ];
    }

    /** Question posée au membre sur sa propre fiche (null : formulation habituelle). */
    private function selfPrompt(QuestType $type): ?string
    {
        return match ($type) {
            QuestType::BirthDate => __('Quelle est ta date de naissance ?'),
            QuestType::Address => __('Dans quelle ville habites-tu ? (la ville suffit)'),
            QuestType::BirthPlace => __('Où es-tu né·e ?'),
            default => null,
        };
    }

    private function personPrompt(QuestType $type, Person $person): string
    {
        // Accords : une clé complète par forme (elle / il ; née / né / né·e
        // quand le genre est inconnu).
        $gender = match ($person->gender) {
            'F' => 'F',
            'M' => 'M',
            default => 'U',
        };
        $female = $gender === 'F';
        $name = ['name' => $person->name];

        return match ($type) {
            QuestType::BirthDate => __('Quelle est la date de naissance de :name ?', $name),
            QuestType::BirthPlace => match ($gender) {
                'F' => __('Où est née :name ?', $name),
                'M' => __('Où est né :name ?', $name),
                default => __('Où est né·e :name ?', $name),
            },
            QuestType::DeathStatus => $female
                ? __(':name est-elle encore en vie ?', $name)
                : __(':name est-il encore en vie ?', $name),
            QuestType::DeathDateOld => match ($gender) {
                'F' => __('Savez-vous quand :name est décédée ?', $name),
                'M' => __('Savez-vous quand :name est décédé ?', $name),
                default => __('Savez-vous quand :name est décédé·e ?', $name),
            },
            QuestType::DeathPlace => match ($gender) {
                'F' => __('Où :name est-elle décédée ?', $name),
                'M' => __('Où :name est-il décédé ?', $name),
                default => __('Où :name est-il décédé·e ?', $name),
            },
            QuestType::Gender => $female
                ? __(':name était-elle un homme ou une femme ?', $name)
                : __(':name était-il un homme ou une femme ?', $name),
            QuestType::ParentFather => __('Qui est le père de :name ?', $name),
            QuestType::ParentMother => __('Qui est la mère de :name ?', $name),
            QuestType::MaritalStatus => match ($gender) {
                'F' => __(':name a-t-elle été mariée ou en couple ?', $name),
                'M' => __(':name a-t-il été marié ou en couple ?', $name),
                default => __(':name a-t-il été marié·e ou en couple ?', $name),
            },
            QuestType::MaidenName => __('Quel était le nom de jeune fille de :name ?', $name),
            QuestType::Job => $female
                ? __('Quel métier :name a-t-elle exercé ?', $name)
                : __('Quel métier :name a-t-il exercé ?', $name),
            QuestType::Education => $female
                ? __('Où :name a-t-elle étudié (école, diplôme…) ?', $name)
                : __('Où :name a-t-il étudié (école, diplôme…) ?', $name),
            QuestType::Residence => $female
                ? __('Où :name a-t-elle habité ?', $name)
                : __('Où :name a-t-il habité ?', $name),
            QuestType::Address => __('Quelle est l\'adresse actuelle de :name ?', $name),
            QuestType::HowMet => __('Comment as-tu connu :name ?', $name),
            default => $person->name,
        };
    }

    /**
     * Contexte de la question « comment as-tu connu X » : photos ensemble,
     * première année, et suggestion « par … » = la personne la plus souvent
     * photographiée à la fois avec soi et avec X.
     */
    private function howMetPayload(User $user, Person $friend): array
    {
        $mine = $this->network->coTagged($user, $user->person_id);
        $theirs = $this->network->coTagged($user, $friend->id);

        $best = null;
        $bestScore = 0;
        foreach ($theirs as $id => [$n]) {
            if ($id === $user->person_id || ! isset($mine[$id])) {
                continue;
            }
            $score = min($n, $mine[$id][0]);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$id, $score];
            }
        }
        $via = $best ? Person::visibleTo($user)->find($best, ['id', 'name']) : null;

        return [
            'photos' => $mine[$friend->id][0] ?? 0,
            'since' => $mine[$friend->id][1] ?? null,
            'via' => $via ? ['id' => $via->id, 'name' => $via->name] : null,
            'contexts' => collect(PersonLink::contextLabels())->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
        ];
    }

    private function personPayload(Person $person): array
    {
        $person->loadMissing('avatar');
        $person->loadCount(Person::matchedFacesCountRelation());

        return [
            'id' => $person->id,
            'name' => $person->name,
            'birth_year' => $person->birth_date?->year,
            'avatar_url' => $this->avatarUrl($person),
        ];
    }

    /** Miroir de DashboardController::avatarUrl / PersonController::resolveAvatarUrl. */
    private function avatarUrl(Person $person): ?string
    {
        return $person->avatarUrl();
    }

    private function hasRelationship(string $personId): bool
    {
        return DB::table('person_relationships')
            ->where('person1_id', $personId)
            ->orWhere('person2_id', $personId)
            ->exists();
    }
}
