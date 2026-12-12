<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TnaBudgetTransfer extends Model
{
    use HasFactory;

    protected $fillable = [
        'transfer_code',
        'tna_proposal_id',
        'source_tna_item_id',
        'destination_tna_item_id',
        'source_program_name',
        'destination_program_name',
        'transfer_amount',
        'source_budget_before',
        'source_realization_at_transfer',
        'source_remaining_before',
        'source_budget_after',
        'source_remaining_after',
        'dest_budget_before',
        'dest_realization_at_transfer',
        'dest_remaining_before',
        'dest_budget_after',
        'dest_remaining_after',
        'reason',
        'approval_type',
        'status',
        'memo_document_path',
        'memo_document_name',
        'approval_notes',
        'transferred_by',
        'transferred_at',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'transfer_amount' => 'decimal:2',
        'source_budget_before' => 'decimal:2',
        'source_realization_at_transfer' => 'decimal:2',
        'source_remaining_before' => 'decimal:2',
        'source_budget_after' => 'decimal:2',
        'source_remaining_after' => 'decimal:2',
        'dest_budget_before' => 'decimal:2',
        'dest_realization_at_transfer' => 'decimal:2',
        'dest_remaining_before' => 'decimal:2',
        'dest_budget_after' => 'decimal:2',
        'dest_remaining_after' => 'decimal:2',
        'transferred_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(TnaProposal::class, 'tna_proposal_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function sourceItem(): BelongsTo
    {
        return $this->belongsTo(TnaItem::class, 'source_tna_item_id');
    }

    public function destinationItem(): BelongsTo
    {
        return $this->belongsTo(TnaItem::class, 'destination_tna_item_id');
    }

    public function transferredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'transferred_by');
    }
}
