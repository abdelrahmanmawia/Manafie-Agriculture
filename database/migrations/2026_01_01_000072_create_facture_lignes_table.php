<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A purchase bill's products (types achats / carburant): product, quantity, unit price HT. The
 * responsable d'achat enters them; they price the magasinier's réceptions of that supplier and
 * product (stock_movements.facture_ligne_id, ValorisationStockService) and the latest one is the
 * product's reference price. Optional: a bill without lines stays a bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facture_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facture_id')->constrained('factures')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->decimal('quantite', 12, 2);
            $table->decimal('prix_unitaire', 12, 2);
            $table->timestamps();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            // The bill line that prices this réception; null on a réception still "à valoriser".
            $table->foreignId('facture_ligne_id')->nullable()->after('annulation_id')->constrained('facture_lignes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('facture_ligne_id');
        });
        Schema::dropIfExists('facture_lignes');
    }
};
