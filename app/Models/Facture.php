<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Facture extends Model
{
    protected $fillable = [
        'farm_id', 'supplier_id', 'type', 'numero', 'date_facture', 'periode_debut', 'periode_fin',
        'montant_ht', 'tva', 'montant_ttc', 'statut', 'date_paiement', 'document_path', 'document_name',
        'notes', 'saisi_par',
    ];

    protected $casts = [
        'date_facture' => 'date:Y-m-d',
        'periode_debut' => 'date:Y-m-d',
        'periode_fin' => 'date:Y-m-d',
        'date_paiement' => 'date:Y-m-d',
        'montant_ht' => 'float',
        'tva' => 'float',
        'montant_ttc' => 'float',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function saisiPar()
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }
}
