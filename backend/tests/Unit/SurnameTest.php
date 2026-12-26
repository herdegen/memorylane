<?php

namespace Tests\Unit;

use App\Support\Surname;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SurnameTest extends TestCase
{
    public static function names(): array
    {
        return [
            ['Duband', 'DUBAND'], ['Eiselé', 'EISELÉ'], ['Le Goff', 'LE GOFF'], ['klein', 'KLEIN'], ['MUNsCHI', 'MUNSCHI'],
            ['de Reilhac', 'de REILHAC'], ["d'Haille", "d'HAILLE"], ['De angulo de garcia', 'DE ANGULO DE GARCIA'], ['COLARD de CHAMPVANS', 'COLARD de CHAMPVANS'],
            ['DELAVELLE dit Richard Guenin', 'DELAVELLE dit Richard Guenin'], ['KLOTZ der Jung', 'KLOTZ der Jung'],
            ['Gastaldi (???)', 'GASTALDI (???)'], ['', ''], [null, null],
        ];
    }

    #[DataProvider('names')]
    public function test_capitales_sans_toucher_aux_particules(?string $in, ?string $out): void
    {
        $this->assertSame($out, Surname::format($in));
    }
}
