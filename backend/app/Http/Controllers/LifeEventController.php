<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\Person;
use App\Models\PersonRelationship;
use App\Rules\VisiblePerson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Moments de vie (frise) rattachés à une personne. Création/édition réservées
 * à un admin ou au créateur de la fiche (cf. #20).
 */
class LifeEventController extends Controller
{
    /**
     * Types de moments : liste FERMÉE (« sous-moments » définis) pour que le
     * diaporama puisse s'appuyer dessus (icônes, mise en scène par type).
     */
    public const TYPES = [
        // Moments de vie
        'moment', 'job', 'education', 'residence', 'voyage',
        // Parcours & distinctions
        'military', 'distinction',
        // Fêtes religieuses
        'bapteme', 'communion', 'confirmation', 'mariage_religieux',
        // Fêtes & célébrations
        'mariage', 'fiancailles', 'anniversaire', 'diplome', 'fete',
        'custom',
    ];

    public function store(Request $request, Person $person)
    {
        $this->authorizeManage($person);

        $data = $this->validated($request);
        $photos = $data['photos'] ?? null;
        $spouseId = $data['spouse_id'] ?? null;
        unset($data['photos'], $data['spouse_id']);
        $data['person_id'] = $person->id;
        $data['user_id'] = auth()->id();

        // Union refusée (cf. BranchGuard) : le moment n'est pas créé non plus.
        $event = DB::transaction(function () use ($data, $photos, $person, $spouseId) {
            $event = LifeEvent::create($data);
            $this->syncPhotos($event, $photos);
            $this->linkSpouse($person, $event, $spouseId);

            return $event;
        });

        return response()->json(['message' => __('Moment ajouté'), 'event' => $event], 201);
    }

    public function update(Request $request, LifeEvent $lifeEvent)
    {
        // Le moment d'une fiche qu'on ne voit pas (cercle d'amis) n'existe pas.
        abort_unless($lifeEvent->person?->isVisibleTo($request->user()), 404);
        $this->authorizeManage($lifeEvent->person);
        $this->authorizeSharedEvent($request->user(), $lifeEvent);

        $data = $this->validated($request);
        $photos = $data['photos'] ?? null;
        $spouseId = $data['spouse_id'] ?? null;
        unset($data['photos'], $data['spouse_id']);

        // Ce que l'éditeur ne voit pas (photo d'un autre cercle, privée) n'est
        // ni retiré ni remplacé : il ne pouvait pas le choisir.
        $hidden = $lifeEvent->photos()->whereNotIn('media.id', Media::accessibleBy($request->user())->select('id'))->pluck('media.id')->all();
        if ($photos !== null && $hidden !== []) {
            $photos = array_values(array_unique([...$photos, ...$hidden]));
        }
        if ($lifeEvent->media_id && array_key_exists('media_id', $data)
            && ! Media::accessibleBy($request->user())->whereKey($lifeEvent->media_id)->exists()) {
            unset($data['media_id']);
        }
        // Idem pour l'album lié : un album que l'éditeur ne voit pas reste lié.
        if ($lifeEvent->album_id && empty($data['album_id'])
            && ! Album::accessibleBy($request->user())->whereKey($lifeEvent->album_id)->exists()) {
            unset($data['album_id']);
        }

        $before = ['date' => $lifeEvent->event_date?->format('Y-m-d'), 'place' => $lifeEvent->place];
        DB::transaction(function () use ($data, $photos, $lifeEvent, $spouseId, $before) {
            $lifeEvent->update($data);
            $this->syncPhotos($lifeEvent, $photos);
            $this->linkSpouse($lifeEvent->person, $lifeEvent, $spouseId, $before);
        });

        return response()->json(['message' => __('Moment mis à jour'), 'event' => $lifeEvent->fresh()]);
    }

    /**
     * « Rattacher l'album à un moment » (page d'un album) : l'album devient la
     * galerie du moment. Mêmes règles que modifier le moment ; l'album doit
     * être visible du compte. Un album déjà lié que le compte ne voit pas
     * n'est pas remplacé.
     */
    public function linkAlbum(Request $request, LifeEvent $lifeEvent)
    {
        $user = $request->user();
        abort_unless($lifeEvent->person?->isVisibleTo($user), 404);
        $this->authorizeManage($lifeEvent->person);
        $this->authorizeSharedEvent($user, $lifeEvent);

        $data = $request->validate(['album_id' => 'required|uuid']);
        $album = Album::accessibleBy($user)->find($data['album_id']);
        abort_unless($album !== null, 404);

        if ($lifeEvent->album_id && $lifeEvent->album_id !== $album->id
            && ! Album::accessibleBy($user)->whereKey($lifeEvent->album_id)->exists()) {
            abort(422, __('Ce moment est déjà lié à un autre album.'));
        }

        $lifeEvent->update(['album_id' => $album->id]);

        return response()->json(['message' => __('Album rattaché à « :moment ».', ['moment' => $lifeEvent->title])]);
    }

    public function destroy(LifeEvent $lifeEvent)
    {
        abort_unless($lifeEvent->person?->isVisibleTo(auth()->user()), 404);
        // Ajouter/modifier un moment : tout membre. Le supprimer (sans
        // historique) : son auteur, le créateur de la fiche, un admin ou le droit
        // « supprimer les moments ».
        $user = auth()->user();
        abort_unless(
            $user !== null && ($user->isAdmin() || ($user->hasPermission('events.delete') && $lifeEvent->person?->isInFamilyOf($user))
                || $lifeEvent->user_id === $user->id || $lifeEvent->person?->user_id === $user->id),
            403
        );
        $this->authorizeSharedEvent($user, $lifeEvent);

        $lifeEvent->delete();

        return response()->json(['message' => __('Moment supprimé')]);
    }

    /**
     * Moment « Mariage » avec un conjoint choisi : l'union existe dans l'arbre
     * (lien de conjoint daté et situé), au lieu d'un nom écrit dans le titre.
     * Une union déjà connue garde sa date et son lieu ; seuls les champs vides
     * sont complétés. Sur la frise, le moment remplace la carte d'union.
     */
    private function linkSpouse(Person $person, LifeEvent $event, ?string $spouseId, array $before = []): void
    {
        if (! $spouseId || $event->type !== 'mariage') {
            return;
        }
        abort_if($spouseId === $person->id, 422, __('Une personne ne peut pas etre son propre conjoint'));
        $spouse = Person::findOrFail($spouseId);
        $this->authorizeManage($spouse);

        $ids = [$person->id, $spouse->id];
        sort($ids);
        $union = PersonRelationship::whereIn('type', ['spouse', 'partner'])
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('person1_id', $ids[0])->where('person2_id', $ids[1]))
                ->orWhere(fn ($q) => $q->where('person1_id', $ids[1])->where('person2_id', $ids[0])))
            ->first()
            ?? new PersonRelationship(['person1_id' => $ids[0], 'person2_id' => $ids[1], 'type' => 'spouse']);
        // Date et lieu suivis quand l'union portait ceux du moment avant sa
        // modification (sinon la carte d'union réapparaîtrait à part).
        if ($union->start_date === null || ($before['date'] ?? null) === $union->start_date?->format('Y-m-d')) {
            $union->start_date = $event->event_date;
        }
        if ($union->start_place === null || (($before['place'] ?? null) !== null && $before['place'] === $union->start_place)) {
            $union->start_place = $event->place;
        }
        $union->media_id ??= $event->media_id;
        $union->save();
    }

    /**
     * Fiche commune à plusieurs familles : un moment se modifie ou se
     * supprime par son auteur ou par la famille référente de la fiche.
     */
    private function authorizeSharedEvent(\App\Models\User $user, LifeEvent $lifeEvent): void
    {
        app(\App\Services\SharedFiches::class)->authorizeEventEdit($user, $lifeEvent);
    }

    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(self::TYPES)],
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'place' => 'nullable|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90|required_with:longitude',
            'longitude' => 'nullable|numeric|between:-180,180|required_with:latitude',
            'event_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:event_date',
            // Ce qu'on affiche de la date : jour exact, mois seul ou année seule.
            'date_precision' => ['nullable', Rule::in(['day', 'month', 'year'])],
            'media_id' => 'nullable|uuid|exists:media,id',
            'album_id' => 'nullable|uuid|exists:albums,id',
            // Galerie du moment : plusieurs photos, dans l'ordre envoyé.
            'photos' => 'nullable|array|max:24',
            'photos.*' => 'uuid|distinct',
            // Mariage : le conjoint (fiche existante ou créée à la volée).
            'spouse_id' => ['nullable', 'uuid', new VisiblePerson],
        ]);

        // Toutes les photos de la galerie doivent être accessibles au visiteur.
        if (! empty($validated['photos'])) {
            $accessible = Media::accessibleBy(auth()->user())
                ->whereIn('id', $validated['photos'])
                ->count();
            abort_unless($accessible === count($validated['photos']), 403);
        }

        // Le média illustrant le moment doit être accessible au visiteur.
        if (! empty($validated['media_id'])) {
            $accessible = Media::accessibleBy(auth()->user())
                ->whereKey($validated['media_id'])
                ->exists();
            abort_unless($accessible, 403);
        }

        // Idem pour l'album lié (galerie du moment).
        if (! empty($validated['album_id'])) {
            $accessible = Album::accessibleBy(auth()->user())
                ->whereKey($validated['album_id'])
                ->exists();
            abort_unless($accessible, 403);
        }

        $validated['type'] = $validated['type'] ?? 'moment';
        $validated['date_precision'] = $validated['date_precision'] ?? 'day';

        return $validated;
    }

    /**
     * Remplace la galerie du moment (null = champ absent : on ne touche à rien).
     *
     * @param  list<string>|null  $photos  ids de médias, dans l'ordre d'affichage
     */
    private function syncPhotos(LifeEvent $event, ?array $photos): void
    {
        if ($photos === null) {
            return;
        }
        $pivot = [];
        foreach (array_values($photos) as $i => $id) {
            $pivot[$id] = ['order' => $i];
        }
        $event->photos()->sync($pivot);
    }

    /**
     * Gérable par un admin ou le créateur de la fiche.
     */
    private function authorizeManage(Person $person): void
    {
        abort_unless((bool) auth()->user()?->canEditFamilyTree(), 403);
    }
}
