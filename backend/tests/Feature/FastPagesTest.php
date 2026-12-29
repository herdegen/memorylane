<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use App\Support\ReadyProps;
use App\Support\RequestMemo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\PropsResolver;
use Tests\TestCase;

/** Grosses pages : données envoyées d'un bloc, lectures lourdes faites une fois. */
class FastPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_gros_bloc_donne_exactement_le_json_d_inertia(): void
    {
        $user = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $user->id, 'birth_date' => '1950-02-03']);
        $props = [
            'rows' => array_fill(0, 600, ['id' => 1, 'x' => null, 'l' => [], 'd' => now()->startOfDay()]),
            'mixed' => ['person' => $person, 'all' => collect([$person]), 'many' => range(1, 1500)],
            'list' => collect(range(1, 1200))->map(fn ($i) => ['i' => $i]),
            'small' => ['a' => 1],
        ];
        $resolve = fn (array $p) => json_encode((new PropsResolver(Request::create('/x'), 'X'))->resolve([], $p)[0]);

        $this->assertSame($resolve($props), $resolve(array_map(fn ($v) => ReadyProps::from($v), $props)));
        $this->assertIsNotArray(ReadyProps::from($props['rows']));
        $this->assertSame(['a' => 1], ReadyProps::from($props['small']));
    }

    public function test_un_type_d_inertia_au_milieu_est_laisse_a_inertia(): void
    {
        $value = ['big' => range(1, 2000), 'later' => Inertia::optional(fn () => 1)];

        $this->assertSame($value, ReadyProps::from($value));
    }

    public function test_une_donnee_non_demandee_n_est_pas_calculee(): void
    {
        Route::middleware('web')->get('/_essai', fn () => Inertia::render('Dashboard', [
            'a' => fn () => ['ok' => true],
            'b' => fn () => throw new \RuntimeException('ne doit pas être calculée'),
        ]));

        $this->withoutVite()->get('/_essai', [
            'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'Dashboard', 'X-Inertia-Partial-Data' => 'a',
        ])->assertOk()->assertJsonPath('props.a.ok', true)->assertJsonMissingPath('props.b');
    }

    public function test_la_memoire_de_page_se_vide_a_la_moindre_ecriture(): void
    {
        $user = User::factory()->create();
        Route::middleware('web')->match(['get', 'post'], '/_memo', function () use ($user) {
            $n = 0;
            $read = function () use (&$n) {
                return RequestMemo::remember('essai', function () use (&$n) {
                    return ++$n;
                });
            };
            $seen = [$read(), $read()];
            DB::table('users')->where('id', $user->id)->update(['name' => 'Autre']);

            return [...$seen, $read()];
        })->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

        $this->getJson('/_memo')->assertExactJson([1, 1, 2]);
        $this->postJson('/_memo')->assertExactJson([1, 2, 3]); // jamais pendant un enregistrement
    }
}
