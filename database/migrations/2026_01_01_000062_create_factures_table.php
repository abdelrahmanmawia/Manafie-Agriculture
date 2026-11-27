<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The responsable d'achat's domain, "achats": every bill the farm gets (electricity, water,
 * telephone, maintenance, rent... and labour), against the one supplier list the magasinier also
 * picks from on a réception. A bill's type says what it does in Pointage: a labour company's
 * (main d'œuvre, the security company) adds to its period's cost, the interim company's and the
 * transporter's are checked against what the app computes from the pointage, the rest is only
 * recorded. A supplier can hold a labour contract (prices, headcounts, dates); a labour bill
 * keeps the terms it was entered under. The responsable consults it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('acces_achats', 15)->default('aucun')->after('acces_irrigation');
        });
        DB::table('users')->where('role', 'farm_manager')->update(['acces_achats' => 'consultation']);

        Schema::table('suppliers', function (Blueprint $table) {
            // A labour contract, when the supplier has one (mode_facturation null: none).
            $table->string('service', 100)->nullable();
            $table->string('mode_facturation', 20)->nullable(); // par_jour | forfait
            $table->decimal('prix_nuit', 10, 2)->nullable();
            $table->decimal('prix_jour', 10, 2)->nullable();
            $table->decimal('forfait', 12, 2)->nullable(); // per period
            $table->unsignedSmallInteger('effectif_nuit')->nullable();
            $table->unsignedSmallInteger('effectif_jour')->nullable();
            $table->date('contrat_debut')->nullable();
            $table->date('contrat_fin')->nullable();
        });

        Schema::create('factures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->string('numero', 100)->nullable();
            // A labour bill is often entered from the company's sheet before the invoice comes.
            $table->date('date_facture')->nullable();
            // The date the bill counts on (its year, its month): its own date, or for a bill
            // tied to the pointage (labour, interim, transport) the end of the period it bills.
            $table->date('date_ref');
            $table->date('periode_debut')->nullable();
            $table->date('periode_fin')->nullable();
            // A labour bill: the days the company sent, and the contract's terms when entered.
            $table->unsignedInteger('jours_nuit')->default(0);
            $table->unsignedInteger('jours_jour')->default(0);
            $table->decimal('prix_nuit', 10, 2)->nullable();
            $table->decimal('prix_jour', 10, 2)->nullable();
            $table->decimal('forfait', 12, 2)->nullable();
            $table->unsignedSmallInteger('effectif_nuit')->nullable();
            $table->unsignedSmallInteger('effectif_jour')->nullable();
            $table->decimal('montant_ht', 12, 2)->nullable();
            $table->decimal('tva', 12, 2)->nullable();
            $table->decimal('montant_ttc', 12, 2);
            $table->string('statut', 20)->default('a_payer'); // non_recue | a_payer | payee
            $table->date('date_paiement')->nullable();
            $table->string('document_path')->nullable();
            $table->string('document_name')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['farm_id', 'date_ref']);
            $table->index(['supplier_id', 'type', 'periode_debut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factures');
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['service', 'mode_facturation', 'prix_nuit', 'prix_jour', 'forfait', 'effectif_nuit', 'effectif_jour', 'contrat_debut', 'contrat_fin']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('acces_achats');
        });
    }
};
