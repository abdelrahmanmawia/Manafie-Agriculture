<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fertiliser's content, % by weight of each element (CompositionEngraisService::ELEMENTS:
 * {"N": 15.5, "CaO": 26}), and for a product counted in litres its density (kg/L), so the
 * sorties turn into the units each bloc got.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('composition')->nullable()->after('dar_jours');
            $table->decimal('densite', 6, 3)->nullable()->after('composition');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['composition', 'densite']);
        });
    }
};
