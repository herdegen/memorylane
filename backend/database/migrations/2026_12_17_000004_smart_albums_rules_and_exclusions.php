<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Albums intelligents : on distingue les photos ajoutées par les règles des
 * ajouts à la main (le recalcul ne touche qu'aux premières), et on retient les
 * photos retirées à la main pour que le recalcul ne les remette pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('album_media', function (Blueprint $table) {
            $table->boolean('added_by_rules')->default(false)->after('pin_order');
        });

        // Jusqu'ici, le recalcul remplaçait tout le contenu d'un album
        // intelligent : tout ce qu'il contient vient donc de ses règles.
        DB::table('album_media')
            ->whereIn('album_id', DB::table('albums')->where('is_smart', true)->select('id'))
            ->update(['added_by_rules' => true]);

        Schema::create('album_smart_exclusions', function (Blueprint $table) {
            $table->uuid('album_id');
            $table->uuid('media_id');
            $table->timestamps();

            $table->primary(['album_id', 'media_id']);
            $table->foreign('album_id')->references('id')->on('albums')->cascadeOnDelete();
            $table->foreign('media_id')->references('id')->on('media')->cascadeOnDelete();
            $table->index('media_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('album_smart_exclusions');
        Schema::table('album_media', function (Blueprint $table) {
            $table->dropColumn('added_by_rules');
        });
    }
};
