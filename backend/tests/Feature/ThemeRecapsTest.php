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
            $this->photos($d, 2, $this->album("Gournay $d"), [], [48.86, 2.57]);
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
}
