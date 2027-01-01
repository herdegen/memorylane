<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** « Aide-moi à compléter cet album » : une demande envoyée à un proche. */
class AlbumHelpRequest extends Model
{
    use HasUuids;

    /** On ne redemande pas la même chose à la même personne avant ce délai. */
    public const COOLDOWN_DAYS = 3;

    /** Demandes envoyées par compte et par jour. */
    public const DAILY_LIMIT = 20;

    protected $fillable = ['album_id', 'user_id', 'requester_id', 'message', 'opened_at'];

    protected $casts = ['opened_at' => 'datetime'];

    public function album()
    {
        return $this->belongsTo(Album::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }
}
