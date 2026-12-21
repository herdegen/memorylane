<?php

namespace App\Http\Controllers;

use App\Models\Album;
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

        return $this->attachTo($request, [$media->id]);
    }

    /**
     * Range plusieurs photos ou documents (sélection d'un album) dans un
     * moment ou une carte Naissance / Décès, à la suite de ceux qui y sont.
     */
    public function attachMany(Request $request)
    {
        $data = $request->validate([
            'media_ids' => 'required|array|min:1|max:'.self::MAX,
            'media_ids.*' => 'uuid|distinct',
        ]);
        $ids = $data['media_ids'];
        // Tout doit être visible du compte : sinon rien n'est rangé.
        abort_unless(Media::accessibleBy($request->user())->whereIn('id', $ids)->count() === count($ids), 403);
        // Une vidéo n'a pas sa place dans la galerie d'un moment (la frise ne la montre pas).
        abort_if(Media::whereIn('id', $ids)->whereNotIn('type', ['photo', 'document'])->exists(), 422, __('Seules les photos et les documents vont dans un moment.'));

        return $this->attachTo($request, $ids);
    }

    /**
     * Moments d'une fiche (naissance et décès compris), pour « Rattacher à un
     * moment » : la personne choisie d'abord, puis son moment. Avec
     * `media_ids` ou `album_id`, chaque moment dit s'il les contient déjà.
     */
    public function personMoments(Request $request, Person $person)
    {
        $user = $request->user();
        abort_unless($person->isVisibleTo($user), 404);
        $data = $request->validate([
            'media_ids' => 'nullable|array|max:'.self::MAX,
            'media_ids.*' => 'uuid|distinct',
            'album_id' => 'nullable|uuid',
        ]);
        $mediaIds = $data['media_ids'] ?? [];
        $albumId = $data['album_id'] ?? null;

        $events = $person->lifeEvents()->with('album:id,name')->orderBy('event_date')->get();
        $visibleAlbums = Album::accessibleBy($user)->whereIn('id', $events->pluck('album_id')->filter()->unique())->pluck('id')->flip();
        // Médias de chaque moment (galerie + illustration), pour « déjà dedans ».
        $inEvent = $mediaIds === [] ? collect() : \DB::table('life_event_media')
            ->whereIn('life_event_id', $events->pluck('id'))->whereIn('media_id', $mediaIds)
            ->get(['life_event_id', 'media_id'])->groupBy('life_event_id')->map(fn ($rows) => $rows->pluck('media_id')->all());
        $inCard = fn (string $kind) => $mediaIds !== []
            && \DB::table('person_event_media')->where('person_id', $person->id)->where('kind', $kind)->whereIn('media_id', $mediaIds)->count() === count($mediaIds);

        $moments = collect();
        if ($person->birth_date) {
            $moments->push(['kind' => 'birth', 'title' => __('Naissance'), 'date' => $person->birth_date->toDateString(), 'added' => $inCard('birth')]);
        }
        foreach ($events as $e) {
            $added = $albumId
                ? $e->album_id === $albumId
                : $mediaIds !== [] && array_diff($mediaIds, [...($inEvent[$e->id] ?? []), $e->media_id]) === [];
            $moments->push([
                'life_event_id' => $e->id,
                'kind' => $e->type,
                'title' => $e->title,
                'date' => $e->event_date?->toDateString(),
                'added' => $added,
                // Album déjà lié : son nom s'il est visible, sinon seulement qu'il y en a un.
                'album' => $e->album_id ? ($visibleAlbums->has($e->album_id) ? ['id' => $e->album_id, 'name' => $e->album?->name] : ['id' => null, 'name' => null]) : null,
            ]);
        }
        if ($person->death_date) {
            $moments->push(['kind' => 'death', 'title' => __('Décès'), 'date' => $person->death_date->toDateString(), 'added' => $inCard('death')]);
        }

        return response()->json([
            'can_edit' => $user->canEditFamilyTree(),
            'person' => ['id' => $person->id, 'name' => $person->name],
            'moments' => $moments->values(),
        ]);
    }

    /**
     * Range des médias (déjà vérifiés visibles) dans un moment ou une carte
     * Naissance / Décès : mêmes règles que modifier la frise de la fiche.
     *
     * @param  list<string>  $ids
     */
    private function attachTo(Request $request, array $ids)
    {
        $user = $request->user();
        abort_unless($user->canEditFamilyTree(), 403);
        $data = $request->validate([
            'life_event_id' => 'nullable|uuid|required_without:person_id',
            'person_id' => 'nullable|uuid|required_without:life_event_id',
            'kind' => ['nullable', 'required_with:person_id', Rule::in(self::KINDS)],
        ]);

        if (! empty($data['life_event_id'])) {
            $event = LifeEvent::with('person')->findOrFail($data['life_event_id']);
            abort_unless($event->person?->isVisibleTo($user), 404);
            app(\App\Services\SharedFiches::class)->authorizeEventEdit($user, $event);
            $present = $event->photos()->pluck('media.id')->all();
            $new = array_values(array_diff($ids, $present));
            abort_if(count($present) + count($new) > self::MAX, 422, __('Ce moment a déjà :max photos.', ['max' => self::MAX]));
            $order = (int) $event->photos()->max('life_event_media.order');
            foreach ($new as $id) {
                $event->photos()->attach($id, ['order' => ++$order]);
            }
            $label = $event->title;
        } else {
            $person = Person::findOrFail($data['person_id']);
            abort_unless($person->isVisibleTo($user), 404);
            $present = $person->eventMedia($data['kind'])->pluck('media.id')->all();
            $new = array_values(array_diff($ids, $present));
            abort_if(count($present) + count($new) > self::MAX, 422, __('Ce moment a déjà :max photos.', ['max' => self::MAX]));
            if ($new !== []) {
                $this->sync($person, $data['kind'], [...$present, ...$new]);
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
