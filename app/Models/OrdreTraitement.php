<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrdreTraitement extends Model
{
    protected $table = 'ordres_traitement';

    protected $fillable = [
        'farm_id', 'numero', 'type', 'statut', 'bloc_id', 'surface_ha', 'date_prevue', 'date_execution',
        'cible', 'stade', 'methode', 'bouillie_l_ha', 'operateur_id', 'responsable_id', 'execute_par',
        'observations', 'motif_annulation',
    ];

    protected $casts = [
        'date_prevue' => 'date',
        'date_execution' => 'date',
        'surface_ha' => 'decimal:4',
        'bouillie_l_ha' => 'decimal:2',
    ];

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function bloc(): BelongsTo
    {
        return $this->belongsTo(Bloc::class);
    }

    public function secteurs(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class, 'ordre_traitement_secteurs', 'ordre_traitement_id', 'sector_id');
    }

    public function produits(): HasMany
    {
        return $this->hasMany(OrdreTraitementProduit::class);
    }

    public function sorties(): HasMany
    {
        return $this->hasMany(ManualStockEntry::class);
    }

    public function operateur(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'operateur_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function executePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'execute_par');
    }
}
