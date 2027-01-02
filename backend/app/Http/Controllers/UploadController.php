<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\UploadSession;
use App\Services\MediaService;
use App\Services\S3Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Upload multipart direct navigateur -> Scaleway S3 (gros fichiers / vidéos).
 *
 * Le fichier ne transite jamais par PHP/nginx : le navigateur téléverse chaque
 * part directement sur S3 via une URL présignée, puis notifie le backend qui
 * finalise l'upload et crée le Media. Contourne les limites 2 Go et permet la
 * reprise part par part.
 */
class UploadController extends Controller
{
    /**
     * Taille d'une part : petite, pour qu'une coupure (téléphone en 4G) fasse
     * perdre peu et que la reprise soit rapide ; plus grande pour les très gros
     * fichiers (S3 accepte 10 000 parts). Min S3 = 5 Mo (sauf dernière part).
     */
    public const PART_SIZE = 16 * 1024 * 1024;

    public const LARGE_PART_SIZE = 100 * 1024 * 1024;

    private const LARGE_FILE = 4 * 1024 * 1024 * 1024;

    /** Types MIME autorisés pour l'upload direct. */
    public const ALLOWED_MIMES = [
        'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-matroska', 'video/webm',
        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'application/pdf',
        // Vieux formats vidéo : convertis en MP4 optimisé après l'envoi.
        ...MediaService::LEGACY_VIDEO_MIMES,
    ];

    public function __construct(
        protected S3Service $s3,
        protected MediaService $mediaService,
    ) {}

    /** Plafond configurable (défaut 20 Go). */
    protected function maxBytes(): int
    {
        return (int) config('media.upload_max_bytes');
    }

    /**
     * Démarre l'upload multipart : crée l'upload S3 + la session de suivi.
     */
    public function initiate(Request $request)
    {
        $validated = $request->validate([
            'original_name' => 'required|string|max:255',
            'mime_type'     => 'required|string|in:' . implode(',', self::ALLOWED_MIMES),
            'size'          => 'required|integer|min:1|max:' . $this->maxBytes(),
        ]);

        $type = $this->mediaService->determineMediaType($validated['mime_type']);
        // Extension dérivée du type annoncé (contrôlé ci-dessus), pas du nom.
        $ext = MediaService::extensionForMime($validated['mime_type']);
        $key = $this->s3->generateFilePath($type, $ext);

        try {
            $uploadId = $this->s3->createMultipartUpload($key, $validated['mime_type']);
        } catch (\Throwable $e) {
            Log::error('Upload initiate failed', ['error' => $e->getMessage()]);
            return response()->json(['error' => __('Impossible d\'initier l\'upload.')], 500);
        }

        $partSize = $validated['size'] > self::LARGE_FILE ? self::LARGE_PART_SIZE : self::PART_SIZE;

        $session = UploadSession::create([
            'user_id'       => auth()->id(),
            'upload_id'     => $uploadId,
            's3_key'        => $key,
            'original_name' => $validated['original_name'],
            'mime_type'     => $validated['mime_type'],
            'size'          => $validated['size'],
            'type'          => $type,
            'part_size'     => $partSize,
        ]);

        return response()->json([
            'upload_session_id' => $session->id,
            'part_size'         => $partSize,
            'part_count'        => (int) ceil($validated['size'] / $partSize),
        ], 201);
    }

    /**
     * État d'un upload en cours : parts déjà montées sur S3 (reprise).
     * Renvoie 404 si la session n'existe plus (upload à relancer de zéro).
     */
    public function status(Request $request)
    {
        $validated = $request->validate([
            'upload_session_id' => 'required|uuid',
        ]);

        // Terminé, mais la réponse n'était pas arrivée au téléphone.
        if ($media = $this->alreadyDone($validated['upload_session_id'])) {
            return $this->doneResponse($media)->setStatusCode(200);
        }

        $session = $this->ownedSession($validated['upload_session_id']);

        try {
            $uploaded = $this->s3->listUploadedParts($session->s3_key, $session->upload_id);
        } catch (\Throwable $e) {
            // Upload S3 disparu/expiré : la session locale est caduque.
            $session->delete();
            return response()->json(['error' => __('Upload introuvable, à relancer.')], 410);
        }

        // Envoi commencé avant que la taille soit mémorisée : parts de 100 Mo.
        $partSize = $session->part_size ?? self::LARGE_PART_SIZE;

        return response()->json([
            'upload_session_id' => $session->id,
            'part_size'         => $partSize,
            'part_count'        => (int) ceil($session->size / $partSize),
            'original_name'     => $session->original_name,
            'size'              => $session->size,
            'uploaded_parts'    => $uploaded,
        ]);
    }

    /**
     * URL présignée pour téléverser une part donnée.
     */
    public function partUrl(Request $request)
    {
        $validated = $request->validate([
            'upload_session_id' => 'required|uuid',
            'part_number'       => 'required|integer|min:1|max:10000',
        ]);

        $session = $this->ownedSession($validated['upload_session_id']);

        $url = $this->s3->presignUploadPart($session->s3_key, $session->upload_id, $validated['part_number']);

        return response()->json(['url' => $url]);
    }

    /**
     * Finalise l'upload : assemble les parts et crée le Media.
     */
    public function complete(Request $request)
    {
        $validated = $request->validate([
            'upload_session_id'  => 'required|uuid',
            'parts'              => 'required|array|min:1',
            'parts.*.part_number' => 'required|integer|min:1',
            'parts.*.etag'       => 'required|string',
        ]);

        // Réponse perdue (coupure), puis nouvel essai : même média, pas de doublon.
        return Cache::lock($this->doneKey($validated['upload_session_id']).':lock', 300)->block(120, function () use ($validated) {
            if ($media = $this->alreadyDone($validated['upload_session_id'])) {
                return $this->doneResponse($media);
            }

            return $this->finish($this->ownedSession($validated['upload_session_id']), $validated['parts']);
        });
    }

    /** Assemble les parts sur S3 et crée le Media. */
    private function finish(UploadSession $session, array $uploadedParts): JsonResponse
    {
        $parts = collect($uploadedParts)
            ->sortBy('part_number')
            ->map(fn ($p) => ['PartNumber' => (int) $p['part_number'], 'ETag' => $p['etag']])
            ->values()
            ->all();

        try {
            $this->s3->completeMultipartUpload($session->s3_key, $session->upload_id, $parts);
        } catch (\Throwable $e) {
            Log::error('Upload complete failed', ['session' => $session->id, 'error' => $e->getMessage()]);
            return response()->json(['error' => __('Échec de la finalisation de l\'upload.')], 500);
        }

        $media = $this->mediaService->createFromS3Object(
            userId: $session->user_id,
            key: $session->s3_key,
            originalName: $session->original_name,
            mimeType: $session->mime_type,
            size: $session->size,
            type: $session->type,
        );

        $session->delete();
        Cache::put($this->doneKey($session->id), $media->id, now()->addDay());

        return $this->doneResponse($media);
    }

    private function doneKey(string $sessionId): string
    {
        return 'upload-done:'.auth()->id().':'.$sessionId;
    }

    private function alreadyDone(string $sessionId): ?Media
    {
        $id = Cache::get($this->doneKey($sessionId));

        return $id ? Media::where('user_id', auth()->id())->find($id) : null;
    }

    private function doneResponse(Media $media): JsonResponse
    {
        $media->url = $this->mediaService->fileUrl($media);

        return response()->json([
            'message' => __('Upload terminé'),
            'media'   => $media,
        ], 201);
    }

    /**
     * Annule un upload en cours (libère les parts sur S3).
     */
    public function abort(Request $request)
    {
        $validated = $request->validate([
            'upload_session_id' => 'required|uuid',
        ]);

        $session = $this->ownedSession($validated['upload_session_id']);

        try {
            $this->s3->abortMultipartUpload($session->s3_key, $session->upload_id);
        } catch (\Throwable $e) {
            Log::warning('Upload abort failed', ['session' => $session->id, 'error' => $e->getMessage()]);
        }

        $session->delete();

        return response()->json(['message' => __('Upload annulé')]);
    }

    /**
     * Récupère une session d'upload appartenant à l'utilisateur courant.
     */
    protected function ownedSession(string $id): UploadSession
    {
        return UploadSession::where('id', $id)
            ->where('user_id', auth()->id())
            ->firstOrFail();
    }
}
