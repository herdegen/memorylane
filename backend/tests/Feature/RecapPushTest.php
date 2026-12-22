<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Notifications\Push\MonthlyRecapReady;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Récap du mois en notification : un seul, jamais deux fois le même, réglable. */
class RecapPushTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-05 11:00', 'Europe/Paris'));
        Notification::fake();
        $this->user = User::factory()->create(['role' => 'admin']);
        $this->user->updatePushSubscription('https://push.example.org/me', 'k', 't');
        $this->user->setPreference('push', ['social' => true, 'birthdays' => true, 'digest' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function album(string $name, string $date, int $photos, ?string $precision = null): Album
    {
        $album = Album::factory()->create(['user_id' => $this->user->id, 'name' => $name]);
        foreach (range(1, $photos) as $i) {
            $m = Media::factory()->photo()->create(['user_id' => $this->user->id, 'taken_at' => $date]);
            if ($precision) {
                $m->forceFill(['taken_at_precision' => $precision])->save();
            }
            $album->media()->attach($m->id, ['order' => $i]);
        }

        return $album;
    }

    public function test_un_album_d_il_y_a_trente_ans_ce_mois_ci(): void
    {
        $album = $this->album('Metz sous la neige', '1996-12-10', 8);
        $this->album('Décembre 2003', '2003-12-10', 12);          // 23 ans : moins rond
        $this->album('Scans vers 1986', '1986-12-01', 9, 'year'); // date approximative
        $this->album('L’an dernier', '2025-12-24', 20);
        $this->album('Trop peu', '2006-12-24', 3);

        $this->artisan('memorylane:recap-push')->assertSuccessful();

        Notification::assertSentTo($this->user, MonthlyRecapReady::class, function (MonthlyRecapReady $n) use ($album) {
            $data = $n->toWebPush($this->user, $n)->toArray();
            $this->assertSame('Il y a 30 ans ce mois-ci', $data['title']);
            $this->assertSame('Metz sous la neige : 8 photos à revoir', $data['body']);

            return $data['data']['url'] === "/albums/{$album->id}";
        });

        // Une seconde fois dans le mois : rien. Le mois suivant sans matière : rien.
        $this->artisan('memorylane:recap-push')->assertSuccessful();
        Notification::assertSentToTimes($this->user, MonthlyRecapReady::class, 1);
    }

    public function test_un_proche_au_fil_des_ans_le_mois_de_son_anniversaire(): void
    {
        $mother = Person::factory()->create(['user_id' => $this->user->id, 'name' => 'Christine H', 'first_name' => 'Christine', 'birth_date' => '1958-12-20', 'death_date' => null]);
        $me = Person::factory()->create(['user_id' => $this->user->id, 'birth_date' => '1988-06-16', 'mother_id' => $mother->id]);
        $this->user->update(['person_id' => $me->id]);
        foreach (range(2001, 2006) as $year) {
            $m = Media::factory()->photo()->create(['user_id' => $this->user->id, 'taken_at' => "$year-07-01"]);
            $m->people()->attach($mother->id);
            // Il faut VOIR la personne : son visage est reconnu.
            \App\Models\DetectedFace::create(['media_id' => $m->id, 'person_id' => $mother->id, 'status' => 'matched', 'provider' => 'insightface',
                'confidence' => 0.9, 'bounding_box' => ['x' => 10, 'y' => 10, 'width' => 10, 'height' => 10]]);
        }

        $this->artisan('memorylane:recap-push')->assertSuccessful();

        Notification::assertSentTo($this->user, MonthlyRecapReady::class, fn (MonthlyRecapReady $n) => $n->recap['type'] === 'years'
            && $n->recap['url'] === '/recaps?voir='.urlencode("years:{$mother->id}")
            && $n->text()[0] === 'Christine au fil des ans');
    }

    public function test_reglages_respectes_et_essai_limite_aux_admins(): void
    {
        $this->album('Noël 1996', '1996-12-24', 8);
        $member = User::factory()->create(['role' => 'user']);
        $member->updatePushSubscription('https://push.example.org/m', 'k', 't');
        $member->setPreference('push', ['social' => true, 'birthdays' => true, 'digest' => true]);
        $this->user->setPreference('push', ['social' => true, 'birthdays' => true, 'digest' => true, 'recaps' => false]);

        $this->artisan('memorylane:recap-push')->assertSuccessful();
        $this->artisan('memorylane:recap-push --dry-run')->assertSuccessful();
        Notification::assertNothingSent();
        $this->assertNull($this->user->fresh()->preferences['recap_push'] ?? null);

        $this->actingAs($this->user)->putJson('/push/preferences', ['social' => true, 'birthdays' => true, 'digest' => true, 'recaps' => true])
            ->assertOk()->assertJsonPath('preferences.recaps', true);
    }
}
