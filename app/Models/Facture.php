<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Facture extends Model
{
    protected $fillable = [
        'farm_id', 'supplier_id', 'type', 'numero', 'designation', 'date_facture', 'date_ref', 'periode_debut', 'periode_fin',
        'jours_nuit', 'jours_jour', 'prix_nuit', 'prix_jour', 'forfait', 'effectif_nuit', 'effectif_jour',
        'montant_ht', 'tva', 'montant_ttc', 'statut', 'date_paiement', 'document_path', 'document_name',
        'notes', 'saisi_par',
    ];

    protected $casts = [
        'date_facture' => 'date:Y-m-d',
        'date_ref' => 'date:Y-m-d',
        'periode_debut' => 'date:Y-m-d',
        'periode_fin' => 'date:Y-m-d',
        'date_paiement' => 'date:Y-m-d',
        'jours_nuit' => 'integer',
        'jours_jour' => 'integer',
        'prix_nuit' => 'float',
        'prix_jour' => 'float',
        'forfait' => 'float',
        'effectif_nuit' => 'integer',
        'effectif_jour' => 'integer',
        'montant_ht' => 'float',
        'tva' => 'float',
        'montant_ttc' => 'float',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Its products, on a purchase bill (FactureService::TYPES_LIGNES). */
    public function lignes()
    {
        return $this->hasMany(FactureLigne::class)->orderBy('id');
    }

    public function saisiPar()
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }
}
