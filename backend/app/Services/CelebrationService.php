<?php

namespace App\Services;

use App\Models\Person;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Anniversaires de naissance et de décès : logique partagée entre le
 * tableau de bord (fenêtre de 15 jours) et les push quotidiens du jour J
 * (cercle proche de l'utilisateur).
 */
class CelebrationService
{
    /**
     * Fiches généalogiques sans date de décès : au-delà de cet âge, la personne
     * est présumée décédée (ni fête ni anniversaire souhaités).
     */
    public const MAX_PLAUSIBLE_AGE = 100;

    /**
     * Cercle « proche » (notifications, accueil, lettre) : tout le monde à
     * 3 liens au plus (parents, enfants, frères et sœurs, grands-parents,
     * oncles et tantes, neveux…), et quelques parentés plus longues.
     */
    public const PUSH_CIRCLE_MAX_DISTANCE = 3;

    /** Parentés à plus de 3 liens qui restent proches (choix 22/12/2026). */
    public const EXTRA_CLOSE = [
        'parent.parent.child.child',         // cousins et cousines germains
        'parent.parent.child.spouse',        // oncles et tantes par alliance
        'parent.parent.parent.child',        // grands-oncles et grands-tantes
        'parent.parent.parent.child.spouse', // … et leur conjoint
    ];

    /**
     * Anniversaires de décès : seulement les disparitions de moins de 50 ans
     * (des proches dont on se souvient), pas les ancêtres de la généalogie.
     */
    public const MEMORIAL_MAX_YEARS = 50;

    /** Au-delà, un ancêtre plutôt qu'un proche dont on se souvient. */
    public const BIRTH_MEMORIAL_MAX_AGE = 120;

    public function __construct(
        protected GenealogyService $genealogy,
    ) {}

    /**
     * Anniversaires (personnes vivantes, âge plausible) dans les $windowDays
     * prochains jours, à partir de $people (défaut : toutes les personnes).
     *
     * @return Collection<int, array{person: Person, age: int, days_until: int}>
     */
    public function upcomingBirthdays(CarbonInterface $today, int $windowDays, ?Builder $people = null): Collection
    {
        $today = Carbon::instance($today)->startOfDay();

        $query = ($people ?? Person::query())
            ->whereNotNull('birth_date')
            ->whereNull('death_date');

        return $query->get()
            ->map(function (Person $person) use ($today, $windowDays) {
                $days = self::daysUntilAnniversary($person->birth_date, $today, $windowDays);
                if ($days === null) {
                    return null;
                }
                $age = $today->copy()->addDays($days)->year - $person->birth_date->year;

                return $age > self::MAX_PLAUSIBLE_AGE
                    ? null
                    : ['person' => $person, 'age' => $age, 'days_until' => $days];
            })
            ->filter()
            ->values();
    }

    /**
     * Anniversaires de décès (disparitions de moins de MEMORIAL_MAX_YEARS
     * ans) dans les $windowDays prochains jours, aux dizaines seulement (10,
     * 20 ans…) : chaque année, il y en avait trop (choix 22/12/2026).
     *
     * @return Collection<int, array{person: Person, years: int, days_until: int}>
     */
    public function upcomingMemorials(CarbonInterface $today, int $windowDays, ?Builder $people = null): Collection
    {
        $today = Carbon::instance($today)->startOfDay();

        return ($people ?? Person::query())
            ->whereNotNull('death_date')
            ->where('death_date', '>', $today->copy()->subYears(self::MEMORIAL_MAX_YEARS + 1))
            ->get()
            ->map(function (Person $person) use ($today, $windowDays) {
                // Décès connu à l'année seulement (saisi au 1er janvier) : pas
                // de faux « En mémoire » le jour de l'An.
                if ($person->death_date->format('m-d') === '01-01') {
                    return null;
                }
                $days = self::daysUntilAnniversary($person->death_date, $today, $windowDays);
                if ($days === null) {
                    return null;
                }
                $years = $today->copy()->addDays($days)->year - $person->death_date->year;

                return $years < 1 || $years > self::MEMORIAL_MAX_YEARS || $years % 10 !== 0
                    ? null
                    : ['person' => $person, 'years' => $years, 'days_until' => $days];
            })
            ->filter()
            ->values();
    }

    /**
     * Naissance de proches disparus, aux dizaines seulement (« aurait 100
     * ans ») : à donner avec le cercle proche.
     *
     * @return Collection<int, array{person: Person, age: int, days_until: int}>
     */
    public function upcomingBirthMemorials(CarbonInterface $today, int $windowDays, Builder $people): Collection
    {
        $today = Carbon::instance($today)->startOfDay();

        return $people->whereNotNull('birth_date')->whereNotNull('death_date')->get()
            ->map(function (Person $person) use ($today, $windowDays) {
                // Naissance connue à l'année seulement (1er janvier) : pas de faux jour.
                if ($person->birth_date->format('m-d') === '01-01') {
                    return null;
                }
                $days = self::daysUntilAnniversary($person->birth_date, $today, $windowDays);
                if ($days === null) {
                    return null;
                }
                $age = $today->copy()->addDays($days)->year - $person->birth_date->year;

                return $age % 10 === 0 && $age > 0 && $age <= self::BIRTH_MEMORIAL_MAX_AGE
                    ? ['person' => $person, 'age' => $age, 'days_until' => $days]
                    : null;
            })
            ->filter()
            ->values();
    }

    /**
     * Personnes que l'on peut croire vivantes : pas de date de décès, et une
     * naissance de moins de MAX_PLAUSIBLE_AGE ans ou un compte. Un arbre est
     * plein d'ancêtres dont le décès n'a jamais été saisi.
     */
    public static function presumedLiving(Builder $people): Builder
    {
        return $people->whereNull('people.death_date')
            ->where(fn ($q) => $q
                ->where('people.birth_date', '>=', now()->subYears(self::MAX_PLAUSIBLE_AGE)->startOfYear())
                ->orWhereExists(fn ($u) => $u->selectRaw('1')->from('users')->whereColumn('users.person_id', 'people.id')));
    }

    /** Anniversaires de décès du jour $day uniquement. */
    public function memorialsOn(CarbonInterface $day, ?Builder $people = null): Collection
    {
        return $this->upcomingMemorials($day, 0, $people);
    }

    /** Anniversaires du jour $day uniquement. */
    public function birthdaysOn(CarbonInterface $day, ?Builder $people = null): Collection
    {
        return $this->upcomingBirthdays($day, 0, $people);
    }

    /**
     * Anniversaires du jour $day qui concernent l'utilisateur : son cercle
     * proche dans la famille (avec l'âge) et les fiches de ses cercles d'amis
     * (sans l'âge : entre amis, on fête, on ne compte pas). Sert au push du
     * matin et à la fête affichée à la première visite du jour.
     *
     * @return Collection<int, array{person: Person, age: ?int, friend: bool}>
     */
    public function birthdaysFor(User $user, CarbonInterface $day): Collection
    {
        $family = $this->birthdaysOn($day, $this->closeCircleQuery($user)->where('in_family_directory', true));
        $friendIds = \Illuminate\Support\Facades\DB::table('household_person')->whereIn('household_id', $user->friendCircleIds())->pluck('person_id');
        $friends = $friendIds->isEmpty()
            ? collect()
            : $this->birthdaysOn($day, Person::visibleTo($user)->whereIn('people.id', $friendIds)->where('in_family_directory', false));

        return $family->map(fn ($b) => ['person' => $b['person'], 'age' => $b['age'], 'friend' => false])
            ->concat($friends->map(fn ($b) => ['person' => $b['person'], 'age' => null, 'friend' => true]))
            ->unique(fn ($b) => $b['person']->id)
            ->values();
    }

    /**
     * Personnes du cercle proche de l'utilisateur, depuis sa fiche « moi »
     * (3 liens au plus, et EXTRA_CLOSE). Repli sans fiche liée (ou isolée dans
     * l'arbre) : les personnes présentes sur des médias qu'il peut voir.
     */
    public function closeCircleQuery(User $user): Builder
    {
        $distance = $this->genealogy->proximity($user->person_id)['distance'];
        $ids = array_keys(array_filter($distance, fn ($d) => $d <= self::PUSH_CIRCLE_MAX_DISTANCE));
        if ($ids !== []) {
            foreach ($this->genealogy->pathsFrom($user->person_id, 5) as $id => $edges) {
                if (in_array(implode('.', $edges), self::EXTRA_CLOSE, true)) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids !== []) {
            return Person::visibleTo($user)->whereIn('id', $ids);
        }

        return Person::visibleTo($user)->whereHas('media', fn ($q) => $q->accessibleBy($user));
    }

    /**
     * Jours restants avant la prochaine occurrence (mois + jour) de la date,
     * ou null au-delà de la fenêtre.
     */
    public static function daysUntilAnniversary(Carbon $date, Carbon $today, int $windowDays): ?int
    {
        // Année courante d'abord (29 février : Carbon reporte au 1er mars).
        $next = $date->copy()->year($today->year)->startOfDay();
        if ($next->lt($today)) {
            $next->addYear();
        }

        $days = (int) $today->diffInDays($next);

        return $days <= $windowDays ? $days : null;
    }
}
