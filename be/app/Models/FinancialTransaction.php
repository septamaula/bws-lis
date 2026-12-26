<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinancialTransaction extends Model
{
    protected $fillable = [
        'trx_number',
        'training_class_id',
        'training_program_id',
        'claim_scope',
        'class_enrollment_id',
        'budget_key',
        'tna_proposal_id',
        'category',
        'description',
        'amount',
        'maker_id',
        'checker_id',
        'status',
        'current_step_order',
        'approval_status_badge',
        'submitted_at',
        'checker_notes',
        'receipt_attachment_url',
        'receipt_file_path',
        'receipt_file_name',
        'items',
        'claim_lines',
        'approved_at',
        'disbursed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'current_step_order' => 'integer',
        'items' => 'array',
        'claim_lines' => 'array',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'disbursed_at' => 'datetime',
    ];

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checker_id');
    }

    public function trainingClass(): BelongsTo
    {
        return $this->belongsTo(TrainingClass::class);
    }

    public function trainingProgram(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class, 'training_program_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(ClassEnrollment::class, 'class_enrollment_id');
    }

    public function tnaProposal(): BelongsTo
    {
        return $this->belongsTo(TnaProposal::class);
    }

    public function approvalHistories(): HasMany
    {
        return $this->hasMany(ApprovalHistory::class, 'record_id')
            ->where('module_code', 'transaction')
            ->orderBy('id');
    }

    /**
     * Generate a unique sequential transaction number with collision protection.
     */
    public static function generateNextTrxNumber(?string $year = null): string
    {
        $prefix = 'TRX-'.($year ?: date('Y')).'-';
        $latest = self::where('trx_number', 'like', $prefix.'%')
            ->orderByDesc('trx_number')
            ->value('trx_number');

        if (is_string($latest) && preg_match('/^TRX-\d{4}-(\d+)$/', $latest, $matches) === 1) {
            $seq = ((int) $matches[1]) + 1;
        } else {
            $seq = self::count() + 1;
        }

        $trxNumber = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (self::where('trx_number', $trxNumber)->exists()) {
            $seq++;
            $trxNumber = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        return $trxNumber;
    }
}
