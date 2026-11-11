<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrdreTraitementProduit extends Model
{
    protected $table = 'ordre_traitement_produits';

    protected $fillable = [
        'ordre_traitement_id', 'product_id', 'dose', 'dose_unite', 'quantite_prevue', 'quantite_reelle', 'dar_jours',
    ];

    protected $casts = [
        'dose' => 'decimal:4',
        'quantite_prevue' => 'decimal:2',
        'quantite_reelle' => 'decimal:2',
    ];

    public function ordre(): BelongsTo
    {
        return $this->belongsTo(OrdreTraitement::class, 'ordre_traitement_id');
    }

    // withTrashed(): an archived product still names the line it was used on.
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
