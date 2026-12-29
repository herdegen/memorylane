<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Scout\Searchable;

/**
 * Histoire de famille : un récit en chapitres qui concerne une ou plusieurs
 * personnes. Elle suit sa personne principale : qui voit cette fiche peut la
 * lire, une fois publiée (l'auteur et les admins la voient dès le brouillon).
 */
class Story extends Model
{
    use HasUuids, Searchable, SoftDeletes;

    public const KINDS = ['documented', 'memory', 'legend'];

    /** Genres de couverture (mêmes clés que resources/js/utils/bookCover.js). */
    public const COVER_STYLES = ['cloth', 'portrait', 'place', 'art', 'thriller', 'leather', 'print', 'arms'];

    protected $fillable = [
        'cover', 'user_id', 'household_id', 'share_with_families', 'title', 'summary', 'kind', 'credits', 'album_id', 'sensitive', 'uncertain', 'disagreements', 'published_at',
    ];

    public function toSearchableArray(): array
    {
        return [
            'title' => $this->title,
            'summary' => $this->summary,
            // Champs calculés : seulement pour Meilisearch (le moteur
            // « database » des tests cherche dans les colonnes réelles).
            ...(config('scout.driver') === 'meilisearch' ? [
                'people' => $this->people()->pluck('people.name')->all(),
                'text' => $this->chapters()->get()
                    ->map(fn ($c) => $c->title.' '.collect($c->blocks)->pluck('text')->filter()->implode(' '))
                    ->implode("\n"),
            ] : []),
        ];
    }

    protected function casts(): array
    {
        return [
            'cover' => 'array',
            'sensitive' => 'boolean',
            'uncertain' => 'boolean',
            'share_with_families' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function album()
    {
        return $this->belongsTo(Album::class);
    }

    public function chapters()
    {
        return $this->hasMany(StoryChapter::class)->orderBy('position');
    }

    public function people()
    {
        return $this->belongsToMany(Person::class, 'story_person')
            ->withPivot(['is_main', 'role', 'position'])
            ->orderBy('story_person.position');
    }

    public function questions()
    {
        return $this->hasMany(StoryQuestion::class)->orderBy('position');
    }

    /** Versions enregistrées, de la plus récente à la plus ancienne. */
    public function versions()
    {
        return $this->hasMany(StoryVersion::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /** Co-auteurs : ils modifient l'histoire comme son auteur. */
    public function editors()
    {
        return $this->belongsToMany(User::class, 'story_editors')->withPivot('added_by')->withTimestamps();
    }

    public function notes()
    {
        return $this->hasMany(StoryNote::class)->orderBy('created_at');
    }

    /** Histoires lisibles : publiées (ou les siennes), dont la personne principale est visible. */
    public function scopeVisibleTo($query, ?User $user)
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where(fn ($q) => $q->whereNotNull('published_at')->orWhere('user_id', $user->id)
                ->orWhereHas('editors', fn ($e) => $e->where('users.id', $user->id)))
            ->where(fn ($w) => $w
                ->whereHas('people', fn ($p) => $p->where('story_person.is_main', true)->visibleTo($user))
                // Partagée avec les autres familles : lisible par qui voit une de ses personnes.
                ->orWhere(fn ($x) => $x->where('stories.share_with_families', true)
                    ->whereHas('people', fn ($p) => $p->visibleTo($user))));
    }

    /**
     * Histoires du cercle affiché : fiche principale dans le cercle courant
     * (sa famille, ou ce cercle d'amis), comme le reste de l'appli. Pour les
     * listes (accueil, bibliothèque, télé, quêtes, arbre) : un admin ou un
     * membre de plusieurs cercles n'y voit pas les histoires d'un autre
     * groupe. Ouvrir une histoire par son lien reste régi par visibleTo.
     * Plusieurs familles : une histoire reste dans la famille où elle a été
     * écrite, sauf si l'auteur la partage avec les autres familles.
     */
    public function scopeInContext($query, User $user)
    {
        $query->where(fn ($q) => $q->whereNotNull('published_at')->orWhere('user_id', $user->id)
            ->orWhereHas('editors', fn ($e) => $e->where('users.id', $user->id)));

        $main = fn ($p) => $p->where('story_person.is_main', true)->inContext($user);
        $circle = $user->currentCircle();
        if (! $circle || $circle->isFriends()) {
            return $query->whereHas('people', $main);
        }

        // Famille : celles écrites ici, plus celles que leur auteur a rendues
        // visibles dans les autres familles où figure une de leurs personnes.
        return $query->where(fn ($w) => $w
            ->where('stories.household_id', $circle->id)
            ->orWhere(fn ($x) => $x->whereNull('stories.household_id')->whereHas('people', $main))
            ->orWhere(fn ($x) => $x->where('stories.share_with_families', true)
                ->whereHas('people', fn ($p) => $p->inContext($user))));
    }

    public function isVisibleTo(?User $user): bool
    {
        return $user !== null && static::visibleTo($user)->whereKey($this->id)->exists();
    }

    /** L'auteur, ses co-auteurs, les admins et les rôles « modifier toutes les histoires » (celles qu'ils voient). */
    public function canEdit(?User $user): bool
    {
        return $user !== null && ($user->isAdmin() || $this->user_id === $user->id
            || $this->editors()->whereKey($user->id)->exists()
            || ($user->hasPermission('stories.edit') && $this->isVisibleTo($user)));
    }

    /** Choisir les co-auteurs : l'auteur, les admins, les rôles « modifier toutes les histoires ». */
    public function canManageEditors(?User $user): bool
    {
        return $user !== null && ($user->isAdmin() || $this->user_id === $user->id
            || ($user->hasPermission('stories.edit') && $this->isVisibleTo($user)));
    }

    /** Supprimer : l'auteur, les admins, les rôles « supprimer n'importe quelle histoire ». */
    public function canDelete(?User $user): bool
    {
        return $user !== null && ($user->isAdmin() || $this->user_id === $user->id
            || ($user->hasPermission('stories.delete') && $this->isVisibleTo($user)));
    }

    public function mainPerson(): ?Person
    {
        return $this->people->first(fn (Person $p) => $p->pivot->is_main) ?? $this->people->first();
    }

    /** Image de couverture : celle choisie, sinon la première de l'histoire. */
    public function coverMediaId(): ?string
    {
        // Polar et vieux cuir se passent d'image tant qu'on n'en choisit pas.
        $drawn = in_array($this->cover['style'] ?? null, ['thriller', 'leather', 'print', 'arms'], true);

        return $this->cover['media_id'] ?? ($drawn ? null : ($this->mediaIds()[0] ?? null));
    }

    /** Identifiants des médias cités dans les chapitres, dans l'ordre. */
    public function mediaIds(): array
    {
        return $this->chapters
            ->flatMap(fn (StoryChapter $c) => collect($c->blocks)->where('type', 'media')->pluck('media_id'))
            ->filter()->unique()->values()->all();
    }
}
