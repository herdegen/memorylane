<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Invitation d'un compte EXISTANT dans un cercle : il entre quand il accepte.
 * (Pour quelqu'un qui n'a pas encore de compte : Invitation, par e-mail.)
 */
class CircleInvitation extends Model
{
    use HasUuids;

    /** Après un refus, délai avant de pouvoir réinviter la même personne. */
    public const RETRY_DAYS = 30;

    protected $fillable = ['household_id', 'user_id', 'invited_by', 'declined_at'];

    protected function casts(): array
    {
        return ['declined_at' => 'datetime'];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('declined_at');
    }

    public function household()
    {
        return $this->belongsTo(Household::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function inviter()
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * Invitations en attente d'un compte, pour son accueil.
     *
     * @return list<array{id: string, circle: string, kind: string, by: ?string}>
     */
    public static function waitingFor(User $user): array
    {
        return static::pending()->where('user_id', $user->id)->with(['household', 'inviter:id,name'])->oldest()->get()
            ->map(fn (self $i) => [
                'id' => $i->id,
                'circle' => $i->household->name,
                'kind' => $i->household->kind,
                'by' => $i->inviter?->name,
            ])->all();
    }
}
