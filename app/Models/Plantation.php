<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What grows on a secteur, or one of its parcelles: a culture (and variety), how many or how much. */
class Plantation extends Model
{
    protected $fillable = ['sector_id', 'parcelle_id', 'culture_id', 'variete_id', 'nombre', 'surface_ha', 'annee_plantation'];

    protected $casts = [
        'nombre' => 'integer',
        'surface_ha' => 'float',
        'annee_plantation' => 'integer',
    ];

    public function sector()
    {
        return $this->belongsTo(Sector::class);
    }

    public function parcelle()
    {
        return $this->belongsTo(Parcelle::class);
    }

    public function culture()
    {
        return $this->belongsTo(Culture::class);
    }

    public function variete()
    {
        return $this->belongsTo(Variete::class);
    }
}
