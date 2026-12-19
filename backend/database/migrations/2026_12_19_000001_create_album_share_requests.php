<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demandes de partage d'un album avec une autre famille : un membre qui n'est
 * pas propriétaire demande au propriétaire d'ajouter l'album à sa famille.
 * Une demande refusée ou annulée est supprimée (on peut redemander).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('album_share_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('album_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('requested_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['album_id', 'household_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('album_share_requests');
    }
};
