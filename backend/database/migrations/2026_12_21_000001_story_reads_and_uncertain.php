<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Page Histoires : une histoire lue jusqu'en bas est « lue » pour ce compte
 * (marqueur, rangée à droite) ; une histoire peut contenir des hypothèses non
 * prouvées (badge, case cochée par l'auteur).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('story_reads', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('story_id')->constrained()->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->primary(['user_id', 'story_id']);
        });
        Schema::table('stories', function (Blueprint $table) {
            $table->boolean('uncertain')->default(false)->after('sensitive');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('story_reads');
        Schema::table('stories', fn (Blueprint $table) => $table->dropColumn('uncertain'));
    }
};
