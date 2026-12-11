<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trois index en double : chacun double exactement la contrainte d'unicité
 * posée sur les mêmes colonnes (jamais lus, tenus à jour à chaque écriture).
 */
return new class extends Migration
{
    private const INDEXES = [
        'albums_share_token_index' => 'albums (share_token)',
        'album_access_album_id_user_id_index' => 'album_access (album_id, user_id)',
        'tags_name_index' => 'tags (name)',
    ];

    public function up(): void
    {
        foreach (array_keys(self::INDEXES) as $index) {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $index => $on) {
            DB::statement("CREATE INDEX IF NOT EXISTS {$index} ON {$on}");
        }
    }
};
