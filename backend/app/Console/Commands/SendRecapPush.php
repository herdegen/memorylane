<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\Push\MonthlyRecapReady;
use App\Services\MonthlyRecap;
use App\Services\PushNotifier;
use Illuminate\Console\Command;

/**
 * Push « récap du mois » : un par membre et par mois au plus, le premier
 * samedi à 11 h, à ceux qui ont activé la catégorie. Destinataires réglés par
 * RECAP_PUSH_AUDIENCE (admins | everyone).
 */
class SendRecapPush extends Command
{
    protected $signature = 'memorylane:recap-push
        {--user= : Un seul compte (id ou e-mail), quel que soit le réglage des destinataires}
        {--dry-run : Montre le récap choisi, sans rien envoyer ni retenir}';

    protected $description = 'Envoie le récap du mois en notification';

    public function handle(MonthlyRecap $recaps): int
    {
        $today = today(PushNotifier::TIMEZONE);
        $only = $this->option('user');
        $dry = (bool) $this->option('dry-run');
        $sent = 0;

        User::realPeople()
            ->when($only, fn ($q) => $q->where(str_contains($only, '@') ? 'email' : 'id', $only))
            ->when(! $only && config('memorylane.recap_push_audience') !== 'everyone', fn ($q) => $q->where('role', 'admin'))
            ->each(function (User $user) use ($recaps, $today, $dry, &$sent) {
                if (! $dry && (! $user->wantsPush('recaps') || $recaps->sentThisMonth($user, $today))) {
                    return;
                }
                $recap = $recaps->pick($user, $today);
                if (! $recap) {
                    return;
                }
                $push = new MonthlyRecapReady($recap);
                if ($dry) {
                    $this->line("{$user->name} : ".implode(' — ', $push->text())." ({$recap['url']})");

                    return;
                }
                // Retenu d'abord : mieux vaut un récap perdu que deux reçus.
                $recaps->markSent($user, $recap['key'], $today);
                $user->notify($push);
                $sent++;
            });

        $this->info($dry ? 'Essai : rien envoyé.' : "{$sent} récap(s) envoyé(s).");

        return self::SUCCESS;
    }
}
