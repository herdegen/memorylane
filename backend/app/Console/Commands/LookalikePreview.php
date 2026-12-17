<?php

namespace App\Console\Commands;

use App\Models\Person;
use App\Models\User;
use App\Services\LookalikeService;
use Illuminate\Console\Command;

/**
 * Aperçu de « Qui ressemble à qui ? » sur les vraies données, jour par jour,
 * tel que le verrait un compte : personne du jour, ses sosies (distance entre
 * centres, note de jeu, lien de parenté) et la paire de photos. Ne dépend pas
 * du réglage LOOKALIKE_ENABLED (sert justement à valider avant de l'activer).
 */
class LookalikePreview extends Command
{
    protected $signature = 'faces:lookalike-preview
        {--user= : e-mail du compte lecteur}
        {--days=30 : nombre de jours à partir d\'aujourd\'hui}
        {--from= : premier jour (AAAA-MM-JJ, défaut : aujourd\'hui)}
        {--circle= : id du cercle (défaut : cercle courant du compte)}
        {--pairs=10 : paires les plus proches de la famille à lister (0 = aucune)}
        {--max= : seuil de distance entre centres à essayer (défaut : LOOKALIKE_MAX_DISTANCE)}';

    protected $description = 'Aperçu jour par jour de « Qui ressemble à qui ? » pour un compte';

    public function handle(LookalikeService $lookalikes): int
    {
        $user = User::where('email', $this->option('user'))->first();
        if (! $user) {
            $this->error('Compte introuvable : --user=<email>.');

            return self::FAILURE;
        }
        if ($circle = $this->option('circle')) {
            if (! collect($user->circles())->contains('id', $circle)) {
                $this->error("Ce compte n'est pas membre du cercle {$circle}.");

                return self::FAILURE;
            }
            $user = $user->inCircle($circle);
        }
        if (config('memorylane.faces.engine') !== 'insightface') {
            $this->warn('Moteur de visages ≠ insightface : seuils non calibrés, la carte resterait masquée.');
        }
        if (! config('memorylane.lookalike.enabled')) {
            $this->line('<comment>Réglage LOOKALIKE_ENABLED coupé : la carte n\'apparaît pas encore sur l\'accueil.</comment>');
        }
        if ($this->option('max') !== null) {
            config(['memorylane.lookalike.max_distance' => (float) $this->option('max')]);
        }
        auth()->setUser($user);

        $started = microtime(true);
        $model = $lookalikes->model($user);
        $names = Person::withTrashed()->whereIn('id', array_keys($model['centres']))->pluck('name', 'id');
        $circleName = $user->currentCircle()?->name ?? 'répertoire commun';

        $this->info(sprintf(
            '%s — cercle « %s » : %d personnes avec un centre (≥ %d visages), %d candidates (sosie ≤ %.2f), meilleure paire %s. Calcul : %.1f s.',
            $user->name, $circleName, count($model['centres']), config('memorylane.lookalike.min_faces'),
            count($model['neighbours']), config('memorylane.lookalike.max_distance'),
            $model['best'] !== null ? number_format($model['best'], 3) : '—', microtime(true) - $started,
        ));

        if (($limit = (int) $this->option('pairs')) > 0) {
            $pairs = [];
            foreach ($model['neighbours'] as $id => $list) {
                foreach ($list as [$other, $distance]) {
                    if (strcmp($id, $other) < 0) {
                        $pairs[] = [$id, $other, $distance];
                    }
                }
            }
            usort($pairs, fn ($a, $b) => $a[2] <=> $b[2]);
            $this->newLine();
            $this->line("<options=bold>Paires les plus proches de la famille</>");
            foreach (array_slice($pairs, 0, $limit) as [$a, $b, $distance]) {
                $this->line(sprintf('  %.3f  note %.2f  %s ↔ %s', $distance, $lookalikes->note($distance, $model['best']), $names[$a] ?? $a, $names[$b] ?? $b));
            }
        }

        $day = $this->option('from') ? \Carbon\Carbon::parse($this->option('from')) : now();
        $seen = [];
        for ($i = 0, $days = max(1, (int) $this->option('days')); $i < $days; $i++, $day = $day->copy()->addDay()) {
            $this->newLine();
            $plan = $lookalikes->plan($user, $day, $model);
            if (! $plan) {
                $this->line($day->toDateString().'  (aucun candidat)');

                continue;
            }
            $card = $lookalikes->render($user, $plan);
            $centre = $model['centres'][$plan['person_id']];
            // Nouveau tour possible : une personne peut revenir avant que tous soient repassés.
            $again = isset($seen[$plan['person_id']]) ? '  ⟲ vue le '.$seen[$plan['person_id']] : '';
            $seen[$plan['person_id']] ??= $day->toDateString();
            $this->line(sprintf(
                '<options=bold>%s  %s</> (%d visages %s)%s',
                $day->toDateString(), $names[$plan['person_id']] ?? $plan['person_id'], $centre['faces'],
                $centre['verified_only'] ? 'vérifiés' : 'dont identifications auto', $again,
            ));
            $relations = collect($card['lookalikes'] ?? [])->keyBy('id');
            foreach ($plan['lookalikes'] as $n => $l) {
                $shown = $relations->get($l['id']);
                $this->line(sprintf(
                    '   %d. %-32s %.3f  note %.2f  %-17s %s',
                    $n + 1, $names[$l['id']] ?? $l['id'], $l['distance'], $l['note'],
                    $shown['label'] ?? '', $shown['relation'] ?? '(lien non nommé)',
                ));
            }
            if ($card['pair'] ?? null) {
                [$a, $b] = $card['pair'];
                $this->line(sprintf(
                    '   photos : /media/%s (%s) ↔ /media/%s (%s), distance visage-visage %.3f',
                    $a['media_id'], $a['year'] ?? 's.d.', $b['media_id'], $b['year'] ?? 's.d.', $plan['pair'][2],
                ));
            } else {
                $this->line('   photos : aucune paire');
            }
        }

        return self::SUCCESS;
    }
}
