<?php

namespace App\Notifications\Push;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/** « Marie demande à partager « Y » avec Famille Z » — au propriétaire de l'album. */
class AlbumShareRequested extends PushNotification
{
    public function __construct(
        public string $actorFirstName,
        public string $albumName,
        public string $householdName,
    ) {}

    public static function category(): string
    {
        return 'social';
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return $this->message(
            __('Demande de partage'),
            __(':name aimerait partager votre album « :album » avec :circle.', ['name' => $this->actorFirstName, 'album' => $this->albumName, 'circle' => $this->householdName]),
            '/albums',
            'album-share-request',
        );
    }
}
