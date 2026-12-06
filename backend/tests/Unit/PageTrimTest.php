<?php

namespace Tests\Unit;

use App\Jobs\GenerateMediaConversions;
use Tests\TestCase;

/**
 * Pages d'un PDF scanné : les grandes marges blanches sont retirées, une
 * mention isolée en bas de page (« Scanné avec CamScanner ») ne compte pas.
 */
class PageTrimTest extends TestCase
{
    public function test_les_marges_et_la_mention_isolee_sont_retirees(): void
    {
        if (! class_exists(\Imagick::class)) {
            $this->markTestSkipped('Imagick absent');
        }
        $path = tempnam(sys_get_temp_dir(), 'page').'.jpg';
        $img = new \Imagick;
        $img->newImage(1000, 1400, 'white');
        $draw = new \ImagickDraw;
        $draw->setFillColor('black');
        // Colonnes de texte : bloc encré de 100,100 à 900,600 (rayé de blancs).
        for ($y = 100; $y < 600; $y += 12) {
            $draw->rectangle(100, $y, 900, $y + 6);
        }
        // Mention isolée en bas à droite.
        $draw->rectangle(700, 1340, 950, 1355);
        $img->drawImage($draw);
        $img->setImageFormat('jpeg');
        $img->writeImage($path);

        GenerateMediaConversions::trimMargins($path);

        [$w, $h] = getimagesize($path);
        $this->assertLessThan(900, $w);
        $this->assertGreaterThan(780, $w);
        $this->assertLessThan(600, $h);
        $this->assertGreaterThan(480, $h);
        @unlink($path);
    }
}
