<?php

namespace App\Notifications\Push;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/** Le récap du mois : « Il y a 30 ans ce mois-ci — Noël 1996, 31 photos à revoir ». */
class MonthlyRecapReady extends PushNotification
{
    /** @param array{type: string, key: string, url: string, name: string, count: int, years: int} $recap */
    public function __construct(public array $recap) {}

    public static function category(): string
    {
        return 'recaps';
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        [$title, $body] = $this->text();

        // Deux jours : un souvenir n'est pas à la minute près.
        return $this->message($title, $body, $this->recap['url'], 'recap-'.$this->recap['key'], 172800);
    }

    /** @return array{0: string, 1: string} */
    public function text(): array
    {
        $r = $this->recap;

        return match ($r['type']) {
            'album' => [
                __('Il y a :years ans ce mois-ci', ['years' => $r['years']]),
                trans_choice(':name : :count photo à revoir|:name : :count photos à revoir', $r['count'], ['name' => $r['name']]),
            ],
            'years' => [
                __(':name au fil des ans', ['name' => $r['name']]),
                trans_choice('Une photo par année, sur :count année. C’est le mois de son anniversaire !|Une photo par année, sur :count années. C’est le mois de son anniversaire !', $r['count']),
            ],
            'theme' => [
                $r['name'],
                ! empty($r['new'])
                    ? trans_choice(':count nouvelle photo depuis la dernière fois.|:count nouvelles photos depuis la dernière fois.', $r['new'])
                    : __(':count photos, de :from à :to.', ['count' => $r['count'], 'from' => $r['from'], 'to' => $r['to']]),
            ],
            default => [
                __('L’année :year dans la mémoire familiale', ['year' => $r['name']]),
                __('Les plus belles photos retrouvées cette année, en deux minutes.'),
            ],
        };
    }
}
