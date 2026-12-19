<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Demande d'ajout d'un album à une famille, en attente du propriétaire. */
class AlbumShareRequest extends Model
{
    use HasUuids;

    protected $fillable = ['album_id', 'household_id', 'requested_by'];

    public function album(): BelongsTo
    {
        return $this->belongsTo(Album::class);
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
