<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeCompetencyHistory extends Model
{
    protected $fillable = [
        'karyawan_id',
        'competency_id',
        'previous_level',
        'new_level',
        'target_level',
        'weight_gained',
        'total_weight_after',
        'source',
        'training_program_id',
        'training_class_id',
        'class_enrollment_id',
        'notes',
        'recorded_by',
        'recorded_at',
    ];

    protected $casts = [
        'previous_level' => 'integer',
        'new_level' => 'integer',
        'target_level' => 'integer',
        'weight_gained' => 'float',
        'total_weight_after' => 'float',
        'recorded_at' => 'datetime',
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
        return $this->belongsTo(TrainingProgram::class, 'training_program_id');
    }

    public function trainingClass(): BelongsTo
    {
        return $this->belongsTo(TrainingClass::class, 'training_class_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(ClassEnrollment::class, 'class_enrollment_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
