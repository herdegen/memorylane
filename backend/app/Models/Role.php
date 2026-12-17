<?php

namespace App\Models;

use App\Support\Permissions;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Rôle paramétrable : un nom et des droits cochés (cf. App\Support\Permissions). */
class Role extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'description', 'permissions'];

    protected function casts(): array
    {
        return ['permissions' => 'array'];
    }

    protected static function booted(): void
    {
        // Seulement des droits connus (un droit retiré du code disparaît).
        static::saving(fn (self $role) => $role->permissions = array_values(array_intersect(Permissions::all(), (array) $role->permissions)));
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function allows(string $permission): bool
    {
        return in_array($permission, (array) $this->permissions, true);
    }
}
