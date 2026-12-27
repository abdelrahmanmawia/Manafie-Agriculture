<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Operation extends Model
{
    use HasFactory;

    protected $fillable = ['farm_id', 'culture_id', 'name', 'abbreviation', 'unit_rate'];

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }

    /** The crop it's done for, when only one (Récolte banane, Jardin): its days are that culture's cost. */
    public function culture()
    {
        return $this->belongsTo(Culture::class);
    }
}
