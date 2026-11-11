<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Treatment orders (fertigation, foliar, phyto, épandage): the technicien writes them, the
 * magasinier executes them, which takes their products out of the magasin as sorties. A third
 * access domain, "technique", is the technicien's; phyto products carry their active ingredient and
 * their DAR (days to wait before harvesting).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('acces_technique', 15)->default('aucun')->after('acces_stock');
        });

        Schema::table('product_categories', function (Blueprint $table) {
            $table->boolean('is_phyto')->default(false)->after('is_engrais');
        });
        // The farm's "Pesticides" category is its phyto one.
        DB::table('product_categories')->where('is_carburant', false)->where('is_engrais', false)
            ->where(fn ($q) => $q->where('name', 'like', 'Pesticide%')->orWhere('name', 'like', 'Phyto%'))
            ->update(['is_phyto' => true]);

        Schema::table('products', function (Blueprint $table) {
            $table->string('matiere_active')->nullable()->after('unit_cost');
            $table->unsignedSmallInteger('dar_jours')->nullable()->after('matiere_active');
        });

        Schema::create('ordres_traitement', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->string('type', 20);
            $table->string('statut', 15)->default('prevu');
            // A treatment is the farm's trace of what went on a bloc: the bloc can't vanish under it.
            $table->foreignId('bloc_id')->constrained()->restrictOnDelete();
            $table->decimal('surface_ha', 10, 4);
            $table->date('date_prevue');
            $table->date('date_execution')->nullable();
            $table->string('cible')->nullable();
            $table->string('stade')->nullable();
            $table->string('methode')->nullable();
            $table->decimal('bouillie_l_ha', 10, 2)->nullable();
            $table->foreignId('operateur_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('execute_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('observations')->nullable();
            $table->string('motif_annulation')->nullable();
            $table->timestamps();

            $table->unique(['farm_id', 'numero']);
            $table->index(['farm_id', 'statut']);
        });

        Schema::create('ordre_traitement_secteurs', function (Blueprint $table) {
            $table->foreignId('ordre_traitement_id')->constrained('ordres_traitement')->cascadeOnDelete();
            $table->foreignId('sector_id')->constrained()->cascadeOnDelete();
            $table->primary(['ordre_traitement_id', 'sector_id']);
        });

        Schema::create('ordre_traitement_produits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ordre_traitement_id')->constrained('ordres_traitement')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('dose', 12, 4);
            $table->string('dose_unite', 10);
            $table->decimal('quantite_prevue', 12, 2);
            $table->decimal('quantite_reelle', 12, 2)->nullable();
            $table->unsignedSmallInteger('dar_jours')->nullable();
            $table->timestamps();
        });

        Schema::table('manual_stock_entries', function (Blueprint $table) {
            $table->foreignId('ordre_traitement_id')->nullable()->after('parcelle_id')->constrained('ordres_traitement')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('manual_stock_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ordre_traitement_id');
        });
        Schema::dropIfExists('ordre_traitement_produits');
        Schema::dropIfExists('ordre_traitement_secteurs');
        Schema::dropIfExists('ordres_traitement');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['matiere_active', 'dar_jours']);
        });
        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropColumn('is_phyto');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('acces_technique');
        });
    }
};
