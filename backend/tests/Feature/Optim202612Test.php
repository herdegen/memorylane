<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\DetectedFace;
use App\Models\Media;
use App\Models\MediaConversion;
use App\Models\Person;
use App\Models\User;
use App\Services\DocumentReader;
use App\Services\Vision\FaceMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Passe d'optimisation de décembre 2026 : pages allégées, cache des visages
 * borné, photo illisible par Tesseract lue via sa grande version.
 */
class Optim202612Test extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Media $photo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        $this->user = User::factory()->create();
        $this->photo = Media::factory()->create([
            'user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg',
            'file_path' => 'media/original.jpg', 'content_hash' => str_repeat('a', 64),
        ]);
        MediaConversion::create([
            'media_id' => $this->photo->id, 'conversion_name' => 'large', 'file_path' => 'media/large.jpg',
            'width' => 1600, 'height' => 1200, 'size' => 1000, 'mime_type' => 'image/jpeg',
        ]);
    }

    private function assertLight(array $media): void
    {
        foreach (['file_path', 'content_hash', 'perceptual_hash', 'similar_group_id'] as $field) {
            $this->assertArrayNotHasKey($field, $media);
        }
        $this->assertEqualsCanonicalizing(['conversion_name', 'url', 'width', 'height'], array_keys($media['conversions'][0]));
    }

    public function test_un_album_n_envoie_ni_chemin_de_stockage_ni_empreinte(): void
    {
        $album = Album::factory()->create(['user_id' => $this->user->id, 'share_token' => 'jeton-optim']);
        $album->media()->attach($this->photo->id);

        $this->assertLight($this->actingAs($this->user)->getJson("/albums/{$album->id}")->assertOk()->json('media.0'));

        auth()->logout();
        $this->get('/albums/shared/jeton-optim')->assertOk()
            ->assertInertia(fn ($page) => $this->assertLight($page->toArray()['props']['album']['media'][0]));
    }

    public function test_une_seule_entree_de_cache_par_proprietaire_pour_les_visages(): void
    {
        config(['memorylane.faces.engine' => 'insightface']);
        $vector = array_fill(0, 512, 0.0);
        $vector[3] = 0.6;
        $vector[7] = -0.8;
        $person = Person::factory()->create(['user_id' => $this->user->id]);
        $face = DetectedFace::create([
            'media_id' => $this->photo->id, 'person_id' => $person->id, 'status' => 'matched',
            'bounding_box' => ['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10],
            'embedding_v2' => $vector, 'engine' => 'insightface', 'provider' => 'insightface',
        ]);
        $matcher = app(FaceMatcher::class);
        $key = "face-refs3:insightface:{$this->user->id}";

        [$ref] = $matcher->referencesFor($this->user->id);
        $this->assertSame([$face->id, $person->id, $this->photo->id], [$ref[0], $ref[1], $ref[3]]);
        $this->assertEqualsWithDelta($vector, $ref[2], 1e-6);
        $first = Cache::get($key)['version'];

        // Identification retirée : la même clé est remplacée, avec sa nouvelle version.
        $face->update(['person_id' => null, 'status' => 'unmatched']);
        $this->assertSame([], $matcher->referencesFor($this->user->id));
        $this->assertGreaterThan($first, Cache::get($key)['version']);
    }

    public function test_original_illisible_par_tesseract_la_grande_version_est_lue(): void
    {
        $disk = Storage::disk(config('filesystems.default'));
        $disk->put('media/original.jpg', 'abîmé');
        $disk->put('media/large.jpg', 'lisible');
        $tsv = "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n5\t1\t1\t1\t1\t1\t0\t0\t10\t10\t96\tBonjour";
        $read = [];
        Process::fake(function ($process) use (&$read, $tsv) {
            $read[] = $bytes = file_get_contents($process->command[1]);

            return $bytes === 'lisible' ? Process::result($tsv) : Process::result(errorOutput: 'pix not read', exitCode: 1);
        });

        $this->assertSame(['words' => 1, 'text' => 'Bonjour'], app(DocumentReader::class)->read($this->photo));
        $this->assertSame(['abîmé', 'lisible'], $read);
    }
}
