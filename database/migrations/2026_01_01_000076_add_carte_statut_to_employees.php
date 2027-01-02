<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a worker's national ID card stands, as the office checked it (EmployeeController::STATUTS_CARTE):
 * conforme, a_refaire (its number or photo has a problem: carte_note says which), absente (no card
 * handed in). Null = not checked yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('carte_statut', 20)->nullable()->after('cin_photo_path');
            $table->string('carte_note', 255)->nullable()->after('carte_statut');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['carte_statut', 'carte_note']);
        });
    }
};
