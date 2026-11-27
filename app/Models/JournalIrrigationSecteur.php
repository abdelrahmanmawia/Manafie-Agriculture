<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalIrrigationSecteur extends Model
{
    protected $table = 'journal_irrigation_secteurs';

    protected $fillable = ['journal_irrigation_id', 'sector_id', 'heures', 'volume_m3', 'volume_saisi'];

    protected $casts = [
        'heures' => 'decimal:2',
        'volume_m3' => 'decimal:2',
        'volume_saisi' => 'boolean',
    ];

    public function journal(): BelongsTo
    {
        return $this->belongsTo(JournalIrrigation::class, 'journal_irrigation_id');
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }
}
