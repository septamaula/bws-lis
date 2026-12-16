<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentDetail extends Model
{
    protected $fillable = [
        'detail_number',
        'payment_form_id',
        'payment_id_code',
        'financial_transaction_id',
        'source_line_index',
        'training_program_id',
        'training_class_id',
        'class_enrollment_id',
        'pic_user_id',
        'pic_name',
        'transaction_date',
        'cls_code',
        'program_code',
        'program_name',
        'budget_key',
        'category',
        'payee_type',
        'amount',
        'nik_or_acc_no',
        'acc_name',
        'bank_name',
        'invoice_number',
        'remarks',
        'dpp_amount',
        'ppn_amount',
        'pph_amount',
        'total_transfer',
        'payment_code',
        'check_key',
        'receipt_file_path',
        'receipt_file_name',
        'validation_status',
        'validated_by',
        'validated_at',
        'validation_notes',
    ];

    protected $casts = [
        'transaction_date' => 'date',
        'amount' => 'decimal:2',
        'dpp_amount' => 'decimal:2',
        'ppn_amount' => 'decimal:2',
        'pph_amount' => 'decimal:2',
        'total_transfer' => 'decimal:2',
        'validated_at' => 'datetime',
    ];

    public function paymentForm(): BelongsTo
    {
        return $this->belongsTo(PaymentForm::class, 'payment_form_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'financial_transaction_id');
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

    public function picUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_user_id');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }
}
