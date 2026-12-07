<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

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

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
