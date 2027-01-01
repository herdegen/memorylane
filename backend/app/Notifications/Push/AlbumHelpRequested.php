<?php

namespace App\Notifications\Push;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/** « Matthieu a besoin de vous pour compléter l'album X ». */
class AlbumHelpRequested extends PushNotification
{
    public function __construct(
        public string $actorFirstName,
        public string $albumName,
        public string $albumId,
    ) {}

    public static function category(): string
    {
        return 'social';
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return $this->message(
            __('Un coup de main ?'),
            __(':name a besoin de vous pour compléter l\'album « :album ».', ['name' => $this->actorFirstName, 'album' => $this->albumName]),
            "/albums/{$this->albumId}/aider",
            "album-help-{$this->albumId}",
            7 * 86400,
        );
    }
}
