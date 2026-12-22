<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\Household;
use App\Models\Media;
use App\Models\User;
use App\Services\GeocodeService;
use App\Services\MonthlyRecap;
use App\Services\ThemeRecaps;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Récaps par thème : Noël, une région l'été, les mariages — selon ce que chacun peut voir. */
class ThemeRecapsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([\App\Jobs\ResolvePlaceNames::class, \App\Jobs\ResolveRegions::class]);
        $this->me = User::factory()->create();
    }

    private function photos(string $date, int $n, ?Album $album = null, array $extra = [], ?array $at = null): void
    {
        for ($i = 0; $i < $n; $i++) {
            $m = Media::factory()->photo()->create(['user_id' => $this->me->id, 'taken_at' => $date]);
            $m->forceFill($extra)->save();
            $album?->media()->attach($m->id, ['order' => $i]);
            if ($at) {
                $m->metadata()->create(['latitude' => $at[0], 'longitude' => $at[1]]);
            }
        }
    }

    private function album(string $name, ?string $theme = null): Album
    {
        return Album::factory()->create(['user_id' => $this->me->id, 'name' => $name, 'theme' => $theme]);
    }

    private function keys(User $user): array
    {
        Cache::flush();

        return array_column(app(ThemeRecaps::class)->available($user->fresh()), 'key');
    }

    public function test_noel_par_la_date_ou_par_l_album(): void
    {
        $this->photos('1995-12-24', 3);
        $this->photos('1996-12-25', 3);
        $this->photos('1762-12-25', 2);                                             // document ancien
        $this->photos('2001-12-25', 2, null, ['transcription' => 'Faire-part']);    // page de texte
        $this->photos('1980-12-25', 2, null, ['taken_at_precision' => 'year']);     // date approximative
        $this->assertSame([], $this->keys($this->me), 'deux Noëls seulement');

        // Un album « Noël » compte même si ses scans ne sont datés qu'à l'année.
        $this->photos('1989-01-01', 2, $this->album('Noëls à Montigny'), ['taken_at_precision' => 'year']);
        $this->assertSame(['noel'], $this->keys($this->me));

        $json = $this->actingAs($this->me)->getJson('/recaps/theme/noel')->assertOk()->json();
        $this->assertSame('Noël à travers le temps', $json['title']);
        $this->assertSame(['1989', '1995', '1996'], array_values(array_unique(array_column(array_filter($json['slides'], fn ($s) => $s['type'] === 'photo'), 'chapter'))));
        $this->actingAs($this->me)->postJson('/recaps/seen', ['key' => 'theme:noel'])->assertOk();
    }

    /** Chacun a son Noël : seulement les photos partagées avec lui. */
    public function test_chacun_selon_ses_acces(): void
    {
        $family = Household::create(['name' => 'Famille', 'kind' => Household::KIND_FAMILY, 'invite_policy' => 'everyone', 'created_by' => $this->me->id]);
        $member = User::factory()->create();
        $family->addMember($this->me, $this->me);
        $family->addMember($member, $this->me);
        foreach ([1991, 1995, 1996] as $y) {
            $shared = $this->album("Noël $y");
            $this->photos("$y-12-25", 2, $shared);
            $shared->households()->attach($family->id, ['granted_by' => $this->me->id]);
        }
        $this->photos('2007-12-25', 2); // gardées pour moi

        Cache::flush();
        $mine = app(ThemeRecaps::class)->available($this->me->fresh())[0];
        $theirs = app(ThemeRecaps::class)->available($member->fresh())[0];
        $this->assertSame([8, 2007], [$mine['photos'], $mine['to']]);
        $this->assertSame([6, 1996], [$theirs['photos'], $theirs['to']]);
        $this->actingAs(User::factory()->create())->getJson('/recaps/theme/noel')->assertNotFound();
    }

    /** La Bretagne des étés, pas la région où l'on vit toute l'année. */
    public function test_region_ou_l_on_revient_l_ete(): void
    {
        $this->partialMock(GeocodeService::class, function ($mock) {
            $mock->shouldReceive('cachedRegion')->andReturnUsing(fn ($lat) => $lat < 48.7 ? 'Bretagne' : 'Île-de-France');
        });
        foreach ([1993, 1996, 2018] as $y) {
            $this->photos("$y-07-14", 2, $this->album("Bretagne $y", 'voyage'), [], [48.6, -2.2]);
        }
        foreach (['2009-06-10', '2010-07-10', '2011-08-10', '2012-02-10', '2013-03-10'] as $d) {
            $this->photos($d, 2, $this->album("Week-end $d"), [], [48.86, 2.57]);
        }

        $this->assertSame(['ete-bretagne'], $this->keys($this->me));
        $recap = app(MonthlyRecap::class)->pick($this->me->fresh(), Carbon::parse('2027-07-03'));
        $this->assertSame('Bretagne, d’été en été', $recap['name']);
        $this->assertSame([1993, 2018], [$recap['from'], $recap['to']]);
    }

    public function test_mariages_un_par_album(): void
    {
        foreach (['1955-06-01' => 'Roger et Marie-Anne', '1984-04-28' => 'Christine et Vincent', '2020-08-15' => 'Matthieu et Marion'] as $d => $name) {
            $this->photos($d, 3, $this->album($name, 'mariage'));
        }
        $this->assertSame(['mariages'], $this->keys($this->me));
        $slides = $this->actingAs($this->me)->getJson('/recaps/theme/mariages')->assertOk()->json('slides');
        $this->assertSame(['Roger et Marie-Anne', 'Christine et Vincent', 'Matthieu et Marion'], array_values(array_unique(array_filter(array_column($slides, 'label')))));
    }

    private function noels(array $years, int $each = 2): void
    {
        foreach ($years as $y) {
            $this->photos("$y-12-25", $each);
        }
    }

    /** Une photo de Noël ajoutée après coup : le récap se complète et le dit. */
    public function test_un_recap_regarde_se_complete_et_le_signale(): void
    {
        $this->noels([1995, 1996, 1997]);
        $card = fn () => collect($this->actingAs($this->me)->get('/recaps')->viewData('page')['props']['themes'])->firstWhere('key', 'theme:noel');
        $this->assertSame([false, 0], [$card()['seen'], $card()['new']], 'jamais regardé : rien de « nouveau »');

        $this->actingAs($this->me)->postJson('/recaps/seen', ['key' => 'theme:noel'])->assertOk();
        $this->assertSame([true, 0], [$card()['seen'], $card()['new']]);

        // Quatre photos de 2026 : une nouvelle année, sans rien régler.
        $this->noels([2025], 4);
        Cache::flush();
        $this->assertSame([false, 4, 2025], [$card()['seen'], $card()['new'], $card()['to']]);

        $slides = $this->actingAs($this->me)->getJson('/recaps/theme/noel')->assertOk()->json('slides');
        $this->assertStringContainsString('4 nouvelles depuis la dernière fois', $slides[0]['card']['description']);
        $this->assertCount(4, array_filter($slides, fn ($s) => ($s['label'] ?? null) === 'Nouveau' && $s['chapter'] === '2025'));

        // De retour à la une hors saison, puis plus rien une fois regardé.
        $featured = fn () => collect(app(\App\Services\RecapService::class)->featured($this->me->fresh(), Carbon::parse('2026-05-10')))->pluck('subtitle', 'key')->all();
        $this->assertSame(['theme:noel' => '4 nouvelles photos'], $featured());
        $december = app(\App\Services\RecapService::class)->featured($this->me->fresh(), Carbon::parse('2026-12-12'));
        $this->assertSame(['4 nouvelles photos'], array_column($december, 'subtitle'), 'une seule fois, même en saison');
        $this->actingAs($this->me)->postJson('/recaps/seen', ['key' => 'theme:noel'])->assertOk();
        $this->assertSame([], $featured());
    }

    /** Une photo ancienne à qui l'on retrouve sa date compte aussi, sans être récente. */
    public function test_une_date_retrouvee_complete_le_recap(): void
    {
        $this->noels([1995, 1996, 1997]);
        $old = Media::factory()->photo()->create(['user_id' => $this->me->id, 'taken_at' => null]);
        $this->actingAs($this->me)->postJson('/recaps/seen', ['key' => 'theme:noel'])->assertOk();
        $old->update(['taken_at' => '1989-12-24']);
        Cache::flush();
        $card = app(\App\Services\RecapService::class)->themeCards($this->me->fresh())[0];
        $this->assertSame([1, 1989], [$card['new'], $card['from']]);
    }

    public function test_serie_d_albums_reconnue_a_son_nom(): void
    {
        foreach (['2007-07-10' => 'Disney Juillet 2007', '2008-12-06' => 'Disney Decembre 2008'] as $d => $name) {
            $this->photos($d, 3, $this->album($name));
        }
        foreach (['2001-05-05' => 'Album de Paul', '2002-05-05' => 'Album de Jean', '2003-05-05' => 'Album bleu'] as $d => $name) {
            $this->photos($d, 3, $this->album($name));
        }
        $this->assertSame([], $this->keys($this->me));

        $this->photos('2010-05-05', 3, $this->album('Disney 2010'));
        $this->assertSame(['serie-disney'], $this->keys($this->me));
        $this->assertSame('Disney, d’année en année', app(ThemeRecaps::class)->available($this->me)[0]['title']);
    }

    public function test_nouvel_an_paques_et_anniversaires(): void
    {
        // Réveillon à cheval sur deux années : une seule étape.
        $this->photos('2015-12-31 23:30', 1);
        $this->photos('2016-01-01 00:20', 1);
        $this->photos('2016-12-31 22:00', 2);
        $this->photos('1990-01-01 00:00', 5); // date par défaut
        $this->assertSame([], $this->keys($this->me));
        $this->photos('2018-01-01 00:10', 2);
        $this->assertSame(['nouvel-an'], $this->keys($this->me));

        foreach (['1997-03-30', '2018-04-01', '2024-04-01'] as $d) { // dimanches et lundi de Pâques
            $this->photos($d, 2);
        }
        $this->assertSame(['nouvel-an', 'paques'], $this->keys($this->me));

        $paul = \App\Models\Person::factory()->create(['user_id' => $this->me->id, 'birth_date' => '1980-06-12']);
        foreach ([1990, 1991, 1992] as $y) {
            $this->photos("$y-06-12", 2); // ce jour-là, mais sans lui
        }
        $this->assertSame(['nouvel-an', 'paques'], $this->keys($this->me));
        foreach (Media::whereRaw("to_char(taken_at, 'MMDD') = '0612'")->get() as $m) {
            \App\Models\DetectedFace::create(['media_id' => $m->id, 'person_id' => $paul->id, 'status' => 'matched', 'provider' => 'insightface',
                'confidence' => 0.9, 'bounding_box' => ['x' => 10, 'y' => 10, 'width' => 10, 'height' => 10]]);
        }
        $this->assertSame(['nouvel-an', 'paques', 'anniversaires'], $this->keys($this->me));
    }

    /** Au-delà de 28 années, on en saute — jamais la dernière. */
    public function test_quarante_noels_gardent_le_premier_et_le_dernier(): void
    {
        $this->noels(range(1981, 2020), 1);
        Cache::flush();
        $years = array_values(array_filter(array_column($this->actingAs($this->me)->getJson('/recaps/theme/noel')->json('slides'), 'chapter')));
        $this->assertCount(ThemeRecaps::MAX_PHOTOS, $years);
        $this->assertSame(['1981', '2020'], [$years[0], end($years)]);
        $this->assertSame($years, collect($years)->sort()->values()->all());
    }

    public function test_une_rafale_ne_donne_qu_une_photo(): void
    {
        $this->noels([1995, 1996], 2);
        foreach (['18:00:00', '18:00:40', '18:01:10', '21:00:00'] as $h) {
            $this->photos("2010-12-24 $h", 1);
        }
        Cache::flush();
        $slides = $this->actingAs($this->me)->getJson('/recaps/theme/noel')->json('slides');
        $this->assertCount(2, array_filter($slides, fn ($s) => ($s['chapter'] ?? null) === '2010'));
    }

    /** Déjà envoyé cette année, mais enrichi depuis : la notification du mois le dit. */
    public function test_notification_d_un_recap_enrichi(): void
    {
        foreach (['1955-06-01' => 'Roger', '1984-04-28' => 'Christine', '2020-08-15' => 'Matthieu'] as $d => $name) {
            $this->photos($d, 3, $this->album($name, 'mariage'));
        }
        $this->actingAs($this->me)->postJson('/recaps/seen', ['key' => 'theme:mariages'])->assertOk();
        $this->me->setPreference('recap_push', ['month' => '2026-09', 'sent' => ['theme:mariages:2026']]);
        $pick = fn () => app(MonthlyRecap::class)->pick($this->me->fresh(), Carbon::parse('2026-10-03'));
        $this->assertNull($pick());

        $this->photos('1960-05-05', 6, $this->album('Yvette', 'mariage'));
        Cache::flush();
        $recap = $pick();
        $this->assertSame(['theme:mariages:2026:plus', 6], [$recap['key'], $recap['new']]);
        $this->assertSame(['Les mariages de la famille', '6 nouvelles photos depuis la dernière fois.'], (new \App\Notifications\Push\MonthlyRecapReady($recap))->text());
    }

    /** Un lieu où l'on revient compte sans album ; un album de voyage lui donne son nom. */
    public function test_lieu_ou_l_on_revient_par_la_position(): void
    {
        $this->partialMock(GeocodeService::class, function ($mock) {
            $mock->shouldReceive('cachedRegion')->andReturn('');
            $mock->shouldReceive('isPlaceNameResolved')->andReturn(true);
            $mock->shouldReceive('cachedPlaceName')->andReturnUsing(fn ($lat) => $lat > 49 ? 'Montigny-lès-Metz' : 'Coupvray');
        });
        foreach ([1954 => '03', 1978 => '07', 1995 => '11'] as $y => $month) {
            $this->photos("$y-$month-08", 4, null, [], [49.107, 6.164]);
        }
        $this->photos('2003-05-08', 12, null, [], [49.5, 6.9]); // une seule année
        $this->assertSame(['lieu-montigny-les-metz'], $this->keys($this->me));
        $this->assertSame('Montigny-lès-Metz, d’année en année', app(ThemeRecaps::class)->available($this->me)[0]['title']);

        // Un seul album « Disney » situé, un autre sans position, et des photos hors album.
        $this->photos('2007-07-14', 4, $this->album('Disney Juillet 2007', 'voyage'), [], [48.870, 2.774]);
        $this->photos('2008-12-06', 4, $this->album('Disney Decembre 2008', 'voyage'));
        $this->assertNotContains('serie-disney', $this->keys($this->me));
        $this->photos('2010-05-14', 4, null, [], [48.872, 2.780]);
        $this->assertContains('serie-disney', $this->keys($this->me));
        $disney = collect(app(ThemeRecaps::class)->available($this->me))->firstWhere('key', 'serie-disney');
        $this->assertSame(['Disney, d’année en année', 2007, 2010, 12], [$disney['title'], $disney['from'], $disney['to'], count($disney['ids'])]);
        $this->actingAs($this->me)->getJson('/recaps/theme/lieu-montigny-les-metz')->assertOk();
    }

    /** Deux visionnages ne montrent pas les mêmes photos ; les années, si. */
    public function test_la_selection_varie_d_une_fois_a_l_autre(): void
    {
        $this->noels([1995, 1996, 1997], 12);
        Cache::flush();
        $seen = [];
        foreach (range(1, 4) as $i) {
            $photos = array_filter($this->actingAs($this->me)->getJson('/recaps/theme/noel')->json('slides'), fn ($s) => $s['type'] === 'photo');
            $this->assertSame(['1995' => 4, '1996' => 4, '1997' => 4], array_count_values(array_column($photos, 'chapter')));
            $seen[] = implode(',', array_column($photos, 'media_id'));
        }
        $this->assertGreaterThan(1, count(array_unique($seen)));
    }
}
