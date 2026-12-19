<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Famille d'une histoire : celle où elle a été écrite. Elle ne s'affiche que
 * là, sauf si l'auteur la rend visible dans les autres familles où figure une
 * des personnes de l'histoire (share_with_families).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->uuid('household_id')->nullable()->after('user_id');
            $table->boolean('share_with_families')->default(false)->after('household_id');
            $table->foreign('household_id')->references('id')->on('households')->nullOnDelete();
        });

        // Existantes : la plus ancienne famille du personnage principal dont
        // l'auteur est membre, sinon sa plus ancienne famille.
        DB::statement(<<<'SQL'
            UPDATE stories s SET household_id = (
                SELECT h.id FROM story_person sp
                JOIN household_person hp ON hp.person_id = sp.person_id
                JOIN households h ON h.id = hp.household_id AND h.kind = 'family'
                LEFT JOIN household_user hu ON hu.household_id = h.id AND hu.user_id = s.user_id
                WHERE sp.story_id = s.id AND sp.is_main
                ORDER BY (hu.user_id IS NULL), h.created_at
                LIMIT 1
            )
            SQL);
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->dropForeign(['household_id']);
            $table->dropColumn(['household_id', 'share_with_families']);
        });
    }
};
