<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Mise en route as its farm wants it: steps it has no use for (passed, counted as done),
     * and no more reminder on the Accueil and the Hub once someone hid it.
     */
    public function up(): void
    {
        Schema::table('farms', function (Blueprint $table) {
            $table->json('mise_en_route_passees')->nullable()->after('campagne_debut_mois');
            $table->timestamp('mise_en_route_masquee_at')->nullable()->after('mise_en_route_passees');
        });
    }

    public function down(): void
    {
        Schema::table('farms', function (Blueprint $table) {
            $table->dropColumn(['mise_en_route_passees', 'mise_en_route_masquee_at']);
        });
    }
};
