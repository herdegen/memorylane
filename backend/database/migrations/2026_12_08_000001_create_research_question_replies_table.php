<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** « Je sais quelque chose » : les réponses de la famille aux questions de recherche. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('research_question_replies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('research_question_id');
            $table->foreign('research_question_id')->references('id')->on('research_questions')->cascadeOnDelete();
            $table->uuid('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['research_question_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('research_question_replies');
    }
};
