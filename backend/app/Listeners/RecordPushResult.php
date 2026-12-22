<?php

namespace App\Listeners;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;

/**
 * Résultat de chaque envoi push, appareil par appareil. Un échec ne fait pas
 * échouer la tâche : sans cette trace, il passerait inaperçu.
 */
class RecordPushResult
{
    public function sent(NotificationSent $event): void
    {
        PushSubscription::whereKey($event->subscription->getKey())->toBase()->update(['last_sent_at' => now(), 'last_failed_at' => null]);
    }

    public function failed(NotificationFailed $event): void
    {
        // Abonnement expiré : déjà supprimé, la mise à jour ne touche rien.
        PushSubscription::whereKey($event->subscription->getKey())->toBase()->update(['last_failed_at' => now()]);
        Log::warning('Push non remis', [
            'subscription' => $event->subscription->getKey(),
            // Le service seulement : l'adresse complète permet d'écrire à l'appareil.
            'service' => parse_url((string) $event->subscription->endpoint, PHP_URL_HOST),
            'status' => $event->report->getResponse()?->getStatusCode(),
            'expired' => $event->report->isSubscriptionExpired(),
        ]);
    }
}
