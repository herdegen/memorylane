<?php

namespace App\Filament\Concerns;

/** Écran réservé à l'administrateur (jamais ouvert par un rôle paramétrable). */
trait AdminOnly
{
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }
}
