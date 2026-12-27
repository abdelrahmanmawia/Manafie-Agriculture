<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A crop a farm grows (avocat, banane, légumes…): its varieties and where it's planted. */
class Culture extends Model
{
    protected $fillable = ['farm_id', 'name', 'comptage', 'unite_recolte', 'poids_unite_kg', 'grades', 'is_active'];

    protected $casts = [
        'poids_unite_kg' => 'float',
        'grades' => 'array',
        'is_active' => 'boolean',
    ];

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }

    public function varietes()
    {
        return $this->hasMany(Variete::class)->orderBy('name');
    }

    public function plantations()
    {
        return $this->hasMany(Plantation::class);
    }
}
