<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Une question que les archives laissent ouverte (« Qui est la fillette
 * entourée ? », « l'arbre dit le 22, l'acte de naturalisation le 20 »),
 * reliée aux fiches et aux documents concernés.
 */
class ResearchQuestion extends Model
{
    use HasUuids;

    public const STATUSES = ['open' => 'Ouverte', 'answered' => 'Résolue', 'dropped' => 'Abandonnée'];

    protected $fillable = ['question', 'details', 'status', 'answer', 'answered_at', 'created_by'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $q) {
            if ($q->status === 'answered' && $q->answered_at === null) {
                $q->answered_at = now();
            }
            if ($q->status === 'open') {
                $q->answered_at = null;
            }
        });
    }

    public function people(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'research_question_person');
    }

    public function media(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'research_question_media');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ResearchQuestionReply::class)->orderBy('created_at');
    }

    /**
     * Questions ouvertes qu'un membre peut voir et auxquelles il peut
     * répondre : TOUTES leurs fiches lui sont visibles (le texte parle
     * d'elles) et au moins une est dans son cercle courant.
     */
    public function scopeOpenFor($query, User $user)
    {
        return $query->where('status', 'open')
            ->whereHas('people')
            ->whereDoesntHave('people', fn ($p) => $p->whereNotIn('people.id', Person::visibleTo($user)->select('people.id')))
            ->whereHas('people', fn ($p) => $p->whereIn('people.id', Person::inContext($user)->select('people.id')));
    }

    /** Questions dont toutes les fiches sont visibles de ce compte (administration, modération). */
    public function scopeAboutVisiblePeople($query, User $user)
    {
        return $user->isAdmin() ? $query
            : $query->whereDoesntHave('people', fn ($p) => $p->whereNotIn('people.id', Person::visibleTo($user)->select('people.id')));
    }

    public function isOpenFor(User $user): bool
    {
        return static::openFor($user)->whereKey($this->getKey())->exists();
    }

    /**
     * Ce qu'en voit un membre : la question, ce qu'on sait, les documents
     * qu'il peut ouvrir, et ce que la famille a déjà répondu.
     */
    public function payloadFor(User $user): array
    {
        $media = $this->media()->accessibleBy($user)->get();
        $service = app(\App\Services\MediaService::class);

        return [
            'id' => $this->id,
            'question' => $this->question,
            'details' => $this->details,
            'documents' => $media->map(fn (Media $m) => [
                'id' => $m->id,
                'title' => $m->title ?: $m->original_name,
                'thumbnail_url' => $service->thumbnailUrl($m),
            ])->values(),
            'replies' => $this->replies->map(fn (ResearchQuestionReply $r) => [
                'id' => $r->id,
                'body' => $r->body,
                'author' => $r->user?->name,
                'mine' => $r->user_id === $user->id,
                'date' => $r->created_at?->toDateString(),
            ])->values(),
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
