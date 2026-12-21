<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReportsImportProgress;
use App\Rules\VisiblePerson;
use App\Jobs\ImportGooglePhotosItems;
use App\Services\GoogleOAuth;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Import depuis Google Photos via le Picker API.
 *
 * Flux : OAuth (photospicker.mediaitems.readonly) → création d'une session
 * Picker → l'utilisateur choisit ses photos dans l'interface Google (il peut
 * y chercher par personne, lieu, date) → polling jusqu'à la fin de la
 * sélection → import en arrière-plan avec rattachement optionnel à une
 * personne et/ou un album MemoryLane.
 */
class GooglePhotosController extends Controller
{
    use ReportsImportProgress;

    protected const PICKER_BASE_URL = 'https://photospicker.googleapis.com/v1';
    protected const SCOPE = 'https://www.googleapis.com/auth/photospicker.mediaitems.readonly';

    /**
     * Page d'import : état de connexion + listes personne/album pour le
     * rattachement.
     */
    public function index(Request $request)
    {
        return Inertia::render('Media/GooglePhotosImport', [
            'isConnected' => $request->session()->has('google_photos.access_token'),
            'pickerSession' => $request->session()->get('google_photos.picker_session'),
            'people' => \App\Models\Person::inContext($request->user())->orderBy('name')->get(['id', 'name']),
            'albums' => \App\Models\Album::importTargetsFor($request->user()),
        ]);
    }

    /**
     * Redirige vers le consentement Google.
     */
    public function connect(Request $request, GoogleOAuth $oauth)
    {
        $state = Str::random(40);
        $request->session()->put('google_photos.oauth_state', $state);

        return redirect()->away($oauth->authorizeUrl(self::SCOPE, $state));
    }

    /**
     * Callback OAuth : échange le code contre un access token (en session).
     * L'URI de retour est partagée avec l'import Google Drive : un state émis
     * par celui-ci lui est renvoyé.
     */
    public function callback(Request $request, GoogleOAuth $oauth)
    {
        $state = $request->input('state');
        if ($state && $state === $request->session()->get('google_drive.oauth_state')) {
            return app(GoogleDriveController::class)->callback($request, $oauth);
        }

        if (
            ! $request->filled('code')
            || $state !== $request->session()->pull('google_photos.oauth_state')
        ) {
            return redirect()->route('google-photos.index')
                ->withErrors(['google' => __('La connexion à Google Photos a échoué. Réessayez.')]);
        }

        $token = $oauth->exchangeCode($request->input('code'));

        if (! $token) {
            return redirect()->route('google-photos.index')
                ->withErrors(['google' => __('Google a refusé la connexion. Réessayez.')]);
        }

        $request->session()->put('google_photos.access_token', $token['access_token']);

        return redirect()->route('google-photos.index');
    }

    /**
     * Crée une session Picker et renvoie l'URL de sélection Google.
     */
    public function createSession(Request $request)
    {
        $token = $request->session()->get('google_photos.access_token');
        abort_unless($token, 409, __('Google Photos n\'est pas connecté.'));

        // Google exige un objet JSON explicite ({}), un corps vide est rejeté
        $response = Http::withToken($token)
            ->withBody('{}', 'application/json')
            ->post(self::PICKER_BASE_URL . '/sessions');

        if (! $response->successful()) {
            return $this->googleErrorResponse($request, $response, 'createSession');
        }

        $request->session()->put('google_photos.picker_session', [
            'id' => $response->json('id'),
            'pickerUri' => $response->json('pickerUri'),
        ]);

        return response()->json([
            'id' => $response->json('id'),
            'pickerUri' => $response->json('pickerUri'),
        ]);
    }

    /**
     * Polling : la sélection est-elle terminée côté Google ?
     */
    public function sessionStatus(Request $request)
    {
        $token = $request->session()->get('google_photos.access_token');
        $session = $request->session()->get('google_photos.picker_session');
        abort_unless($token && $session, 409, __('Aucune session de sélection en cours.'));

        $response = Http::withToken($token)->get(self::PICKER_BASE_URL . '/sessions/' . $session['id']);

        if (! $response->successful()) {
            return $this->googleErrorResponse($request, $response, 'sessionStatus');
        }

        return response()->json([
            'mediaItemsSet' => (bool) $response->json('mediaItemsSet', false),
        ]);
    }

    /**
     * Abandonne la session de sélection en cours (l'utilisateur a fermé
     * l'onglet Picker ou renonce) : on l'oublie côté serveur et, best effort,
     * côté Google. Débloque l'état « En attente de votre sélection ».
     */
    public function cancelSession(Request $request)
    {
        $token = $request->session()->get('google_photos.access_token');
        $session = $request->session()->pull('google_photos.picker_session');

        if ($token && $session) {
            try {
                Http::withToken($token)->delete(self::PICKER_BASE_URL . '/sessions/' . $session['id']);
            } catch (\Throwable $e) {
                // best effort : la session Google expirera d'elle-même
            }
        }

        return response()->json(['cancelled' => true]);
    }

    /**
     * Traduit une erreur de l'API Google en réponse exploitable : token
     * expiré (401) vs API désactivée / autre (avec le vrai message Google,
     * loggé pour diagnostic).
     */
    protected function googleErrorResponse(Request $request, $response, string $context)
    {
        Log::warning("GooglePhotos: {$context} failed", [
            'status' => $response->status(),
            'body' => $response->json() ?? $response->body(),
        ]);

        if ($response->status() === 401) {
            // Token réellement expiré ou révoqué : on repart de la connexion
            $request->session()->forget('google_photos.access_token');
            return response()->json(['error' => 'session_expired'], 401);
        }

        return response()->json([
            'error' => 'google_error',
            'google_status' => $response->status(),
            'message' => $response->json('error.message') ?? __('Erreur Google inconnue.'),
        ], 502);
    }

    /**
     * Lance l'import en arrière-plan, avec rattachement optionnel.
     */
    public function import(Request $request)
    {
        $validated = $request->validate([
            'person_id' => ['nullable', 'uuid', new VisiblePerson],
            // L'album cible : le sien, ou un album ouvert aux contributions qu'on voit.
            'album_id' => [
                'nullable',
                'uuid',
                function ($attribute, $value, $fail) {
                    $album = \App\Models\Album::find($value);
                    if (! $album || ! \Illuminate\Support\Facades\Gate::allows('contribute', $album)) {
                        $fail(__('Album introuvable.'));
                    }
                },
            ],
            'new_album_name' => ['nullable', 'string', 'max:255'],
        ]);

        $token = $request->session()->get('google_photos.access_token');
        $session = $request->session()->get('google_photos.picker_session');
        abort_unless($token && $session, 409, __('Aucune sélection à importer.'));

        // Album cible : soit un existant, soit un nouveau créé à la volée.
        $albumId = $validated['album_id'] ?? null;
        if (! $albumId && ! empty($validated['new_album_name'])) {
            $albumId = \App\Models\Album::create([
                'user_id' => auth()->id(),
                'name' => $validated['new_album_name'],
            ])->id;
        }

        // Réinitialise l'état terminal (un nouvel import n'est pas « terminé »).
        Cache::forget(ImportGooglePhotosItems::statusKey(auth()->id()));

        ImportGooglePhotosItems::dispatch(
            userId: auth()->id(),
            accessToken: $token,
            pickerSessionId: $session['id'],
            personId: $validated['person_id'] ?? null,
            albumId: $albumId,
        );

        // La session Picker ne sert plus côté navigateur
        $request->session()->forget('google_photos.picker_session');

        if ($request->wantsJson()) {
            return response()->json([
                'started_at' => now()->toIso8601String(),
                'message' => __('Import lancé.'),
            ]);
        }

        return redirect()->route('media.index')->with(
            'success',
            __('Import lancé : vos photos Google arrivent dans la galerie d\'ici quelques minutes.')
        );
    }

    /**
     * Suivi de l'import en cours (affichage progressif côté page d'import).
     */
    public function importedStatus(Request $request, MediaService $mediaService)
    {
        return $this->importProgress($request, $mediaService, ImportGooglePhotosItems::statusKey(auth()->id()));
    }
}
