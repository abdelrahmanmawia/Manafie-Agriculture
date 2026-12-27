<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Variete extends Model
{
    protected $fillable = ['culture_id', 'name'];

    public function culture()
    {
        return $this->belongsTo(Culture::class);
    }
}
