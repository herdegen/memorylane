<?php

namespace App\Services;

use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * L'arbre « personne par personne » : quelqu'un au centre, sa famille autour.
 * Partagé par la télévision et le téléphone, où une grande toile à faire
 * glisser ne se lit pas. Seulement les fiches de SA famille (inFamilyOf).
 */
class TreeFamily
{
    /** Remontée des ancêtres : largement au-delà des arbres les plus anciens. */
    public const MAX_GENERATIONS = 20;

    public function __construct(private GenealogyService $genealogy) {}

    /** Soi si l'on est dans l'arbre, sinon la personne la plus photographiée. */
    public function startId(User $user): ?string
    {
        if ($user->person_id && Person::inFamilyOf($user)->whereKey($user->person_id)->exists()) {
            return $user->person_id;
        }

        return Person::inFamilyOf($user)->withCount('media')->orderByDesc('media_count')->value('id');
    }

    /** Une personne, ses parents, son ou ses conjoints, ses frères et sœurs, ses enfants. */
    public function around(User $user, string $personId): array
    {
        $q = fn () => Person::inFamilyOf($user)->with('avatar')->withMatchedFacesCount()
            ->withCount(['media as tv_photos' => fn ($m) => $m->inContext($user)->whereIn('type', ['photo', 'video'])]);
        $focus = $q()->findOrFail($personId);
        $byBirth = fn ($query) => $query->orderByRaw('birth_date IS NULL')->orderBy('birth_date')->orderBy('name');

        $parents = $byBirth($q()->whereIn('id', array_filter([$focus->father_id, $focus->mother_id])))->get()
            ->sortBy(fn ($p) => $p->id === $focus->father_id ? 0 : 1)->values();
        $children = $byBirth($q()->where(fn ($w) => $w->where('father_id', $focus->id)->orWhere('mother_id', $focus->id)))->get();
        $siblings = ($focus->father_id || $focus->mother_id)
            ? $byBirth($q()->where('id', '!=', $focus->id)->where(fn ($w) => $w
                ->when($focus->father_id, fn ($x) => $x->orWhere('father_id', $focus->father_id))
                ->when($focus->mother_id, fn ($x) => $x->orWhere('mother_id', $focus->mother_id))))->get()
            : collect();

        $unions = DB::table('person_relationships')
            ->where('person1_id', $focus->id)->orWhere('person2_id', $focus->id)
            ->get()->keyBy(fn ($r) => $r->person1_id === $focus->id ? $r->person2_id : $r->person1_id);
        $spouses = $q()->whereIn('id', $unions->keys())->get()
            ->sortBy(fn ($p) => [$unions[$p->id]->end_date ? 1 : 0, $unions[$p->id]->start_date ?? '9999'])->values();

        // Lien de parenté avec soi, pour chaque carte.
        $paths = $user->person_id ? $this->genealogy->pathsFrom($user->person_id, 8) : [];
        // Qui a encore de la famille au-delà (flèches sur les cartes).
        $ids = collect([$focus])->concat($parents)->concat($children)->concat($siblings)->concat($spouses)->pluck('id');
        // (parmi SA famille : pas de flèche vers des fiches qu'il ne voit pas)
        $withChildren = Person::inFamilyOf($user)->whereIn('father_id', $ids)->pluck('father_id')
            ->concat(Person::inFamilyOf($user)->whereIn('mother_id', $ids)->pluck('mother_id'))->flip();
        $parentIds = Person::inFamilyOf($user)->select('people.id')
            ->whereIn('people.id', collect([$focus])->concat($parents)->concat($children)->concat($siblings)->concat($spouses)
                ->flatMap(fn ($p) => [$p->father_id, $p->mother_id])->filter()->unique()->values())
            ->pluck('people.id')->flip();

        $node = function (Person $p) use ($paths, $user, $withChildren, $parentIds) {
            return $this->card($p, $user, $paths) + [
                'photos' => (int) $p->tv_photos,
                'has_parents' => isset($parentIds[$p->father_id ?? '']) || isset($parentIds[$p->mother_id ?? '']),
                'has_children' => isset($withChildren[$p->id]),
            ];
        };

        return [
            'focus' => $node($focus),
            'parents' => $parents->map($node)->values(),
            'spouses' => $spouses->map(fn ($p) => $node($p) + ['union' => $this->unionLabel($unions[$p->id], $p)])->values(),
            'siblings' => $siblings->map($node)->values(),
            'children' => $children->map($node)->values(),
        ];
    }

    /**
     * Les parents de chacun des parents, pour les montrer au-dessus d'eux.
     *
     * @param  list<array{id: string}>  $parents
     * @return array<string, array{father: ?array, mother: ?array}> par id de parent
     */
    public function grandparents(User $user, iterable $parents): array
    {
        $ids = collect($parents)->pluck('id');
        $links = Person::inFamilyOf($user)->whereIn('people.id', $ids)->get(['people.id', 'father_id', 'mother_id']);
        $people = $this->cards($user, $links->flatMap(fn ($p) => [$p->father_id, $p->mother_id])->filter()->unique()->values());

        return $links->mapWithKeys(fn ($p) => [$p->id => [
            'father' => $people[$p->father_id] ?? null,
            'mother' => $people[$p->mother_id] ?? null,
        ]])->all();
    }

    /**
     * Ancêtres génération par génération, côté paternel puis maternel. Un
     * ancêtre trouvé par deux branches n'apparaît qu'une fois, au plus près.
     *
     * @return list<array{generation: int, people: list<array>}>
     */
    public function ancestors(User $user, string $personId): array
    {
        $start = Person::inFamilyOf($user)->whereKey($personId)->firstOrFail(['people.id', 'father_id', 'mother_id']);
        // id => côté (« father » / « mother »), dans l'ordre de l'arbre.
        $level = array_filter([$start->father_id ?? '' => 'father', $start->mother_id ?? '' => 'mother'], fn ($id) => $id !== '', ARRAY_FILTER_USE_KEY);
        $seen = [$start->id => true];
        $levels = [];
        for ($g = 1; $g <= self::MAX_GENERATIONS && $level; $g++) {
            $found = Person::inFamilyOf($user)->whereIn('people.id', array_keys($level))
                ->get(['people.id', 'father_id', 'mother_id'])->keyBy('id');
            $next = [];
            foreach ($level as $id => $side) {
                if (! isset($found[$id]) || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $levels[$g][$id] = $side;
                foreach ([$found[$id]->father_id, $found[$id]->mother_id] as $parent) {
                    if ($parent) {
                        $next[$parent] ??= $side;
                    }
                }
            }
            $level = $next;
        }
        $cards = $this->cards($user, collect($levels)->flatMap(fn ($l) => array_keys($l)));

        return collect($levels)->map(fn ($ids, $g) => [
            'generation' => $g,
            'people' => collect($ids)->map(fn ($side, $id) => $cards[$id] + ['side' => $side])->values()->all(),
        ])->values()->all();
    }

    /** @return Collection<string, array> cartes légères, par id */
    private function cards(User $user, Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }
        $paths = $user->person_id ? $this->genealogy->pathsFrom($user->person_id, self::MAX_GENERATIONS) : [];

        return Person::inFamilyOf($user)->whereIn('people.id', $ids)->with('avatar')->withMatchedFacesCount()->get()
            ->mapWithKeys(fn (Person $p) => [$p->id => $this->card($p, $user, $paths)]);
    }

    /** Ce qu'affiche une carte, quel que soit l'écran. */
    private function card(Person $p, User $user, array $paths): array
    {
        $relation = $p->id === $user->person_id ? __('Vous')
            : (isset($paths[$p->id]) ? GenealogyService::relationLabel($paths[$p->id], $p->gender) : null);

        return [
            'id' => $p->id,
            'name' => $p->name,
            'first_name' => \App\Http\Controllers\SimpleModeController::shortName($p),
            'last_name' => $p->last_name,
            'life' => self::lifeLabel($p),
            'relation' => $relation ? \Illuminate\Support\Str::ucfirst($relation) : null,
            'avatar_url' => $p->avatarUrl(),
            'gender' => $p->gender,
            'deceased' => $p->death_date !== null,
        ];
    }

    /** « Mariés en 1955 », « En couple », « Séparés en 1990 ». */
    private function unionLabel(object $union, Person $spouse): string
    {
        $married = $union->type !== 'partner';
        if ($union->end_date) {
            $year = substr($union->end_date, 0, 4);

            return $married ? __('Divorcés en :year', ['year' => $year]) : __('Séparés en :year', ['year' => $year]);
        }
        if ($union->start_date) {
            $year = substr($union->start_date, 0, 4);

            return $married ? __('Mariés en :year', ['year' => $year]) : __('En couple depuis :year', ['year' => $year]);
        }

        return $married ? __('Mariés') : __('En couple');
    }

    /** « Née en 1958 », « 1911 – 1998 », « † 1870 ». */
    public static function lifeLabel(Person $person): ?string
    {
        if (! $person->birth_date) {
            return $person->death_date ? '† '.$person->death_date->year : null;
        }

        return $person->death_date
            ? $person->birth_date->year.' – '.$person->death_date->year
            : ($person->gender === 'F'
                ? __('Née en :year', ['year' => $person->birth_date->year])
                : __('Né en :year', ['year' => $person->birth_date->year]));
    }
}
