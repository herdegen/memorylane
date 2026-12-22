<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - recap_views.known : ce que le récap contenait quand il a été regardé, pour
 *   dire ensuite « 3 nouvelles photos » (quelle que soit la raison de leur
 *   arrivée : envoi, partage, date retrouvée, visage reconnu) ;
 * - push_subscriptions : dernier envoi réussi et dernier échec par appareil.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recap_views', fn (Blueprint $table) => $table->jsonb('known')->nullable());
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recap_views', fn (Blueprint $table) => $table->dropColumn('known'));
        Schema::table('push_subscriptions', fn (Blueprint $table) => $table->dropColumn(['last_sent_at', 'last_failed_at']));
    }
};
