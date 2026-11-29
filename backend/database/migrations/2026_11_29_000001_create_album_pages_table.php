<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Album-livre : les pages scannées d'un album fait main, feuilletées dans
 * l'application. Chaque page garde ses zones (photos collées, en % de la
 * page) reliées aux photos de l'album. Le PDF d'origine reste téléchargeable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('album_pages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('album_id')->constrained('albums')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('title')->nullable();
            $table->text('caption')->nullable();
            $table->string('image_path');
            $table->string('preview_path');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->json('hotspots')->nullable();
            $table->timestamps();
            $table->index(['album_id', 'position']);
        });
        Schema::table('albums', function (Blueprint $table) {
            $table->string('book_pdf_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('albums', function (Blueprint $table) {
            $table->dropColumn('book_pdf_path');
        });
        Schema::dropIfExists('album_pages');
    }
};
