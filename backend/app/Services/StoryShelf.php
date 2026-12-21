<?php

namespace App\Services;

use App\Models\Person;
use App\Models\Story;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rangement de la page Histoires : une section par grand-parent du lecteur
 * (nommée par son nom de famille, de naissance pour une grand-mère), où vont
 * les histoires dont une personne est son ancêtre (ou lui-même) ; les autres
 * vont dans « Hors de votre lignée directe ». Sans fiche « moi » : une seule
 * section.
 */
class StoryShelf
{
    /**
     * @param  Collection<int, Story>  $stories  déjà triées par proximité
     * @return array{sections: list<array>, sectionOf: array<string, string>}
     */
    public function arrange(User $user, Collection $stories): array
    {
        $me = $user->person_id ? Person::find($user->person_id) : null;
        $grandparents = [];
        foreach ([[$me?->father, 'paternel'], [$me?->mother, 'maternel']] as [$parent, $side]) {
            foreach ([$parent?->father, $parent?->mother] as $gp) {
                if ($gp) $grandparents[] = [$gp, $side];
            }
        }
        if (! $grandparents) {
            return ['sections' => [['key' => 'all', 'title' => __('Toutes les histoires'), 'sub' => null, 'initial' => null, 'empty' => false]], 'sectionOf' => $stories->mapWithKeys(fn ($s) => [$s->id => 'all'])->all()];
        }

        // Ascendance de chaque grand-parent (lui compris), d'un seul chargement.
        $parents = DB::table('people')->whereNull('deleted_at')->get(['id', 'father_id', 'mother_id'])->keyBy('id');
        // Ascendance d'un grand-parent : [id => générations depuis le lecteur].
        $ancestry = function (string $id) use ($parents): array {
            $depth = [$id => 2];
            $queue = [$id];
            while ($queue) {
                $x = array_shift($queue);
                $row = $parents[$x] ?? null;
                foreach ([$row?->father_id, $row?->mother_id] as $p) {
                    if ($p && ! isset($depth[$p])) { $depth[$p] = $depth[$x] + 1; $queue[] = $p; }
                }
            }

            return $depth;
        };
        $sets = [];
        foreach ($grandparents as [$gp]) $sets[$gp->id] = $ancestry($gp->id);

        $sectionOf = [];
        $closest = []; // section → génération de l'ancêtre le plus proche
        $counts = [];
        foreach ($stories as $story) {
            $best = null;
            $hits = 0;
            foreach ($sets as $gpId => $set) {
                $n = $story->people->filter(fn ($p) => isset($set[$p->id]))->count();
                if ($n > $hits) { $hits = $n; $best = $gpId; }
            }
            $key = $best ?? 'others';
            $sectionOf[$story->id] = $key;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($best) {
                $d = $story->people->map(fn ($p) => $sets[$best][$p->id] ?? null)->filter()->min();
                $closest[$key] = min($closest[$key] ?? PHP_INT_MAX, $d ?? PHP_INT_MAX);
            }
        }

        // Ordre : l'ancêtre le plus proche d'abord (à égalité, la section la
        // plus fournie), puis les grands-parents sans histoire, puis « hors lignée ».
        $order = collect(array_keys($counts))->reject(fn ($k) => $k === 'others')
            ->sortBy(fn ($k) => [$closest[$k] ?? PHP_INT_MAX, -$counts[$k]])->values()->all();
        if (isset($counts['others'])) $order[] = 'others';
        $sections = [];
        foreach ($grandparents as [$gp, $side]) {
            $female = $gp->gender === 'F';
            $sections[$gp->id] = [
                'key' => $gp->id,
                'title' => self::birthSurname($gp),
                'sub' => $female
                    ? ($side === 'paternel' ? __('côté de votre grand-mère paternelle') : __('côté de votre grand-mère maternelle'))
                    : ($side === 'paternel' ? __('côté de votre grand-père paternel') : __('côté de votre grand-père maternel')),
                'person_id' => $gp->id,
            ];
        }
        $sections['others'] = ['key' => 'others', 'title' => __('Hors de votre lignée directe'), 'sub' => __('familles alliées et amis'), 'person_id' => null];
        $ordered = [];
        foreach ($order as $k) if (isset($sections[$k]) && $k !== 'others') $ordered[] = $sections[$k] + ['empty' => false];
        foreach ($sections as $k => $s) if ($k !== 'others' && ! in_array($k, $order, true)) $ordered[] = $s + ['empty' => true];
        if (in_array('others', $order, true)) $ordered[] = $sections['others'] + ['empty' => false];
        foreach ($ordered as &$s) $s['initial'] = $s['key'] === 'others' ? '·' : mb_strtoupper(mb_substr($s['title'], 0, 1));

        return ['sections' => $ordered, 'sectionOf' => $sectionOf];
    }

    /** Nom de naissance : celui du père, sinon le nom de jeune fille, sinon le nom. Casse de titre. */
    public static function birthSurname(Person $p): string
    {
        $raw = $p->father?->last_name ?: ($p->maiden_name ?: ($p->last_name ?: $p->name));

        return preg_replace_callback('/\b(De|Du|Von|Van)\b/u', fn ($m) => mb_strtolower($m[1]), mb_convert_case(mb_strtolower($raw), MB_CASE_TITLE));
    }
}
