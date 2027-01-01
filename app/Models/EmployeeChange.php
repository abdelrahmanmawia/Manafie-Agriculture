<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One change to a worker's file (see EmployeeObserver). Written once, never edited. */
class EmployeeChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'farm_id', 'action', 'avant', 'apres', 'user_id'];

    protected $casts = [
        'avant' => 'array',
        'apres' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
