<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Traductions automatiques des contenus (histoires, légendes, notes), gardées
 * par empreinte du texte d'origine : un texte n'est envoyé qu'une fois au
 * traducteur, et une modification du texte appelle une nouvelle traduction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_translations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('source_hash', 64);
            $table->string('target_locale', 5);
            $table->string('source_locale', 5)->nullable();
            $table->text('text');
            $table->timestamps();
            $table->unique(['source_hash', 'target_locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_translations');
    }
};
