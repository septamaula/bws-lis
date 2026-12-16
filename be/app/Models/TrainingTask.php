<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrainingTask extends Model
{
    protected $fillable = [
        'task_code',
        'training_class_id',
        'class_enrollment_id',
        'karyawan_id',
        'user_id',
        'participant_name',
        'participant_nik',
        'title',
        'notes',
        'file_path',
        'file_name',
        'deadline',
        'score',
        'feedback',
        'status',
        'created_by',
        'graded_by',
        'graded_at',
    ];

    protected $casts = [
        'training_class_id' => 'integer',
        'class_enrollment_id' => 'integer',
        'karyawan_id' => 'integer',
        'user_id' => 'integer',
        'deadline' => 'date',
        'score' => 'decimal:2',
        'graded_at' => 'datetime',
    ];

    public function trainingClass(): BelongsTo
    {
        return $this->belongsTo(TrainingClass::class, 'training_class_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(ClassEnrollment::class, 'class_enrollment_id');
    }

    public function karyawan(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'karyawan_id', 'karyawan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by');
    }
}
