<?php

namespace App\Notifications\Push;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * « Marie a ajouté 5 photos à votre album « Y » » — au propriétaire d'un
 * album ouvert aux contributions, quand quelqu'un d'autre y ajoute des éléments.
 */
class AlbumMediaContributed extends PushNotification
{
    public function __construct(
        public string $actorFirstName,
        public string $albumName,
        public string $albumId,
        public int $count,
    ) {}

    public static function category(): string
    {
        return 'social';
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return $this->message(
            __('« :name »', ['name' => $this->albumName]),
            trans_choice(':name a ajouté un élément à votre album.|:name a ajouté :count éléments à votre album.', $this->count, ['name' => $this->actorFirstName]),
            "/albums/{$this->albumId}",
            "album-contribution-{$this->albumId}",
        )->renotify();
    }
}
