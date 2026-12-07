<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liseuse des documents : texte relu par quelqu'un (une correction ne le
 * remet pas « à relire ») et doutes signalés en marge d'un paragraphe.
 * text_checked_at, lui, reste la date de la lecture automatique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->timestamp('text_reviewed_at')->nullable();
            $table->uuid('text_reviewed_by')->nullable();
            $table->foreign('text_reviewed_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('media_text_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('media_id');
            $table->foreign('media_id')->references('id')->on('media')->cascadeOnDelete();
            $table->uuid('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            // Paragraphe visé (numéro dans le texte découpé, cf. DocumentText)
            // et son début, pour le retrouver s'il a bougé.
            $table->unsignedInteger('paragraph')->nullable();
            $table->string('excerpt', 200)->nullable();
            // misread, translation, inconsistency, other
            $table->string('kind', 24);
            $table->text('body')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->foreign('resolved_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['media_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_text_notes');
        Schema::table('media', function (Blueprint $table) {
            $table->dropForeign(['text_reviewed_by']);
            $table->dropColumn(['text_reviewed_at', 'text_reviewed_by']);
        });
    }
};
