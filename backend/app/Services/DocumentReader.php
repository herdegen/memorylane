<?php

namespace App\Services;

use App\Models\Media;
use App\Services\Vision\FaceEngine;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Lecture automatique du texte d'une photo (Tesseract, sur le serveur : les
 * images ne sortent pas). Assez de mots lus avec assurance : c'est un
 * document (lettre tapée, coupure de presse, acte imprimé…), classé dans
 * « Documents », et son texte devient la transcription s'il n'y en avait pas.
 * L'écriture manuscrite n'est pas lue : on la classe à la main.
 */
class DocumentReader
{
    /** Mots fiables (confiance ≥ MIN_CONFIDENCE, 3 lettres ou plus) pour parler de document. */
    public const MIN_WORDS = 30;

    public const MIN_CONFIDENCE = 70;

    public function __construct(private FaceEngine $faces, private S3Service $s3) {}

    public static function available(): bool
    {
        return (bool) config('memorylane.documents.ocr', true) && is_executable(self::binary());
    }

    private static function binary(): string
    {
        return config('memorylane.documents.tesseract', '/usr/bin/tesseract');
    }

    /**
     * Lit le texte d'une photo.
     *
     * @return array{words: int, text: string}|null null si l'image est introuvable ou la lecture impossible
     */
    public function read(Media $media): ?array
    {
        if ($media->mime_type === 'application/pdf') {
            return $this->readPdf($media);
        }
        $source = $this->faces->sourcePath($media);
        if (! $source) {
            return null;
        }
        $output = $this->tesseract($source, $error);

        // Original que Tesseract ne sait pas ouvrir (JPEG abîmé, panorama de
        // téléphone…) : on lit la grande version, refaite par ImageMagick.
        // Sans cela, la photo était retentée en vain chaque nuit.
        if ($output === null && $error !== null) {
            $large = $media->conversions()->where('conversion_name', 'large')->value('file_path');
            if ($large && $large !== $source) {
                $output = $this->tesseract($large, $error);
            }
        }
        if ($output === null && $error !== null) {
            Log::warning('DocumentReader : échec de Tesseract', ['media_id' => $media->id, 'error' => mb_substr($error, 0, 300)]);
        }

        return $output === null ? null : self::parse($output);
    }

    /** Pages lues au plus dans un PDF scanné (au-delà : la liseuse, à la main). */
    public const PDF_MAX_PAGES = 10;

    /**
     * PDF : son texte s'il en contient (PDF « numérique »), sinon chaque page
     * (jusqu'à PDF_MAX_PAGES) convertie en image puis lue par Tesseract.
     *
     * @return array{words: int, text: string}|null
     */
    public function readPdf(Media $media): ?array
    {
        $bytes = $media->file_path ? Storage::disk($this->s3->getDisk())->get($media->file_path) : null;
        if (! $bytes) {
            return null;
        }
        $pdf = tempnam(sys_get_temp_dir(), 'pdf_');
        file_put_contents($pdf, $bytes);
        $pages = [];
        try {
            $text = Process::timeout(60)->run(['pdftotext', '-enc', 'UTF-8', '-l', (string) self::PDF_MAX_PAGES, $pdf, '-']);
            if ($text->successful() && self::countWords($text->output()) >= self::MIN_WORDS) {
                return ['words' => self::countWords($text->output()), 'text' => trim(preg_replace("/\f/", "\n\n", $text->output()))];
            }
            $render = Process::timeout(180)->run(['pdftoppm', '-r', '200', '-png', '-l', (string) self::PDF_MAX_PAGES, $pdf, $pdf]);
            if (! $render->successful()) {
                Log::warning('DocumentReader : PDF illisible', ['media_id' => $media->id, 'error' => mb_substr($render->errorOutput(), 0, 300)]);

                return null;
            }
            $pages = glob($pdf.'-*.png') ?: [];
            sort($pages, SORT_NATURAL);
            $words = 0;
            $texts = [];
            foreach ($pages as $i => $page) {
                $out = $this->tesseractFile($page, $error);
                if ($out === null) {
                    continue;
                }
                $read = self::parse($out);
                $words += $read['words'];
                if ($read['text'] !== '') {
                    $texts[] = (count($pages) > 1 ? '— '.__('Page :n', ['n' => $i + 1])." —\n" : '').$read['text'];
                }
            }

            return $pages ? ['words' => $words, 'text' => implode("\n\n", $texts)] : null;
        } finally {
            @unlink($pdf);
            foreach ($pages as $page) {
                @unlink($page);
            }
        }
    }

    /** Mots fiables d'un texte brut (3 lettres ou plus), comme dans parse(). */
    private static function countWords(string $text): int
    {
        return count(array_filter(preg_split('/\s+/u', $text), fn ($w) => mb_strlen(preg_replace('/[^\pL]/u', '', $w)) >= 3));
    }

    /** Sortie brute de Tesseract pour un fichier du stockage, ou null ($error : son message, null si fichier absent). */
    private function tesseract(string $path, ?string &$error = null): ?string
    {
        $error = null;
        $bytes = Storage::disk($this->s3->getDisk())->get($path);
        if (! $bytes) {
            return null;
        }
        $file = tempnam(sys_get_temp_dir(), 'ocr_');
        file_put_contents($file, $bytes);

        try {
            return $this->tesseractFile($file, $error);
        } finally {
            @unlink($file);
        }
    }

    /** Sortie brute de Tesseract pour un fichier local. */
    private function tesseractFile(string $file, ?string &$error = null): ?string
    {
        $error = null;
        // psm 1 : découpe automatique avec détection de l'orientation (scans à l'envers).
        $result = Process::timeout(180)->run([self::binary(), $file, 'stdout', '-l', 'fra+deu', '--psm', '1', 'tsv']);
        if ($result->successful()) {
            return $result->output();
        }
        $error = $result->errorOutput() ?: 'code '.$result->exitCode();

        return null;
    }

    /**
     * Sortie TSV de Tesseract → texte par lignes et paragraphes, et nombre de
     * mots fiables.
     *
     * @return array{words: int, text: string}
     */
    public static function parse(string $tsv): array
    {
        $lines = [];
        $words = 0;
        foreach (preg_split('/\R/', trim($tsv)) as $i => $row) {
            $cols = explode("\t", $row);
            if ($i === 0 || count($cols) < 12 || (int) $cols[0] !== 5) {
                continue; // en-tête, ou pas un mot
            }
            [, , $block, $par, $line] = $cols;
            $conf = (float) $cols[10];
            $word = trim($cols[11]);
            if ($word === '') {
                continue;
            }
            if ($conf >= self::MIN_CONFIDENCE && mb_strlen(preg_replace('/[^\pL]/u', '', $word)) >= 3) {
                $words++;
            }
            $lines["{$block}.{$par}"][(int) $line][] = $word;
        }

        $paragraphs = [];
        foreach ($lines as $paragraph) {
            ksort($paragraph);
            $paragraphs[] = implode("\n", array_map(fn ($l) => implode(' ', $l), $paragraph));
        }

        return ['words' => $words, 'text' => trim(implode("\n\n", $paragraphs))];
    }

    /**
     * Lit une photo et range le résultat : document ou non, transcription
     * proposée si elle était vide. Ne revient jamais sur un classement fait à
     * la main.
     *
     * @return bool|null vrai = document, null = lecture impossible
     */
    public function classify(Media $media): ?bool
    {
        $pdf = $media->mime_type === 'application/pdf';
        if ($media->type !== 'photo' && ! $pdf) {
            return null;
        }
        $read = $this->read($media);
        if ($read === null) {
            return null;
        }

        // Un PDF est un document par nature, même peu lisible.
        $isDocument = $pdf || $read['words'] >= self::MIN_WORDS;
        $changes = ['text_checked_at' => now()];
        if ($isDocument && $media->document_source === null) {
            $changes['is_document'] = true;
            $changes['document_source'] = 'ocr';
        }
        if ($isDocument && blank($media->transcription) && $read['text'] !== '') {
            $changes['transcription'] = $read['text']."\n\n(".__('Lecture automatique du texte, à relire.').')';
            $changes['transcription_source'] = 'ocr';
        }
        $media->forceFill($changes)->save();

        return $isDocument;
    }
}
