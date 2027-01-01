<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The activity log (JournalActiviteService): logins, pages opened, actions and downloads, with
 * the account, farm, device and IP. What was opened or changed, never what was typed. Kept when
 * an account is deleted (the user_id goes null, the e-mail of a failed login stays).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_activite', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('farm_id')->nullable();
            $table->string('type', 20); // connexion | page | action | telechargement
            $table->string('evenement', 80); // the route name, or login / echec / logout / verrouille
            $table->string('libelle', 255);
            $table->string('cible_type', 40)->nullable();
            $table->unsignedBigInteger('cible_id')->nullable();
            $table->string('email', 190)->nullable();
            $table->string('methode', 8)->nullable();
            $table->string('chemin', 255)->nullable();
            $table->unsignedSmallInteger('statut')->nullable();
            $table->string('resultat', 10)->default('ok'); // ok | refuse | interdit | erreur
            $table->boolean('alerte')->default(false);
            $table->string('ip', 45)->nullable();
            $table->string('appareil', 60)->nullable();
            $table->string('appareil_id', 16)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['user_id', 'created_at']);
            $table->index(['farm_id', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index(['evenement', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_activite');
    }
};
