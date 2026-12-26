<?php

namespace App\Policies;

use App\Models\TrainingTask;
use App\Models\User;

class TrainingTaskPolicy
{
    /**
     * Determine whether the user can download the attached task document.
     */
    public function downloadFile(User $user, TrainingTask $task): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if ($task->user_id !== null && (int) $task->user_id === (int) $user->id) {
            return true;
        }

        if ($task->created_by !== null && (int) $task->created_by === (int) $user->id) {
            return true;
        }

        $enrollment = $task->relationLoaded('enrollment')
            ? $task->enrollment
            : $task->enrollment()->first();

        if ($enrollment) {
            if ($enrollment->user_id !== null && (int) $enrollment->user_id === (int) $user->id) {
                return true;
            }

            if (! empty($user->nik) && ! empty($enrollment->nik) && strcasecmp((string) $enrollment->nik, (string) $user->nik) === 0) {
                return true;
            }
        }

        if ($task->training_class_id !== null) {
            $class = $task->relationLoaded('trainingClass')
                ? $task->trainingClass
                : $task->trainingClass()->first();

            if ($class) {
                if ($class->facilitator_id !== null && (int) $class->facilitator_id === (int) $user->id) {
                    return true;
                }

                $picIds = array_map('intval', is_array($class->pic_user_ids) ? $class->pic_user_ids : []);
                if (in_array((int) $user->id, $picIds, true)) {
                    return true;
                }
            }
        }

        return $this->hasAdminTaskPermission($user);
    }

    private function isSuperAdmin(User $user): bool
    {
        return $user->role_name === 'Super Admin'
            || ($user->level && $user->level->is_admin);
    }

    private function hasAdminTaskPermission(User $user): bool
    {
        foreach ([
            'tasks/view',
            'tasks/manage',
            'tasks/grade',
            'class/view',
            'class/create',
            'class/edit',
            'class/maker_submit',
            'class/checker_approve',
            'evaluation/manage',
        ] as $key) {
            if ($user->hasAccess($key)) {
                return true;
            }
        }

        return false;
    }
}
