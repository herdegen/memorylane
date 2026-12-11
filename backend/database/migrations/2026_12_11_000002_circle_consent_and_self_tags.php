<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - circle_invitations : un compte existant est INVITÉ dans un cercle, il
 *   accepte ou refuse (avant : ajouté d'office).
 * - media_person.self_tag : la personne s'est identifiée elle-même sur la
 *   photo d'un autre (cf. Media::SELF_TAG_*) ; n'ouvre aucun accès tant que
 *   le propriétaire de la photo, ou quelqu'un d'autre, n'a pas confirmé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('circle_invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('declined_at')->nullable();
            $table->timestamps();
            $table->unique(['household_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('media_person', function (Blueprint $table) {
            $table->string('self_tag', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media_person', fn (Blueprint $table) => $table->dropColumn('self_tag'));
        Schema::dropIfExists('circle_invitations');
    }
};
