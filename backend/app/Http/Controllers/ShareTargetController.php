<?php

namespace App\Http\Controllers;

use App\Services\MediaService;
use Illuminate\Http\Request;

/**
 * Cible du Web Share Target : reçoit les fichiers envoyés via
 * « Partager → MemoryLane » depuis la galerie du téléphone (PWA installée).
 */
class ShareTargetController extends Controller
{
    public function __construct(
        protected MediaService $mediaService
    ) {}

    public function store(Request $request)
    {
        // Exempté de CSRF (le formulaire vient du téléphone, pas de la page) :
        // on refuse au moins les envois déclenchés par un site tiers.
        abort_if($request->header('Sec-Fetch-Site') === 'cross-site', 403);

        $request->validate([
            'media'   => ['required', 'array', 'min:1'],
            'media.*' => ['file', 'mimetypes:image/jpeg,image/png,image/gif,image/webp,image/heic,image/heif,image/tiff,video/mp4,video/quicktime,video/x-msvideo,video/x-matroska,video/webm', 'max:512000'],
        ], [
            'media.required' => __('Aucun fichier reçu.'),
            'media.*.mimetypes' => __('Seules les photos et vidéos sont acceptées.'),
        ]);

        $userId = auth()->id();
        $count = 0;

        foreach ($request->file('media') as $file) {
            $this->mediaService->uploadMedia($file, $userId);
            $count++;
        }

        return redirect()->route('media.index')->with(
            'success',
            $count === 1
                ? __('Votre photo est arrivée dans la galerie.')
                : __('Vos :count médias sont arrivés dans la galerie.', ['count' => $count])
        );
    }
}
