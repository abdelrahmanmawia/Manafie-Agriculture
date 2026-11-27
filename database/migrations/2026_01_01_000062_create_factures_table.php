<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The responsable d'achat's domain, "achats": the farm's bills (electricity, water, telephone,
 * maintenance, rent...) as they come, against the one supplier list the magasinier also picks
 * from on a réception, and the contracted companies' charges (moved here from Pointage). A bill
 * is only recorded: its amount, its dates, the file. The responsable consults it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('acces_achats', 15)->default('aucun')->after('acces_irrigation');
        });
        DB::table('users')->where('role', 'farm_manager')->update(['acces_achats' => 'consultation']);

        Schema::create('factures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->string('numero', 100)->nullable();
            $table->date('date_facture');
            $table->date('periode_debut')->nullable();
            $table->date('periode_fin')->nullable();
            $table->decimal('montant_ht', 12, 2)->nullable();
            $table->decimal('tva', 12, 2)->nullable();
            $table->decimal('montant_ttc', 12, 2);
            $table->string('statut', 20)->default('a_payer'); // a_payer | payee
            $table->date('date_paiement')->nullable();
            $table->string('document_path')->nullable();
            $table->string('document_name')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['farm_id', 'date_facture']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factures');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('acces_achats');
        });
    }
};
