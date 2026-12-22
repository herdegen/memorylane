<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Scans TIFF : convertis en JPEG à l'arrivée, comme les photos d'iPhone. */
class TiffUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        Queue::fake();
        $this->user = User::factory()->create();
    }

    /** @param  list<array{0:int,1:int}>  $pages */
    private function tiff(array $pages, string $name = 'scan.tif', ?callable $tweak = null): UploadedFile
    {
        $image = new \Imagick;
        foreach ($pages as [$w, $h]) {
            $image->newImage($w, $h, 'rgb(200,30,30)', 'tiff');
            if ($tweak) $tweak($image);
        }
        $path = tempnam(sys_get_temp_dir(), 'tif');
        $image->writeImages('tiff:'.$path, true);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function send(UploadedFile $file)
    {
        return $this->actingAs($this->user)->postJson('/media', ['file' => $file]);
    }

    /** @return array{0: Media, 1: \Imagick} */
    private function stored(): array
    {
        $media = Media::sole();
        $jpeg = new \Imagick;
        $jpeg->readImageBlob(Storage::disk(config('filesystems.default'))->get($media->file_path));
        $this->assertSame('JPEG', $jpeg->getImageFormat());

        return [$media, $jpeg];
    }

    public function test_un_tiff_devient_un_jpeg(): void
    {
        $this->send($this->tiff([[600, 400]], 'Mamie 1953.TIFF'))->assertCreated();

        [$media] = $this->stored();
        $this->assertSame(['photo', 'image/jpeg', 'Mamie 1953.jpg', 600, 400], [$media->type, $media->mime_type, $media->original_name, $media->width, $media->height]);
        $this->assertStringEndsWith('.jpg', $media->file_path);
        $this->assertSame(hash('sha256', Storage::disk(config('filesystems.default'))->get($media->file_path)), $media->content_hash);
    }

    public function test_seize_bits_transparence_et_quadrichromie(): void
    {
        foreach ([
            fn ($i) => $i->setImageDepth(16),
            fn ($i) => $i->transformImageColorspace(\Imagick::COLORSPACE_CMYK),
        ] as $tweak) {
            Media::query()->forceDelete();
            $this->send($this->tiff([[300, 200]], 'scan.tif', $tweak))->assertCreated();
            [, $jpeg] = $this->stored();
            $this->assertSame(\Imagick::COLORSPACE_SRGB, $jpeg->getImageColorspace());
            $c = $jpeg->getImagePixelColor(10, 10)->getColor();
            $this->assertEqualsWithDelta(200, $c['r'], 6);
            $this->assertEqualsWithDelta(30, $c['g'], 6);
        }

        Media::query()->forceDelete();
        $this->send($this->tiff([[300, 200]], 'scan.tif', fn ($i) => $i->setImageAlpha(0.0)))->assertCreated();
        [, $jpeg] = $this->stored();
        $this->assertGreaterThan(250, $jpeg->getImagePixelColor(10, 10)->getColor()['g'], 'transparent → blanc, pas noir');
    }

    public function test_vignette_jointe_ignoree_mais_plusieurs_pages_refusees(): void
    {
        $this->send($this->tiff([[160, 100], [800, 500]]))->assertCreated();
        $this->assertSame(800, $this->stored()[0]->width);

        $this->send($this->tiff([[800, 500], [800, 500]]))->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'plusieurs pages']);
        $this->assertSame(1, Media::count());
    }

    /** TIFF minimal écrit à la main, avec appareil et dates (général, prise de vue). */
    private function tiffWithExif(string $model, ?string $original): UploadedFile
    {
        [$w, $h] = [40, 30];
        $pixels = str_repeat("\xC8\x1E\x1E", $w * $h);
        $ifd = 8 + strlen($pixels);
        $model = str_pad($model, 19)."\0";
        $date = "2026:12:02 12:30:00\0";
        $extra = $ifd + 2 + 13 * 12 + 4;
        $exif = $extra + 6 + 20 + 20;
        $entries = [[256, 4, 1, $w], [257, 4, 1, $h], [258, 3, 3, $extra], [259, 3, 1, 1], [262, 3, 1, 2], [272, 2, 20, $extra + 6],
            [273, 4, 1, 8], [277, 3, 1, 3], [278, 4, 1, $h], [279, 4, 1, strlen($pixels)], [284, 3, 1, 1], [306, 2, 20, $extra + 26], [34665, 4, 1, $exif]];
        $tiff = "II*\0".pack('V', $ifd).$pixels.pack('v', 13);
        foreach ($entries as $e) $tiff .= pack('vvVV', ...$e);
        $tiff .= pack('V', 0).pack('v3', 8, 8, 8).$model.$date;
        $tiff .= $original
            ? pack('v', 1).pack('vvVV', 36867, 2, 20, $exif + 18).pack('V', 0).$original."\0"
            : pack('v', 1).pack('vvVV', 34855, 3, 1, 100).pack('V', 0);
        $path = tempnam(sys_get_temp_dir(), 'tif');
        file_put_contents($path, $tiff);

        return new UploadedFile($path, 'photo.tif', null, null, true);
    }

    public function test_la_date_de_prise_de_vue_est_reprise_pas_celle_du_scan(): void
    {
        $this->send($this->tiffWithExif('Canon EOS 300D', '2003:07:14 10:20:30'))->assertCreated();
        $media = Media::sole();
        $this->assertSame('2003-07-14 10:20:30', $media->taken_at->format('Y-m-d H:i:s'));

        // Le traitement du JPEG converti (sans EXIF) n'efface rien.
        (new \App\Jobs\ProcessUploadedMedia($media))->handle(app(\App\Services\ExifExtractor::class), app(\App\Services\S3Service::class));
        $this->assertSame('Canon EOS 300D', trim($media->fresh()->metadata->camera_model));
        $this->assertSame('2003-07-14', $media->fresh()->taken_at->format('Y-m-d'));

        // Numérisation : la date du fichier (2026) n'est pas celle de la photo.
        Media::query()->forceDelete();
        $this->send($this->tiffWithExif('Modele inconnu', null))->assertCreated();
        $this->assertNull(Media::sole()->taken_at);
    }

    public function test_un_fichier_brut_d_appareil_photo_est_refuse(): void
    {
        $this->send($this->tiff([[300, 200]], 'DSC_0001.NEF'))->assertUnprocessable()->assertJsonValidationErrors(['file' => 'RAW']);
        $this->assertSame(0, Media::count());
    }
}
