<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    protected $fillable = [
        'farm_id', 'name', 'is_active',
        'service', 'mode_facturation', 'prix_nuit', 'prix_jour', 'forfait', 'effectif_nuit', 'effectif_jour', 'contrat_debut', 'contrat_fin',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'prix_nuit' => 'float',
        'prix_jour' => 'float',
        'forfait' => 'float',
        'effectif_nuit' => 'integer',
        'effectif_jour' => 'integer',
        'contrat_debut' => 'date:Y-m-d',
        'contrat_fin' => 'date:Y-m-d',
    ];

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function factures()
    {
        return $this->hasMany(Facture::class);
    }
}
