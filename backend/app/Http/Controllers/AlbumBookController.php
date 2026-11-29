<?php

namespace App\Http\Controllers;

use App\Models\Album;
use App\Models\AlbumPage;
use App\Models\Media;
use App\Services\MediaService;
use App\Services\S3Service;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Album-livre : feuilleter les pages scannées d'un album fait main. Chaque
 * photo collée est une zone cliquable qui ouvre la photo de l'album.
 */
class AlbumBookController extends Controller
{
    public function __construct(private MediaService $media, private S3Service $s3) {}

    public function show(Album $album)
    {
        Gate::authorize('view', $album);
        $pages = $album->pages()->get();
        abort_if($pages->isEmpty(), 404);

        // Photos des zones, que le visiteur peut voir (visionneuse).
        $ids = $pages->flatMap(fn (AlbumPage $p) => collect($p->hotspots ?? [])->pluck('media_id'))->unique()->values();
        $media = Media::accessibleBy(auth()->user())->whereIn('media.id', $ids)->with('conversions')->get();
        $this->media->hydrateSignedUrls($media);
        $visible = $media->pluck('id')->flip();

        return Inertia::render('Albums/Book', [
            'album' => ['id' => $album->id, 'name' => $album->name, 'description' => $album->description],
            'pages' => $pages->map(fn (AlbumPage $p) => [
                'id' => $p->id,
                'position' => $p->position,
                'title' => $p->title,
                'caption' => $p->caption,
                'width' => $p->width,
                'height' => $p->height,
                'image' => route('albums.book.page', [$album, $p, 'preview']),
                'full' => route('albums.book.page', [$album, $p, 'full']),
                'hotspots' => collect($p->hotspots ?? [])->filter(fn ($h) => isset($visible[$h['media_id']]))->values(),
            ])->values(),
            'media' => $media->values(),
            'pdfUrl' => $album->book_pdf_path ? route('albums.book.pdf', $album) : null,
        ]);
    }

    /** Image d'une page (aperçu ou scan entier), pour qui voit l'album. */
    public function image(Album $album, AlbumPage $page, string $size)
    {
        Gate::authorize('view', $album);
        abort_unless($page->album_id === $album->id, 404);
        [$url, $remaining] = $this->s3->getStableTemporaryUrl($size === 'full' ? $page->image_path : $page->preview_path);

        return redirect()->away($url)->header('Cache-Control', 'private, max-age='.max(60, $remaining - 300));
    }

    public function pdf(Album $album)
    {
        Gate::authorize('view', $album);
        abort_unless($album->book_pdf_path, 404);
        [$url] = $this->s3->getStableTemporaryUrl($album->book_pdf_path);

        return redirect()->away($url);
    }
}
