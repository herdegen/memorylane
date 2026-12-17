<?php

namespace Tests\Feature;

use App\Services\NameDayService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Un prénom n'est fêté qu'à sa date principale (Daniel : 11 décembre, pas le 17). */
class NameDayMainDateTest extends TestCase
{
    public function test_un_prenom_n_est_fete_qu_a_sa_date_principale(): void
    {
        Cache::flush();
        $day = fn ($d) => ['response' => ['prenoms' => [
            'majeurs' => ['Daniel' => ['id' => '738'], 'Gaël' => ['id' => '187']],
            'majeur' => ['Daniel' => ['lien' => 'http://nominis.cef.fr:80/contenus/prenom/738/Daniel.html'],
                'Gaël' => ['lien' => 'http://nominis.cef.fr:80/contenus/prenom/187/Gael.html']],
            'derives' => ['Danielle' => ['id' => '741', 'lien' => 'http://nominis.cef.fr:80/contenus/prenom/741/Danielle.html']],
        ]]];
        Http::fake([
            'nominis.cef.fr/json/*' => fn () => Http::response($day(null)),
            'nominis.cef.fr/contenus/prenom/738/*' => Http::response('<meta name="description" content="Prénom Daniel… Fête le 11 décembre (Saint Daniel le Stylite).">'),
            'nominis.cef.fr/contenus/prenom/741/*' => Http::response('<meta name="description" content="Prénom Danielle… Fête le 11 décembre (Saint Daniel le Stylite).">'),
            'nominis.cef.fr/contenus/prenom/187/*' => Http::response('<meta name="description" content="Prénom Gaël… Fête le 17 décembre (Saint Judicaël).">'),
        ]);

        $names = app(NameDayService::class)->refresh(Carbon::parse('2026-12-17'));
        $this->assertSame(['gael'], $names);

        $names = app(NameDayService::class)->refresh(Carbon::parse('2026-12-11'));
        $this->assertEqualsCanonicalizing(['daniel', 'danielle'], $names);

        // Fiches lues une seule fois.
        Http::assertSentCount(5);
    }

    public function test_le_premier_du_mois(): void
    {
        Cache::flush();
        Http::fake(['nominis.cef.fr/*' => Http::response('Fête le 1er janvier (Sainte Marie)')]);
        $this->assertSame('01-01', app(NameDayService::class)->mainDate('Marie', 'http://nominis.cef.fr:80/contenus/prenom/1/Marie.html'));
    }
}
