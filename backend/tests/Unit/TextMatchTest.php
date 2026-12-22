<?php

namespace Tests\Unit;

use App\Support\TextMatch;
use PHPUnit\Framework\TestCase;

class TextMatchTest extends TestCase
{
    public function test_nom_faute_de_frappe_et_partie(): void
    {
        $this->assertSame(2, TextMatch::score('Montigny-lès-Metz', 'metz'));
        $this->assertSame(2, TextMatch::score('Matthieu HERDEGEN', 'matieu'));
        $this->assertSame(2, TextMatch::score('Pierre KIEFFER', 'kieffr'));
        $this->assertSame(1, TextMatch::score('Mariage Yvette', 'mariage reine'));
        $this->assertSame(0, TextMatch::score('Alexandre HERDEGEN', 'metz'));
        $this->assertSame(0, TextMatch::score(null, 'metz'));
        $this->assertTrue(TextMatch::hasWords('Montigny-lès-Metz, France', 'Metz'));
        $this->assertFalse(TextMatch::hasWords('Saint-Paulien', 'paul'));
    }

    public function test_passage_ou_le_mot_apparait(): void
    {
        $text = 'Né à Cocheren. Décédé à Métz le 11 janvier 1981 « après une longue maladie » entouré des siens et de son cœur de famille.';
        $this->assertStringContainsString('Décédé à Métz le 11 janvier', TextMatch::excerpt($text, 'metz'));
        $this->assertNull(TextMatch::excerpt($text, 'forbach'));
        $this->assertNull(TextMatch::excerpt($text, 'etz'), 'pas au milieu d’un mot');
        $this->assertNull(TextMatch::excerpt('', 'metz'));
    }
}
