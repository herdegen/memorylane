<?php

namespace Tests\Feature;

use App\Jobs\GenerateMediaConversions;
use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\MediaConversion;
use App\Models\Person;
use App\Models\User;
use App\Services\S3Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Documents dans la frise : un PDF lu en pages (miniature + pages), proposé
 * dans le sélecteur des moments ; photos et documents des cartes Naissance
 * et Décès ; « Ajouter à un moment » depuis la page d'un média.
 */
class DocumentsInMomentsTest extends TestCase
{
    use RefreshDatabase;

    private function documentWithPreview(User $owner): Media
    {
        $doc = Media::factory()->create(['user_id' => $owner->id, 'type' => 'document', 'mime_type' => 'application/pdf', 'original_name' => 'chronique.pdf']);
        MediaConversion::create(['media_id' => $doc->id, 'conversion_name' => 'medium', 'file_path' => 'media/chronique_medium.jpg', 'width' => 600, 'height' => 800, 'size' => 1, 'mime_type' => 'image/jpeg']);

        return $doc;
    }

    public function test_un_pdf_est_lu_en_pages_avec_sa_miniature(): void
    {
        $disk = config('filesystems.default');
        Storage::fake($disk);
        Storage::disk($disk)->put('media/docs/chronique.pdf', '%PDF-1.4 factice');

        // Faux pdftoppm : deux pages JPEG (l'image de test n'a pas poppler).
        $img = new \Imagick();
        $img->newImage(1200, 1700, new \ImagickPixel('#f4efe2'));
        $img->setImageFormat('jpeg');
        $page = tempnam(sys_get_temp_dir(), 'page').'.jpg';
        file_put_contents($page, $img->getImageBlob());
        $fake = tempnam(sys_get_temp_dir(), 'pdftoppm');
        file_put_contents($fake, "#!/bin/sh\nfor p; do prefix=\"\$p\"; done\ncp {$page} \"\$prefix-01.jpg\"\ncp {$page} \"\$prefix-02.jpg\"\n");
        chmod($fake, 0755);
        config(['memorylane.documents.pdftoppm' => $fake]);

        $doc = Media::factory()->create(['type' => 'document', 'mime_type' => 'application/pdf', 'original_name' => 'chronique.pdf', 'file_path' => 'media/docs/chronique.pdf']);
        (new GenerateMediaConversions($doc, false))->handle(app(S3Service::class));

        $names = $doc->conversions()->pluck('conversion_name')->sort()->values()->all();
        $this->assertSame(['large', 'medium', 'page-001', 'page-002', 'small', 'thumbnail'], $names);
        foreach ($doc->conversions as $c) {
            Storage::disk($disk)->assertExists($c->file_path);
        }
        @unlink($fake);
        @unlink($page);
    }

    public function test_le_selecteur_des_moments_propose_les_documents_lus(): void
    {
        $me = User::factory()->create();
        $doc = $this->documentWithPreview($me);
        Media::factory()->create(['user_id' => $me->id, 'type' => 'document', 'mime_type' => 'application/pdf']); // sans aperçu : écarté

        $ids = array_column($this->actingAs($me)->getJson('/media/pick?tab=recent')->assertOk()->json('data'), 'id');
        $this->assertSame([$doc->id], $ids);
    }

    public function test_photos_et_documents_sur_naissance_et_deces(): void
    {
        $me = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $me->id, 'birth_date' => '1792-10-09', 'death_date' => '1868-01-24']);
        $acte = Media::factory()->photo()->create(['user_id' => $me->id]);
        $doc = $this->documentWithPreview($me);

        $this->actingAs($me)->putJson("/people/{$person->id}/event-media/birth", ['photos' => [$acte->id]])->assertOk();
        $this->actingAs($me)->putJson("/people/{$person->id}/event-media/death", ['photos' => [$doc->id]])->assertOk();

        $items = collect($this->actingAs($me)->getJson("/people/{$person->id}/timeline")->assertOk()->json())->keyBy('kind');
        $this->assertSame([$acte->id], array_column($items['birth']['photos'], 'id'));
        $this->assertSame([$doc->id], array_column($items['death']['photos'], 'id'));

        // Média d'un autre compte : refusé ; type de carte inconnu : 404.
        $foreign = Media::factory()->photo()->create();
        $this->actingAs($me)->putJson("/people/{$person->id}/event-media/birth", ['photos' => [$foreign->id]])->assertForbidden();
        $this->actingAs($me)->putJson("/people/{$person->id}/event-media/mariage", ['photos' => []])->assertNotFound();
    }

    public function test_ajouter_a_un_moment_depuis_la_page_du_media(): void
    {
        $me = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $me->id, 'name' => 'Franz Dionys EISELÉ', 'birth_date' => '1792-10-09']);
        $event = LifeEvent::create(['person_id' => $person->id, 'user_id' => $me->id, 'type' => 'moment', 'title' => 'Tient la chronique d’Oberweier', 'event_date' => '1816-01-01']);
        $doc = $this->documentWithPreview($me);
        $doc->people()->attach($person->id);

        $targets = $this->actingAs($me)->getJson("/media/{$doc->id}/moments/targets")->assertOk()->json('people.0');
        $this->assertSame('Franz Dionys EISELÉ', $targets['name']);
        $this->assertSame(['birth', 'moment'], array_column($targets['moments'], 'kind'));

        $this->actingAs($me)->postJson("/media/{$doc->id}/moments", ['life_event_id' => $event->id])->assertOk();
        $this->actingAs($me)->postJson("/media/{$doc->id}/moments", ['person_id' => $person->id, 'kind' => 'birth'])->assertOk();
        $this->actingAs($me)->postJson("/media/{$doc->id}/moments", ['life_event_id' => $event->id])->assertOk(); // déjà dedans : sans doublon

        $this->assertSame([$doc->id], $event->photos()->pluck('media.id')->all());
        $this->assertSame([$doc->id], $person->eventMedia('birth')->pluck('media.id')->all());

        $this->withoutVite();
        $this->actingAs($me)->get("/media/{$doc->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->has('moments', 2));

        // Un autre compte, sans accès au document : 404.
        $this->actingAs(User::factory()->create())->postJson("/media/{$doc->id}/moments", ['life_event_id' => $event->id])->assertNotFound();
    }
}
