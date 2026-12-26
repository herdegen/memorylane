<?php

namespace App\Http\Controllers;

use App\Models\Person;
use App\Services\GenealogyService;
use App\Services\MediaService;
use App\Services\Vision\AvatarFacePositionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class FamilyTreeController extends Controller
{
    public function __construct(
        private MediaService $mediaService,
        private AvatarFacePositionService $avatarPositions,
        private GenealogyService $genealogy,
    ) {}

    public function index(Request $request)
    {
        // Sans accès à la famille (cercles d'amis seulement), pas d'arbre :
        // le réseau en tient lieu.
        if (! $request->user()->canSeeFamilyDirectory()) {
            return redirect()->route('network.index');
        }

        return Inertia::render('FamilyTree/Index');
    }

    /**
     * Return the tree data as JSON for the visualization library.
     */
    public function treeData(Request $request)
    {
        // Arbre = répertoire familial, ouvert à qui voit la famille (un compte
        // qui n'a que des cercles d'amis n'a pas d'arbre).
        $people = $this->familyQuery($request)
            ->with(['avatar.conversions'])
            ->withMatchedFacesCount()
            ->get();

        [$spouseMap, $childrenMap] = $this->buildRelationMaps();
        $facePositions = $this->avatarPositions->forPeople($people);
        $known = $people->pluck('id')->flip()->all();

        $nodes = $people->map(fn (Person $person) => $this->buildNode($person, $spouseMap, $childrenMap, $facePositions, $known));

        return response()->json($nodes->values());
    }

    /** Téléphone : une personne au centre, sa famille autour, ses grands-parents au-dessus. */
    public function family(Request $request, \App\Services\TreeFamily $tree, ?string $person = null)
    {
        $user = $request->user();
        abort_unless($user->canSeeFamilyDirectory(), 404);
        $id = $person ?? $tree->startId($user);
        abort_unless($id, 404);
        $family = $tree->around($user, $id);

        return response()->json($family + ['grandparents' => (object) $tree->grandparents($user, $family['parents'])]);
    }

    /** Téléphone : les ancêtres d'une personne, génération par génération. */
    public function ancestors(Request $request, \App\Services\TreeFamily $tree, string $person)
    {
        abort_unless($request->user()->canSeeFamilyDirectory(), 404);

        return response()->json(['generations' => $tree->ancestors($request->user(), $person)]);
    }

    /**
     * Return a subtree centered on a specific person.
     */
    public function subtree(Request $request, Person $person)
    {
        // Arbre public : lecture ouverte à tous les comptes connectés.
        $relatedIds = $this->gatherRelatedIds($person, 3, 3);

        $people = $this->familyQuery($request)
            ->whereIn('id', $relatedIds)
            ->with(['avatar.conversions'])
            ->withMatchedFacesCount()
            ->get();

        [$spouseMap, $childrenMap] = $this->buildRelationMaps();
        $facePositions = $this->avatarPositions->forPeople($people);
        $known = $people->pluck('id')->flip()->all();

        $nodes = $people->map(fn (Person $p) => $this->buildNode($p, $spouseMap, $childrenMap, $facePositions, $known));

        return response()->json($nodes->values());
    }

    /**
     * Charge en 2 requêtes les maps conjoint(s) et enfants de TOUTES les
     * personnes (avant : 2 requêtes PAR personne lors de la construction de
     * l'arbre complet).
     *
     * @return array{0: array<string, array<int, string>>, 1: array<string, array<int, string>>}
     */
    private function buildRelationMaps(): array
    {
        $spouseMap = [];
        foreach (DB::table('person_relationships')->get(['person1_id', 'person2_id']) as $rel) {
            $spouseMap[$rel->person1_id][] = $rel->person2_id;
            $spouseMap[$rel->person2_id][] = $rel->person1_id;
        }

        $childrenMap = [];
        $children = Person::query()
            ->where(fn ($q) => $q->whereNotNull('father_id')->orWhereNotNull('mother_id'))
            ->get(['id', 'father_id', 'mother_id']);
        foreach ($children as $child) {
            if ($child->father_id) {
                $childrenMap[$child->father_id][] = $child->id;
            }
            if ($child->mother_id) {
                $childrenMap[$child->mother_id][] = $child->id;
            }
        }

        return [$spouseMap, $childrenMap];
    }

    /**
     * Fiches de l'arbre pour le compte : répertoire familial visible, vide si
     * le compte ne voit pas la famille.
     */
    private function familyQuery(Request $request)
    {
        return Person::inFamilyOf($request->user());
    }

    /** Fiches présentes dans une histoire publiée que le visiteur peut lire (calculé une fois). */
    private ?array $storyPeople = null;

    private function storyPeople(): array
    {
        return $this->storyPeople ??= \Illuminate\Support\Facades\DB::table('story_person')
            ->whereIn('story_id', \App\Models\Story::inContext(auth()->user())->whereNotNull('published_at')->select('stories.id'))
            ->pluck('person_id')->flip()->all();
    }

    /** Proximité de parenté avec le compte (calculée une fois) : range la recherche de l'arbre. */
    private ?array $closeness = null;

    private function closeness(): array
    {
        return $this->closeness ??= $this->genealogy->closeness(auth()->user()?->person_id);
    }

    private function buildNode(Person $person, array $spouseMap, array $childrenMap, array $facePositions = [], ?array $known = null): array
    {
        // Liens restreints aux fiches renvoyées (pas d'id d'un autre cercle).
        $keep = fn (array $ids) => array_values(array_filter(array_unique($ids), fn ($id) => $known === null || isset($known[$id])));
        $inTree = fn (?string $id) => $id !== null && ($known === null || isset($known[$id])) ? $id : null;

        $user = auth()->user();

        return [
            'id' => $person->id,
            // Édition rapide depuis le panneau de l'arbre : mêmes droits que la
            // fiche (tout membre de la famille, hors invités et tablettes).
            'can_edit' => (bool) $user?->canEditFamilyTree(),
            'data' => [
                'name' => $person->name,
                'first_name' => $person->first_name,
                'last_name' => $person->last_name,
                'maiden_name' => $person->maiden_name,
                'gender' => $person->gender,
                'birth_date' => $person->birth_date?->format('Y-m-d'),
                'death_date' => $person->death_date?->format('Y-m-d'),
                'birth_place' => $person->birth_place,
                'death_place' => $person->death_place,
                'avatar_url' => $this->avatarUrl($person),
                // object-position centré sur le visage (issue #51) — seulement
                // pour les avatars « photo entière », null sinon.
                'avatar_position' => $facePositions[$person->id] ?? null,
                'slug' => $person->slug,
                'proximity' => $this->closeness()[$person->id] ?? null,
                // Apparaît dans une histoire publiée lisible : petit livre sur la carte.
                'has_story' => isset($this->storyPeople()[$person->id]),
            ],
            'rels' => [
                'father' => $inTree($person->father_id),
                'mother' => $inTree($person->mother_id),
                'spouses' => $keep($spouseMap[$person->id] ?? []),
                'children' => $keep($childrenMap[$person->id] ?? []),
            ],
        ];
    }

    private function gatherRelatedIds(Person $person, int $ancestorDepth, int $descendantDepth): array
    {
        $ids = [$person->id];

        $this->gatherAncestors($person, $ancestorDepth, $ids);
        $this->gatherDescendants($person, $descendantDepth, $ids);

        // Spouses of all gathered people
        $spouseIds = DB::table('person_relationships')
            ->where(function ($q) use ($ids) {
                $q->whereIn('person1_id', $ids)
                    ->orWhereIn('person2_id', $ids);
            })
            ->get()
            ->flatMap(fn ($r) => [$r->person1_id, $r->person2_id])
            ->toArray();

        return array_unique(array_merge($ids, $spouseIds));
    }

    private function gatherAncestors(Person $person, int $depth, array &$ids): void
    {
        if ($depth <= 0) {
            return;
        }

        if ($person->father_id && ! in_array($person->father_id, $ids)) {
            $ids[] = $person->father_id;
            $father = Person::find($person->father_id);
            if ($father) {
                $this->gatherAncestors($father, $depth - 1, $ids);
            }
        }

        if ($person->mother_id && ! in_array($person->mother_id, $ids)) {
            $ids[] = $person->mother_id;
            $mother = Person::find($person->mother_id);
            if ($mother) {
                $this->gatherAncestors($mother, $depth - 1, $ids);
            }
        }
    }

    private function gatherDescendants(Person $person, int $depth, array &$ids): void
    {
        if ($depth <= 0) {
            return;
        }

        $children = Person::where('father_id', $person->id)
            ->orWhere('mother_id', $person->id)
            ->get();

        foreach ($children as $child) {
            if (! in_array($child->id, $ids)) {
                $ids[] = $child->id;
                $this->gatherDescendants($child, $depth - 1, $ids);
            }
        }
    }

    /**
     * URL d'avatar pour l'arbre : photo de profil sinon (fallback) recadrage
     * du visage tagué (endpoint people.faceAvatar). Nécessite matched_faces_count.
     */
    private function avatarUrl(Person $person): ?string
    {
        return $person->avatarUrl();
    }
}
