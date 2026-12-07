<?php

namespace App\Jobs;

use App\Jobs\Concerns\DownloadsMediaToTemp;
use App\Models\Media;
use App\Models\MediaConversion;
use App\Services\PerceptualHashService;
use App\Services\S3Service;
use App\Services\VideoMetadataService;
use FFMpeg\Coordinate\TimeCode;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;

class GenerateMediaConversions implements ShouldQueue
{
    /** Fichiers des miniatures remplacées pendant ce passage (effacés à la fin). */
    protected array $replacedPaths = [];

    use DownloadsMediaToTemp, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 600;

    /**
     * Conversion configurations for images.
     */
    protected array $imageConversions = [
        'thumbnail' => ['width' => 150, 'height' => 150, 'fit' => 'cover'],
        'small' => ['width' => 400, 'height' => 400, 'fit' => 'contain'],
        'medium' => ['width' => 800, 'height' => 800, 'fit' => 'contain'],
        'large' => ['width' => 1600, 'height' => 1600, 'fit' => 'contain'],
    ];

    /**
     * Conversion configurations for video thumbnails (frame extraction sizes).
     */
    protected array $videoConversions = [
        'thumbnail' => ['width' => 300, 'height' => 300, 'fit' => 'cover'],
        'small' => ['width' => 600, 'height' => 600, 'fit' => 'contain'],
        'medium' => ['width' => 1200, 'height' => 1200, 'fit' => 'contain'],
    ];

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Media $media,
        public bool $analyzeFaces = true,
    ) {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(S3Service $s3Service): void
    {
        try {
            Log::info('GenerateMediaConversions: Starting conversion generation', [
                'media_id' => $this->media->id,
                'type' => $this->media->type,
                'file_path' => $this->media->file_path,
            ]);

            // Generate conversions based on media type
            if ($this->media->type === 'photo') {
                $this->generateImageConversions($s3Service);
            } elseif ($this->media->type === 'video') {
                $this->generateVideoConversions($s3Service);
            } elseif ($this->media->type === 'document' && $this->media->mime_type === 'application/pdf') {
                $this->generatePdfConversions($s3Service);
            }

            // Anciennes versions des miniatures refaites : plus référencées.
            foreach (array_unique($this->replacedPaths) as $path) {
                if (! MediaConversion::where('file_path', $path)->exists()) {
                    $s3Service->delete($path);
                }
            }
            $this->replacedPaths = [];

            Log::info('GenerateMediaConversions: Conversion generation completed', [
                'media_id' => $this->media->id,
                'conversions_count' => $this->media->conversions()->count(),
            ]);

            // Visages : analysés côté serveur une fois les conversions prêtes.
            if ($this->analyzeFaces && \App\Services\Vision\FaceEngine::enabled()) {
                AnalyzeFaces::dispatch($this->media);
            }
            // Texte : une lettre tapée, un journal… rangés dans « Documents ».
            if ($this->media->type === 'photo' && \App\Services\DocumentReader::available()) {
                ReadDocumentText::dispatch($this->media);
            }
        } catch (\Exception $e) {
            Log::error('GenerateMediaConversions: Conversion generation failed', [
                'media_id' => $this->media->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /** Pages d'un PDF converties au plus (au-delà : téléchargement seulement). */
    public const PDF_MAX_PAGES = 300;

    /**
     * PDF : la première page donne les miniatures (vignette, aperçu), et
     * chaque page devient une image lisible (conversions « page-001 »…),
     * feuilletée sur la page du document et utilisable dans la frise.
     */
    protected function generatePdfConversions(S3Service $s3Service): void
    {
        $pdftoppm = config('memorylane.documents.pdftoppm', '/usr/bin/pdftoppm');
        if (! is_executable($pdftoppm)) {
            Log::warning('GenerateMediaConversions : pdftoppm introuvable, PDF sans aperçu', ['media_id' => $this->media->id]);

            return;
        }
        $pdf = $this->downloadFileToTemp($s3Service);
        if (! $pdf) {
            return;
        }
        $dir = sys_get_temp_dir().'/pdf_'.uniqid();
        @mkdir($dir);

        try {
            $result = \Illuminate\Support\Facades\Process::timeout(900)->run([
                $pdftoppm, '-jpeg', '-jpegopt', 'quality=82', '-r', '150', '-scale-to', '2000',
                '-l', (string) self::PDF_MAX_PAGES, $pdf, "{$dir}/page",
            ]);
            $pages = glob("{$dir}/page-*.jpg") ?: [];
            sort($pages, SORT_NATURAL);
            if (! $result->successful() || $pages === []) {
                Log::warning('GenerateMediaConversions : PDF illisible', ['media_id' => $this->media->id, 'error' => mb_substr($result->errorOutput(), 0, 300)]);

                return;
            }

            // Miniatures : depuis la première page.
            $this->generateImageConversions($s3Service, $pages[0]);

            // Pages lisibles.
            foreach ($pages as $i => $page) {
                $name = sprintf('page-%03d', $i + 1);
                self::trimMargins($page);
                [$width, $height] = getimagesize($page) ?: [null, null];
                $path = $this->uploadConversionToS3($s3Service, $page, $name);
                MediaConversion::updateOrCreate(
                    ['media_id' => $this->media->id, 'conversion_name' => $name],
                    ['file_path' => $path, 'width' => $width, 'height' => $height, 'size' => filesize($page), 'mime_type' => 'image/jpeg'],
                );
            }
            // Pages en trop d'une version précédente (PDF remplacé, plus court).
            foreach ($this->media->conversions()->where('conversion_name', 'like', 'page-%')->get() as $old) {
                if ((int) substr($old->conversion_name, 5) > count($pages)) {
                    $this->replacedPaths[] = $old->file_path;
                    $old->delete();
                }
            }
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
            @unlink($pdf);
        }
    }

    /**
     * Page scannée : retire les grandes marges blanches autour de la zone
     * imprimée (la liseuse montre la page à côté du texte, chaque pixel
     * compte). On mesure l'encre ligne par ligne sur une version réduite et on
     * garde le plus gros bloc d'encre : une mention isolée (« Scanné avec
     * CamScanner »), une tache ou un bord sombre ne comptent pas. Petite marge
     * gardée ; sans effet si la page est déjà pleine.
     */
    public static function trimMargins(string $path): void
    {
        if (! class_exists(\Imagick::class)) {
            return;
        }
        try {
            $img = new \Imagick($path);
            $w = $img->getImageWidth();
            $h = $img->getImageHeight();
            $probe = clone $img;
            $sw = min(400, $w);
            $sh = max(1, (int) round($h * $sw / $w));
            $probe->resizeImage($sw, $sh, \Imagick::FILTER_BOX, 1);
            $probe->setImageColorspace(\Imagick::COLORSPACE_GRAY);
            $px = $probe->exportImagePixels(0, 0, $sw, $sh, 'I', \Imagick::PIXEL_CHAR);
            $probe->clear();

            $ink = fn (int $v) => $v < 150;
            $rows = array_fill(0, $sh, 0);
            for ($y = 0; $y < $sh; $y++) {
                for ($x = 0; $x < $sw; $x++) {
                    $rows[$y] += $ink($px[$y * $sw + $x]) ? 1 : 0;
                }
            }
            [$y0, $y1] = self::mainBand($rows, 0.02 * $sw, (int) ceil(0.04 * $sh));
            if ($y0 === null) {
                $img->clear();

                return;
            }
            $cols = array_fill(0, $sw, 0);
            for ($y = $y0; $y <= $y1; $y++) {
                for ($x = 0; $x < $sw; $x++) {
                    $cols[$x] += $ink($px[$y * $sw + $x]) ? 1 : 0;
                }
            }
            [$x0, $x1] = self::mainBand($cols, 0.02 * ($y1 - $y0 + 1), (int) ceil(0.04 * $sw));
            if ($x0 === null) {
                $img->clear();

                return;
            }

            $k = $w / $sw;
            $pad = (int) round(0.015 * max($w, $h));
            $cx = max(0, (int) floor($x0 * $k) - $pad);
            $cy = max(0, (int) floor($y0 * $k) - $pad);
            $cw = min($w, (int) ceil(($x1 + 1) * $k) + $pad) - $cx;
            $ch = min($h, (int) ceil(($y1 + 1) * $k) + $pad) - $cy;
            // Rien à gagner, ou rognage suspect (page presque vide).
            if ($cw * $ch > 0.92 * $w * $h || $cw < 0.3 * $w || $ch < 0.3 * $h) {
                $img->clear();

                return;
            }
            $img->cropImage($cw, $ch, $cx, $cy);
            $img->setImagePage(0, 0, 0, 0);
            $img->setImageCompressionQuality(82);
            $img->writeImage($path);
            $img->clear();
        } catch (\Throwable $e) {
            Log::info('GenerateMediaConversions : page non rognée', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Le plus gros bloc de lignes (ou colonnes) encrées : on regroupe celles
     * qui dépassent $min en tolérant des trous de $gap, et on garde le groupe
     * qui a le plus d'encre. [début, fin] ou [null, null].
     */
    private static function mainBand(array $counts, float $min, int $gap): array
    {
        $best = [null, null, 0];
        $start = null;
        $last = null;
        $sum = 0;
        foreach ($counts as $i => $c) {
            if ($c <= $min) {
                continue;
            }
            if ($start !== null && $i - $last > $gap) {
                if ($sum > $best[2]) {
                    $best = [$start, $last, $sum];
                }
                $start = null;
                $sum = 0;
            }
            $start ??= $i;
            $last = $i;
            $sum += $c;
        }
        if ($start !== null && $sum > $best[2]) {
            $best = [$start, $last, $sum];
        }

        return [$best[0], $best[1]];
    }

    /**
     * Generate image conversions (thumbnails, optimized versions).
     */
    protected function generateImageConversions(S3Service $s3Service, ?string $sourcePath = null): void
    {
        try {
            // Download original file from S3 (ou image déjà prête : 1re page d'un PDF)
            $tempOriginalPath = $sourcePath ?? $this->downloadFileToTemp($s3Service);
            if (! $tempOriginalPath) {
                Log::warning('GenerateMediaConversions: Failed to download image from S3', [
                    'media_id' => $this->media->id,
                ]);

                return;
            }

            // Décodage UNIQUE de l'original, réduit d'emblée à la plus grande
            // taille utile ; chaque conversion part ensuite de cette copie
            // légère. Imagick : la mémoire de l'image est hors memory_limit PHP
            // (bornée par la policy ImageMagick). Avant : 4 décodages GD pleine
            // taille + rotation EXIF → mémoire PHP épuisée dès ~40 Mpx.
            $manager = new ImageManager(new Driver);
            $max = max(array_merge(array_column($this->imageConversions, 'width'), array_column($this->imageConversions, 'height')));
            $base = $manager->decode($tempOriginalPath)->scaleDown(width: $max, height: $max);

            foreach ($this->imageConversions as $conversionName => $config) {
                try {
                    $image = clone $base;

                    // Apply conversion based on fit type
                    if ($config['fit'] === 'cover') {
                        // Cover: resize and crop to exact dimensions
                        $image->cover($config['width'], $config['height']);
                    } else {
                        // Contain: resize maintaining aspect ratio
                        $image->scale(
                            width: $config['width'],
                            height: $config['height']
                        );
                    }

                    // Save to temporary file
                    $tempConversionPath = sys_get_temp_dir().'/conversion_'.uniqid().'.jpg';
                    // v4 : toJpeg(quality:)->save() → save() encode selon l'extension (.jpg) avec les options
                    $image->save($tempConversionPath, quality: 85);

                    // Upload to S3
                    $conversionFilePath = $this->uploadConversionToS3(
                        $s3Service,
                        $tempConversionPath,
                        $conversionName
                    );

                    // Get dimensions and file size
                    $width = $image->width();
                    $height = $image->height();
                    $size = filesize($tempConversionPath);

                    // Save conversion record to database
                    MediaConversion::updateOrCreate(
                        [
                            'media_id' => $this->media->id,
                            'conversion_name' => $conversionName,
                        ],
                        [
                            'file_path' => $conversionFilePath,
                            'width' => $width,
                            'height' => $height,
                            'size' => $size,
                            'mime_type' => 'image/jpeg',
                        ]
                    );

                    // Empreinte perceptuelle (dHash) pour la détection de
                    // quasi-doublons (#42). On la calcule sur la conversion
                    // « small » (400px, ratio conservé) et NON sur l'original :
                    // le dHash réduit de toute façon en 9×8, mais décoder
                    // l'original plein format (+ auto-rotation EXIF) épuise la
                    // mémoire sur les grandes photos. Mise à jour CIBLÉE de la
                    // colonne (n'écrase pas les champs EXIF posés en parallèle).
                    if ($conversionName === 'small') {
                        $this->storePerceptualHash($tempConversionPath);
                    }

                    // Clean up temporary conversion file
                    @unlink($tempConversionPath);

                    Log::info('GenerateMediaConversions: Image conversion generated', [
                        'media_id' => $this->media->id,
                        'conversion_name' => $conversionName,
                        'width' => $width,
                        'height' => $height,
                    ]);
                } catch (\Exception $e) {
                    Log::error('GenerateMediaConversions: Failed to generate image conversion', [
                        'media_id' => $this->media->id,
                        'conversion_name' => $conversionName,
                        'error' => $e->getMessage(),
                    ]);
                    // Continue with next conversion
                }
            }

            // Clean up temporary original file (l'image fournie reste à l'appelant)
            if ($sourcePath === null) {
                @unlink($tempOriginalPath);
            }
        } catch (\Exception $e) {
            Log::error('GenerateMediaConversions: Image conversion process failed', [
                'media_id' => $this->media->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Generate video conversions: extract a representative frame and resize to multiple sizes.
     */
    protected function generateVideoConversions(S3Service $s3Service): void
    {
        try {
            // Download original file from S3
            $tempOriginalPath = $this->downloadFileToTemp($s3Service);
            if (! $tempOriginalPath) {
                Log::warning('GenerateMediaConversions: Failed to download video from S3', [
                    'media_id' => $this->media->id,
                ]);

                return;
            }

            $ffmpeg = \App\Services\FfmpegFactory::ffmpeg(3600);

            // Extraction des métadonnées techniques sur le fichier déjà téléchargé
            // (évite un second téléchargement S3 par un job séparé). Non bloquant :
            // les conversions restent générées même si ffprobe échoue.
            $videoMetadataService = app(VideoMetadataService::class);

            try {
                $videoMetadataService->extractFromFile($this->media, $tempOriginalPath);
            } catch (\Exception $e) {
                Log::warning('GenerateMediaConversions: Video metadata extraction failed', [
                    'media_id' => $this->media->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Transcodage web si le format source n'est pas lisible nativement
            if ($videoMetadataService->needsWebVersion($this->media)) {
                $this->media->markConverting(true);
                TranscodeVideoForWeb::dispatch($this->media);
            }

            // Image choisie par l'utilisateur (thumbnail_at), sinon à 10 % de
            // la durée (plus représentative que la 1re seconde).
            $durationSeconds = (float) ($this->media->duration ?? 0);
            $targetSecond = $this->media->thumbnail_at !== null
                ? (float) $this->media->thumbnail_at
                : ($durationSeconds >= 1 ? max(1, (int) round($durationSeconds * 0.1)) : 0);

            $video = $ffmpeg->open($tempOriginalPath);
            $manager = new ImageManager(new Driver);

            // Extract the source frame once, then resize into each conversion
            $rawFramePath = sys_get_temp_dir().'/video_frame_'.uniqid().'.jpg';

            try {
                $frame = $video->frame(TimeCode::fromSeconds($targetSecond));
                $frame->save($rawFramePath);
            } catch (\Exception $e) {
                try {
                    // Fallback to the first frame (very short or partially corrupt video)
                    $frame = $video->frame(TimeCode::fromSeconds(0));
                    $frame->save($rawFramePath);
                } catch (\Exception $fallbackException) {
                    // Pas de frame extractible : on continue sans conversions plutôt
                    // que de faire échouer le job (comportement d'origine)
                    Log::error('GenerateMediaConversions: Failed to extract video frame', [
                        'media_id' => $this->media->id,
                        'error' => $fallbackException->getMessage(),
                    ]);
                    @unlink($tempOriginalPath);

                    return;
                }
            }

            foreach ($this->videoConversions as $conversionName => $config) {
                try {
                    $tempConversionPath = sys_get_temp_dir().'/video_conv_'.uniqid().'.jpg';
                    $image = $manager->decode($rawFramePath);

                    if ($config['fit'] === 'cover') {
                        $image->cover($config['width'], $config['height']);
                    } else {
                        $image->scale(width: $config['width'], height: $config['height']);
                    }

                    $image->save($tempConversionPath, quality: 85);

                    $conversionFilePath = $this->uploadConversionToS3(
                        $s3Service,
                        $tempConversionPath,
                        $conversionName
                    );

                    MediaConversion::updateOrCreate(
                        [
                            'media_id' => $this->media->id,
                            'conversion_name' => $conversionName,
                        ],
                        [
                            'file_path' => $conversionFilePath,
                            'width' => $image->width(),
                            'height' => $image->height(),
                            'size' => filesize($tempConversionPath),
                            'mime_type' => 'image/jpeg',
                        ]
                    );

                    @unlink($tempConversionPath);

                    Log::info('GenerateMediaConversions: Video conversion generated', [
                        'media_id' => $this->media->id,
                        'conversion_name' => $conversionName,
                    ]);
                } catch (\Exception $e) {
                    Log::error('GenerateMediaConversions: Failed to generate video conversion', [
                        'media_id' => $this->media->id,
                        'conversion_name' => $conversionName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            @unlink($rawFramePath);
            @unlink($tempOriginalPath);
        } catch (\Exception $e) {
            Log::error('GenerateMediaConversions: Video conversion process failed', [
                'media_id' => $this->media->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Calcule et enregistre l'empreinte perceptuelle depuis un fichier local
     * (une petite conversion). Non bloquant : un échec ne doit pas faire échouer
     * la génération des conversions.
     */
    protected function storePerceptualHash(string $localPath): void
    {
        try {
            $phash = app(PerceptualHashService::class)->fromFile($localPath);
            if ($phash) {
                Media::whereKey($this->media->id)->update(['perceptual_hash' => $phash]);
            }
        } catch (\Throwable $e) {
            Log::warning('GenerateMediaConversions: perceptual hash failed', [
                'media_id' => $this->media->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Upload a conversion file to S3.
     *
     * @return string The S3 file path
     */
    protected function uploadConversionToS3(S3Service $s3Service, string $localPath, string $conversionName): string
    {
        // Generate file path for conversion
        $extension = pathinfo($localPath, PATHINFO_EXTENSION);
        $directory = dirname($this->media->file_path);
        $filename = pathinfo($this->media->file_path, PATHINFO_FILENAME);
        $conversionPath = "{$directory}/{$filename}_{$conversionName}.{$extension}";

        // Miniature refaite (nouvelle image de vidéo, rotation…) : nouveau nom,
        // donc nouvelle adresse — sinon le navigateur garde l'ancienne image
        // en cache (l'adresse signée reste la même pendant une heure).
        // L'ancien fichier est effacé une fois la nouvelle version enregistrée.
        $previous = MediaConversion::where('media_id', $this->media->id)
            ->where('conversion_name', $conversionName)->value('file_path');
        if ($previous !== null) {
            $conversionPath = "{$directory}/{$filename}_{$conversionName}-".base_convert((string) (int) (microtime(true) * 1000), 10, 36).".{$extension}";
            $this->replacedPaths[] = $previous;
        }

        // Determine visibility based on disk
        $visibility = in_array($s3Service->getDisk(), ['local', 'public']) ? 'public' : 'private';

        // Upload to S3
        $s3Service->putFile($localPath, $conversionPath, $visibility);

        return $conversionPath;
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('GenerateMediaConversions: Job failed permanently', [
            'media_id' => $this->media->id,
            'error' => $exception->getMessage(),
        ]);
    }
}
