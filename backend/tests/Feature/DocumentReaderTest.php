<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use App\Services\DocumentReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Documents : lecture automatique du texte (Tesseract), classement dans
 * « Documents », classement et texte saisis à la main.
 */
class DocumentReaderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_lecture_du_tsv_de_tesseract(): void
    {
        $tsv = implode("\n", [
            "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext",
            "1\t1\t0\t0\t0\t0\t0\t0\t100\t100\t-1\t",
            "5\t1\t1\t1\t1\t1\t0\t0\t10\t10\t96\tLe",
            "5\t1\t1\t1\t1\t2\t0\t0\t10\t10\t95\tcrime",
            "5\t1\t1\t1\t2\t1\t0\t0\t10\t10\t91\tFolie-Regnault",
            "5\t1\t2\t1\t1\t1\t0\t0\t10\t10\t30\tbrouillé",
            "5\t1\t2\t1\t1\t2\t0\t0\t10\t10\t88\t26",
        ]);

        $read = DocumentReader::parse($tsv);

        $this->assertSame(2, $read['words'], 'mots fiables de 3 lettres ou plus');
        $this->assertSame("Le crime\nFolie-Regnault\n\nbrouillé 26", $read['text']);
    }

    private function readerReading(int $words, string $text = 'Monsieur le Directeur'): DocumentReader
    {
        $reader = Mockery::mock(DocumentReader::class)->makePartial();
        $reader->shouldReceive('read')->andReturn(['words' => $words, 'text' => $text]);

        return $reader;
    }

    public function test_assez_de_texte_c_est_un_document_et_son_texte_est_propose(): void
    {
        $letter = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg']);
        $this->assertTrue($this->readerReading(120)->classify($letter));
        $letter->refresh();
        $this->assertTrue($letter->is_document);
        $this->assertSame('ocr', $letter->document_source);
        $this->assertStringStartsWith('Monsieur le Directeur', $letter->transcription);
        $this->assertSame('ocr', $letter->transcription_source);
        $this->assertNotNull($letter->text_checked_at);

        $holiday = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg']);
        $this->assertFalse($this->readerReading(4, 'PLAGE')->classify($holiday));
        $this->assertFalse($holiday->refresh()->is_document);
        $this->assertNull($holiday->transcription);
        $this->assertNotNull($holiday->text_checked_at, 'lue une fois, pas relue chaque nuit');
    }

    public function test_un_pdf_scanne_est_lu_et_reste_un_document(): void
    {
        $pdf = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'document', 'mime_type' => 'application/pdf', 'is_document' => false]);
        $this->assertTrue($this->readerReading(3, 'UNIAT bulletin')->classify($pdf), 'un PDF est un document même peu lisible');
        $pdf->refresh();
        $this->assertStringStartsWith('UNIAT bulletin', $pdf->transcription);
        $this->assertNotNull($pdf->text_checked_at);
    }

    public function test_le_texte_d_un_pdf_numerique_est_lu_sans_tesseract(): void
    {
        if (! is_executable('/usr/bin/pdftotext')) {
            $this->markTestSkipped('pdftotext absent');
        }
        $words = implode(' ', array_fill(0, 40, 'Monsieur'));
        $content = "BT /F1 12 Tf 20 700 Td ({$words}) Tj ET";
        $objs = ["<< /Type /Catalog /Pages 2 0 R >>", "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 3000 800] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
            "<< /Length ".strlen($content)." >>\nstream\n{$content}\nendstream", "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"];
        $pdfText = "%PDF-1.4\n"; $offsets = [];
        foreach ($objs as $n => $o) { $offsets[] = strlen($pdfText); $pdfText .= ($n + 1)." 0 obj\n{$o}\nendobj\n"; }
        $xref = strlen($pdfText);
        $pdfText .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n".implode('', array_map(fn ($o) => sprintf("%010d 00000 n \n", $o), $offsets));
        $pdfText .= "trailer\n<< /Size ".(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
        $disk = app(\App\Services\S3Service::class)->getDisk();
        \Illuminate\Support\Facades\Storage::fake($disk);
        \Illuminate\Support\Facades\Storage::disk($disk)->put('docs/lettre.pdf', $pdfText);
        $media = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'document', 'mime_type' => 'application/pdf', 'file_path' => 'docs/lettre.pdf']);

        $read = app(DocumentReader::class)->readPdf($media);
        $this->assertSame(40, $read['words']);
        $this->assertStringStartsWith('Monsieur Monsieur', $read['text']);
    }

    public function test_jamais_de_retour_sur_ce_qui_a_ete_fait_a_la_main(): void
    {
        $media = Media::factory()->create([
            'user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg',
            'is_document' => false, 'document_source' => 'manual', 'transcription' => 'Texte relu',
        ]);

        $this->readerReading(200)->classify($media);

        $media->refresh();
        $this->assertFalse($media->is_document);
        $this->assertSame('Texte relu', $media->transcription);
    }

    public function test_onglets_photos_et_documents(): void
    {
        $photo = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg']);
        $scan = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg', 'is_document' => true]);

        $ids = fn (string $type) => collect($this->actingAs($this->user)->getJson("/media?type={$type}")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$scan->id], $ids('document'));
        $this->assertSame([$photo->id], $ids('photo'));
    }

    public function test_classer_et_recopier_a_la_main(): void
    {
        $media = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg', 'is_document' => true, 'document_source' => 'ocr', 'transcription' => 'lu', 'transcription_source' => 'ocr']);

        $this->actingAs($this->user)->putJson("/media/{$media->id}", ['is_document' => false])->assertOk();
        $this->assertFalse($media->refresh()->is_document);
        $this->assertSame('manual', $media->document_source);

        $this->actingAs($this->user)->putJson("/media/{$media->id}", ['transcription' => 'Texte relu et corrigé'])->assertOk();
        $this->assertSame('manual', $media->refresh()->transcription_source);
    }

    public function test_commande_sans_tesseract(): void
    {
        config(['memorylane.documents.tesseract' => '/introuvable/tesseract']);
        $this->artisan('media:read-documents')->assertFailed();
    }

    public function test_la_lecture_est_mise_en_file_apres_les_conversions(): void
    {
        // Sans Tesseract (machines de test), la ligne n'est jamais atteinte :
        // un job sans Dispatchable cassait les conversions en production.
        \Illuminate\Support\Facades\Queue::fake();
        $media = Media::factory()->create(['user_id' => $this->user->id, 'type' => 'photo', 'mime_type' => 'image/jpeg']);
        \App\Jobs\ReadDocumentText::dispatch($media);
        \Illuminate\Support\Facades\Queue::assertPushedOn('faces', \App\Jobs\ReadDocumentText::class);
    }
}
