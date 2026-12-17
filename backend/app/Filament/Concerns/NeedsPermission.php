<?php

namespace App\Filament\Concerns;

use App\Models\User;

/**
 * Écran ouvert à l'admin et aux rôles qui ont le droit static::PERMISSION
 * (cf. App\Support\Permissions). Pour eux, seulement ce qu'ils voient dans
 * l'application : scopedUser() rend le compte à qui restreindre les
 * requêtes, ou null pour l'admin (tout).
 */
trait NeedsPermission
{
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasPermission(static::PERMISSION);
    }

    protected static function scopedUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User && ! $user->isAdmin() ? $user : null;
    }
}
