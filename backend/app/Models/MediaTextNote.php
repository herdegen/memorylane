<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Un doute signalé en marge du texte d'un document : mot mal lu, traduction
 * à revoir, incohérence avec un autre document… (liseuse des documents).
 */
class MediaTextNote extends Model
{
    use HasUuids;

    public const KINDS = ['misread', 'translation', 'inconsistency', 'other'];

    protected $fillable = ['media_id', 'user_id', 'paragraph', 'excerpt', 'kind', 'body'];

    protected function casts(): array
    {
        return [
            'paragraph' => 'integer',
            'resolved_at' => 'datetime',
        ];
    }

    public function media()
    {
        return $this->belongsTo(Media::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function resolvedBy()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
