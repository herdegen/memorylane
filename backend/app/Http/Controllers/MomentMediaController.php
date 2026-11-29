<?php

namespace App\Http\Controllers;

use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\Person;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Photos et documents des moments de la frise :
 * - la galerie des cartes Naissance et Décès (qui viennent de la fiche) ;
 * - « Ajouter à un moment » depuis la page d'une photo ou d'un document,
 *   parmi les moments des personnes qui y figurent.
 */
class MomentMediaController extends Controller
{
    public const KINDS = ['birth', 'death'];

    /** Max. de photos/documents par carte (comme la galerie d'un moment). */
    private const MAX = 24;

    /** Galerie d'une carte Naissance ou Décès, dans l'ordre envoyé. */
    public function updateEventMedia(Request $request, Person $person, string $kind)
    {
        $user = $request->user();
        abort_unless(in_array($kind, self::KINDS, true), 404);
        abort_unless($person->isVisibleTo($user), 404);
        abort_unless($user->canEditFamilyTree(), 403);
        $data = $request->validate([
            'photos' => 'present|array|max:'.self::MAX,
            'photos.*' => 'uuid|distinct',
        ]);
        $ids = $data['photos'];
        abort_unless(Media::accessibleBy($user)->whereIn('id', $ids)->count() === count($ids), 403);

        // Ceux que le visiteur ne voit pas restent (ajoutés par un autre membre).
        $hidden = $person->eventMedia($kind)->whereNotIn('media.id', Media::accessibleBy($user)->select('id'))->pluck('media.id')->all();
        $this->sync($person, $kind, array_values(array_unique([...$ids, ...$hidden])));

        return response()->json(['message' => __('Enregistré.')]);
    }

    /**
     * Moments où ranger ce média : ceux des personnes identifiées dessus
     * (fiches visibles), naissance et décès compris.
     */
    public function targets(Request $request, Media $media)
    {
        $user = $request->user();
        abort_unless(Media::accessibleBy($user)->whereKey($media->id)->exists(), 404);

        $people = $media->people()->visibleTo($user)->with('lifeEvents')->orderBy('name')->limit(12)->get();
        $inEvent = \DB::table('life_event_media')->where('media_id', $media->id)->pluck('life_event_id')->flip();
        $inCard = \DB::table('person_event_media')->where('media_id', $media->id)->get()
            ->mapWithKeys(fn ($r) => ["{$r->person_id}:{$r->kind}" => true]);

        return response()->json([
            'can_edit' => $user->canEditFamilyTree(),
            'people' => $people->map(function (Person $p) use ($inEvent, $inCard) {
                $moments = collect();
                if ($p->birth_date) {
                    $moments->push(['kind' => 'birth', 'title' => __('Naissance'), 'date' => $p->birth_date->toDateString(), 'added' => isset($inCard["{$p->id}:birth"])]);
                }
                foreach ($p->lifeEvents->sortBy('event_date') as $e) {
                    $moments->push(['life_event_id' => $e->id, 'kind' => $e->type, 'title' => $e->title, 'date' => $e->event_date?->toDateString(), 'added' => isset($inEvent[$e->id])]);
                }
                if ($p->death_date) {
                    $moments->push(['kind' => 'death', 'title' => __('Décès'), 'date' => $p->death_date->toDateString(), 'added' => isset($inCard["{$p->id}:death"])]);
                }

                return ['id' => $p->id, 'name' => $p->name, 'moments' => $moments->values()->all()];
            })->values(),
        ]);
    }

    /** Range ce média dans un moment (ou une carte Naissance / Décès). */
    public function attach(Request $request, Media $media)
    {
        $user = $request->user();
        abort_unless(Media::accessibleBy($user)->whereKey($media->id)->exists(), 404);
        abort_unless($user->canEditFamilyTree(), 403);
        $data = $request->validate([
            'life_event_id' => 'nullable|uuid|required_without:person_id',
            'person_id' => 'nullable|uuid|required_without:life_event_id',
            'kind' => ['nullable', 'required_with:person_id', Rule::in(self::KINDS)],
        ]);

        if (! empty($data['life_event_id'])) {
            $event = LifeEvent::with('person')->findOrFail($data['life_event_id']);
            abort_unless($event->person?->isVisibleTo($user), 404);
            if (! $event->photos()->whereKey($media->id)->exists()) {
                abort_if($event->photos()->count() >= self::MAX, 422, __('Ce moment a déjà :max photos.', ['max' => self::MAX]));
                $event->photos()->attach($media->id, ['order' => (int) $event->photos()->max('life_event_media.order') + 1]);
            }
            $label = $event->title;
        } else {
            $person = Person::findOrFail($data['person_id']);
            abort_unless($person->isVisibleTo($user), 404);
            $ids = $person->eventMedia($data['kind'])->pluck('media.id')->all();
            if (! in_array($media->id, $ids, true)) {
                abort_if(count($ids) >= self::MAX, 422, __('Ce moment a déjà :max photos.', ['max' => self::MAX]));
                $this->sync($person, $data['kind'], [...$ids, $media->id]);
            }
            $label = $data['kind'] === 'birth' ? __('Naissance') : __('Décès');
        }

        return response()->json(['message' => __('Ajouté à « :moment ».', ['moment' => $label])]);
    }

    private function sync(Person $person, string $kind, array $ids): void
    {
        \DB::table('person_event_media')->where('person_id', $person->id)->where('kind', $kind)->delete();
        $now = now();
        \DB::table('person_event_media')->insert(collect($ids)->values()->map(fn ($id, $i) => [
            'person_id' => $person->id, 'kind' => $kind, 'media_id' => $id, 'order' => $i, 'created_at' => $now, 'updated_at' => $now,
        ])->all());
    }
}
