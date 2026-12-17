<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Rôles paramétrables (en plus d'« administrateur ») : un compte peut en
 * recevoir un, qui lui donne des droits choisis. Un rôle « Éditeur » est
 * préparé avec tous les droits disponibles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 80)->unique();
            $table->string('description', 255)->nullable();
            $table->jsonb('permissions')->default('[]');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignUuid('role_id')->nullable()->after('role')->constrained('roles')->nullOnDelete();
        });

        DB::table('roles')->insert([
            'id' => (string) Str::uuid7(),
            'name' => 'Éditeur',
            'description' => 'Fait vivre le site avec l’admin : corrige les contenus de tout le monde, gère les invitations, aide au nettoyage.',
            'permissions' => json_encode(Permissions::all()),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('role_id'));
        Schema::dropIfExists('roles');
    }
};
