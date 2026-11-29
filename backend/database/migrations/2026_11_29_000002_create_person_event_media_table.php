<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photos et documents des cartes Naissance et Décès de la frise (acte de
 * naissance, faire-part, tombe…) : ces cartes viennent de la fiche, elles
 * n'ont pas de moment où ranger une galerie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_event_media', function (Blueprint $table) {
            $table->foreignUuid('person_id')->constrained('people')->cascadeOnDelete();
            $table->string('kind', 16); // birth | death
            $table->foreignUuid('media_id')->constrained('media')->cascadeOnDelete();
            $table->unsignedSmallInteger('order')->default(0);
            $table->timestamps();
            $table->primary(['person_id', 'kind', 'media_id']);
            $table->index('media_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_event_media');
    }
};
