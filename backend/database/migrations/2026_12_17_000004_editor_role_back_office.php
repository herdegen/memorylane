<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Nouveaux outils d'administration ouverts aux rôles : donnés au rôle « Éditeur ». */
return new class extends Migration
{
    private const ADDED = ['admin.albums', 'admin.media', 'admin.vision', 'admin.tags', 'admin.users'];

    public function up(): void
    {
        $role = DB::table('roles')->where('name', 'Éditeur')->first();
        if ($role) {
            $permissions = array_values(array_unique([...json_decode($role->permissions, true) ?: [], ...self::ADDED]));
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $role = DB::table('roles')->where('name', 'Éditeur')->first();
        if ($role) {
            $permissions = array_values(array_diff(json_decode($role->permissions, true) ?: [], self::ADDED));
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions)]);
        }
    }
};
