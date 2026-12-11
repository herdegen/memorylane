<?php

namespace App\Notifications\Push;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/** « Marie vous invite dans « X » » — au compte invité, qui accepte ou refuse sur son accueil. */
class CircleInvitationReceived extends PushNotification
{
    public function __construct(
        public string $actorFirstName,
        public string $householdName,
        public string $householdId,
    ) {}

    public static function category(): string
    {
        return 'social';
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return $this->message(
            __('Invitation dans un cercle'),
            __(':name vous invite dans « :circle ».', ['circle' => $this->householdName, 'name' => $this->actorFirstName]),
            '/dashboard',
            "circle-invitation-{$this->householdId}",
        );
    }
}
