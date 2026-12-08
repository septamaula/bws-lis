<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PositionCompetency extends Model
{
    protected $fillable = [
        'jabatan',
        'competency_id',
        'required_level',
        'is_mandatory',
        'notes',
    ];

    protected $casts = [
        'required_level' => 'integer',
        'is_mandatory' => 'boolean',
    ];

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class, 'competency_id');
    }
}
