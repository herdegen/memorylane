<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Album ouvert aux contributions : tous ceux qui voient l'album peuvent y
 * ajouter leurs photos et documents (réglage du propriétaire, fermé par
 * défaut). On retient qui a ajouté chaque élément : un contributeur ne
 * retire que ses ajouts. Les lignes existantes restent sans auteur
 * (= ajoutées par le propriétaire de l'album).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('albums', function (Blueprint $table) {
            $table->boolean('open_to_contributions')->default(false)->after('share_with_tagged');
        });

        Schema::table('album_media', function (Blueprint $table) {
            $table->uuid('added_by')->nullable()->after('added_by_rules');
            // Compte supprimé : l'élément reste dans l'album, sans auteur.
            $table->foreign('added_by')->references('id')->on('users')->nullOnDelete();
            $table->index('added_by');
        });
    }

    public function down(): void
    {
        Schema::table('album_media', function (Blueprint $table) {
            $table->dropForeign(['added_by']);
            $table->dropIndex(['added_by']);
            $table->dropColumn('added_by');
        });

        Schema::table('albums', function (Blueprint $table) {
            $table->dropColumn('open_to_contributions');
        });
    }
};
