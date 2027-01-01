<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Demander de l'aide » sur un album : qui a demandé à qui de nommer les
 * visages et de raconter les photos. Et un souvenir peut désormais s'écrire :
 * une ligne de voice_notes porte un enregistrement OU un texte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('album_help_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('album_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('requester_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('message')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();
            $table->index(['album_id', 'user_id', 'created_at']);
        });

        Schema::table('voice_notes', function (Blueprint $table) {
            $table->text('body')->nullable();
            $table->string('file_path')->nullable()->change();
            $table->string('mime_type', 100)->nullable()->change();
            $table->unsignedBigInteger('size')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('album_help_requests');
        Schema::table('voice_notes', fn (Blueprint $table) => $table->dropColumn('body'));
    }
};
