<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Album dont les photos ne font jamais l'objet d'une question « Complétez la
 * mémoire familiale » (tableaux, images trouvées sur internet, brochures) :
 * personne dans la famille ne peut y répondre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('albums', function (Blueprint $table) {
            $table->boolean('no_questions')->default(false)->after('open_to_contributions');
        });
    }

    public function down(): void
    {
        Schema::table('albums', function (Blueprint $table) {
            $table->dropColumn('no_questions');
        });
    }
};
