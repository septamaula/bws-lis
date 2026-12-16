<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeCompetency extends Model
{
    protected $fillable = [
        'karyawan_id',
        'competency_id',
        'current_level',
        'target_level',
        'progress_weight',
        'is_cleared',
        'source',
        'last_training_program_id',
        'last_training_class_id',
        'achieved_at',
        'notes',
    ];

    protected $casts = [
        'current_level' => 'integer',
        'target_level' => 'integer',
        'progress_weight' => 'float',
        'is_cleared' => 'boolean',
        'achieved_at' => 'datetime',
    ];

    public function karyawan(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'karyawan_id', 'karyawan_id');
    }

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class, 'competency_id');
    }

    public function trainingProgram(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class, 'last_training_program_id');
    }

    public function trainingClass(): BelongsTo
    {
        return $this->belongsTo(TrainingClass::class, 'last_training_class_id');
    }
}
