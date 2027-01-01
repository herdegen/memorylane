<?php

namespace App\Http\Controllers;

use App\Mail\AlbumHelpMail;
use App\Models\Album;
use App\Models\AlbumAccess;
use App\Models\AlbumHelpRequest;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Notifications\Push\AlbumHelpRequested;
use App\Notifications\Push\PushNotification;
use App\Services\MediaService;
use App\Services\PushNotifier;
use App\Services\QuestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;

/**
 * « Demander de l'aide » : inviter un proche à nommer les visages, dater et
 * raconter les photos d'un album. Le mail mène au jeu « Qui est-ce ? » de
 * l'album, qui propose ensuite de raconter les photos, une par une.
 */
class AlbumHelpController extends Controller
{
    /** À qui demander : les comptes de mes cercles, ceux qui sont sur les photos d'abord. */
    public function candidates(Request $request, Album $album)
    {
        $this->authorizeAsk($request, $album);

        $onAlbum = DB::table('media_person as mp')
            ->join('album_media as am', 'am.media_id', '=', 'mp.media_id')
            ->where('am.album_id', $album->id)->distinct()->pluck('mp.person_id')->flip();
        $asked = AlbumHelpRequest::where('album_id', $album->id)
            ->selectRaw('user_id, max(created_at) as at')->groupBy('user_id')->pluck('at', 'user_id');

        return response()->json([
            'people' => $this->recipients($request->user())->get()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'on_album' => $u->person_id !== null && isset($onAlbum[$u->person_id]),
                    'has_access' => $album->isAccessibleBy($u),
                    'asked_at' => isset($asked[$u->id]) ? \Illuminate\Support\Carbon::parse($asked[$u->id])->toIso8601String() : null,
                    'can_ask' => ! isset($asked[$u->id]) || \Illuminate\Support\Carbon::parse($asked[$u->id])->lte(now()->subDays(AlbumHelpRequest::COOLDOWN_DAYS)),
                ])
                ->sortBy([['on_album', 'desc'], ['has_access', 'desc'], ['name', 'asc']])->values(),
        ]);
    }

    public function store(Request $request, Album $album, PushNotifier $push)
    {
        $this->authorizeAsk($request, $album);
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1|max:5',
            'user_ids.*' => 'uuid',
            'message' => 'nullable|string|max:1000',
        ]);
        $me = $request->user();

        $recent = AlbumHelpRequest::where('album_id', $album->id)
            ->where('created_at', '>', now()->subDays(AlbumHelpRequest::COOLDOWN_DAYS))->pluck('user_id');
        $recipients = $this->recipients($me)->whereIn('id', $validated['user_ids'])->whereNotIn('id', $recent)->get();
        if ($recipients->isEmpty()) {
            return response()->json(['message' => __('Cette personne a déjà reçu une demande pour cet album ces derniers jours.')], 422);
        }
        $today = AlbumHelpRequest::where('requester_id', $me->id)->where('created_at', '>', now()->subDay())->count();
        if ($today + $recipients->count() > AlbumHelpRequest::DAILY_LIMIT) {
            return response()->json(['message' => __('Vous avez envoyé beaucoup de demandes aujourd\'hui. Réessayez demain.')], 422);
        }

        foreach ($recipients as $user) {
            $help = DB::transaction(function () use ($album, $user, $me, $validated) {
                // Pour répondre, il faut voir l'album : l'envoi le dit avant.
                if (! $album->isAccessibleBy($user)) {
                    AlbumAccess::firstOrCreate(['album_id' => $album->id, 'user_id' => $user->id], ['granted_by' => $me->id]);
                }

                return AlbumHelpRequest::create([
                    'album_id' => $album->id, 'user_id' => $user->id, 'requester_id' => $me->id,
                    'message' => trim((string) ($validated['message'] ?? '')) ?: null,
                ]);
            });
            Mail::to($user)->queue(new AlbumHelpMail($help));
            $push->social($user, new AlbumHelpRequested(PushNotification::firstName($me->name), $album->name, $album->id), $me);
        }

        return response()->json([
            'message' => trans_choice('Demande envoyée à :names.|Demandes envoyées à :names.', $recipients->count(), ['names' => $recipients->pluck('name')->join(', ')]),
        ], 201);
    }

    /** Bouton du mail : « Qui est-ce ? » sur l'album, ou les photos à raconter si tout le monde est nommé. */
    public function open(Request $request, Album $album, QuestService $quests)
    {
        Gate::authorize('view', $album);
        $user = $request->user();
        abort_if($user->isGuest(), 403);
        AlbumHelpRequest::where('album_id', $album->id)->where('user_id', $user->id)->whereNull('opened_at')->update(['opened_at' => now()]);

        return $quests->pendingFaces($user, $album)->isNotEmpty()
            ? redirect()->route('quests.faces', ['album' => $album->id])
            : redirect()->route('albums.help.show', $album);
    }

    /** Les photos une par une : visages à nommer, date, souvenirs. */
    public function show(Request $request, Album $album, QuestService $quests, MediaService $mediaService)
    {
        Gate::authorize('view', $album);
        $user = $request->user();
        abort_if($user->isGuest(), 403);

        $ask = AlbumHelpRequest::with('requester')->where('album_id', $album->id)->where('user_id', $user->id)->latest()->first();

        $faces = $quests->pendingFaces($user, $album)->groupBy('media_id');
        $photos = $album->media()->where('type', 'photo')->where('is_document', false)
            ->with(['conversions', 'people:people.id,people.name', 'voiceNotes.person', 'voiceNotes.user'])->get();
        // Les noms d'un autre cercle ne sortent pas d'ici.
        $visible = Person::visibleTo($user)->whereIn('people.id', $photos->flatMap(fn (Media $m) => $m->people->modelKeys())->unique())->pluck('people.id')->flip();

        return Inertia::render('Albums/Help', [
            'album' => ['id' => $album->id, 'name' => $album->name],
            'ask' => $ask ? ['by' => strtok((string) $ask->requester?->name, ' ') ?: null, 'message' => $ask->message] : null,
            'photos' => $photos->map(fn (Media $m) => [
                'id' => $m->id,
                'url' => $mediaService->thumbnailUrl($m, ['large', 'medium']),
                'title' => $m->title,
                'taken_at' => $m->taken_at?->format('Y-m-d\TH:i'),
                'taken_at_precision' => $m->taken_at_precision,
                'people' => $m->people->filter(fn ($p) => isset($visible[$p->id]))->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values(),
                'faces' => ($faces[$m->id] ?? collect())->map(fn ($f) => ['id' => $f->id, 'box' => $f->bounding_box])->values(),
                'notes' => $m->voiceNotes->map(fn ($n) => VoiceNoteController::payload($n, $user))->values(),
            ])
                // Là où il reste quelqu'un à reconnaître d'abord, puis dans l'ordre de l'album.
                ->sortBy(fn ($p) => $p['faces']->isEmpty() ? 1 : 0)->values(),
        ]);
    }

    private function authorizeAsk(Request $request, Album $album): void
    {
        Gate::authorize('grantAccess', $album);
        abort_if($request->user()->isGuest(), 403);
    }

    /** Membres de MES cercles (même pour un admin), sauf moi, invités et tablettes. */
    private function recipients(User $me): Builder
    {
        return User::realPeople()->whereKeyNot($me->id)->whereNotNull('email')
            ->whereHas('households', fn ($h) => $h->whereIn('households.id', $me->householdIds()))
            ->orderBy('name');
    }
}
