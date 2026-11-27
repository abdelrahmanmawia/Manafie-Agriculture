<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JournalIrrigation extends Model
{
    protected $table = 'journaux_irrigation';

    protected $fillable = [
        'farm_id', 'date', 'compteur_debut', 'compteur_fin', 'volume_m3', 'pluie_mm', 't_min', 't_max', 'observations', 'saisi_par',
    ];

    protected $casts = [
        'date' => 'date',
        'compteur_debut' => 'decimal:2',
        'compteur_fin' => 'decimal:2',
        'volume_m3' => 'decimal:2',
        'pluie_mm' => 'decimal:1',
        't_min' => 'decimal:1',
        't_max' => 'decimal:1',
    ];

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function secteurs(): HasMany
    {
        return $this->hasMany(JournalIrrigationSecteur::class);
    }

    public function irrigateurs(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'journal_irrigation_irrigateurs', 'journal_irrigation_id', 'employee_id');
    }

    public function saisiPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }
}
