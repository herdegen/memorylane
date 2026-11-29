<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\AlbumPage;
use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Album-livre : pages scannées à feuilleter, photos collées cliquables. */
class AlbumBookTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(config('filesystems.default'));
        $this->me = User::factory()->create();
    }

    public function test_feuilleter_les_pages_et_ouvrir_les_photos(): void
    {
        $album = Album::factory()->create(['user_id' => $this->me->id]);
        $photo = Media::factory()->photo()->create(['user_id' => $this->me->id, 'title' => 'Sainte-Odile']);
        $album->media()->attach($photo->id);
        $hidden = Media::factory()->photo()->create(); // pas visible du visiteur
        AlbumPage::create(['album_id' => $album->id, 'position' => 1, 'title' => 'Couverture', 'image_path' => 'p/1.jpg', 'preview_path' => 'p/1_preview.jpg', 'width' => 1000, 'height' => 1300]);
        $page = AlbumPage::create(['album_id' => $album->id, 'position' => 2, 'title' => 'Sainte-Odile', 'image_path' => 'p/2.jpg', 'preview_path' => 'p/2_preview.jpg', 'width' => 1000, 'height' => 1300,
            'hotspots' => [['media_id' => $photo->id, 'x' => 10, 'y' => 20, 'w' => 30, 'h' => 25], ['media_id' => $hidden->id, 'x' => 50, 'y' => 50, 'w' => 20, 'h' => 20]]]);

        $this->actingAs($this->me)->get("/albums/{$album->id}")->assertInertia(fn ($p) => $p->where('bookPages', 2));
        $this->actingAs($this->me)->get("/albums/{$album->id}/livre")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Albums/Book', false)
                ->has('pages', 2)
                ->where('pages.1.title', 'Sainte-Odile')
                ->where('pages.1.hotspots', [['media_id' => $photo->id, 'x' => 10, 'y' => 20, 'w' => 30, 'h' => 25]])
                ->has('media', 1)
                ->where('pdfUrl', null));

        $this->actingAs($this->me)->get("/albums/{$album->id}/livre/pages/{$page->id}/preview")->assertRedirect();
        $this->actingAs($this->me)->get("/albums/{$album->id}/livre/pages/{$page->id}/full")->assertRedirect();
        // Une page d'un autre album, un étranger, un album sans livre.
        $other = Album::factory()->create(['user_id' => $this->me->id]);
        $this->actingAs($this->me)->get("/albums/{$other->id}/livre/pages/{$page->id}/preview")->assertNotFound();
        $this->actingAs($this->me)->get("/albums/{$other->id}/livre")->assertNotFound();
        $this->actingAs(User::factory()->create())->get("/albums/{$album->id}/livre")->assertForbidden();
    }

    public function test_import_des_pages_et_reperage_des_photos(): void
    {
        $dir = storage_path('framework/testing/livre-'.uniqid());
        File::makeDirectory("$dir/pages", 0775, true);
        File::makeDirectory("$dir/photos", 0775, true);
        // Une photo à motifs, collée sur une page crème à (300, 400).
        $photo = new \Imagick;
        $photo->newImage(400, 300, new \ImagickPixel('#ffffff'));
        $draw = new \ImagickDraw;
        foreach (range(0, 5) as $i) {
            $draw->setFillColor(new \ImagickPixel($i % 2 ? '#111111' : '#888888'));
            $draw->rectangle($i * 60, $i * 40, $i * 60 + 90, $i * 40 + 70);
        }
        $photo->drawImage($draw);
        $photo->setImageFormat('jpeg');
        $photo->writeImage("$dir/photos/IMG_0063 - Sainte-Odile - photo 1.jpg");
        $page = new \Imagick;
        $page->newImage(1000, 1300, new \ImagickPixel('#e8dcc4'));
        $page->compositeImage($photo, \Imagick::COMPOSITE_OVER, 300, 400);
        $page->setImageFormat('jpeg');
        $page->writeImage("$dir/pages/IMG_0063 - Sainte-Odile - page.jpg");
        $cover = clone $page;
        $cover->writeImage("$dir/pages/IMG_0074 - Couverture de l'album - page.jpg");

        $album = Album::factory()->create(['user_id' => $this->me->id, 'name' => 'Album de René Maurice']);
        $media = Media::factory()->photo()->create(['user_id' => $this->me->id, 'original_name' => 'IMG_0063 - Sainte-Odile - photo 1.jpg']);
        $album->media()->attach($media->id);

        $this->artisan('album:import-book', ['album' => 'Album de René Maurice', 'pages' => "$dir/pages", '--photos' => "$dir/photos"])->assertSuccessful();

        $pages = $album->pages()->get();
        $this->assertSame(['Couverture de l\'album', 'Sainte-Odile'], $pages->pluck('title')->all(), 'la couverture d’abord');
        $spot = $pages[1]->hotspots[0];
        $this->assertSame($media->id, $spot['media_id']);
        $this->assertEqualsWithDelta(30, $spot['x'], 1.5);
        $this->assertEqualsWithDelta(400 / 1300 * 100, $spot['y'], 1.5);
        $this->assertEqualsWithDelta(40, $spot['w'], 1.5);
        Storage::disk(config('filesystems.default'))->assertExists($pages[1]->preview_path);
        File::deleteDirectory($dir);
    }
}
