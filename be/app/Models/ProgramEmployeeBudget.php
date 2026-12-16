<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProgramEmployeeBudget extends Model
{
    protected $fillable = [
        'training_program_id',
        'training_class_id',
        'class_enrollment_id',
        'karyawan_id',
        'nik',
        'employee_name',
        'role_type',
        'allocation_scope',
        'payee_key',
        'position',
        'placement',
        'grade',
        'budget_key',
        'program_budget_item_id',
        'amount',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function program(): BelongsTo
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

    public function budgetItem(): BelongsTo
    {
        return $this->belongsTo(ProgramBudgetItem::class, 'program_budget_item_id');
    }
}
