<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Couverture d'une histoire, présentée comme un livre : genre de couverture
 * (biographie, voyage, livre d'art, polar, cuir, toile), image choisie et son
 * cadrage. Null : toile, avec la première image de l'histoire.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', fn (Blueprint $table) => $table->json('cover')->nullable()->after('uncertain'));
    }

    public function down(): void
    {
        Schema::table('stories', fn (Blueprint $table) => $table->dropColumn('cover'));
    }
};
