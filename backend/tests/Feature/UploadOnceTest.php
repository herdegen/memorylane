<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Photo renvoyée par le téléphone après une coupure : pas de doublon. */
class UploadOnceTest extends TestCase
{
    use RefreshDatabase;

    private function send(array $extra = [])
    {
        return $this->postJson('/media', ['file' => UploadedFile::fake()->image('plage.jpg', 60, 40), ...$extra]);
    }

    public function test_the_same_upload_key_gives_the_same_photo_for_its_owner_only(): void
    {
        Storage::fake('local');
        Queue::fake();
        $key = str_repeat('a1', 16);

        $this->actingAs(User::factory()->create());
        $first = $this->send(['upload_key' => $key])->assertStatus(201)->json('media.id');
        $this->send(['upload_key' => $key])->assertStatus(201)->assertJsonPath('media.id', $first);
        $this->assertSame(1, Media::count());

        // Autre clé, ou aucune : une autre photo.
        $this->send(['upload_key' => str_repeat('b2', 16)])->assertStatus(201);
        $this->send()->assertStatus(201);
        $this->assertSame(3, Media::count());

        // La clé d'un autre membre ne donne pas accès à sa photo.
        $this->actingAs(User::factory()->create());
        $this->assertNotSame($first, $this->send(['upload_key' => $key])->assertStatus(201)->json('media.id'));
    }

    public function test_a_malformed_key_is_refused(): void
    {
        $this->actingAs(User::factory()->create());
        $this->send(['upload_key' => 'trop-court'])->assertStatus(422);
    }
}
