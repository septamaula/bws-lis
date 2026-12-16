<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected $fillable = [
        'nik',
        'name',
        'email',
        'password',
        'role_name',
        'level_id',
        'karyawan_id',
        'department',
        'branch',
        'phone',
        'avatar',
        'is_active',
        'can_access_employee_portal',
        'can_access_superapp',
        'last_login_at',
        'last_login_ip',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_access_employee_portal' => 'boolean',
            'can_access_superapp' => 'boolean',
        ];
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(ClassEnrollment::class);
    }

    public function tnaProposals(): HasMany
    {
        return $this->hasMany(TnaProposal::class, 'proposed_by');
    }

    public function facilitatedClasses(): HasMany
    {
        return $this->hasMany(TrainingClass::class, 'facilitator_id');
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(UserLevel::class, 'level_id', 'level_id');
    }

    public function karyawan(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'karyawan_id', 'karyawan_id');
    }

    public function hasAccess(string $controllerKey): bool
    {
        if ($this->level && $this->level->is_admin) {
            return true;
        }

        return $this->level ? $this->level->hasAccess($controllerKey) : false;
    }

    /**
     * Resolve effective RBAC permission keys attached to this user via their UserLevel.
     *
     * @return array<int, string>
     */
    public function resolveAccessKeys(): array
    {
        if ($this->role_name === 'Super Admin' || ($this->level && $this->level->is_admin)) {
            return ['*'];
        }

        return $this->level ? $this->level->getAccessKeys() : [];
    }
}
