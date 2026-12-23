<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Person;
use App\Services\CelebrationService;
use App\Services\MediaService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    /** Personnes éloignées : annoncées seulement ce nombre de jours avant. */
    private const DISTANT_WINDOW_DAYS = 3;

    /** Fenêtre (en jours) des fêtes & anniversaires à venir affichés. */
    private const CELEBRATIONS_WINDOW_DAYS = 15;

    public function __construct(
        protected MediaService $mediaService,
        protected CelebrationService $celebrations,
    ) {}

    public function index()
    {
        $onThisDay = $this->onThisDay();

        return Inertia::render('Dashboard', [
            'onThisDay' => $onThisDay,
            'celebrations' => $this->celebrations(),
            // Récaps à la une (anniversaire : « Prénom au fil des ans »)
            'recaps' => app(\App\Services\RecapService::class)->featured(auth()->user()),
            // La personne du jour est le REPLI quand aucun souvenir daté du jour.
            'personOfTheDay' => $onThisDay->isEmpty() ? $this->personOfTheDay() : null,
            'showGuide' => auth()->user()->dashboard_guide_hidden_at === null,
            // « Une histoire de famille » : la plus récente du mois, sinon une par semaine.
            'story' => $this->storyOfTheWeek(),
            // « Qui ressemble à qui ? » : la carte se charge à part (calcul
            // mis en cache pour la journée), seulement si le réglage est actif.
            'lookalikeEnabled' => app(\App\Services\LookalikeService::class)->availableFor(auth()->user()),
            // Invitations reçues dans un cercle, à accepter ou refuser.
            'circleInvitations' => \App\Models\CircleInvitation::waitingFor(auth()->user()),
            // Personnes qui se sont identifiées sur MES photos, à confirmer.
            'selfTags' => collect(app(\App\Services\SelfTags::class)->pendingFor(auth()->user()))
                ->map(fn ($i) => [
                    'media_id' => $i['media_id'],
                    'person_id' => $i['person_id'],
                    'name' => $i['name'],
                    'albums' => $i['albums'],
                    'thumbnail_url' => app(\App\Services\MediaService::class)->thumbnailUrl($i['media']),
                ])->values(),
            // Médias ajoutés à SA fiche par d'autres, à valider.
            'fichePending' => app(\App\Services\FichePublisher::class)->pendingFor(auth()->user())
                ->map(fn ($m) => [
                    'id' => $m->id,
                    'type' => $m->type,
                    'thumbnail_url' => app(\App\Services\MediaService::class)->thumbnailUrl($m),
                    'by' => strtok($m->user?->name ?? '', ' '),
                ])->values(),
        ]);
    }

    /**
     * Histoire mise en avant sur l'accueil : celle publiée ce mois-ci (la plus
     * récente), sinon une histoire tirée au sort pour la semaine.
     */
    private function storyOfTheWeek(): ?array
    {
        $user = auth()->user();
        $stories = \App\Models\Story::inContext($user)->whereNotNull('published_at')
            ->with(['people', 'chapters'])->orderByDesc('published_at')->get();
        if ($stories->isEmpty()) {
            return null;
        }
        $story = $stories->first(fn ($s) => $s->published_at->gte(now()->subDays(30)))
            ?? $stories[crc32($user->id.now()->format('o-W')) % $stories->count()];

        $mediaId = $story->mediaIds()[0] ?? null;
        $cover = $mediaId ? \App\Models\Media::accessibleBy($user)->with('conversions')->find($mediaId) : null;
        $main = $story->mainPerson();

        return [
            'id' => $story->id,
            'title' => $story->title,
            'summary' => \Illuminate\Support\Str::limit((string) $story->summary, 220),
            'kind' => $story->kind,
            'chapters' => $story->chapters->count(),
            'cover' => $cover ? $this->mediaService->thumbnailUrl($cover, ['medium', 'small']) : null,
            'main' => $main ? ['id' => $main->id, 'name' => $main->name] : null,
            'new' => $story->published_at->gte(now()->subDays(30)),
        ];
    }

    /**
     * « Qui ressemble à qui ? » : la personne du jour et ses sosies (null s'il
     * n'y a pas de candidat ou si le réglage est coupé).
     */
    public function lookalike(Request $request, \App\Services\LookalikeService $lookalikes)
    {
        return response()->json(['lookalike' => $lookalikes->forDashboard($request->user())]);
    }

    /**
     * Masque le bloc « Bien démarrer » pour ce compte (définitif, par personne).
     */
    public function hideGuide(Request $request)
    {
        $request->user()->forceFill(['dashboard_guide_hidden_at' => now()])->save();

        return response()->json(['message' => __('Guide masqué.')]);
    }

    /**
     * « Ce jour-là » : les médias pris un même jour (mois + jour) les années
     * précédentes, groupés par année, de la plus récente à la plus ancienne.
     */
    protected function onThisDay()
    {
        $today = now();

        // Famille : ses propres photos ; cercle d'amis : les photos du cercle
        // (y compris celles des autres membres).
        $user = auth()->user();
        $memories = Media::with('conversions')
            ->when(
                $user->mode() === \App\Models\Household::KIND_FRIENDS,
                fn ($q) => $q->inContext($user),
                // Famille : ses photos, hors celles partagées seulement entre amis.
                fn ($q) => $q->inContext($user)->where('media.user_id', $user->id),
            )
            ->whereNotNull('taken_at')
            ->exactDate()
            ->notAText()
            ->whereRaw('EXTRACT(MONTH FROM taken_at) = ?', [$today->month])
            ->whereRaw('EXTRACT(DAY FROM taken_at) = ?', [$today->day])
            ->whereRaw('EXTRACT(YEAR FROM taken_at) < ?', [$today->year])
            ->orderByDesc('taken_at')
            ->limit(48)
            ->get();

        $this->mediaService->hydrateSignedUrls($memories);

        return $memories
            ->groupBy(fn ($media) => $media->taken_at->year)
            ->map(fn ($group, $year) => [
                'year'      => (int) $year,
                'years_ago' => $today->year - (int) $year,
                'media'     => $group->take(8)->values(),
            ])
            ->sortByDesc('year')
            ->values();
    }

    /**
     * Fêtes & anniversaires dans les 15 prochains jours : anniversaires de
     * naissance (personnes vivantes) et anniversaires de mariage/union
     * (unions non terminées, dates portées par person_relationships).
     */
    protected function celebrations()
    {
        $today = now()->startOfDay();
        $entries = collect();
        $user = auth()->user();
        $friends = $user->mode() === \App\Models\Household::KIND_FRIENDS;
        // Les proches d'abord ; les autres n'ont que la place qui reste. Entre
        // amis, pas de parenté : tout le monde est proche.
        $closeIds = $friends ? null : $this->celebrations->closeCircleQuery($user)->pluck('people.id')->flip();
        $isClose = fn ($id) => $closeIds === null || isset($closeIds[$id]);

        // Anniversaires de naissance (logique partagée avec le push quotidien).
        $birthdays = $this->celebrations->upcomingBirthdays(
            $today,
            self::CELEBRATIONS_WINDOW_DAYS,
            Person::inContext(auth()->user()),
        );
        $this->loadAvatars($birthdays->pluck('person'));

        foreach ($birthdays as ['person' => $person, 'age' => $age, 'days_until' => $days]) {
            $entries->push([
                'kind' => 'birthday',
                'emoji' => '🎂',
                'title' => $person->name,
                // Entre amis, pas d'âge : juste le jour.
                'sub' => auth()->user()->mode() === \App\Models\Household::KIND_FRIENDS
                    ? $this->whenLabel($days, __('Aujourd\'hui'), __('Demain'), __('Dans :days jours', ['days' => $days]))
                    : $this->whenLabel(
                        $days,
                        trans_choice(':count an aujourd\'hui|:count ans aujourd\'hui', $age),
                        trans_choice(':count an demain|:count ans demain', $age),
                        trans_choice(':count an dans :days jours|:count ans dans :days jours', $age, ['days' => $days]),
                    ),
                'days_until' => $days,
                'avatar_url' => $this->avatarUrl($person),
                'person_id' => $person->id,
            ]);
        }

        // Proches disparus : leur naissance, aux dizaines seulement.
        $births = $friends ? collect() : $this->celebrations->upcomingBirthMemorials(
            $today,
            self::CELEBRATIONS_WINDOW_DAYS,
            $this->celebrations->closeCircleQuery($user),
        );
        $this->loadAvatars($births->pluck('person'));
        foreach ($births as ['person' => $person, 'age' => $age, 'days_until' => $days]) {
            $entries->push([
                'kind' => 'memorial',
                'emoji' => '🕯️',
                'title' => $person->name,
                'sub' => $this->whenLabel(
                    $days,
                    __('Aurait :count ans aujourd\'hui', ['count' => $age]),
                    __('Aurait :count ans demain', ['count' => $age]),
                    trans_choice('Aurait :age ans dans :count jour|Aurait :age ans dans :count jours', $days, ['age' => $age]),
                ),
                'days_until' => $days,
                'avatar_url' => $this->avatarUrl($person),
                'person_id' => $person->id,
            ]);
        }

        // Anniversaires de décès (dizaines) : uniquement le cercle proche du
        // visiteur, ton sobre. Famille
        // seulement : pas d'« en mémoire » dans l'accueil d'un cercle d'amis.
        $memorials = auth()->user()->mode() === \App\Models\Household::KIND_FRIENDS
            ? collect()
            : $this->celebrations->upcomingMemorials(
                $today,
                self::CELEBRATIONS_WINDOW_DAYS,
                $this->celebrations->closeCircleQuery(auth()->user()),
            );
        $this->loadAvatars($memorials->pluck('person'));

        foreach ($memorials as ['person' => $person, 'years' => $years, 'days_until' => $days]) {
            $entries->push([
                'kind' => 'memorial',
                'emoji' => '🕯️',
                'title' => $person->name,
                'sub' => $this->whenLabel(
                    $days,
                    trans_choice('En mémoire · :count an aujourd\'hui|En mémoire · :count ans aujourd\'hui', $years),
                    trans_choice('En mémoire · :count an demain|En mémoire · :count ans demain', $years),
                    trans_choice('En mémoire · :count an dans :days jours|En mémoire · :count ans dans :days jours', $years, ['days' => $days]),
                ),
                'days_until' => $days,
                'avatar_url' => $this->avatarUrl($person),
                'person_id' => $person->id,
            ]);
        }

        // Fêtes des prénoms du jour (calendrier Nominis, cache local) :
        // uniquement le jour J, pour les personnes vivantes dont le prénom
        // correspond (accents/casse ignorés).
        $names = app(\App\Services\NameDayService::class)->namesFor($today);
        if ($names !== []) {
            // Proches présumés vivants ; entre amis, toutes les fiches du cercle
            // (leur date de naissance est rarement connue).
            $celebrated = ($friends
                ? Person::inContext($user)->whereNull('death_date')
                : CelebrationService::presumedLiving(Person::inContext($user))->whereIn('people.id', $closeIds->keys()))
                ->get(['people.id', 'people.name', 'people.first_name', 'people.avatar_media_id'])
                ->filter(function (Person $person) use ($names) {
                    $first = $person->first_name ?: strtok($person->name, ' ');
                    return $first && in_array(\App\Services\NameDayService::normalize($first), $names, true);
                });
            $this->loadAvatars($celebrated);

            foreach ($celebrated as $person) {
                $first = $person->first_name ?: strtok($person->name, ' ');
                $entries->push([
                    'kind' => 'nameday',
                    'emoji' => '🥳',
                    'title' => $person->name,
                    'sub' => __('Bonne fête :name !', ['name' => $first]),
                    'days_until' => 0,
                    'avatar_url' => $this->avatarUrl($person),
                    'person_id' => $person->id,
                ]);
            }
        }

        // Anniversaires de mariage / d'union.
        $unions = DB::table('person_relationships as r')
            ->join('people as p1', 'p1.id', '=', 'r.person1_id')
            ->join('people as p2', 'p2.id', '=', 'r.person2_id')
            ->whereIn('r.person1_id', Person::inContext(auth()->user())->select('people.id'))
            ->whereIn('r.person2_id', Person::inContext(auth()->user())->select('people.id'))
            ->whereNotNull('r.start_date')
            ->whereNull('r.end_date')
            ->whereNull('p1.death_date')
            ->whereNull('p2.death_date')
            // Décès jamais saisi (ancêtres) : ni conjoint de plus de 100 ans, ni
            // noces au-delà du platine.
            ->where('r.start_date', '>=', $today->copy()->subYears(75)->toDateString())
            ->where(fn ($q) => $q->whereNull('p1.birth_date')->orWhere('p1.birth_date', '>=', $today->copy()->subYears(CelebrationService::MAX_PLAUSIBLE_AGE)->toDateString()))
            ->where(fn ($q) => $q->whereNull('p2.birth_date')->orWhere('p2.birth_date', '>=', $today->copy()->subYears(CelebrationService::MAX_PLAUSIBLE_AGE)->toDateString()))
            ->get(['r.start_date', 'r.type', 'p1.id as p1_id', 'p1.name as p1_name', 'p2.name as p2_name']);

        foreach ($unions as $union) {
            $start = Carbon::parse($union->start_date)->startOfDay();
            $days = CelebrationService::daysUntilAnniversary($start, $today, self::CELEBRATIONS_WINDOW_DAYS);
            if ($days === null) {
                continue;
            }
            $years = $today->copy()->addDays($days)->year - $start->year;
            $entries->push([
                'kind' => 'wedding',
                'emoji' => '💍',
                'title' => "{$union->p1_name} & {$union->p2_name}",
                'sub' => $union->type === 'partner'
                    ? $this->whenLabel(
                        $days,
                        trans_choice(':count an d\'union aujourd\'hui|:count ans d\'union aujourd\'hui', $years),
                        trans_choice(':count an d\'union demain|:count ans d\'union demain', $years),
                        trans_choice(':count an d\'union dans :days jours|:count ans d\'union dans :days jours', $years, ['days' => $days]),
                    )
                    : $this->whenLabel(
                        $days,
                        trans_choice(':count an de mariage aujourd\'hui|:count ans de mariage aujourd\'hui', $years),
                        trans_choice(':count an de mariage demain|:count ans de mariage demain', $years),
                        trans_choice(':count an de mariage dans :days jours|:count ans de mariage dans :days jours', $years, ['days' => $days]),
                    ),
                'days_until' => $days,
                'avatar_url' => null,
                'person_id' => $union->p1_id,
            ]);
        }

        // Les autres : seulement les tout derniers jours avant la date (à 8 jours,
        // l'anniversaire d'une cousine éloignée n'intéresse pas encore).
        return $entries
            ->map(fn ($e) => $e + ['close' => $isClose($e['person_id'])])
            ->filter(fn ($e) => $e['close'] || $e['days_until'] <= self::DISTANT_WINDOW_DAYS)
            ->sortBy(fn ($e) => [$e['close'] ? 0 : 1, $e['days_until']])
            ->values()->take(12);
    }

    /**
     * Phrase selon l'échéance (aujourd'hui, demain, dans N jours) : chaque
     * variante est une phrase entière, traduite à l'appel.
     */
    private function whenLabel(int $days, string $today, string $tomorrow, string $later): string
    {
        return match (true) {
            $days === 0 => $today,
            $days === 1 => $tomorrow,
            default => $later,
        };
    }

    /**
     * Personne du jour (repli sans souvenir daté) : tirage déterministe par
     * date parmi les personnes ayant des médias — la même pour tout le monde,
     * toute la journée.
     */
    protected function personOfTheDay(): ?array
    {
        $ids = Person::inContext(auth()->user())->has('media')->orderBy('id')->pluck('id');
        if ($ids->isEmpty()) {
            return null;
        }

        $pick = $ids[crc32(now()->toDateString()) % $ids->count()];

        $person = Person::with('avatar.conversions')
            ->withCount('media')
            ->withMatchedFacesCount()
            ->find($pick);

        // Photos visibles par le visiteur : la plus ancienne date l'accroche,
        // les 4 plus récentes font la bande de vignettes.
        $photos = $person->media()
            ->inContext(auth()->user())
            ->where('type', 'photo')
            ->whereNotNull('taken_at')
            ->with('conversions')
            ->orderByDesc('taken_at')
            ->limit(4)
            ->get();
        $this->mediaService->hydrateSignedUrls($photos);

        $oldestYear = $person->media()
            ->inContext(auth()->user())
            ->whereNotNull('taken_at')
            ->min('taken_at');

        return [
            'id' => $person->id,
            'name' => $person->name,
            'avatar_url' => $this->avatarUrl($person),
            'media_count' => $person->media_count,
            'oldest_year' => $oldestYear ? Carbon::parse($oldestYear)->year : null,
            'photos' => $photos,
        ];
    }

    /**
     * Avatar d'une personne : photo de profil explicite, sinon recadrage du
     * visage tagué (miroir de PersonController::resolveAvatarUrl).
     */
    /**
     * Charge de quoi calculer l'avatar, seulement pour les quelques fiches
     * retenues (et non pour tout le répertoire parcouru).
     */
    private function loadAvatars(\Illuminate\Support\Collection $people): void
    {
        if ($people->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($people->all()))
                ->load('avatar:id')
                ->loadCount(Person::matchedFacesCountRelation());
        }
    }

    private function avatarUrl(Person $person): ?string
    {
        return $person->avatarUrl();
    }
}
