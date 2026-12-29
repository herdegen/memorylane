<?php

namespace App\Providers;

use App\Models\Album;
use App\Models\Household;
use App\Models\Media;
use App\Policies\AlbumPolicy;
use App\Policies\HouseholdPolicy;
use App\Policies\MediaPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Heure de démarrage du processus : un worker de file la garde en
        // mémoire, ce qui prouve après un déploiement qu'il tourne bien avec
        // le nouveau code (cf. memorylane:deploy-probe).
        $this->app->instance('memorylane.booted_at', microtime(true));
        // Analyse des visages en double : calculée une fois par requête (la
        // page admin la consulte pour chaque cellule du tableau).
        $this->app->scoped(\App\Services\Vision\DuplicateFaceResolver::class);
        // Familles et famille référente des fiches communes : une fois par requête.
        $this->app->scoped(\App\Services\SharedFiches::class);
        // Partage par branche : racines du compte mémorisées pour la requête.
        $this->app->scoped(\App\Services\BranchAccess::class);
        $this->app->scoped(\App\Support\RequestMemo::class);
        $this->app->singleton(\Inertia\ResponseFactory::class, \App\Support\FastInertia::class);

    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Support\RequestMemo::flushOnWrite();

        // Recherche sans accents ni casse (« gael » → « Gaël ») : cf. App\Support\Unaccent.
        foreach ([\Illuminate\Database\Query\Builder::class, \Illuminate\Database\Eloquent\Builder::class] as $builder) {
            $builder::macro('whereUnaccentLike', function (string|array $columns, string $term) {
                return \App\Support\Unaccent::apply($this, $columns, $term);
            });
            $builder::macro('orWhereUnaccentLike', function (string|array $columns, string $term) {
                return \App\Support\Unaccent::apply($this, $columns, $term, 'or');
            });
        }

        // Trace de chaque envoi push (réussi ou non), par appareil.
        \Illuminate\Support\Facades\Event::listen(\NotificationChannels\WebPush\Events\NotificationSent::class, [\App\Listeners\RecordPushResult::class, 'sent']);
        \Illuminate\Support\Facades\Event::listen(\NotificationChannels\WebPush\Events\NotificationFailed::class, [\App\Listeners\RecordPushResult::class, 'failed']);

        // En prod : migrate:fresh/refresh/reset/rollback et db:wipe interdits
        // (incident du 07/10 : rollback qui a supprimé une table).
        DB::prohibitDestructiveCommands($this->app->isProduction());

        // Dev sur une copie des données réelles : aucun mail ne doit partir.
        if (config('mail.force_log')) {
            foreach (array_keys(config('mail.mailers')) as $mailer) {
                config(["mail.mailers.{$mailer}" => ['transport' => 'log']]);
            }
        }

        // Tableau de bord des tâches de fond (/horizon) : admins seulement.
        \Laravel\Horizon\Horizon::auth(fn ($request) => (bool) $request->user()?->isAdmin()
            && ! ($request->hasSession() && $request->session()->has('tv_device_id')));

        Gate::policy(Album::class, AlbumPolicy::class);
        Gate::policy(Media::class, MediaPolicy::class);
        Gate::policy(Household::class, HouseholdPolicy::class);
    }
}
