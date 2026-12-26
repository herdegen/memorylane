<?php

namespace App\Services;

use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\PersonLink;
use App\Models\User;
use App\Services\Vision\AvatarFacePositionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Réseau de personnes « tissé par les photos » : deux personnes sont liées
 * quand elles sont taguées sur une même photo (lien fort, poids = nb de
 * photos), ou dans un même album (lien faible, masqué par défaut côté front).
 *
 * Calculé PAR VIEWER sur Media::scopeAccessibleBy : un lien n'est jamais
 * révélé par une photo que le viewer ne peut pas voir.
 */
class NetworkService
{
    /** Lot mis en cache : le graphe change peu et le calcul agrège tout. */
    private const CACHE_TTL = 300;

    public function __construct(
        private AvatarFacePositionService $avatarPositions,
    ) {}

    /**
     * @return array{nodes: array<int, array>, edges: array<int, array>, self_id: ?string}
     */
    public function graphFor(User $user): array
    {
        return Cache::remember($this->cacheKey($user), self::CACHE_TTL, fn () => $this->build($user));
    }

    public function forget(User $user): void
    {
        Cache::forget($this->cacheKey($user));
    }

    /**
     * Le graphe dépend du cercle courant ET de l'état des données : une
     * empreinte des tables qui le tissent (identifications, fiches de
     * cercle, partages, albums) change dès qu'on identifie quelqu'un ou
     * qu'on partage — le cache n'affiche jamais un réseau périmé.
     */
    private function cacheKey(User $user): string
    {
        return "network:graph:{$user->id}:".($user->currentCircle()?->id ?? 'none').':'.self::dataFingerprint();
    }

    /** Empreinte des tables qui relient personnes et photos (cf. cacheKey). */
    public static function dataFingerprint(): string
    {
        return md5(json_encode(array_map(
            fn ($table) => [DB::table($table)->count(), DB::table($table)->max('updated_at')],
            ['media_person', 'household_person', 'household_media', 'album_household', 'album_media', 'album_access', 'person_links', 'people', 'person_relationships'],
        )));
    }

    /**
     * Personnes taguées avec $personId sur des photos visibles du viewer :
     * [person_id => [count, first_year]], plus fortes d'abord.
     *
     * @return array<string, array{0: int, 1: ?int}>
     */
    public function coTagged(User $user, string $personId): array
    {
        $year = $this->yearExpression('m');

        return DB::table('media_person as a')
            ->join('media_person as b', 'b.media_id', '=', 'a.media_id')
            ->join('media as m', 'm.id', '=', 'a.media_id')
            ->whereNull('m.deleted_at')
            ->where('a.person_id', $personId)
            ->whereColumn('b.person_id', '!=', 'a.person_id')
            ->whereIn('a.media_id', Media::accessibleBy($user)->select('media.id'))
            ->groupBy('b.person_id')
            ->selectRaw("b.person_id, COUNT(*) as n, MIN({$year}) as first_year")
            ->orderByDesc('n')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->person_id => [(int) $r->n, $r->first_year !== null ? (int) $r->first_year : null]])
            ->all();
    }

    /**
     * Médias que les deux personnes partagent ET que le viewer peut voir.
     */
    public function mediaTogether(User $user, string $personA, string $personB, int $limit = 24)
    {
        return Media::accessibleBy($user)
            ->whereHas('people', fn ($q) => $q->where('people.id', $personA))
            ->whereHas('people', fn ($q) => $q->where('people.id', $personB))
            ->with('conversions')
            ->orderByRaw('COALESCE(taken_at, created_at) DESC')
            ->limit($limit)
            ->get();
    }

    private function build(User $user): array
    {
        $accessible = Media::accessibleBy($user)->select('media.id');
        $yearExpr = $this->yearExpression('m');

        // Liens forts : co-présence sur une même photo.
        $strong = DB::table('media_person as a')
            ->join('media_person as b', function ($j) {
                $j->on('a.media_id', '=', 'b.media_id')->whereColumn('a.person_id', '<', 'b.person_id');
            })
            ->join('media as m', 'm.id', '=', 'a.media_id')
            ->whereNull('m.deleted_at')
            ->whereIn('a.media_id', $accessible)
            ->groupBy('a.person_id', 'b.person_id')
            ->selectRaw("a.person_id as source, b.person_id as target, COUNT(*) as weight, MIN({$yearExpr}) as first_year, MAX({$yearExpr}) as last_year")
            ->get();

        // Liens faibles : présents dans un même album accessible (sur des
        // médias accessibles), sans avoir de photo commune.
        $albumPresence = DB::table('album_media as am')
            ->join('media_person as mp', 'mp.media_id', '=', 'am.media_id')
            ->join('media as m', 'm.id', '=', 'am.media_id')
            ->whereNull('m.deleted_at')
            ->whereIn('am.album_id', Album::accessibleBy($user)->select('albums.id'))
            ->whereIn('am.media_id', Media::accessibleBy($user)->select('media.id'))
            ->select('am.album_id', 'mp.person_id')
            ->selectRaw("MIN({$yearExpr}) as year")
            ->groupBy('am.album_id', 'mp.person_id');

        $weak = DB::query()
            ->fromSub($albumPresence, 'x')
            ->joinSub($albumPresence, 'y', function ($j) {
                $j->on('x.album_id', '=', 'y.album_id')->whereColumn('x.person_id', '<', 'y.person_id');
            })
            ->groupBy('x.person_id', 'y.person_id')
            ->selectRaw('x.person_id as source, y.person_id as target, COUNT(*) as weight, MIN(CASE WHEN x.year > y.year THEN x.year ELSE y.year END) as first_year')
            ->get();

        $strongKeys = [];
        foreach ($strong as $e) {
            $strongKeys[$e->source.'|'.$e->target] = true;
        }

        $edges = [];
        foreach ($strong as $e) {
            $edges[] = $this->edge($e, 'photo');
        }
        foreach ($weak as $e) {
            if (! isset($strongKeys[$e->source.'|'.$e->target])) {
                $edges[] = $this->edge($e, 'album');
            }
        }

        // « En quelle année vous êtes-vous connus ? » : la réponse fixe
        // l'année du lien (et donc l'apparition sur la frise), à la place de
        // la première photo ensemble.
        $metYears = $this->metYears($user);
        foreach ($edges as &$edge) {
            $pair = strcmp($edge['source'], $edge['target']) < 0 ? $edge['source'].'|'.$edge['target'] : $edge['target'].'|'.$edge['source'];
            if (isset($metYears[$pair])) {
                $edge['first_year'] = $metYears[$pair];
                $edge['met_year'] = $metYears[$pair];
            }
        }
        unset($edge);

        // Frise vue depuis « moi » : rien avant ma naissance, et un lien
        // n'apparaît qu'une fois ses deux personnes entrées dans ma vie
        // (une photo de mes beaux-parents de 1978 : à ma rencontre avec
        // ma femme).
        if ($entry = $this->entryYears($user, $edges)) {
            foreach ($edges as &$edge) {
                $floor = max($entry['people'][$edge['source']] ?? $entry['self'], $entry['people'][$edge['target']] ?? $entry['self']);
                if ($edge['first_year'] !== null && $edge['first_year'] < $floor) {
                    $edge['first_year'] = $floor;
                }
            }
            unset($edge);
        }

        $personIds = collect($edges)->flatMap(fn ($e) => [$e['source'], $e['target']]);
        if ($user->person_id) {
            $personIds->push($user->person_id);
        }

        // Famille et amis sont deux mondes séparés.
        // - Famille : le répertoire familial, rien d'autre.
        // - Cercle d'amis : ses fiches, PLUS les personnes d'AUTRES CERCLES
        //   D'AMIS qui apparaissent sur des photos visibles avec quelqu'un du
        //   cercle (un pas). Jamais la famille, sauf fiche ajoutée au cercle.
        $inContext = Person::inContext($user)
            ->whereIn('people.id', $personIds->unique()->values())
            ->pluck('people.id')
            ->flip();
        $circle = $user->currentCircle();
        $outside = [];
        $outsideCircle = [];
        if ($circle?->isFriends()) {
            $neighbours = [];
            foreach ($edges as $e) {
                if ($e['kind'] !== 'photo') {
                    continue;
                }
                if (isset($inContext[$e['source']]) && ! isset($inContext[$e['target']])) {
                    $neighbours[$e['target']] = true;
                } elseif (isset($inContext[$e['target']]) && ! isset($inContext[$e['source']])) {
                    $neighbours[$e['source']] = true;
                }
            }
            // Seulement les fiches rattachées à un autre cercle d'amis ; on
            // retient ce cercle pour les regrouper à l'écran.
            if ($neighbours !== []) {
                $rows = DB::table('household_person as hp')
                    ->join('households as h', 'h.id', '=', 'hp.household_id')
                    ->where('h.kind', \App\Models\Household::KIND_FRIENDS)
                    ->where('h.id', '!=', $circle->id)
                    ->whereIn('hp.person_id', array_keys($neighbours))
                    ->orderBy('h.name')
                    ->get(['hp.person_id', 'h.id', 'h.name']);
                foreach ($rows as $row) {
                    $outside[$row->person_id] = true;
                    $outsideCircle[$row->person_id] ??= ['id' => $row->id, 'name' => $row->name];
                }
            }
        }
        $kept = $inContext->all() + $outside;
        $edges = array_values(array_filter($edges, fn ($e) => isset($kept[$e['source']], $kept[$e['target']])));
        $personIds = collect(array_keys($kept));
        $visible = Person::visibleTo($user)->whereIn('people.id', $personIds)->pluck('people.id')->flip();

        // Nombre de photos accessibles par personne + première année.
        $stats = DB::table('media_person as mp')
            ->join('media as m', 'm.id', '=', 'mp.media_id')
            ->whereNull('m.deleted_at')
            ->whereIn('mp.media_id', Media::accessibleBy($user)->select('media.id'))
            ->whereIn('mp.person_id', $personIds)
            ->groupBy('mp.person_id')
            ->selectRaw("mp.person_id, COUNT(*) as photos, MIN({$yearExpr}) as first_year")
            ->get()
            ->keyBy('person_id');

        $people = Person::whereIn('id', $personIds)
            ->with('avatar.conversions')
            ->withMatchedFacesCount()
            ->get();
        $positions = $this->avatarPositions->forPeople($people);

        $nodes = $people->map(fn (Person $p) => [
            'id' => $p->id,
            'name' => $p->name,
            // Hors du cercle courant ; `restricted` = fiche d'un autre cercle
            // (nom seul : ni avatar, ni lien vers la fiche).
            'outside' => ! isset($inContext[$p->id]),
            'circle' => $outsideCircle[$p->id] ?? null,
            'restricted' => ! isset($visible[$p->id]),
            'avatar_url' => isset($visible[$p->id]) ? $this->avatarUrl($p) : null,
            'avatar_position' => $positions[$p->id] ?? null,
            'photos' => (int) ($stats[$p->id]->photos ?? 0),
            'first_year' => isset($stats[$p->id]) ? (int) $stats[$p->id]->first_year : null,
            'is_self' => $p->id === $user->person_id,
        ])->values()->all();

        // Photos réunissant au moins deux personnes (celles qui tissent les liens).
        $photoCount = DB::table('media_person as mp')
            ->join('media as m', 'm.id', '=', 'mp.media_id')
            ->whereNull('m.deleted_at')
            ->whereIn('mp.media_id', Media::accessibleBy($user)->select('media.id'))
            ->groupBy('mp.media_id')
            ->havingRaw('COUNT(*) >= 2')
            ->select('mp.media_id')
            ->get()
            ->count();

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'self_id' => $user->person_id,
            'context' => $circle ? ['id' => $circle->id, 'name' => $circle->name, 'kind' => $circle->kind] : null,
            'photo_count' => $photoCount,
            'kin' => $circle?->isFriends() ? null : $this->kinMap($user),
        ];
    }

    /**
     * L'arbre de la famille, en compact, pour ranger le réseau par parenté :
     * `ids`, puis pour chacun ses voisins [rang, type] (p parent, s conjoint,
     * c enfant). Les fiches intermédiaires sans photo y figurent (sans nom),
     * jamais une fiche que le compte ne voit pas.
     *
     * @return array{ids: list<string>, links: list<list<array{0: int, 1: string}>>}
     */
    private function kinMap(User $user): array
    {
        $people = Person::inContext($user)->orderBy('people.id')->get(['people.id', 'people.father_id', 'people.mother_id']);
        $rank = $people->pluck('id')->flip();
        $links = array_fill(0, $people->count(), []);
        foreach ($people as $p) {
            foreach ([$p->father_id, $p->mother_id] as $parent) {
                if ($parent && isset($rank[$parent])) {
                    $links[$rank[$p->id]][] = [$rank[$parent], 'p'];
                }
            }
        }
        foreach (DB::table('person_relationships')->orderBy('id')->get(['person1_id', 'person2_id']) as $r) {
            if (isset($rank[$r->person1_id], $rank[$r->person2_id])) {
                $links[$rank[$r->person1_id]][] = [$rank[$r->person2_id], 's'];
                $links[$rank[$r->person2_id]][] = [$rank[$r->person1_id], 's'];
            }
        }
        foreach ($people as $p) {
            foreach ([$p->father_id, $p->mother_id] as $parent) {
                if ($parent && isset($rank[$parent])) {
                    $links[$rank[$parent]][] = [$rank[$p->id], 'c'];
                }
            }
        }

        return ['ids' => $people->pluck('id')->all(), 'links' => $links];
    }

    /**
     * Année d'entrée de chacun dans la vie du compte, dont la fiche « moi »
     * est née l'année N : la famille par le sang dès N (ou dès sa propre
     * naissance) ; un conjoint à la rencontre (année déclarée ou première
     * photo ou album ensemble), sinon à l'union ; sa famille dès cette
     * rencontre, ou plus tôt si une photo nous réunit ; les conjoints de
     * ces familles dès leur union ; les autres à la rencontre déclarée ou à
     * la première photo avec moi. Jamais avant N ni avant sa naissance.
     * Null sans fiche « moi » datée.
     *
     * @param  list<array>  $edges  années déjà corrigées par les rencontres déclarées
     * @return array{self: int, people: array<string, int>}|null
     */
    private function entryYears(User $user, array $edges): ?array
    {
        $self = $user->person_id ? Person::find($user->person_id, ['id', 'birth_date']) : null;
        if (! $self?->birth_date) {
            return null;
        }
        $selfYear = (int) $self->birth_date->format('Y');

        $parents = [];
        $children = [];
        $birth = [];
        foreach (DB::table('people')->whereNull('deleted_at')->get(['id', 'father_id', 'mother_id', 'birth_date']) as $p) {
            if ($p->birth_date) {
                $birth[$p->id] = (int) substr((string) $p->birth_date, 0, 4);
            }
            foreach ([$p->father_id, $p->mother_id] as $parent) {
                if ($parent) {
                    $parents[$p->id][] = $parent;
                    $children[$parent][] = $p->id;
                }
            }
        }
        $unions = [];
        foreach (DB::table('person_relationships')->get(['person1_id', 'person2_id', 'start_date']) as $r) {
            $year = $r->start_date ? (int) substr((string) $r->start_date, 0, 4) : null;
            $unions[$r->person1_id][$r->person2_id] = $year;
            $unions[$r->person2_id][$r->person1_id] = $year;
        }
        // Famille par le sang : ses ancêtres et tous leurs descendants.
        $bloodOf = function (string $id) use ($parents, $children): array {
            $up = [$id => true];
            for ($queue = [$id]; $queue !== [];) {
                foreach ($parents[array_shift($queue)] ?? [] as $next) {
                    if (! isset($up[$next])) {
                        $up[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
            $all = $up;
            for ($queue = array_keys($up); $queue !== [];) {
                foreach ($children[array_shift($queue)] ?? [] as $next) {
                    if (! isset($all[$next])) {
                        $all[$next] = true;
                        $queue[] = $next;
                    }
                }
            }

            return array_keys($all);
        };
        $earliest = function (?int ...$years): ?int {
            $known = array_filter($years, fn ($y) => $y !== null);

            return $known === [] ? null : min($known);
        };

        // Première photo ou album avec moi (ou rencontre déclarée).
        $withMe = [];
        foreach ($edges as $e) {
            $other = match ($self->id) {
                $e['source'] => $e['target'],
                $e['target'] => $e['source'],
                default => null,
            };
            if ($other && $e['first_year'] !== null) {
                $withMe[$other] = min($withMe[$other] ?? PHP_INT_MAX, $e['first_year']);
            }
        }

        $entry = array_fill_keys($bloodOf($self->id), $selfYear);
        foreach ($unions[$self->id] ?? [] as $spouse => $start) {
            $entry[$spouse] ??= $earliest($withMe[$spouse] ?? null, $start) ?? $selfYear;
            foreach ($bloodOf($spouse) as $id) {
                $entry[$id] ??= $earliest($withMe[$id] ?? null, $entry[$spouse]);
            }
        }
        foreach (array_keys($entry) as $id) {
            foreach ($unions[$id] ?? [] as $spouse => $start) {
                $entry[$spouse] ??= $earliest($withMe[$spouse] ?? null, max($start ?? 0, $entry[$id]));
            }
        }
        foreach ($withMe as $id => $year) {
            $entry[$id] ??= $year;
        }
        foreach ($entry as $id => $year) {
            $entry[$id] = max($year, $selfYear, $birth[$id] ?? $selfYear);
        }

        return ['self' => $selfYear, 'people' => $entry];
    }

    /**
     * Année de rencontre déclarée par paire (« a|b », ids triés) : la réponse
     * du compte qui regarde d'abord, sinon la plus ancienne des réponses.
     *
     * @return array<string, int>
     */
    private function metYears(User $user): array
    {
        $years = [];
        $mine = [];
        foreach (PersonLink::whereNotNull('met_year')->get(['person1_id', 'person2_id', 'created_by', 'met_year']) as $link) {
            $pair = strcmp($link->person1_id, $link->person2_id) < 0
                ? $link->person1_id.'|'.$link->person2_id
                : $link->person2_id.'|'.$link->person1_id;
            if ($link->created_by === $user->id) {
                $mine[$pair] = $link->met_year;
            }
            $years[$pair] = isset($years[$pair]) ? min($years[$pair], $link->met_year) : $link->met_year;
        }

        return $mine + $years;
    }

    private function edge(object $e, string $kind): array
    {
        return [
            'source' => $e->source,
            'target' => $e->target,
            'weight' => (int) $e->weight,
            'first_year' => $e->first_year !== null ? (int) $e->first_year : null,
            'last_year' => isset($e->last_year) ? (int) $e->last_year : null,
            'kind' => $kind,
        ];
    }

    /** Année de prise de vue (repli : date d'import), portable pgsql/sqlite. */
    private function yearExpression(string $alias): string
    {
        $col = "COALESCE({$alias}.taken_at, {$alias}.created_at)";

        return DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', {$col}) AS INTEGER)"
            : "CAST(EXTRACT(YEAR FROM {$col}) AS INTEGER)";
    }

    private function avatarUrl(Person $person): ?string
    {
        return $person->avatarUrl();
    }
}
