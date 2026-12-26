<?php

namespace App\Http\Controllers;

use App\Services\AlbumDating;
use App\Rules\VisiblePerson;
use App\Jobs\GenerateHeroClip;
use App\Models\Album;
use App\Services\HeroClipService;
use App\Models\Household;
use App\Models\AlbumAccess;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Models\AlbumShareRequest;
use App\Notifications\Push\AlbumAccessGranted;
use App\Notifications\Push\AlbumMediaContributed;
use App\Notifications\Push\PushNotification;
use App\Services\PushNotifier;
use App\Services\AlbumDiscovery;
use App\Services\MediaService;
use App\Services\SmartAlbumService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class AlbumController extends Controller
{
    protected MediaService $mediaService;
    protected SmartAlbumService $smartAlbumService;

    public function __construct(MediaService $mediaService, SmartAlbumService $smartAlbumService)
    {
        $this->mediaService = $mediaService;
        $this->smartAlbumService = $smartAlbumService;
    }

    /**
     * Règles de validation communes aux albums (dont les règles intelligentes).
     */
    protected function albumRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            // Date de l'album : héritée par ses photos et vidéos sans date.
            'date' => 'nullable|date',
            'theme' => ['nullable', 'string', \Illuminate\Validation\Rule::in(Album::THEMES)],
            'no_questions' => 'sometimes|boolean',
            'cover_media_id' => 'nullable|uuid|exists:media,id',
            'is_smart' => 'boolean',
            'smart_rules' => 'nullable|array',
            ...$this->smartRuleRules(),
        ];
    }

    /** Validation des critères d'un album intelligent (ancien person_id compris). */
    protected function smartRuleRules(): array
    {
        return [
            'smart_rules.person_id' => ['nullable', 'uuid', new VisiblePerson],
            // Plusieurs personnes : toutes ensemble sur la photo.
            'smart_rules.person_ids' => 'nullable|array|max:10',
            'smart_rules.person_ids.*' => ['uuid', new VisiblePerson],
            'smart_rules.tag_id' => 'nullable|integer|exists:tags,id',
            'smart_rules.year' => 'nullable|integer|min:1800|max:2200',
            'smart_rules.year_from' => 'nullable|integer|min:1800|max:2200',
            'smart_rules.year_to' => 'nullable|integer|min:1800|max:2200',
            'smart_rules.type' => 'nullable|in:photo,video,document',
        ];
    }

    /**
     * Valide un formulaire d'album : un album intelligent sans aucun critère
     * est refusé (il prendrait TOUTES les photos du propriétaire), et une
     * période doit aller dans le bon sens.
     */
    protected function validateAlbum(Request $request, array $rules, ?Album $album = null): array
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($request, $album) {
            $isSmart = $request->has('is_smart') ? $request->boolean('is_smart') : (bool) $album?->is_smart;
            $smartRules = $request->has('smart_rules') ? $request->input('smart_rules') : $album?->smart_rules;
            $smartRules = is_array($smartRules) ? $smartRules : [];

            if ($isSmart && ! SmartAlbumService::hasCriteria($smartRules)) {
                $validator->errors()->add('smart_rules', __('Choisissez au moins un critère : une personne, un tag, une année, une période ou un type.'));
            }

            $from = $smartRules['year_from'] ?? null;
            $to = $smartRules['year_to'] ?? null;
            if (is_numeric($from) && is_numeric($to) && (int) $to < (int) $from) {
                $validator->errors()->add('smart_rules.year_to', __('L’année de fin doit venir après l’année de début.'));
            }
        });

        $validated = $validator->validate();

        // Règles rangées sous leur forme canonique ; un album ordinaire n'en garde pas.
        if (array_key_exists('is_smart', $validated) || array_key_exists('smart_rules', $validated)) {
            $isSmart = (bool) ($validated['is_smart'] ?? $album?->is_smart);
            $validated['smart_rules'] = $isSmart
                ? SmartAlbumService::normalizeRules($validated['smart_rules'] ?? $album?->smart_rules)
                : null;
        }

        return $validated;
    }

    /**
     * Aperçu d'un album intelligent avant d'enregistrer : combien de médias il
     * contiendrait avec ces critères (album existant : avec son public, ses
     * ajouts à la main et ses photos retirées).
     */
    public function smartPreview(Request $request)
    {
        $validated = $request->validate([
            'album_id' => 'nullable|uuid',
            'smart_rules' => 'nullable|array',
            ...$this->smartRuleRules(),
        ]);

        $album = null;
        if (! empty($validated['album_id'])) {
            $album = Album::findOrFail($validated['album_id']);
            Gate::authorize('update', $album);
        }

        return response()->json(
            $this->smartAlbumService->preview($validated['smart_rules'] ?? [], $request->user(), $album)
        );
    }

    /** Les photos retirées à la main d'un album intelligent peuvent revenir. */
    public function clearSmartExclusions(Album $album)
    {
        Gate::authorize('update', $album);

        $count = DB::table('album_smart_exclusions')->where('album_id', $album->id)->delete();
        $this->smartAlbumService->refresh($album);

        return response()->json([
            'message' => trans_choice(':count média retiré à la main peut revenir.|:count médias retirés à la main peuvent revenir.', $count),
            'count' => $count,
        ]);
    }

    public function index(Request $request)
    {
        // Mes albums + ceux partagés avec moi (accès accordé / cercle / tagué).
        $albums = Album::accessibleBy(auth()->user())
            ->withCount(['media', 'accesses', 'households'])
            ->with(['coverMedia.conversions', 'user:id,name', 'households:id'])
            ->orderBy('updated_at', 'desc')
            ->get();

        $inContext = app(AlbumDiscovery::class)->inContextIds($request->user(), $albums);
        $current = $request->user()->currentCircle();
        $myRequests = $current
            ? AlbumShareRequest::where('requested_by', $request->user()->id)->where('household_id', $current->id)->pluck('id', 'album_id')
            : collect();

        $albums->transform(function ($album) use ($inContext, $myRequests) {
            $album->is_owner = $album->user_id === auth()->id();
            // Album ouvert aux contributions (déjà accessible ici) : l'uploader
            // et « Ajouter à un album » le proposent aussi.
            $album->can_contribute = $album->is_owner
                || ($album->open_to_contributions && ! auth()->user()->isGuest());
            // Cercles de l'album : l'uploader ne propose que ceux du cercle courant.
            $album->household_ids = $album->households->pluck('id')->values();
            $album->unsetRelation('households');
            // Rangement de la page : albums du cercle courant d'abord, les
            // autres à part (grisés, avec « Partager avec ce cercle »).
            $album->in_context = isset($inContext[$album->id]);
            // Demande envoyée au propriétaire pour l'ajouter à la famille courante.
            $album->share_request_id = $myRequests[$album->id] ?? null;
            $cover = $this->coverMediaFor($album);
            if ($cover) {
                $album->cover_url = $this->getCoverUrl($cover);
            }
            return $album;
        });

        if ($request->wantsJson()) {
            return response()->json($albums);
        }

        app(AlbumDiscovery::class)->attach($albums);
        $news = Album::newPhotosFor($request->user(), $albums->pluck('id')->all());
        $albums->each(fn ($album) => $album->new_count = $news[$album->id] ?? 0);

        return Inertia::render('Albums/Index', [
            'albums' => $albums,
            // Seul l'album à l'honneur sert ici (les rangées restent pour la télévision).
            'discovery' => app(AlbumDiscovery::class)->sections($request->user(), $albums, withRows: false),
            // Demandes reçues : d'autres membres aimeraient partager mes albums avec leur famille.
            'shareRequests' => AlbumShareRequest::query()
                ->whereHas('album', fn ($a) => $a->where('user_id', $request->user()->id))
                ->with(['album:id,name', 'household:id,name', 'requester:id,name'])
                ->oldest()
                ->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'album' => ['id' => $r->album->id, 'name' => $r->album->name],
                    'circle' => $r->household->name,
                    'requester' => $r->requester?->name,
                ]),
        ]);
    }


    public function store(Request $request)
    {
        $validated = $this->validateAlbum($request, $this->albumRules() + [
            // Création « album à partir d'une sélection » : IDs de médias à
            // attacher directement (galerie ou fin d'upload). Optionnel.
            'media_ids' => 'nullable|array|max:5000',
            'media_ids.*' => 'uuid',
            // Partagé dès sa création avec un de ses cercles (choix explicite).
            'share_household_id' => 'nullable|uuid',
        ]);

        $mediaIds = $validated['media_ids'] ?? [];
        $shareWith = $validated['share_household_id'] ?? null;
        unset($validated['media_ids'], $validated['share_household_id']);
        abort_if($shareWith && ! in_array($shareWith, $request->user()->householdIds(), true), 403, __('Vous ne pouvez partager qu\'avec vos propres cercles.'));

        if ($mediaIds !== []) {
            $this->ensureMediaAccessible($mediaIds);
        }
        // Couverture : uniquement une photo que l'on peut voir (sinon ses
        // métadonnées seraient servies à tous les lecteurs de l'album).
        if (! empty($validated['cover_media_id'])) {
            $this->ensureMediaAccessible([$validated['cover_media_id']]);
        }

        $album = Album::create([
            ...$validated,
            'user_id' => auth()->id(),
        ]);

        if ($shareWith) {
            $album->households()->attach($shareWith, ['granted_by' => $request->user()->id]);
        }

        // Un album intelligent se remplit dès sa création
        $this->smartAlbumService->refresh($album);

        // Album manuel créé avec une sélection initiale de médias.
        if (! $album->is_smart && ! empty($mediaIds)) {
            $this->attachMediaToAlbum($album, $mediaIds);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => __('Album cree avec succes'),
                'album' => $album,
            ], 201);
        }

        return redirect()->route('albums.show', $album)
            ->with('success', __('Album cree avec succes'));
    }

    public function show(Request $request, Album $album)
    {
        // Lecture élargie : propriétaire, album public, accès accordé, ou tagué.
        Gate::authorize('view', $album);

        // Album intelligent : contenu recalculé à l'affichage (rapide à
        // l'échelle familiale, garantit un contenu à jour)
        if ($album->is_smart) {
            $this->smartAlbumService->refresh($album);
        }

        $album->load(['coverMedia.conversions', 'media.conversions', 'media.tags']);
        $album->loadCount(['media', 'accesses', 'households']);
        $album->load('user:id,name');

        // Nombre de visages reconnus (matched) par média : le diaporama animé
        // s'en sert pour donner la priorité aux photos où des personnes sont
        // identifiées (pondération, pas de filtrage).
        // NB : contrainte volontairement différente de Person::withMatchedFacesCount
        // (modèle Media, et pas d'exigence de bounding_box ici).
        // + visages encore à identifier : bouton « Qui est-ce ? » de la page
        // (téléphone) qui ne montre que ces photos.
        $album->media->loadCount([
            'detectedFaces as matched_faces_count' => fn ($q) => $q->where('status', 'matched'),
        ]);

        // Visages à identifier par photo, tels que le jeu « Qui est-ce ? » les
        // proposera (arrière-plans, inconnus du cercle, mes « passer » écartés).
        $pending = app(\App\Services\QuestService::class)->pendingFacesByMedia($request->user(), $album);
        $album->media->each(fn ($m) => $m->pending_faces_count = $pending[$m->id] ?? 0);

        // « Qui était là ? » : aperçu des participants déclarés (carte sous le
        // héro sur téléphone) ; la liste complète s'édite dans la modale.
        $album->participants_preview = $album->participants()
            ->visibleTo($request->user())
            ->orderBy('name')
            ->get(['people.id', 'people.name'])
            ->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->name])
            ->values();

        $this->mediaService->hydrateSignedUrls($album->media);

        $cover = $this->coverMediaFor($album);
        if ($cover) {
            $album->cover_url = $this->getCoverUrl($cover);
        }

        $album->hero = $this->heroFor($album);

        $album->is_owner = $album->user_id === auth()->id();
        // Album ouvert aux contributions : ajouter ses photos, situer celles
        // qui n'ont pas de lieu, retirer ses ajouts.
        $album->can_contribute = Gate::allows('contribute', $album);
        $this->markContributions($album);
        // Lien anonyme : son URL n'est donnée qu'au propriétaire.
        $album->share_url = $album->is_owner ? $album->getShareUrl() : null;

        // Position du héro (fond carte) : barycentre des médias géolocalisés.
        $location = \App\Models\MediaMetadata::whereIn('media_id', $album->media->pluck('id'))
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->selectRaw('avg(latitude) as latitude, avg(longitude) as longitude, count(*) as located_count')
            ->first();
        // Éléments encore sans lieu : un contributeur peut les situer.
        $album->unlocated_count = $album->media->count() - (int) ($location->located_count ?? 0);
        $album->hero_location = ($location && (int) $location->located_count > 0)
            ? [
                'latitude' => (float) $location->latitude,
                'longitude' => (float) $location->longitude,
                'count' => (int) $location->located_count,
            ]
            : null;

        $album->places = $this->placesOf($album);

        // Album à thème : ce que la page met en avant avant toutes les photos.
        $album->highlights = app(\App\Services\AlbumHighlights::class)->for($album, $request->user());
        $album->can_edit = Gate::allows('update', $album);
        // Album intelligent : photos retirées à la main, qui ne reviennent pas
        // (le formulaire propose de les laisser revenir).
        $album->smart_excluded_count = ($album->is_smart && $album->can_edit)
            ? DB::table('album_smart_exclusions')->where('album_id', $album->id)->count()
            : 0;

        if ($request->wantsJson()) {
            return response()->json($album);
        }

        $album->markSeenBy($request->user());

        return Inertia::render('Albums/Show', [
            'album' => $album,
            // Histoire tirée de cet album (lisible par le visiteur), s'il y en a une.
            'story' => \App\Models\Story::visibleTo(auth()->user())->where('album_id', $album->id)
                ->orderByRaw('published_at IS NULL')->first(['id', 'title']),
            // Album-livre : nombre de pages à feuilleter (0 : pas de livre).
            'bookPages' => $album->pages()->count(),
            // Moments de frise dont cet album est la galerie (fiches visibles).
            'moments' => \App\Models\LifeEvent::where('album_id', $album->id)
                ->whereHas('person', fn ($p) => $p->visibleTo($request->user()))
                ->with('person:id,name')
                ->orderBy('event_date')
                ->limit(12)
                ->get()
                ->map(fn ($e) => [
                    'id' => $e->id,
                    'title' => $e->title,
                    'date' => $e->event_date?->toDateString(),
                    'person' => ['id' => $e->person->id, 'name' => $e->person->name],
                ])->values(),
        ]);
    }

    public function update(Request $request, Album $album)
    {
        Gate::authorize('update', $album);

        $validated = $this->validateAlbum($request, $this->albumRules() + [
            // L'album cesse d'être intelligent : garder ses photos ajoutées
            // automatiquement (elles deviennent ordinaires) ou les retirer.
            'smart_removal' => 'nullable|in:keep,remove',
        ], $album);
        if (! empty($validated['cover_media_id']) && $validated['cover_media_id'] !== $album->cover_media_id) {
            $this->ensureMediaAccessible([$validated['cover_media_id']]);
        }

        $removeAutomatic = ($validated['smart_removal'] ?? 'keep') === 'remove';
        unset($validated['smart_removal']);
        $wasSmart = $album->is_smart;

        $album->update($validated);

        $message = __('Album modifie avec succes');
        if ($wasSmart && ! $album->is_smart) {
            $removed = $this->smartAlbumService->leaveSmart($album, $removeAutomatic);
            if ($removed > 0) {
                $message = trans_choice('Album mis à jour : :count média ajouté automatiquement a été retiré.|Album mis à jour : :count médias ajoutés automatiquement ont été retirés.', $removed);
            }
        } else {
            // Les règles ont pu changer : on recalcule le contenu
            $this->smartAlbumService->refresh($album->fresh());
        }

        // Date de l'album changée : ses photos sans date suivent.
        if ($album->wasChanged('date')) {
            $dated = app(AlbumDating::class)->applyAlbum($album->fresh());
            if ($dated > 0) {
                $message = $album->date
                    ? trans_choice('Album mis à jour : :count photo sans date a pris la date de l’album.|Album mis à jour : :count photos sans date ont pris la date de l’album.', $dated)
                    : trans_choice('Album mis à jour : :count photo n’a plus de date.|Album mis à jour : :count photos n’ont plus de date.', $dated);
            }
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'album' => $album,
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    public function destroy(Request $request, Album $album)
    {
        Gate::authorize('delete', $album);

        $album->delete();
        // Ses photos ne gardent pas une date héritée d'un album supprimé.
        app(AlbumDating::class)->applyAlbum($album);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => __('Album supprime avec succes'),
            ]);
        }

        return redirect()->route('albums.index')
            ->with('success', __('Album supprime avec succes'));
    }

    public function addMedia(Request $request, Album $album, PushNotifier $push)
    {
        // Propriétaire, ou album ouvert aux contributions qu'on voit.
        Gate::authorize('contribute', $album);

        $validated = $request->validate([
            'media_ids' => 'required|array|max:5000',
            'media_ids.*' => 'uuid',
        ]);

        $user = $request->user();
        if ($album->user_id === $user->id) {
            $this->ensureMediaAccessible($validated['media_ids']);
        } else {
            // Contributeur : seulement SES photos et documents. Ajouter la
            // photo d'un autre l'exposerait à tous ceux qui voient l'album.
            $ids = array_values(array_unique($validated['media_ids']));
            $own = Media::whereIn('id', $ids)->where('user_id', $user->id)->count();
            abort_unless($own === count($ids), 403, __('Vous ne pouvez ajouter que vos propres photos et documents.'));
        }

        $added = $this->attachMediaToAlbum($album, $validated['media_ids']);

        // Le propriétaire est prévenu quand quelqu'un d'autre enrichit son album.
        if ($added !== [] && $album->user_id !== $user->id && $album->user) {
            $push->social(
                $album->user,
                new AlbumMediaContributed(PushNotification::firstName($user->name), $album->name, $album->id, count($added)),
                $user,
            );
        }

        return response()->json([
            'message' => __('Medias ajoutes a l\'album'),
            'added' => count($added),
        ]);
    }

    /**
     * Qui a ajouté chaque élément : `added_by_name` (prénom) pour les ajouts
     * d'un autre que le propriétaire, affiché discrètement dans la visionneuse.
     */
    private function markContributions(Album $album): void
    {
        $authorIds = $album->media->pluck('pivot.added_by')->filter()
            ->reject(fn ($id) => $id === $album->user_id)->unique()->values();
        $names = $authorIds->isEmpty() ? collect() : User::whereIn('id', $authorIds)->pluck('name', 'id');

        $album->media->each(function (Media $m) use ($names) {
            $name = $names[$m->pivot->added_by] ?? null;
            $m->added_by_name = $name ? PushNotification::firstName($name) : null;
        });
    }

    /**
     * Vérifie que TOUS les médias demandés sont accessibles à l'appelant.
     * Sans ce garde, attacher l'UUID du média privé d'un tiers à son propre
     * album s'en ouvrirait la lecture (Media::scopeAccessibleBy considère
     * accessibles les médias des albums accessibles). Couvre aussi les IDs
     * inexistants (non accessibles par définition).
     */
    protected function ensureMediaAccessible(array $mediaIds): void
    {
        $ids = array_values(array_unique($mediaIds));

        $accessibleCount = Media::accessibleBy(auth()->user())
            ->whereIn('id', $ids)
            ->count();

        abort_unless($accessibleCount === count($ids), 403, __('Certains médias sélectionnés ne vous sont pas accessibles.'));
    }

    /**
     * Attache une liste de médias à un album en préservant l'ordre : ignore
     * ceux déjà présents et incrémente `album_media.order`. Définit la
     * couverture sur le premier média si l'album n'en a pas encore.
     *
     * @param array<int,string> $mediaIds
     * @return list<string> les médias nouvellement ajoutés
     */
    protected function attachMediaToAlbum(Album $album, array $mediaIds): array
    {
        $maxOrder = $album->media()->max('album_media.order') ?? -1;

        // 2 requêtes au lieu de 2 par média : les présents en une passe,
        // l'attache groupée en une seule insertion.
        $existing = $album->media()->whereIn('media.id', $mediaIds)->pluck('media.id')->all();

        // Ajout à la main : lève une éventuelle exclusion (photo retirée d'un
        // album intelligent) et fait d'une photo venue des règles un ajout
        // manuel — le recalcul ne la retirera plus.
        DB::table('album_smart_exclusions')->where('album_id', $album->id)->whereIn('media_id', $mediaIds)->delete();
        if ($existing !== []) {
            DB::table('album_media')->where('album_id', $album->id)->whereIn('media_id', $existing)
                ->where('added_by_rules', true)->update(['added_by_rules' => false]);
        }

        $order = $maxOrder;
        $toAttach = collect(array_unique($mediaIds))
            ->diff($existing)
            // Qui a ajouté : un contributeur ne retire que ses ajouts.
            ->mapWithKeys(fn ($mediaId) => [$mediaId => ['order' => ++$order, 'added_by' => auth()->id()]])
            ->all();

        if ($toAttach !== []) {
            $album->media()->attach($toAttach);
            app(AlbumDating::class)->syncMedia(array_keys($toAttach));
        }

        if (!$album->cover_media_id && count($mediaIds) > 0) {
            $album->update(['cover_media_id' => $mediaIds[0]]);
        }

        return array_keys($toAttach);
    }

    public function removeMedia(Request $request, Album $album)
    {
        Gate::authorize('removeItems', $album);

        $validated = $request->validate([
            'media_ids' => 'required|array|max:5000',
            'media_ids.*' => 'uuid',
        ]);

        $userId = auth()->id();
        $ids = $validated['media_ids'];

        // Le propriétaire de l'album peut retirer n'importe quel média. Les
        // autres ne retirent QUE ce qu'ils y ont eux-mêmes ajouté (ou leurs
        // propres photos, qu'ils peuvent toujours reprendre).
        if ($album->user_id !== $userId) {
            $ids = DB::table('album_media')
                ->where('album_id', $album->id)
                ->whereIn('media_id', $ids)
                ->where(fn ($q) => $q->where('added_by', $userId)
                    ->orWhereIn('media_id', Media::where('user_id', $userId)->select('id')))
                ->pluck('media_id')
                ->all();

            abort_if(empty($ids), 403, __('Vous ne pouvez retirer que les médias que vous avez ajoutés.'));
        }

        // Album intelligent : une photo retirée l'est pour de bon, le
        // recalcul ne la remet pas (un ajout à la main lève l'exclusion).
        if ($album->is_smart) {
            $now = now();
            $present = DB::table('album_media')->where('album_id', $album->id)->whereIn('media_id', $ids)->pluck('media_id');
            DB::table('album_smart_exclusions')->insertOrIgnore($present->map(fn ($id) => [
                'album_id' => $album->id,
                'media_id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }

        $album->media()->detach($ids);
        app(AlbumDating::class)->syncMedia($ids);

        if (in_array($album->cover_media_id, $ids, true)) {
            $firstMedia = $album->media()->first();
            $album->update(['cover_media_id' => $firstMedia?->id]);
        }

        return response()->json([
            'message' => __('Medias retires de l\'album'),
            'removed' => count($ids),
        ]);
    }

    public function generateShareToken(Request $request, Album $album)
    {
        Gate::authorize('update', $album);

        $token = $album->generateShareToken();

        return response()->json([
            'message' => __('Lien de partage genere'),
            'share_token' => $token,
            'share_url' => $album->getShareUrl(),
        ]);
    }

    public function revokeShareToken(Request $request, Album $album)
    {
        Gate::authorize('update', $album);

        $album->revokeShareToken();

        return response()->json([
            'message' => __('Lien de partage revoque'),
        ]);
    }

    public function showShared(Request $request, string $token)
    {
        $album = Album::where('share_token', $token)
            ->with(['coverMedia.conversions', 'media.conversions', 'user:id,name'])
            ->firstOrFail();

        $album->loadCount('media');

        // Visiteur anonyme : toutes les URLs passent par la route token.
        $this->mediaService->hydrateSharedUrls($token, $album->media);

        $cover = $this->coverMediaFor($album);
        if ($cover) {
            $thumb = $cover->conversions->firstWhere('conversion_name', 'small')
                ?? $cover->conversions->firstWhere('conversion_name', 'thumbnail');
            $album->cover_url = route('albums.shared.file', array_filter([
                'token' => $token,
                'media' => $cover->id,
                'conversion' => $thumb?->conversion_name,
            ]));
        }

        return Inertia::render('Albums/Shared', [
            'album' => $album,
        ]);
    }

    /**
     * Sert un fichier d'un album partagé par lien secret : le token vaut
     * autorisation, mais uniquement pour les médias DE CET album. 302 vers
     * une présignée S3 courte.
     */
    public function sharedFile(string $token, Media $media, ?string $conversion = null)
    {
        $album = Album::where('share_token', $token)->firstOrFail();

        abort_unless($album->media()->whereKey($media->id)->exists(), 404);

        $conversionPath = null;
        if ($conversion !== null) {
            $conversionModel = $media->conversions()->where('conversion_name', $conversion)->first();
            abort_unless($conversionModel, 404);
            $conversionPath = $conversionModel->file_path;
        }

        return $this->mediaService->cachedFileRedirect($media, $conversionPath);
    }

    /**
     * Média à utiliser comme couverture : la couverture explicite si définie,
     * sinon (fallback) la première photo de l'album. Garantit qu'un album non
     * vide a toujours une vignette, même s'il a été rempli avant l'ajout de la
     * logique de couverture automatique.
     */
    private function coverMediaFor(Album $album): ?Media
    {
        if ($album->coverMedia) {
            return $album->coverMedia;
        }

        return $album->media()->with('conversions')->first();
    }

    private function getCoverUrl(Media $media): string
    {
        return $this->mediaService->thumbnailUrl($media);
    }

    /**
     * Étapes d'un album tourné à plusieurs endroits : médias géolocalisés
     * regroupés par lieu (~2 km), dans l'ordre chronologique (date, puis
     * position dans la vidéo d'origine pour des clips). Sert la carte-trajet
     * de l'en-tête et le diaporama qui voyage.
     *
     * @return list<array{index: int, latitude: float, longitude: float, label: string, media_ids: list<string>, cover_url: string}>
     */
    private function placesOf(Album $album): array
    {
        $coords = \App\Models\MediaMetadata::whereIn('media_id', $album->media->pluck('id'))
            ->whereNotNull('latitude')->whereNotNull('longitude')
            ->get(['media_id', 'latitude', 'longitude'])->keyBy('media_id');
        if ($coords->isEmpty()) {
            return [];
        }

        $located = $album->media->filter(fn ($m) => isset($coords[$m->id]))
            ->sortBy(fn ($m) => [$m->taken_at?->timestamp ?? PHP_INT_MAX, $m->clip_start ?? 0, $m->created_at?->timestamp ?? 0])
            ->values();

        $places = [];
        foreach ($located as $media) {
            $lat = (float) $coords[$media->id]->latitude;
            $lng = (float) $coords[$media->id]->longitude;
            $key = collect($places)->search(fn ($p) => $this->kmBetween($p['latitude'], $p['longitude'], $lat, $lng) < 2);
            if ($key === false) {
                $places[] = [
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'label' => $media->title ?: pathinfo($media->original_name, PATHINFO_FILENAME),
                    'media_ids' => [$media->id],
                    'cover_url' => $this->mediaService->thumbnailUrl($media),
                ];
            } else {
                $places[$key]['media_ids'][] = $media->id;
            }
        }

        return collect($places)->values()->map(fn ($p, $i) => ['index' => $i + 1, ...$p])->all();
    }

    private function kmBetween(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Fond du titre choisi parmi les médias de l'album (tant qu'il y est) :
     * photo (grande conversion) ou vidéo (extrait en boucle ; en attendant
     * qu'il soit prêt, une image de la vidéo). Null : fond par défaut.
     *
     * @return array{type: string, src: ?string, poster: ?string}|null
     */
    private function heroFor(Album $album): ?array
    {
        $media = $album->hero_media_id ? $album->media->firstWhere('id', $album->hero_media_id) : null;
        if (! $media) {
            return null;
        }
        $has = fn (string $name) => $media->conversions->contains('conversion_name', $name);

        if ($media->type === 'video') {
            return [
                'type' => 'video',
                'src' => $has(HeroClipService::CLIP) ? $this->mediaService->fileUrl($media, HeroClipService::CLIP) : null,
                'poster' => $has(HeroClipService::POSTER) ? $this->mediaService->fileUrl($media, HeroClipService::POSTER) : $this->mediaService->thumbnailUrl($media, ['medium', 'small', 'thumbnail']),
            ];
        }
        $size = collect(['large', 'medium'])->first($has);

        return ['type' => 'photo', 'src' => $this->mediaService->fileUrl($media, $size), 'poster' => null];
    }

    /**
     * Choisit le fond du titre parmi les photos et vidéos de l'album (vidéo :
     * extrait préparé en tâche de fond), ou revient au fond par défaut.
     */
    public function setHero(Request $request, Album $album)
    {
        Gate::authorize('manageMedia', $album);

        $validated = $request->validate([
            'media_id' => ['nullable', 'uuid'],
            'start' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (! ($validated['media_id'] ?? null)) {
            $album->forceFill(['hero_media_id' => null])->save();

            return response()->json(['message' => __('Fond par défaut rétabli.')]);
        }

        $media = $album->media()->whereKey($validated['media_id'])->whereIn('type', ['photo', 'video'])->first();
        abort_unless($media, 422, __('Choisissez une photo ou une vidéo de l\'album.'));
        $start = (float) ($validated['start'] ?? 0);
        abort_if($media->type === 'video' && $media->duration && $start >= $media->duration, 422, __('La vidéo ne dure que :seconds s.', ['seconds' => $media->duration]));

        $album->forceFill(['hero_media_id' => $media->id])->save();
        if ($media->type === 'video') {
            GenerateHeroClip::dispatch($media, $start);
        }

        return response()->json([
            'message' => $media->type === 'video' ? __('Fond vidéo en préparation (une minute environ).') : __('Fond du titre défini.'),
            'preparing' => $media->type === 'video',
        ]);
    }

    /**
     * « À la une » : épingle (dans l'ordre donné, après les épinglés actuels)
     * ou désépingle des médias de l'album ; les épinglés s'affichent en tête.
     */
    public function pin(Request $request, Album $album)
    {
        Gate::authorize('manageMedia', $album);

        $validated = $request->validate([
            'media_ids' => ['required', 'array', 'max:200'],
            'media_ids.*' => ['uuid'],
            'pinned' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($album, $validated) {
            $pivot = DB::table('album_media')->where('album_id', $album->id);
            $ids = array_values(array_unique($validated['media_ids']));

            if ($validated['pinned']) {
                $next = (int) (clone $pivot)->max('pin_order') + 1;
                $alreadyPinned = (clone $pivot)->whereNotNull('pin_order')->pluck('media_id')->all();
                foreach (array_diff($ids, $alreadyPinned) as $id) {
                    (clone $pivot)->where('media_id', $id)->update(['pin_order' => $next++]);
                }
            } else {
                (clone $pivot)->whereIn('media_id', $ids)->update(['pin_order' => null]);
            }

            // Numérotation resserrée (0, 1, 2…) dans l'ordre actuel.
            foreach ((clone $pivot)->whereNotNull('pin_order')->orderBy('pin_order')->pluck('media_id') as $rank => $id) {
                (clone $pivot)->where('media_id', $id)->update(['pin_order' => $rank]);
            }
        });

        return response()->json(['message' => $validated['pinned'] ? __('Mis à la une.') : __('Retiré de la une.')]);
    }

    /**
     * Définit la photo de couverture de l'album (média devant appartenir à l'album).
     */
    public function setCover(Request $request, Album $album)
    {
        Gate::authorize('manageMedia', $album);

        $validated = $request->validate([
            'media_id' => ['required', 'uuid', 'exists:media,id'],
        ]);

        abort_unless(
            $album->media()->where('media.id', $validated['media_id'])->exists(),
            422,
            __('Ce média ne fait pas partie de l\'album.')
        );

        $album->update(['cover_media_id' => $validated['media_id']]);

        if ($request->wantsJson()) {
            return response()->json(['message' => __('Photo de couverture définie.')]);
        }

        return redirect()->back()->with('success', __('Photo de couverture définie.'));
    }

    /**
     * Applique une localisation (lat/lng) à TOUS les médias de l'album.
     * Utile car l'API Google Photos Picker retire souvent le GPS des originaux.
     */
    public function geolocate(Request $request, Album $album)
    {
        // Le propriétaire situe tout l'album ; un contributeur seulement ce
        // qui n'a pas encore de lieu (jamais un lieu déjà posé).
        $isManager = Gate::allows('manageMedia', $album);
        if (! $isManager) {
            Gate::authorize('contribute', $album);
        }

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        if (! $isManager) {
            return $this->geolocateMissing($request, $album, (float) $validated['latitude'], (float) $validated['longitude']);
        }

        $mediaIds = $album->media()->pluck('media.id');

        $this->mediaService->bulkSetGeolocation(
            $mediaIds,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
        );

        $count = $mediaIds->count();

        if ($request->wantsJson()) {
            return response()->json(['message' => trans_choice('Localisation appliquée à :count média.|Localisation appliquée à :count médias.', $count), 'count' => $count]);
        }

        return redirect()->back()->with('success', trans_choice('Localisation appliquée à :count média.|Localisation appliquée à :count médias.', $count));
    }

    /**
     * Contributeur : place sur la carte les éléments de l'album encore sans
     * lieu. Chaque photo placée est notée dans son historique (annulable par
     * son auteur, comme une correction de lieu à l'unité).
     */
    private function geolocateMissing(Request $request, Album $album, float $latitude, float $longitude)
    {
        $missing = $album->media()
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('media_metadata as mm')
                ->whereColumn('mm.media_id', 'media.id')
                ->whereNotNull('mm.latitude')->whereNotNull('mm.longitude'))
            ->get(['media.*']);

        $this->mediaService->bulkSetGeolocation($missing->pluck('id'), $latitude, $longitude);

        $history = app(\App\Services\MediaHistory::class);
        $after = ['latitude' => $latitude, 'longitude' => $longitude, 'altitude' => null];
        foreach ($missing as $media) {
            $history->log($media, 'geolocated', ['before' => null, 'after' => $after]);
        }

        $count = $missing->count();
        $message = $count
            ? trans_choice('Lieu ajouté à :count élément qui n’en avait pas.|Lieu ajouté à :count éléments qui n’en avaient pas.', $count)
            : __('Tous les éléments de l’album ont déjà un lieu.');

        return $request->wantsJson()
            ? response()->json(['message' => $message, 'count' => $count])
            : redirect()->back()->with('success', $message);
    }

    /**
     * Ouvrir (ou fermer) l'album aux contributions : tous ceux qui le voient
     * peuvent alors y ajouter leurs photos et documents. Propriétaire seul.
     */
    public function setContributions(Request $request, Album $album)
    {
        Gate::authorize('manageContributions', $album);
        $enabled = $request->validate(['enabled' => 'required|boolean'])['enabled'];

        $album->forceFill(['open_to_contributions' => $enabled])->save();

        return response()->json([
            'open_to_contributions' => $album->open_to_contributions,
            'message' => $enabled
                ? __('Tous ceux qui voient l’album peuvent maintenant y ajouter leurs photos et documents.')
                : __('Vous seul pouvez maintenant ajouter des photos à cet album.'),
        ]);
    }

    /**
     * Liste des comptes ayant accès à l'album, avec l'origine de l'accès.
     */
    public function accessList(Album $album)
    {
        Gate::authorize('view', $album);

        $entries = [];
        $owner = $album->user()->first();
        if ($owner) {
            $entries[] = $this->accessEntry($owner, 'owner');
        }

        foreach ($album->accesses()->with(['user', 'granter'])->get() as $access) {
            if ($access->user) {
                $entries[] = $this->accessEntry($access->user, 'granted', $access->granter?->name);
            }
        }

        // Personnes identifiées sur des photos de l'album, avec un compte :
        // via un cercle de l'album, elles le voient déjà ; sinon elles ne
        // voient que leurs photos — le partage peut leur ouvrir l'album.
        $listedIds = array_column($entries, 'user_id');
        $circleMemberIds = $this->albumCircleMemberIds($album);
        foreach ($this->taggedUsers($album, auth()->user())->whereNotIn('id', $listedIds) as $u) {
            $entries[] = $this->accessEntry($u, match (true) {
                in_array($u->id, $circleMemberIds, true) => 'circle',
                (bool) $album->share_with_tagged => 'tagged_shared',
                default => 'tagged',
            });
        }

        return response()->json($entries);
    }

    /**
     * « Donner accès aux personnes identifiées » : un accès pour chaque compte
     * identifié sur une photo de l'album qui ne le voit pas encore en entier
     * (ni propriétaire, ni accès accordé, ni membre d'un cercle de l'album).
     * Liste recalculée ici, jamais fournie par le client.
     */
    public function grantTaggedAccess(Album $album, PushNotifier $push)
    {
        Gate::authorize('grantAccess', $album);

        $already = $album->accesses()->pluck('user_id')
            ->push($album->user_id)
            ->merge($this->albumCircleMemberIds($album))
            ->all();
        $users = $this->taggedUsers($album, auth()->user())->whereNotIn('id', $already);

        foreach ($users as $user) {
            $access = AlbumAccess::firstOrCreate(
                ['album_id' => $album->id, 'user_id' => $user->id],
                ['granted_by' => auth()->id()],
            );
            if ($access->wasRecentlyCreated) {
                $push->social(
                    $user,
                    new AlbumAccessGranted(PushNotification::firstName(auth()->user()->name), $album->name, $album->id),
                    auth()->user(),
                );
            }
        }

        $n = $users->count();

        return response()->json([
            'granted' => $n,
            'message' => $n ? trans_choice('Accès accordé à :count personne.|Accès accordé à :count personnes.', $n) : __('Tout le monde a déjà accès.'),
        ]);
    }

    /**
     * « Partager tout l'album avec les personnes identifiées dedans » (même
     * celles identifiées plus tard). À l'activation, les comptes identifiés
     * qui ne voyaient pas encore l'album en sont prévenus.
     */
    public function shareWithTagged(Request $request, Album $album, PushNotifier $push)
    {
        Gate::authorize('grantAccess', $album);
        $enabled = $request->validate(['enabled' => 'required|boolean'])['enabled'];

        $before = $enabled && ! $album->share_with_tagged
            // Tous les identifiés (pas seulement ceux que je « connais ») :
            // les prévenir ne me révèle rien sur eux.
            ? $this->taggedUsers($album)
                ->whereNotIn('id', $album->accesses()->pluck('user_id')->push($album->user_id)->merge($this->albumCircleMemberIds($album))->all())
            : collect();

        $album->forceFill(['share_with_tagged' => $enabled])->save();

        foreach ($before as $user) {
            $push->social(
                $user,
                new AlbumAccessGranted(PushNotification::firstName(auth()->user()->name), $album->name, $album->id),
                auth()->user(),
            );
        }

        return response()->json([
            'share_with_tagged' => $album->share_with_tagged,
            'message' => $enabled
                ? __('Les personnes identifiées dans l\'album le voient en entier, y compris celles ajoutées plus tard.')
                : __('Les personnes identifiées ne voient plus que leurs photos.'),
        ]);
    }

    /**
     * Comptes (vraies personnes) dont la fiche est identifiée sur au moins une
     * photo de l'album PAR UN HUMAIN : nommée à la main (pas de visage d'elle
     * sur la photo) ou visage validé — jamais sur la seule foi d'une
     * association automatique. Avec $granter : seulement les comptes qu'il
     * peut voir (comme le choix manuel d'un membre).
     */
    private function taggedUsers(Album $album, ?User $granter = null)
    {
        $taggedPersonIds = DB::table('media_person as mp')
            ->join('album_media as am', 'am.media_id', '=', 'mp.media_id')
            ->where('am.album_id', $album->id)
            ->whereNull('mp.self_tag')
            ->where(fn ($w) => $w
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('detected_faces as df')
                    ->whereColumn('df.media_id', 'mp.media_id')->whereColumn('df.person_id', 'mp.person_id'))
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('detected_faces as df')
                    ->whereColumn('df.media_id', 'mp.media_id')->whereColumn('df.person_id', 'mp.person_id')
                    ->whereNotNull('df.verified_at')))
            ->distinct()
            ->pluck('mp.person_id');

        return User::realPeople()
            ->whereIn('person_id', $taggedPersonIds)
            ->when($granter, fn ($q) => $q->visibleTo($granter))
            ->orderBy('name')
            ->get();
    }

    /** @return list<string> membres des cercles avec lesquels l'album est partagé */
    private function albumCircleMemberIds(Album $album): array
    {
        return DB::table('household_user')
            ->whereIn('household_id', $album->households()->pluck('households.id'))
            ->pluck('user_id')->unique()->values()->all();
    }

    private function accessEntry(User $user, string $origin, ?string $grantedBy = null): array
    {
        return [
            'user_id' => $user->id,
            'name' => $user->name,
            // Adresse e-mail : réservée à l'admin (pas d'annuaire pour tous).
            'email' => auth()->user()?->isAdmin() ? $user->email : null,
            'origin' => $origin, // owner | granted | tagged
            'granted_by' => $grantedBy,
        ];
    }

    /**
     * Comptes candidats pour accorder un accès (recherche nom/email).
     */
    public function grantCandidates(Request $request, Album $album)
    {
        Gate::authorize('grantAccess', $album);

        $q = trim((string) $request->query('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $excluded = $album->accesses()->pluck('user_id')->push($album->user_id)->all();
        $viewer = $request->user();

        // Pas d'annuaire de tous les comptes : seulement les personnes qui
        // partagent un cercle avec moi (l'admin voit tout le monde), et
        // l'adresse e-mail n'est montrée qu'à l'admin.
        $users = User::realPeople()
            ->visibleTo($viewer)
            ->whereNotIn('id', $excluded)
            ->whereUnaccentLike($viewer->isAdmin() ? ['name', 'email'] : 'name', $q)
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'email'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $viewer->isAdmin() ? $u->email : null]);

        return response()->json($users);
    }

    /**
     * Accorder un accès à un compte (délégation possible, cf. AlbumPolicy).
     */
    public function grantAccess(Request $request, Album $album, PushNotifier $push)
    {
        Gate::authorize('grantAccess', $album);

        $validated = $request->validate([
            'user_id' => ['required', 'uuid', 'exists:users,id'],
        ]);

        if ($validated['user_id'] === $album->user_id) {
            return response()->json(['message' => __('Le propriétaire a déjà accès.')], 422);
        }

        $access = AlbumAccess::firstOrCreate(
            ['album_id' => $album->id, 'user_id' => $validated['user_id']],
            ['granted_by' => auth()->id()],
        );

        // Push « accès à l'album » — uniquement à la création de l'accès.
        if ($access->wasRecentlyCreated) {
            $push->social(
                User::findOrFail($validated['user_id']),
                new AlbumAccessGranted(PushNotification::firstName(auth()->user()->name), $album->name, $album->id),
                auth()->user(),
            );
        }

        return response()->json(['message' => __('Accès accordé.')], 201);
    }

    /**
     * Révoquer un accès accordé (owner : n'importe qui ; sinon ses propres octrois).
     */
    public function revokeAccess(Request $request, Album $album)
    {
        $validated = $request->validate([
            'user_id' => ['required', 'uuid'],
        ]);

        $access = $album->accesses()->where('user_id', $validated['user_id'])->first();
        abort_unless($access, 404, __('Aucun accès accordé à révoquer pour ce compte.'));

        Gate::authorize('revokeAccess', [$album, $access]);

        $access->delete();

        return response()->json(['message' => __('Accès révoqué.')]);
    }

    /**
     * Cercles : ceux avec qui l'album est partagé, et ceux où le viewer peut
     * encore le partager (ses cercles ; tous pour l'admin).
     */
    public function circles(Request $request, Album $album)
    {
        Gate::authorize('view', $album);

        $user = $request->user();
        $shared = $album->households()->get(['households.id', 'households.name', 'households.kind']);
        $mine = $user->isAdmin()
            ? Household::orderBy('name')->get(['id', 'name', 'kind'])
            : $user->circles();

        $canGrant = Gate::allows('grantAccess', $album);

        $requested = AlbumShareRequest::where('album_id', $album->id)->where('requested_by', $user->id)->pluck('id', 'household_id');

        return response()->json([
            'requested' => $mine->whereIn('id', $requested->keys())
                ->map(fn ($h) => ['id' => $h->id, 'name' => $h->name, 'kind' => $h->kind, 'request_id' => $requested[$h->id]])->values(),
            'shared' => $shared->map(fn ($h) => [
                'id' => $h->id,
                'name' => $h->name,
                'kind' => $h->kind,
                'can_revoke' => $album->user_id === $user->id || $user->isAdmin() || $h->pivot->granted_by === $user->id,
            ])->values(),
            'available' => $canGrant
                ? $mine->whereNotIn('id', $shared->pluck('id'))->whereNotIn('id', $requested->keys())
                    ->map(fn ($h) => ['id' => $h->id, 'name' => $h->name, 'kind' => $h->kind])->values()
                : [],
        ]);
    }

    /**
     * Partager l'album avec un cercle : quiconque a accès à l'album (comme
     * pour un compte), vers un cercle dont il est membre (l'admin : tout cercle).
     */
    public function shareWithCircle(Request $request, Album $album)
    {
        Gate::authorize('grantAccess', $album);

        $validated = $request->validate([
            'household_id' => ['required', 'uuid', 'exists:households,id'],
        ]);

        $user = $request->user();
        abort_unless(
            $user->isAdmin() || in_array($validated['household_id'], $user->householdIds(), true),
            403,
            __('Vous ne pouvez partager qu\'avec vos propres cercles.')
        );

        // Album d'une autre famille, et pas le sien : on demande au propriétaire.
        $household = Household::findOrFail($validated['household_id']);
        if (AlbumShareRequestController::needsOwner($user, $album, $household)) {
            AlbumShareRequestController::open($user, $album, $household);

            return response()->json($this->circles($request, $album)->getData(true) + [
                'request_sent' => true,
                'message' => __('Demande envoyée à :name.', ['name' => PushNotification::firstName($album->user?->name ?? '')]),
            ], 202);
        }

        $album->households()->syncWithoutDetaching([
            $validated['household_id'] => ['granted_by' => $user->id],
        ]);
        AlbumShareRequest::where('album_id', $album->id)->where('household_id', $household->id)->delete();

        return $this->circles($request, $album);
    }

    /**
     * Retirer le partage avec un cercle : le propriétaire, l'admin, ou celui
     * qui l'a accordé.
     */
    public function unshareWithCircle(Request $request, Album $album, Household $household)
    {
        $user = $request->user();
        $pivot = $album->households()->whereKey($household->id)->first()?->pivot;
        abort_unless($pivot, 404);
        abort_unless($album->user_id === $user->id || $user->isAdmin() || $pivot->granted_by === $user->id, 403);

        $album->households()->detach($household->id);

        return $this->circles($request, $album);
    }
}
