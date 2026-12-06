<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Histoires écrites à plusieurs, sans rien perdre :
 * - story_versions : instantané complet de l'histoire (texte, chapitres,
 *   personnes, questions) à chaque enregistrement, pour l'historique et le
 *   retour à une version précédente ;
 * - story_editors : co-auteurs, qui peuvent modifier l'histoire comme son auteur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('story_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('story_id')->constrained()->cascadeOnDelete();
            // Qui a enregistré cette version (null : compte supprimé depuis).
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            // initial = l'histoire telle qu'elle existait avant l'historique,
            // edit = enregistrement, restore = retour à une version précédente.
            $table->string('reason', 16)->default('edit');
            $table->foreignUuid('restored_from_id')->nullable();
            $table->jsonb('snapshot');
            $table->timestamp('created_at')->nullable();
            $table->index(['story_id', 'created_at']);
        });

        Schema::create('story_editors', function (Blueprint $table) {
            $table->foreignUuid('story_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->primary(['story_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('story_editors');
        Schema::dropIfExists('story_versions');
    }
};
