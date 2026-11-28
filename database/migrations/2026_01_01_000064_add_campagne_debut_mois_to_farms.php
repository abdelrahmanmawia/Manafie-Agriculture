<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The month the farm's campaign (season) starts, set once in its settings, so every report can
 * offer "Campagne 2026/27" instead of typing dates. September by default (avocado: September to
 * August).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farms', function (Blueprint $table) {
            $table->unsignedTinyInteger('campagne_debut_mois')->default(9)->after('box_weight_kg');
        });
    }

    public function down(): void
    {
        Schema::table('farms', function (Blueprint $table) {
            $table->dropColumn('campagne_debut_mois');
        });
    }
};
