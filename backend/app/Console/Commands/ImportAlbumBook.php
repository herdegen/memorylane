<?php

namespace App\Console\Commands;

use App\Models\Album;
use App\Models\AlbumPage;
use App\Services\S3Service;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Album-livre : importe les pages scannées d'un album fait main dans un album
 * MemoryLane (dans l'ordre des fichiers, la couverture d'abord), avec le PDF
 * d'origine. Les photos collées sont repérées sur chaque page (recherche
 * d'image à petite échelle) et reliées aux photos de l'album qui portent le
 * même numéro de scan (« IMG_0063 - … - page.jpg » ↔ « IMG_0063 - … - photo 2.jpg »).
 * Relancer remplace les pages.
 */
class ImportAlbumBook extends Command
{
    protected $signature = 'album:import-book
        {album : identifiant ou nom exact de l\'album}
        {pages : dossier des pages (absolu, ou relatif à storage/app)}
        {--photos= : dossier des photos extraites (scans), pour repérer les zones}
        {--pdf= : PDF d\'origine, téléchargeable depuis le livre}
        {--dry-run : montrer les pages et les zones sans rien écrire}';

    protected $description = 'Importe les pages d\'un album fait main (album-livre) et repère ses photos';

    /** Largeur de travail pour repérer les photos sur la page. */
    private const MATCH_WIDTH = 240;

    /** Au-delà, la photo n'est pas sur la page (0 = identique). */
    private const MAX_DISSIMILARITY = 0.25;

    public function handle(S3Service $s3): int
    {
        $path = fn (?string $p) => $p === null ? null : (str_starts_with($p, '/') ? $p : storage_path('app/'.$p));
        $arg = (string) $this->argument('album');
        $album = (Str::isUuid($arg) ? Album::find($arg) : null) ?? Album::where('name', $arg)->firstOrFail();
        $files = array_values(array_filter(glob(rtrim($path($this->argument('pages')), '/').'/*') ?: [], fn ($f) => preg_match('/\.(jpe?g|png)$/i', $f)));
        natsort($files);
        $files = array_values($files);
        // La couverture d'abord, où qu'elle soit dans le scan.
        $cover = array_filter($files, fn ($f) => str_contains(basename($f), 'Couverture'));
        $files = array_merge(array_values($cover), array_values(array_diff($files, $cover)));
        $photosDir = $path($this->option('photos'));
        $dry = (bool) $this->option('dry-run');

        $media = $album->media()->get(['media.id', 'media.original_name']);
        $this->info(count($files)." page(s) pour « {$album->name} »".($dry ? ' (simulation)' : ''));

        $pages = [];
        foreach ($files as $i => $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $title = trim(preg_replace(['/^IMG_\d+\s*(-\s*)?/', '/\s*-?\s*page$/i'], '', $name)) ?: null;
            preg_match('/^IMG_(\d+)/', $name, $m);
            // Une page à la fois en mémoire (scans de plusieurs dizaines de Mo).
            $page = new \Imagick($file);
            $W = $page->getImageWidth();
            $H = $page->getImageHeight();

            $hotspots = [];
            if ($m && $photosDir) {
                $k = self::MATCH_WIDTH / $W;
                $small = $page;
                $small->resizeImage(self::MATCH_WIDTH, (int) round($H * $k), \Imagick::FILTER_BOX, 1);
                $small->transformImageColorspace(\Imagick::COLORSPACE_GRAY);
                foreach ($media->filter(fn ($md) => str_starts_with((string) $md->original_name, "IMG_{$m[1]}")) as $md) {
                    $src = rtrim($photosDir, '/').'/'.$md->original_name;
                    if (! is_file($src)) {
                        continue;
                    }
                    $t = new \Imagick($src);
                    $tw = max(4, (int) round($t->getImageWidth() * $k));
                    $th = max(4, (int) round($t->getImageHeight() * $k));
                    if ($tw >= self::MATCH_WIDTH || $th >= $small->getImageHeight()) {
                        continue; // scan pleine page, pas une photo collée
                    }
                    $t->resizeImage($tw, $th, \Imagick::FILTER_BOX, 1);
                    $t->transformImageColorspace(\Imagick::COLORSPACE_GRAY);
                    $offset = [];
                    $sim = 1.0;
                    $small->subImageMatch($t, $offset, $sim);
                    $t->clear();
                    if ($sim > self::MAX_DISSIMILARITY) {
                        $this->warn("    ✗ {$md->original_name} : pas retrouvée sur la page (écart ".round($sim, 2).')');

                        continue;
                    }
                    $hotspots[] = [
                        'media_id' => $md->id,
                        'x' => round($offset['x'] / self::MATCH_WIDTH * 100, 2),
                        'y' => round($offset['y'] / $small->getImageHeight() * 100, 2),
                        'w' => round($tw / self::MATCH_WIDTH * 100, 2),
                        'h' => round($th / $small->getImageHeight() * 100, 2),
                    ];
                }
            }
            $this->line(sprintf('  %2d. %-55s %d zone(s)', $i + 1, $title ?? '(sans titre)', count($hotspots)));
            $page->clear();
            $pages[] = compact('file', 'title', 'W', 'H', 'hotspots');
        }

        if ($dry) {
            return self::SUCCESS;
        }

        $disk = Storage::disk($s3->getDisk());
        foreach ($album->pages()->get() as $old) {
            $disk->delete([$old->image_path, $old->preview_path]);
            $old->delete();
        }
        foreach ($pages as $i => $p) {
            $base = "album-pages/{$album->id}/".Str::uuid();
            $s3->putFile($p['file'], "{$base}.jpg", 'private');
            $preview = new \Imagick($p['file']);
            $preview->thumbnailImage(1400, 0);
            $preview->setImageFormat('jpeg');
            $preview->setImageCompressionQuality(84);
            $tmp = sys_get_temp_dir().'/page-'.uniqid().'.jpg';
            $preview->writeImage($tmp);
            $preview->clear();
            $s3->putFile($tmp, "{$base}_preview.jpg", 'private');
            @unlink($tmp);
            AlbumPage::create([
                'album_id' => $album->id, 'position' => $i + 1, 'title' => $p['title'],
                'image_path' => "{$base}.jpg", 'preview_path' => "{$base}_preview.jpg",
                'width' => $p['W'], 'height' => $p['H'], 'hotspots' => $p['hotspots'],
            ]);
        }
        if ($pdf = $path($this->option('pdf'))) {
            $s3->putFile($pdf, "album-pages/{$album->id}/album.pdf", 'private');
            $album->forceFill(['book_pdf_path' => "album-pages/{$album->id}/album.pdf"])->save();
        }
        $this->info(count($pages).' page(s) importée(s).');

        return self::SUCCESS;
    }
}
