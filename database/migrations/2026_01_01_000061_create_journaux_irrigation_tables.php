<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The daily irrigation sheet: the farm's one pump meter read at the start and end of the day,
 * the day's rain and temperatures, who irrigated, and each secteur watered with its hours and its
 * share of the day's m³. A fourth access domain, "irrigation", is the irrigators' (they only
 * write these sheets); the technicien has them through Technique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('acces_irrigation', 15)->default('aucun')->after('acces_technique');
        });

        Schema::create('journaux_irrigation', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('compteur_debut', 14, 2)->nullable();
            $table->decimal('compteur_fin', 14, 2)->nullable();
            $table->decimal('volume_m3', 12, 2)->nullable();
            $table->decimal('pluie_mm', 6, 1)->nullable();
            $table->decimal('t_min', 4, 1)->nullable();
            $table->decimal('t_max', 4, 1)->nullable();
            $table->text('observations')->nullable();
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['farm_id', 'date']);
        });

        Schema::create('journal_irrigation_secteurs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_irrigation_id')->constrained('journaux_irrigation')->cascadeOnDelete();
            // The sheet is the farm's water record: a secteur can't vanish from under it.
            $table->foreignId('sector_id')->constrained()->restrictOnDelete();
            $table->decimal('heures', 6, 2);
            $table->decimal('volume_m3', 12, 2)->nullable();
            // Typed by hand rather than split from the meter.
            $table->boolean('volume_saisi')->default(false);
            $table->timestamps();

            $table->unique(['journal_irrigation_id', 'sector_id'], 'journal_irrigation_secteur_unique');
        });

        Schema::create('journal_irrigation_irrigateurs', function (Blueprint $table) {
            $table->foreignId('journal_irrigation_id')->constrained('journaux_irrigation')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->primary(['journal_irrigation_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_irrigation_irrigateurs');
        Schema::dropIfExists('journal_irrigation_secteurs');
        Schema::dropIfExists('journaux_irrigation');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('acces_irrigation');
        });
    }
};
