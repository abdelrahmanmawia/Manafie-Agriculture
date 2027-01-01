<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the activity log (see JournalActiviteService). Written once, never edited. */
class JournalActivite extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'journal_activite';

    protected $fillable = [
        'user_id', 'farm_id', 'type', 'evenement', 'libelle', 'cible_type', 'cible_id', 'email', 'methode',
        'chemin', 'statut', 'resultat', 'alerte', 'ip', 'appareil', 'appareil_id',
    ];

    protected $casts = [
        'alerte' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }
}
