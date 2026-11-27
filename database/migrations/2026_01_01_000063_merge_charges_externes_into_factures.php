<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Charges externes become bills like the others: each prestataire a supplier (found by name, or
 * added) holding its contract, each charge a "main d'œuvre" bill keeping its days, its terms, its
 * amount, its invoice and its file (left where it is on the disk). Then the two tables go.
 */
return new class extends Migration
{
    private const STATUTS = ['non_recue' => 'non_recue', 'recue' => 'a_payer', 'payee' => 'payee'];

    public function up(): void
    {
        DB::transaction(function () {
            $fournisseurs = [];
            foreach (DB::table('prestataires')->get() as $p) {
                $contrat = [
                    'service' => $p->service, 'mode_facturation' => $p->mode_facturation,
                    'prix_nuit' => $p->prix_nuit, 'prix_jour' => $p->prix_jour, 'forfait' => $p->forfait,
                    'effectif_nuit' => $p->effectif_nuit, 'effectif_jour' => $p->effectif_jour,
                    'contrat_debut' => $p->contrat_debut, 'contrat_fin' => $p->contrat_fin,
                ];
                $existant = DB::table('suppliers')->where('farm_id', $p->farm_id)->where('name', $p->name)->first();
                if ($existant) {
                    DB::table('suppliers')->where('id', $existant->id)->update($contrat + ['updated_at' => now()]);
                    $fournisseurs[$p->id] = $existant->id;
                } else {
                    $fournisseurs[$p->id] = DB::table('suppliers')->insertGetId($contrat + [
                        'farm_id' => $p->farm_id, 'name' => $p->name, 'is_active' => $p->is_active,
                        'created_at' => $p->created_at, 'updated_at' => $p->updated_at,
                    ]);
                }
            }

            foreach (DB::table('charges_externes')->get() as $c) {
                DB::table('factures')->insert([
                    'farm_id' => $c->farm_id,
                    'supplier_id' => $fournisseurs[$c->prestataire_id],
                    'type' => 'main_oeuvre',
                    'numero' => $c->facture_numero,
                    'date_facture' => $c->facture_date,
                    'date_ref' => $c->end_date,
                    'periode_debut' => $c->start_date,
                    'periode_fin' => $c->end_date,
                    'jours_nuit' => $c->jours_nuit,
                    'jours_jour' => $c->jours_jour,
                    'prix_nuit' => $c->prix_nuit,
                    'prix_jour' => $c->prix_jour,
                    'forfait' => $c->forfait,
                    'effectif_nuit' => $c->effectif_nuit,
                    'effectif_jour' => $c->effectif_jour,
                    'montant_ttc' => $c->montant,
                    'statut' => self::STATUTS[$c->statut_facture] ?? 'a_payer',
                    'document_path' => $c->document_path,
                    'document_name' => $c->document_name,
                    'notes' => $c->notes,
                    'created_at' => $c->created_at,
                    'updated_at' => $c->updated_at,
                ]);
            }
        });

        Schema::dropIfExists('charges_externes');
        Schema::dropIfExists('prestataires');
    }

    /** The tables come back empty: the bills stay what they became. */
    public function down(): void
    {
        (require __DIR__.'/2026_01_01_000059_create_charges_externes_tables.php')->up();
    }
};
