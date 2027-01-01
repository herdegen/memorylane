<?php

namespace App\Mail;

use App\Models\AlbumHelpRequest;
use App\Models\Media;
use App\Services\QuestService;
use App\Services\S3Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * « Matthieu a besoin de toi » : un proche demande de nommer les visages et de
 * raconter les photos d'un album. Le bouton mène à la page qui montre les
 * photos une par une. Vignettes embarquées : rien n'est public.
 */
class AlbumHelpMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Demande ou album supprimés entre-temps : plus rien à envoyer. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public AlbumHelpRequest $help) {}

    public function envelope(): Envelope
    {
        $requester = $this->help->requester;

        return new Envelope(
            // Répondre au mail écrit à la personne qui demande, pas au site.
            replyTo: $requester?->email ? [new Address($requester->email, $requester->name)] : [],
            subject: __(':name a besoin de toi pour l’album « :album »', ['name' => $this->requesterName(), 'album' => $this->help->album->name]),
        );
    }

    public function content(): Content
    {
        $album = $this->help->album;
        $user = $this->help->user;
        $pending = app(QuestService::class)->pendingFacesByMedia($user, $album);

        return new Content(
            view: 'mail.album-help',
            text: 'mail.album-help-text',
            with: [
                'firstName' => strtok($user->name, ' '),
                'requesterName' => $this->requesterName(),
                'albumName' => $album->name,
                'personalMessage' => $this->help->message,
                'photoCount' => $album->media()->where('type', 'photo')->count(),
                'faceCount' => array_sum($pending),
                'thumbs' => $this->thumbs(array_keys($pending)),
                'url' => route('albums.help.open', $album),
            ],
        );
    }

    private function requesterName(): string
    {
        return strtok((string) $this->help->requester?->name, ' ') ?: __('Un proche');
    }

    /**
     * Quatre photos de l'album, d'abord celles où il reste des visages à nommer.
     *
     * @return list<string> images JPEG
     */
    private function thumbs(array $preferred): array
    {
        $photos = $this->help->album->media()->where('type', 'photo')->where('is_document', false)->with('conversions')->get()
            ->sortBy(fn (Media $m) => in_array($m->id, $preferred, true) ? 0 : 1)->take(4);
        $disk = Storage::disk(app(S3Service::class)->getDisk());

        return $photos->map(function (Media $m) use ($disk) {
            $path = $m->conversions->firstWhere('conversion_name', 'small')?->file_path
                ?? $m->conversions->firstWhere('conversion_name', 'thumbnail')?->file_path;

            return $path ? rescue(fn () => $disk->get($path), null, false) : null;
        })->filter()->values()->all();
    }
}
