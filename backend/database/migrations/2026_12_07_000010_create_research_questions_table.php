<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Questions de recherche : ce que les archives ne tranchent pas (date en
 * désaccord, lien de parenté à établir, personne à reconnaître), avec les
 * fiches et les documents concernés. Côté admin pour l'instant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('research_questions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('question', 500);
            $table->text('details')->nullable();
            $table->string('status', 16)->default('open');
            $table->text('answer')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
        Schema::create('research_question_person', function (Blueprint $table) {
            $table->uuid('research_question_id');
            $table->uuid('person_id');
            $table->foreign('research_question_id')->references('id')->on('research_questions')->cascadeOnDelete();
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
            $table->primary(['research_question_id', 'person_id']);
        });
        Schema::create('research_question_media', function (Blueprint $table) {
            $table->uuid('research_question_id');
            $table->uuid('media_id');
            $table->foreign('research_question_id')->references('id')->on('research_questions')->cascadeOnDelete();
            $table->foreign('media_id')->references('id')->on('media')->cascadeOnDelete();
            $table->primary(['research_question_id', 'media_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('research_question_media');
        Schema::dropIfExists('research_question_person');
        Schema::dropIfExists('research_questions');
    }
};
