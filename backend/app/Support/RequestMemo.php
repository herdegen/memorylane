<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Mémoire le temps d'une page : une lecture lourde demandée par plusieurs
 * services (l'arbre entier, les albums visibles) n'est faite qu'une fois.
 *
 * Jamais périmée : vidée à la moindre écriture en base, et active seulement
 * pendant l'affichage d'une page (GET) — ni commandes, ni tâches de fond, ni
 * enregistrements.
 */
class RequestMemo
{
    /** @var array<string, mixed> */
    private array $values = [];

    public static function remember(string $key, \Closure $compute): mixed
    {
        if (! app()->bound('request') || ! request()->isMethod('GET') || ! request()->route()) {
            return $compute();
        }
        $memo = app(self::class);
        if (! array_key_exists($key, $memo->values)) {
            $value = $compute();
            $memo->values[$key] = $value;
        }

        return $memo->values[$key];
    }

    public function flush(): void
    {
        $this->values = [];
    }

    /** À appeler une fois au démarrage. */
    public static function flushOnWrite(): void
    {
        $flush = fn () => app()->resolved(self::class) ? app(self::class)->flush() : null;
        DB::listen(function ($query) use ($flush) {
            if (! preg_match('/^\s*(select|with|set|show)\b/i', $query->sql)) {
                $flush();
            }
        });
        // Début de chaque requête HTTP (utile aux tests, qui en enchaînent plusieurs).
        app('events')->listen([\Illuminate\Routing\Events\RouteMatched::class, \Illuminate\Database\Events\TransactionRolledBack::class], $flush);
    }
}
