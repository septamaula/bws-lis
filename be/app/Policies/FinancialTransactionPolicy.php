<?php

namespace App\Policies;

use App\Models\ApprovalFlowStep;
use App\Models\FinancialTransaction;
use App\Models\User;

class FinancialTransactionPolicy
{
    /**
     * Determine whether the user can view the financial transaction detail.
     */
    public function view(User $user, FinancialTransaction $transaction): bool
    {
        return $this->canAccess($user, $transaction);
    }

    /**
     * Determine whether the user can download the transaction receipt attachment.
     */
    public function downloadReceipt(User $user, FinancialTransaction $transaction): bool
    {
        return $this->canAccess($user, $transaction);
    }

    private function canAccess(User $user, FinancialTransaction $transaction): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if ((int) $transaction->maker_id === (int) $user->id) {
            return true;
        }

        if ($transaction->checker_id !== null && (int) $transaction->checker_id === (int) $user->id) {
            return true;
        }

        if ($transaction->class_enrollment_id !== null) {
            $enrollment = $transaction->relationLoaded('enrollment')
                ? $transaction->enrollment
                : $transaction->enrollment()->first();

            if ($enrollment && (int) $enrollment->user_id === (int) $user->id) {
                return true;
            }
        }

        if ($this->hasTransactionPermission($user)) {
            return true;
        }

        $isHistoricalApprover = $transaction->approvalHistories()
            ->where('approver_id', $user->id)
            ->exists();

        if ($isHistoricalApprover) {
            return true;
        }

        $roleName = (string) ($user->role_name ?? '');
        if ($roleName !== '') {
            $isActiveStepApprover = ApprovalFlowStep::query()
                ->where('module_code', 'transaction')
                ->where('is_active', true)
                ->where('role_name', $roleName)
                ->exists();

            if ($isActiveStepApprover) {
                return true;
            }
        }

        return false;
    }

    private function isSuperAdmin(User $user): bool
    {
        return $user->role_name === 'Super Admin'
            || ($user->level && $user->level->is_admin);
    }

    private function hasTransactionPermission(User $user): bool
    {
        foreach ($user->resolveAccessKeys() as $key) {
            if ($key === '*' || str_starts_with($key, 'transaction/')) {
                return true;
            }
        }

        return $user->hasAccess('approvals/payment_l1')
            || $user->hasAccess('approvals/payment_final');
    }
}
