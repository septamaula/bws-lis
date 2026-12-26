<?php

namespace App\Policies;

use App\Models\TrainingClass;
use App\Models\User;

class TrainingClassPolicy
{
    /**
     * Determine whether the user can download an attachment or documentation photo belonging to this class.
     */
    public function downloadAttachment(User $user, TrainingClass $class): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if ($class->facilitator_id !== null && (int) $class->facilitator_id === (int) $user->id) {
            return true;
        }

        $picIds = array_map('intval', is_array($class->pic_user_ids) ? $class->pic_user_ids : []);
        if (in_array((int) $user->id, $picIds, true)) {
            return true;
        }

        $isEnrolled = $class->enrollments()
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id);
                if (! empty($user->nik)) {
                    $query->orWhere('nik', $user->nik);
                }
            })
            ->exists();

        if ($isEnrolled) {
            return true;
        }

        return $this->hasClassAdminPermission($user);
    }

    /**
     * Determine whether the user can download an unlinked/pending class attachment upload.
     */
    public function downloadUnlinkedAttachment(User $user): bool
    {
        return $this->isSuperAdmin($user) || $this->hasClassAdminPermission($user);
    }

    private function isSuperAdmin(User $user): bool
    {
        return $user->role_name === 'Super Admin'
            || ($user->level && $user->level->is_admin);
    }

    private function hasClassAdminPermission(User $user): bool
    {
        foreach ([
            'class/view',
            'class/create',
            'class/edit',
            'class/manage',
            'class/maker_submit',
            'class/checker_approve',
            'program/view',
            'program/edit',
        ] as $key) {
            if ($user->hasAccess($key)) {
                return true;
            }
        }

        return false;
    }
}
