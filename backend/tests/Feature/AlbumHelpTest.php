<?php

namespace Tests\Feature;

use App\Mail\AlbumHelpMail;
use App\Models\Album;
use App\Models\AlbumHelpRequest;
use App\Models\DetectedFace;
use App\Models\Household;
use App\Models\Media;
use App\Models\Person;
use App\Models\User;
use App\Models\VoiceNote;
use App\Notifications\Push\AlbumHelpRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** « Demander de l'aide » : mail à un proche → « Qui est-ce ? » de l'album → raconter les photos. */
class AlbumHelpTest extends TestCase
{
    use RefreshDatabase;

    private User $matthieu;

    private User $vincent;

    private User $etranger;

    private Album $album;

    private Media $photo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        Mail::fake();
        Notification::fake();
        $this->withoutVite();

        $this->matthieu = User::factory()->create(['name' => 'Matthieu H', 'role' => 'admin']);
        $this->vincent = User::factory()->create(['name' => 'Vincent H']);
        $this->etranger = User::factory()->create(['name' => 'Zoé X']);
        $famille = Household::factory()->create(['created_by' => $this->matthieu->id]);
        $famille->members()->attach([$this->matthieu->id, $this->vincent->id]);
        Household::factory()->create(['created_by' => $this->etranger->id])->members()->attach($this->etranger->id);

        $this->album = Album::factory()->create(['user_id' => $this->matthieu->id, 'name' => 'Jeunesse']);
        $this->photo = Media::factory()->create(['user_id' => $this->matthieu->id, 'type' => 'photo']);
        $this->album->media()->attach($this->photo->id, ['order' => 0]);
    }

    private function unknownFace(): DetectedFace
    {
        return DetectedFace::create(['media_id' => $this->photo->id, 'bounding_box' => ['x' => 10, 'y' => 10, 'width' => 20, 'height' => 20], 'status' => 'unmatched', 'provider' => 'test', 'confidence' => 0.9]);
    }

    private function ask(array $data = [])
    {
        return $this->actingAs($this->matthieu)->postJson("/albums/{$this->album->id}/help", $data + ['user_ids' => [$this->vincent->id]]);
    }

    public function test_la_liste_propose_les_membres_de_mes_cercles_meme_a_un_admin(): void
    {
        $people = $this->actingAs($this->matthieu)->getJson("/albums/{$this->album->id}/help/candidates")->assertOk()->json('people');

        $this->assertSame([$this->vincent->id], array_column($people, 'id'));
        $this->assertFalse($people[0]['has_access']);
    }

    public function test_la_demande_part_par_mail_et_ouvre_l_album(): void
    {
        $this->actingAs($this->vincent)->get("/albums/{$this->album->id}/completer")->assertForbidden();

        $this->ask(['message' => 'Tu te souviens ?'])->assertCreated();

        Mail::assertQueued(AlbumHelpMail::class, fn ($m) => $m->hasTo($this->vincent->email) && $m->help->message === 'Tu te souviens ?');
        $push = (new AlbumHelpRequested('Matthieu', 'Jeunesse', $this->album->id))->toWebPush($this->vincent, new AlbumHelpRequested('Matthieu', 'Jeunesse', $this->album->id))->toArray();
        $this->assertSame("/albums/{$this->album->id}/aider", $push['data']['url']);
        $this->assertTrue($this->album->fresh()->isAccessibleBy($this->vincent->fresh()));

        // Pas deux fois la même demande dans la foulée.
        $this->ask()->assertStatus(422);
        Mail::assertQueuedCount(1);
    }

    public function test_hors_de_mes_cercles_ou_sans_voir_l_album_impossible(): void
    {
        $this->ask(['user_ids' => [$this->etranger->id]])->assertStatus(422);
        $this->actingAs($this->etranger)->postJson("/albums/{$this->album->id}/help", ['user_ids' => [$this->vincent->id]])->assertForbidden();
        $this->actingAs($this->etranger)->get("/albums/{$this->album->id}/aider")->assertForbidden();
        Mail::assertNothingQueued();
        $this->assertSame(0, AlbumHelpRequest::count());
    }

    public function test_le_mail_se_compose(): void
    {
        $this->unknownFace();
        \App\Models\AlbumAccess::create(['album_id' => $this->album->id, 'user_id' => $this->vincent->id, 'granted_by' => $this->matthieu->id]);
        $help = AlbumHelpRequest::create(['album_id' => $this->album->id, 'user_id' => $this->vincent->id, 'requester_id' => $this->matthieu->id, 'message' => 'Un <b>mot</b>']);

        $mail = new AlbumHelpMail($help);
        $mail->assertHasSubject('Matthieu a besoin de toi pour l’album « Jeunesse »');
        $mail->assertHasReplyTo($this->matthieu->email);
        $mail->assertSeeInHtml('Un &lt;b&gt;mot&lt;/b&gt;', false);
        $mail->assertSeeInHtml("/albums/{$this->album->id}/aider", false);
        $mail->assertSeeInHtml('1 visage');
        $mail->assertSeeInText("/albums/{$this->album->id}/aider");
    }

    public function test_le_bouton_mene_au_qui_est_ce_puis_aux_souvenirs(): void
    {
        $face = $this->unknownFace();
        $this->ask()->assertCreated();

        $this->actingAs($this->vincent)->get("/albums/{$this->album->id}/aider")->assertRedirect(route('quests.faces', ['album' => $this->album->id]));
        $this->assertNotNull(AlbumHelpRequest::sole()->opened_at);
        $this->get(route('quests.faces', ['album' => $this->album->id]))->assertInertia(fn ($p) => $p->where('helping', true));
        $this->get("/albums/{$this->album->id}/completer")->assertInertia(fn ($p) => $p->component('Albums/Help', false)
            ->where('ask.by', 'Matthieu')->has('photos', 1)->where('photos.0.faces.0.id', $face->id));

        // Plus personne à nommer : directement les photos.
        $face->update(['status' => 'matched', 'person_id' => Person::factory()->create(['user_id' => $this->matthieu->id])->id]);
        $this->get("/albums/{$this->album->id}/aider")->assertRedirect(route('albums.help.show', $this->album));
    }

    public function test_un_souvenir_peut_s_ecrire(): void
    {
        $this->ask()->assertCreated();

        $this->actingAs($this->vincent)->postJson("/media/{$this->photo->id}/voice-notes", [])->assertStatus(422);
        $note = $this->postJson("/media/{$this->photo->id}/voice-notes", ['body' => 'C’était à Royan.'])->assertCreated()
            ->assertJsonPath('voice_note.body', 'C’était à Royan.')->assertJsonPath('voice_note.url', null)->json('voice_note');

        $this->get("/voice-notes/{$note['id']}/file")->assertNotFound();
        $this->assertSame(0, $this->photo->recordedNotes()->count());
        $this->deleteJson("/voice-notes/{$note['id']}")->assertOk();
        $this->assertSame(0, VoiceNote::count());
    }

    public function test_le_lien_de_connexion_ramene_a_la_page_du_mail(): void
    {
        $this->get("/albums/{$this->album->id}/aider")->assertRedirect('/login');

        $this->get(\App\Notifications\MagicLoginLink::urlFor($this->matthieu))->assertRedirect(url("/albums/{$this->album->id}/aider"));
    }

    public function test_je_ne_sais_pas_laisse_le_visage_aux_autres_pas_de_la_famille_le_retire(): void
    {
        $face = $this->unknownFace();
        $this->ask()->assertCreated();
        $left = fn (User $u) => count($this->actingAs($u->fresh())->getJson("/quests/faces/next?album={$this->album->id}")->assertOk()->json('questions'));
        $answer = ['question_type' => 'face_identify', 'subject_id' => $face->id];

        $this->actingAs($this->vincent)->postJson('/quests/answer', $answer + ['answer_kind' => 'dont_know'])->assertCreated();
        $this->assertSame([0, 1], [$left($this->vincent), $left($this->matthieu)]);

        $this->actingAs($this->matthieu)->postJson('/quests/answer', $answer + ['answer_kind' => 'no', 'payload' => ['reason' => 'stranger']])->assertCreated();
        $this->assertSame(0, $left($this->matthieu));
    }
}
