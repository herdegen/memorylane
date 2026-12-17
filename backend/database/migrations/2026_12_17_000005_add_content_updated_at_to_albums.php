<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * « Mis à jour le… » d'un album : la plus récente entre la modification de
 * ses infos (modèle Album) et l'ajout ou le retrait d'une photo.
 *
 * Ajouts et retraits passent par de nombreux chemins (contrôleur, imports,
 * albums intelligents, découpe des vidéos, suppression définitive d'une
 * photo…) : des déclencheurs PostgreSQL sur album_media tiennent la date à
 * jour quel que soit le chemin. Un par instruction (pas par ligne) : ajouter
 * 500 photos d'un coup ne fait qu'une mise à jour de l'album.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('albums', function (Blueprint $table) {
            $table->timestamp('content_updated_at')->nullable();
        });

        // Valeur de départ : l'ajout de sa dernière photo, sinon sa création.
        // Pas updated_at : des mises à jour groupées (thèmes, couvertures…)
        // l'ont posé au même jour pour presque tous les albums.
        DB::statement(<<<'SQL'
            UPDATE albums SET content_updated_at = COALESCE(
                (SELECT max(am.created_at) FROM album_media am WHERE am.album_id = albums.id),
                albums.created_at
            )
        SQL);

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION albums_content_touched_by_insert() RETURNS trigger AS $$
            BEGIN
                UPDATE albums SET content_updated_at = (now() AT TIME ZONE 'UTC')
                WHERE id IN (SELECT DISTINCT album_id FROM added_rows);
                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION albums_content_touched_by_delete() RETURNS trigger AS $$
            BEGIN
                UPDATE albums SET content_updated_at = (now() AT TIME ZONE 'UTC')
                WHERE id IN (SELECT DISTINCT album_id FROM removed_rows);
                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS album_media_content_insert ON album_media;
            CREATE TRIGGER album_media_content_insert
                AFTER INSERT ON album_media
                REFERENCING NEW TABLE AS added_rows
                FOR EACH STATEMENT EXECUTE FUNCTION albums_content_touched_by_insert();

            DROP TRIGGER IF EXISTS album_media_content_delete ON album_media;
            CREATE TRIGGER album_media_content_delete
                AFTER DELETE ON album_media
                REFERENCING OLD TABLE AS removed_rows
                FOR EACH STATEMENT EXECUTE FUNCTION albums_content_touched_by_delete();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS album_media_content_insert ON album_media;
                DROP TRIGGER IF EXISTS album_media_content_delete ON album_media;
                DROP FUNCTION IF EXISTS albums_content_touched_by_insert();
                DROP FUNCTION IF EXISTS albums_content_touched_by_delete();
            SQL);
        }

        Schema::table('albums', function (Blueprint $table) {
            $table->dropColumn('content_updated_at');
        });
    }
};
