<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dernière visite d'un album, par compte : la liste des albums signale les
 * photos ajoutées depuis par les autres (« 3 nouvelles photos »).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('album_views', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('album_id')->constrained()->cascadeOnDelete();
            $table->timestamp('seen_at');
            $table->primary(['user_id', 'album_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('album_views');
    }
};
