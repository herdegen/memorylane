<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Version enregistrée d'une histoire : instantané complet (titre, résumé,
 * chapitres, personnes, questions), au format du formulaire d'édition.
 */
class StoryVersion extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['story_id', 'user_id', 'reason', 'restored_from_id', 'snapshot', 'created_at'];

    protected function casts(): array
    {
        return ['snapshot' => 'array'];
    }

    public function story()
    {
        return $this->belongsTo(Story::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
