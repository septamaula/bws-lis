<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentForm extends Model
{
    protected $fillable = [
        'form_number',
        'form_date',
        'title',
        'division_name',
        'maker_id',
        'maker_name',
        'maker_title',
        'checker_id',
        'checker_name',
        'checker_title',
        'approver_id',
        'approver_name',
        'approver_title',
        'remuneration_staff_name',
        'remuneration_unit_head_name',
        'remuneration_dept_head_name',
        'total_amount',
        'status',
        'notes',
        'submitted_at',
        'checked_at',
        'approved_at',
        'disbursed_at',
    ];

    protected $casts = [
        'form_date' => 'date',
        'total_amount' => 'decimal:2',
        'submitted_at' => 'datetime',
        'checked_at' => 'datetime',
        'approved_at' => 'datetime',
        'disbursed_at' => 'datetime',
    ];

    public function details(): HasMany
    {
        return $this->hasMany(PaymentDetail::class, 'payment_form_id')->orderBy('id');
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checker_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }
}
