<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FactureLigne extends Model
{
    protected $table = 'facture_lignes';

    protected $fillable = ['facture_id', 'product_id', 'quantite', 'prix_unitaire'];

    protected $casts = [
        'quantite' => 'float',
        'prix_unitaire' => 'float',
    ];

    public function facture()
    {
        return $this->belongsTo(Facture::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function receptions()
    {
        return $this->hasMany(StockMovement::class, 'facture_ligne_id');
    }
}
