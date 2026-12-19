<?php

namespace App\Notifications\Push;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/** « Marie a accepté : « Y » est partagé avec Famille Z » — à qui l'a demandé. */
class AlbumShareAccepted extends PushNotification
{
    public function __construct(
        public string $actorFirstName,
        public string $albumName,
        public string $albumId,
        public string $householdName,
    ) {}

    public static function category(): string
    {
        return 'social';
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return $this->message(
            __('Album partagé'),
            __(':name a accepté : l\'album « :album » est partagé avec :circle.', ['name' => $this->actorFirstName, 'album' => $this->albumName, 'circle' => $this->householdName]),
            "/albums/{$this->albumId}",
            "album-share-accepted-{$this->albumId}",
        );
    }
}
