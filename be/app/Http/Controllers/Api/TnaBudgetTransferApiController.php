<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TnaBudgetTransfer;
use App\Models\TnaItem;
use App\Models\TnaProposal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TnaBudgetTransferApiController extends Controller
{
    /**
     * GET /api/tna/budget-transfers
     * Mengambil daftar TNA (khususnya yang Approved & Aktif/Open) beserta riwayat transfer anggaran.
     */
    public function index(Request $request): JsonResponse
    {
        $proposals = TnaProposal::with(['items.category', 'fiscalYear'])
            ->orderByDesc('year')
            ->get()
            ->map(function ($p) {
                $p->is_eligible_for_transfer = ($p->status === 'APPROVED' && $p->tna_status === 'Aktif');

                return $p;
            });

        $transfers = TnaBudgetTransfer::with(['proposal', 'transferredBy', 'approvedBy'])
            ->orderByDesc('id')
            ->get();

        if ($request->filled('tna_proposal_id')) {
            $pid = (int) $request->input('tna_proposal_id');
            $transfers = $transfers->where('tna_proposal_id', $pid)->values();
        }

        return response()->json([
            'proposals' => $proposals,
            'transfers' => $transfers,
        ]);
    }

    /**
     * POST /api/tna/budget-transfers
     * Memindahkan pagu anggaran antar program di dalam TNA yang Approved & masih Open (Aktif).
     * Memastikan Remaining Budget sumber tidak boleh minus.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tna_proposal_id' => 'required|exists:tna_proposals,id',
            'source_tna_item_id' => 'required|exists:tna_items,id',
            'destination_tna_item_id' => 'required|exists:tna_items,id|different:source_tna_item_id',
            'transfer_amount' => 'required|numeric|gt:0',
            'reason' => 'nullable|string|max:500',
            'approval_type' => 'nullable|in:DOCUMENT,WORKFLOW',
            'memo_document' => 'required_if:approval_type,DOCUMENT|nullable|file|mimes:pdf,doc,docx,jpg,jpeg,png|max:15360',
        ], [
            'destination_tna_item_id.different' => 'Program sumber dan program destinasi tidak boleh sama.',
            'transfer_amount.gt' => 'Nominal transfer harus lebih besar dari Rp 0.',
            'memo_document.required_if' => 'Dokumen memo wajib diunggah jika memilih mode Approval Dengan Dokumen.',
        ]);

        $approvalType = $validated['approval_type'] ?? 'DOCUMENT';
        $requireDocument = ($validated['approval_type'] ?? null) === 'DOCUMENT';

        $proposal = TnaProposal::findOrFail($validated['tna_proposal_id']);

        if ($proposal->status !== 'APPROVED') {
            return response()->json([
                'message' => "Transfer anggaran hanya diperbolehkan untuk dokumen TNA yang sudah disetujui (APPROVED). Status saat ini: {$proposal->status}.",
            ], 422);
        }

        if ($proposal->tna_status !== 'Aktif') {
            return response()->json([
                'message' => "Dokumen TNA Tahun {$proposal->year} berstatus {$proposal->tna_status} (tidak open). Transfer anggaran hanya dapat dilakukan saat posisi TNA masih Aktif / Open.",
            ], 422);
        }

        $amount = round((float) $validated['transfer_amount'], 2);
        $user = $request->user();

        $memoPath = null;
        $memoName = null;
        if ($request->hasFile('memo_document') && $request->file('memo_document')->isValid()) {
            $file = $request->file('memo_document');
            $memoName = $file->getClientOriginalName();
            $memoPath = $file->store('attachments/tna_transfers', 'public');
        }

        if ($requireDocument && ! $memoPath) {
            return response()->json([
                'message' => 'Dokumen memo wajib diunggah untuk mode Approval Dengan Dokumen.',
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($proposal, $validated, $amount, $user, $memoPath, $memoName, $approvalType) {
                $source = TnaItem::where('id', $validated['source_tna_item_id'])
                    ->where('tna_proposal_id', $proposal->id)
                    ->lockForUpdate()
                    ->first();

                $dest = TnaItem::where('id', $validated['destination_tna_item_id'])
                    ->where('tna_proposal_id', $proposal->id)
                    ->lockForUpdate()
                    ->first();

                if (! $source || ! $dest) {
                    return ['error' => 'Program sumber atau destinasi tidak ditemukan dalam dokumen TNA terpilih.', 'code' => 422];
                }

                $srcBudgetBefore = (float) ($source->budget ?? $source->estimated_cost ?? 0);
                $srcReal = (float) ($source->realization_amount ?? 0);
                $srcRemainingBefore = round($srcBudgetBefore - $srcReal, 2);

                if ($srcRemainingBefore <= 0) {
                    return [
                        'error' => "Remaining Budget program sumber ({$source->recommended_program}) sudah Rp 0 dan tidak tersedia untuk dipindahkan.",
                        'code' => 422,
                    ];
                }

                if ($amount > $srcRemainingBefore || ($srcBudgetBefore - $amount) < $srcReal) {
                    $formattedRem = 'Rp '.number_format($srcRemainingBefore, 0, ',', '.');

                    return [
                        'error' => "Nominal transfer melebihi Remaining Budget program sumber ({$formattedRem}). Sisa anggaran tidak boleh minus.",
                        'code' => 422,
                    ];
                }

                $destBudgetBefore = (float) ($dest->budget ?? $dest->estimated_cost ?? 0);
                $destReal = (float) ($dest->realization_amount ?? 0);
                $destRemainingBefore = round($destBudgetBefore - $destReal, 2);

                $srcBudgetAfter = round($srcBudgetBefore - $amount, 2);
                $srcRemainingAfter = round($srcBudgetAfter - $srcReal, 2);

                $destBudgetAfter = round($destBudgetBefore + $amount, 2);
                $destRemainingAfter = round($destBudgetAfter - $destReal, 2);

                $isImmediateApprove = ($approvalType === 'DOCUMENT');

                if ($isImmediateApprove) {
                    // Update Source TnaItem
                    $srcPartCount = (int) ($source->target_participants_count ?: 1);
                    $source->update([
                        'budget' => $srcBudgetAfter,
                        'estimated_cost' => $srcBudgetAfter,
                        'cost_per_participant' => round($srcBudgetAfter / max(1, $srcPartCount), 2),
                    ]);

                    // Update Destination TnaItem
                    $destPartCount = (int) ($dest->target_participants_count ?: 1);
                    $dest->update([
                        'budget' => $destBudgetAfter,
                        'estimated_cost' => $destBudgetAfter,
                        'cost_per_participant' => round($destBudgetAfter / max(1, $destPartCount), 2),
                    ]);
                }

                // Generate unique transfer code
                $seq = TnaBudgetTransfer::where('tna_proposal_id', $proposal->id)->count() + 1;
                $code = "TRF-TNA-{$proposal->year}-".str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                while (TnaBudgetTransfer::where('transfer_code', $code)->exists()) {
                    $seq++;
                    $code = "TRF-TNA-{$proposal->year}-".str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                }

                $srcName = $source->recommended_program ?: ($source->sub_category_name ?: 'Program Sumber');
                $destName = $dest->recommended_program ?: ($dest->sub_category_name ?: 'Program Destinasi');

                $transfer = TnaBudgetTransfer::create([
                    'transfer_code' => $code,
                    'tna_proposal_id' => $proposal->id,
                    'source_tna_item_id' => $source->id,
                    'destination_tna_item_id' => $dest->id,
                    'source_program_name' => $srcName,
                    'destination_program_name' => $destName,
                    'transfer_amount' => $amount,
                    'source_budget_before' => $srcBudgetBefore,
                    'source_realization_at_transfer' => $srcReal,
                    'source_remaining_before' => $srcRemainingBefore,
                    'source_budget_after' => $srcBudgetAfter,
                    'source_remaining_after' => $srcRemainingAfter,
                    'dest_budget_before' => $destBudgetBefore,
                    'dest_realization_at_transfer' => $destReal,
                    'dest_remaining_before' => $destRemainingBefore,
                    'dest_budget_after' => $destBudgetAfter,
                    'dest_remaining_after' => $destRemainingAfter,
                    'reason' => $validated['reason'] ?? null,
                    'approval_type' => $approvalType,
                    'status' => $isImmediateApprove ? 'APPROVED' : 'SUBMITTED',
                    'memo_document_path' => $memoPath,
                    'memo_document_name' => $memoName,
                    'transferred_by' => $user?->id,
                    'transferred_at' => now(),
                    'approved_by' => $isImmediateApprove ? $user?->id : null,
                    'approved_at' => $isImmediateApprove ? now() : null,
                ]);

                if ($isImmediateApprove) {
                    // Recompute proposal totals (should remain conserved)
                    $totalBudget = (float) $proposal->items()->sum(DB::raw('COALESCE(budget, estimated_cost, 0)'));
                    $proposal->update([
                        'total_budget_requested' => $totalBudget,
                        'total_budget_approved' => $totalBudget,
                    ]);
                }

                AuditLog::record(
                    $isImmediateApprove ? 'TNA_BUDGET_TRANSFER' : 'TNA_BUDGET_TRANSFER_SUBMITTED',
                    $proposal,
                    [
                        'source_program' => $srcName,
                        'source_budget_before' => $srcBudgetBefore,
                        'dest_program' => $destName,
                        'dest_budget_before' => $destBudgetBefore,
                    ],
                    [
                        'transfer_code' => $code,
                        'approval_type' => $approvalType,
                        'status' => $isImmediateApprove ? 'APPROVED' : 'SUBMITTED',
                        'transfer_amount' => $amount,
                        'source_budget_after' => $srcBudgetAfter,
                        'dest_budget_after' => $destBudgetAfter,
                        'reason' => $validated['reason'] ?? null,
                        'memo_document_name' => $memoName,
                    ]
                );

                return ['transfer' => $transfer->load(['proposal', 'transferredBy', 'approvedBy'])];
            });

            if (isset($result['error'])) {
                return response()->json(['message' => $result['error']], $result['code']);
            }

            $freshProposal = TnaProposal::with(['items.category', 'fiscalYear'])->find($proposal->id);

            $msg = $approvalType === 'DOCUMENT'
                ? 'Transfer anggaran sebesar Rp '.number_format($amount, 0, ',', '.')." ({$result['transfer']->transfer_code}) berhasil diproses & disetujui via dokumen."
                : 'Pengajuan transfer anggaran sebesar Rp '.number_format($amount, 0, ',', '.')." ({$result['transfer']->transfer_code}) berhasil dikirim untuk persetujuan (tanpa dokumen).";

            return response()->json([
                'message' => $msg,
                'transfer' => $result['transfer'],
                'proposal' => $freshProposal,
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Gagal memproses transfer anggaran TNA: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/tna/budget-transfers/{id}/workflow-action
     * Menyetujui atau menolak pengajuan transfer anggaran tanpa dokumen (status SUBMITTED).
     */
    public function workflowAction(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => 'required|in:APPROVE,REJECT',
            'notes' => 'nullable|string|max:500',
        ]);

        $transfer = TnaBudgetTransfer::with('proposal')->findOrFail($id);

        if ($transfer->status !== 'SUBMITTED') {
            return response()->json([
                'message' => "Pengajuan transfer {$transfer->transfer_code} sudah berstatus {$transfer->status}.",
            ], 422);
        }

        $user = $request->user();
        $decision = $validated['decision'];
        $notes = $validated['notes'] ?? null;

        if ($decision === 'REJECT') {
            $transfer->update([
                'status' => 'REJECTED',
                'approval_notes' => $notes,
                'approved_by' => $user?->id,
                'approved_at' => now(),
            ]);

            AuditLog::record(
                'TNA_BUDGET_TRANSFER_REJECTED',
                $transfer->proposal,
                ['transfer_code' => $transfer->transfer_code, 'status' => 'SUBMITTED'],
                ['transfer_code' => $transfer->transfer_code, 'status' => 'REJECTED', 'notes' => $notes]
            );

            return response()->json([
                'message' => "Pengajuan transfer {$transfer->transfer_code} telah ditolak.",
                'transfer' => $transfer->fresh(['proposal', 'transferredBy', 'approvedBy']),
            ]);
        }

        try {
            $result = DB::transaction(function () use ($transfer, $user, $notes) {
                $proposal = TnaProposal::findOrFail($transfer->tna_proposal_id);
                $source = TnaItem::where('id', $transfer->source_tna_item_id)
                    ->where('tna_proposal_id', $proposal->id)
                    ->lockForUpdate()
                    ->first();
                $dest = TnaItem::where('id', $transfer->destination_tna_item_id)
                    ->where('tna_proposal_id', $proposal->id)
                    ->lockForUpdate()
                    ->first();

                if (! $source || ! $dest) {
                    return ['error' => 'Item program sumber atau destinasi tidak ditemukan.', 'code' => 422];
                }

                $amount = (float) $transfer->transfer_amount;
                $srcBudgetBefore = (float) ($source->budget ?? $source->estimated_cost ?? 0);
                $srcReal = (float) ($source->realization_amount ?? 0);
                $srcRemainingBefore = round($srcBudgetBefore - $srcReal, 2);

                if ($amount > $srcRemainingBefore || ($srcBudgetBefore - $amount) < $srcReal) {
                    $formattedRem = 'Rp '.number_format($srcRemainingBefore, 0, ',', '.');

                    return [
                        'error' => "Sisa anggaran sumber saat ini ({$formattedRem}) tidak mencukupi untuk menyetujui transfer ini.",
                        'code' => 422,
                    ];
                }

                $destBudgetBefore = (float) ($dest->budget ?? $dest->estimated_cost ?? 0);
                $destReal = (float) ($dest->realization_amount ?? 0);
                $destRemainingBefore = round($destBudgetBefore - $destReal, 2);

                $srcBudgetAfter = round($srcBudgetBefore - $amount, 2);
                $srcRemainingAfter = round($srcBudgetAfter - $srcReal, 2);
                $destBudgetAfter = round($destBudgetBefore + $amount, 2);
                $destRemainingAfter = round($destBudgetAfter - $destReal, 2);

                $srcPartCount = (int) ($source->target_participants_count ?: 1);
                $source->update([
                    'budget' => $srcBudgetAfter,
                    'estimated_cost' => $srcBudgetAfter,
                    'cost_per_participant' => round($srcBudgetAfter / max(1, $srcPartCount), 2),
                ]);

                $destPartCount = (int) ($dest->target_participants_count ?: 1);
                $dest->update([
                    'budget' => $destBudgetAfter,
                    'estimated_cost' => $destBudgetAfter,
                    'cost_per_participant' => round($destBudgetAfter / max(1, $destPartCount), 2),
                ]);

                $transfer->update([
                    'status' => 'APPROVED',
                    'source_budget_before' => $srcBudgetBefore,
                    'source_realization_at_transfer' => $srcReal,
                    'source_remaining_before' => $srcRemainingBefore,
                    'source_budget_after' => $srcBudgetAfter,
                    'source_remaining_after' => $srcRemainingAfter,
                    'dest_budget_before' => $destBudgetBefore,
                    'dest_realization_at_transfer' => $destReal,
                    'dest_remaining_before' => $destRemainingBefore,
                    'dest_budget_after' => $destBudgetAfter,
                    'dest_remaining_after' => $destRemainingAfter,
                    'approval_notes' => $notes,
                    'approved_by' => $user?->id,
                    'approved_at' => now(),
                ]);

                $totalBudget = (float) $proposal->items()->sum(DB::raw('COALESCE(budget, estimated_cost, 0)'));
                $proposal->update([
                    'total_budget_requested' => $totalBudget,
                    'total_budget_approved' => $totalBudget,
                ]);

                AuditLog::record(
                    'TNA_BUDGET_TRANSFER_APPROVED',
                    $proposal,
                    ['transfer_code' => $transfer->transfer_code, 'status' => 'SUBMITTED'],
                    [
                        'transfer_code' => $transfer->transfer_code,
                        'status' => 'APPROVED',
                        'transfer_amount' => $amount,
                        'source_budget_after' => $srcBudgetAfter,
                        'dest_budget_after' => $destBudgetAfter,
                        'notes' => $notes,
                    ]
                );

                return ['transfer' => $transfer->fresh(['proposal', 'transferredBy', 'approvedBy'])];
            });

            if (isset($result['error'])) {
                return response()->json(['message' => $result['error']], $result['code']);
            }

            return response()->json([
                'message' => "Pengajuan transfer {$transfer->transfer_code} berhasil disetujui dan saldo anggaran telah diperbarui.",
                'transfer' => $result['transfer'],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Gagal memproses persetujuan transfer: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/tna/budget-transfers/{id}/memo
     * Mengunduh / menampilkan dokumen memo pendukung pemindahan anggaran TNA.
     */
    public function downloadMemo(int $id): BinaryFileResponse|JsonResponse
    {
        $transfer = TnaBudgetTransfer::findOrFail($id);

        if (! $transfer->memo_document_path || ! Storage::disk('public')->exists($transfer->memo_document_path)) {
            return response()->json(['message' => 'Dokumen memo tidak ditemukan.'], 404);
        }

        $path = Storage::disk('public')->path($transfer->memo_document_path);

        return response()->download($path, $transfer->memo_document_name ?: basename($path));
    }
}
