<?php

namespace App\Services;

use App\Models\Story;
use App\Models\StoryVersion;
use App\Models\User;

/**
 * Historique des histoires : un instantané complet à chaque enregistrement,
 * au format du formulaire d'édition (ce qui permet d'y revenir tel quel).
 * Rien n'est jamais écrasé sans laisser de trace.
 */
class StoryVersions
{
    /** L'histoire telle qu'elle est, au format du formulaire. */
    public function snapshot(Story $story): array
    {
        $story->load(['people', 'chapters', 'questions']);

        return [
            'title' => $story->title,
            'summary' => $story->summary,
            'kind' => $story->kind,
            'credits' => $story->credits,
            'sensitive' => (bool) $story->sensitive,
            'disagreements' => $story->disagreements,
            'album_id' => $story->album_id,
            'people' => $story->people->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'role' => $p->pivot->role, 'is_main' => (bool) $p->pivot->is_main,
            ])->values()->all(),
            'chapters' => $story->chapters->map(fn ($c) => [
                'title' => $c->title, 'when_label' => $c->when_label, 'blocks' => array_values($c->blocks ?? []),
            ])->values()->all(),
            'questions' => $story->questions->map(fn ($q) => ['id' => $q->id, 'text' => $q->text])->values()->all(),
        ];
    }

    /**
     * Histoire écrite avant l'historique : sa version d'origine est gardée
     * avant la première modification (attribuée à son auteur).
     */
    public function ensureBaseline(Story $story): void
    {
        if (! $story->versions()->exists()) {
            StoryVersion::create([
                'story_id' => $story->id,
                'user_id' => $story->user_id,
                'reason' => 'initial',
                'snapshot' => $this->snapshot($story),
                'created_at' => $story->updated_at ?? now(),
            ]);
        }
    }

    /** Enregistre l'état actuel ; rien si rien n'a changé depuis la dernière version. */
    public function record(Story $story, ?User $user, string $reason = 'edit', ?StoryVersion $from = null): ?StoryVersion
    {
        $snapshot = $this->snapshot($story);
        $last = $story->versions()->first();
        if ($last && $reason === 'edit' && $this->comparable($last->snapshot) === $this->comparable($snapshot)) {
            return null;
        }

        return StoryVersion::create([
            'story_id' => $story->id,
            'user_id' => $user?->id,
            'reason' => $reason,
            'restored_from_id' => $from?->id,
            'snapshot' => $snapshot,
            'created_at' => now(),
        ]);
    }

    /**
     * Ce qui a changé d'une version à la suivante, en mots simples :
     * titre, résumé, chapitres ajoutés / retirés / modifiés, personnes.
     *
     * @return list<string>
     */
    public function changes(?array $before, array $after): array
    {
        if ($before === null) {
            return [];
        }
        $out = [];
        if (($before['title'] ?? null) !== ($after['title'] ?? null)) {
            $out[] = __('Titre modifié');
        }
        if (($before['summary'] ?? null) !== ($after['summary'] ?? null)) {
            $out[] = __('Résumé modifié');
        }
        $titles = fn ($s) => collect($s['chapters'] ?? [])->pluck('title');
        $added = $titles($after)->diff($titles($before));
        $removed = $titles($before)->diff($titles($after));
        foreach ($added as $t) {
            $out[] = __('Chapitre ajouté : :title', ['title' => $t]);
        }
        foreach ($removed as $t) {
            $out[] = __('Chapitre retiré : :title', ['title' => $t]);
        }
        $old = collect($before['chapters'] ?? [])->keyBy('title');
        foreach ($after['chapters'] ?? [] as $c) {
            if ($old->has($c['title']) && $this->comparable(['c' => $old[$c['title']]]) !== $this->comparable(['c' => $c])) {
                $out[] = __('Chapitre modifié : :title', ['title' => $c['title']]);
            }
        }
        if (collect($before['people'] ?? [])->pluck('id')->sort()->values()->all() !== collect($after['people'] ?? [])->pluck('id')->sort()->values()->all()) {
            $out[] = __('Personnes modifiées');
        }
        if ($this->comparable(['q' => $before['questions'] ?? []]) !== $this->comparable(['q' => $after['questions'] ?? []])) {
            $out[] = __('Questions modifiées');
        }
        if (! $out && $this->comparable($before) !== $this->comparable($after)) {
            $out[] = __('Détails modifiés');
        }

        return $out;
    }

    /** Nombre de mots du texte (titre de chapitre + blocs texte et citation). */
    public function words(array $snapshot): int
    {
        $text = collect($snapshot['chapters'] ?? [])->flatMap(fn ($c) => collect($c['blocks'] ?? [])->pluck('text'))->filter()->implode(' ');

        return str_word_count(strip_tags($text), 0, 'àâäéèêëîïôöùûüçÀÂÄÉÈÊËÎÏÔÖÙÛÜÇœŒ’\'-');
    }

    /**
     * Forme comparable : sans les noms affichés (une fiche renommée n'est pas
     * une modification de l'histoire), clés triées (jsonb les réordonne).
     */
    private function comparable(array $snapshot): array
    {
        $snapshot['people'] = collect($snapshot['people'] ?? [])->map(fn ($p) => array_diff_key($p, ['name' => 1]))->all();
        $sort = function (array $a) use (&$sort): array {
            if (! array_is_list($a)) {
                ksort($a);
            }

            return array_map(fn ($v) => is_array($v) ? $sort($v) : $v, $a);
        };

        return $sort($snapshot);
    }
}
