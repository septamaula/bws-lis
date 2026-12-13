<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrainingClass extends Model
{
    protected $fillable = [
        'program_id',
        'tna_proposal_id',
        'class_code',
        'pic_name',
        'pic_user_ids',
        'batch_name',
        'method',
        'start_date',
        'end_date',
        'max_quota',
        'is_unlimited',
        'enrolled_count',
        'location_or_url',
        'facilitator_id',
        'dual_control_status',
        'maker_id',
        'checker_id',
        'checker_notes',
        'approved_at',
        'daily_schedule',
        'duration_hours',
        'duration_days',
        'trainer_name',
        'instructors',
        'passing_grade',
        'description',
        'notes',
        'documents',
        'documentation_photos',
        'evaluation_config',
        'is_attendance_open',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'approved_at' => 'datetime',
        'max_quota' => 'integer',
        'is_unlimited' => 'boolean',
        'enrolled_count' => 'integer',
        'duration_hours' => 'float',
        'duration_days' => 'integer',
        'passing_grade' => 'integer',
        'is_attendance_open' => 'boolean',
        'documents' => 'array',
        'documentation_photos' => 'array',
        'evaluation_config' => 'array',
        'instructors' => 'array',
        'pic_user_ids' => 'array',
    ];

    protected $appends = ['pic_users'];

    /**
     * Resolve linked Master Pengguna (users) records for class PICs.
     *
     * @return array<int, array{id: int, name: string, email: ?string, nik: ?string, department: ?string}>
     */
    public function getPicUsersAttribute(): array
    {
        $ids = array_values(array_filter(array_map('intval', is_array($this->pic_user_ids) ? $this->pic_user_ids : [])));
        if (empty($ids)) {
            return [];
        }

        return User::whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'nik', 'department'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'nik' => $u->nik,
                'department' => $u->department,
            ])
            ->values()
            ->all();
    }

    public function tnaProposal(): BelongsTo
    {
        return $this->belongsTo(TnaProposal::class, 'tna_proposal_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class, 'program_id');
    }

    public function facilitator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'facilitator_id');
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checker_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(ClassEnrollment::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ClassSession::class)->orderBy('session_number');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(ClassAttendance::class);
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(ClassEvaluation::class);
    }
}
