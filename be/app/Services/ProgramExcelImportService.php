<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassEnrollment;
use App\Models\ClassSession;
use App\Models\Karyawan;
use App\Models\ProgramEmployeeBudget;
use App\Models\TrainingClass;
use App\Models\TrainingMaterial;
use App\Models\TrainingProgram;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProgramExcelImportService
{
    public function __construct(
        private readonly ProgramBudgetSyncService $budgetSync,
        private readonly ProgramMaterialSyncService $materialSync,
        private readonly ParticipantScoringService $scoring,
    ) {}

    /**
     * Import #1: Preview or commit Classes + Enrolled Participants from Excel rows.
     * Enforces Master Karyawan existence check and cross-batch duplicate check (for BATCH mode).
     *
     * @param  array<int, array<string, mixed>>  $rawRows
     * @return array<string, mixed>
     */
    public function processClassImport(TrainingProgram $program, array $rawRows, string $mode, User $actor): array
    {
        $program->load(['classes.enrollments']);

        $activeKaryawans = Karyawan::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('st_kerja')->orWhere('st_kerja', '!=', 'NONAKTIF');
            })
            ->get();

        $karByNik = $activeKaryawans->keyBy(fn ($k) => strtolower(trim((string) $k->nik)));
        $karByEmail = $activeKaryawans->filter(fn ($k) => ! empty($k->email))
            ->keyBy(fn ($k) => strtolower(trim((string) $k->email)));
        $usersByEmail = User::whereNotNull('email')->get()->keyBy(fn ($u) => strtolower(trim((string) $u->email)));

        $existingClassesByKey = [];
        $dbEnrolledByNik = []; // lowercase nik => ['class_id' => int, 'class_label' => string]
        foreach ($program->classes as $cls) {
            if (! empty($cls->class_code)) {
                $existingClassesByKey['code:'.strtolower(trim((string) $cls->class_code))] = $cls;
            }
            if (! empty($cls->batch_name)) {
                $existingClassesByKey['name:'.strtolower(trim((string) $cls->batch_name))] = $cls;
            }
            $label = trim(($cls->class_code ? $cls->class_code.' — ' : '').($cls->batch_name ?? 'Class #'.$cls->id));
            foreach ($cls->enrollments as $enr) {
                $nikKey = strtolower(trim((string) ($enr->nik ?? '')));
                if ($nikKey !== '') {
                    $dbEnrolledByNik[$nikKey] = [
                        'class_id' => (int) $cls->id,
                        'class_label' => $label,
                    ];
                }
            }
        }

        $isOpenForAll = $program->isOpenForAll();
        $progStart = $program->start_date?->toDateString();
        $progEnd = $program->end_date?->toDateString();

        $excelEnrolledByNik = []; // lowercase nik => ['target_key' => string, 'batch_label' => string]
        $seenInTargetClass = []; // target_key => [nik => true]

        $classesPreviewMap = [];
        $rowsPreview = [];

        $validParticipantRows = 0;
        $rejectedRows = 0;
        $classOnlyRows = 0;
        $notFoundInMasterCount = 0;
        $alreadyInOtherBatchCount = 0;
        $duplicateCount = 0;
        $invalidDateCount = 0;

        foreach ($rawRows as $idx => $raw) {
            $rowNo = (int) ($raw['row_no'] ?? ($idx + 2));
            $classCode = trim((string) ($raw['class_code'] ?? ''));
            $batchName = trim((string) ($raw['batch_name'] ?? ''));
            $nik = trim((string) ($raw['nik'] ?? ''));
            $rawName = trim((string) ($raw['name'] ?? ''));

            if ($classCode === '' && $batchName === '' && $nik === '' && $rawName === '') {
                continue;
            }

            // Determine matched existing class or target group key
            $matchedClass = null;
            if ($classCode !== '' && isset($existingClassesByKey['code:'.strtolower($classCode)])) {
                $matchedClass = $existingClassesByKey['code:'.strtolower($classCode)];
            } elseif ($batchName !== '' && isset($existingClassesByKey['name:'.strtolower($batchName)])) {
                $matchedClass = $existingClassesByKey['name:'.strtolower($batchName)];
            }

            if ($matchedClass) {
                $targetKey = 'existing:'.$matchedClass->id;
                $resolvedBatchName = $matchedClass->batch_name;
                $resolvedClassCode = $matchedClass->class_code;
            } else {
                if ($batchName === '' && $classCode === '') {
                    if ($program->classes->count() === 1) {
                        $matchedClass = $program->classes->first();
                        $targetKey = 'existing:'.$matchedClass->id;
                        $resolvedBatchName = $matchedClass->batch_name;
                        $resolvedClassCode = $matchedClass->class_code;
                    } else {
                        $resolvedBatchName = $program->title.' — Batch 1';
                        $resolvedClassCode = '';
                        $targetKey = 'new:'.strtolower($resolvedBatchName);
                    }
                } else {
                    $resolvedBatchName = $batchName !== '' ? $batchName : $classCode;
                    $resolvedClassCode = $classCode;
                    $targetKey = 'new:'.strtolower($classCode !== '' ? $classCode : $resolvedBatchName);
                }
            }

            $startDate = $this->normalizeDateString($raw['start_date'] ?? null) ?? ($matchedClass?->start_date?->toDateString() ?? $progStart ?? now()->toDateString());
            $endDate = $this->normalizeDateString($raw['end_date'] ?? null) ?? ($matchedClass?->end_date?->toDateString() ?? $progEnd ?? $startDate);

            // Validate class period
            $dateReason = null;
            if ($endDate < $startDate) {
                $dateReason = "Tanggal selesai ({$endDate}) lebih awal dari tanggal mulai ({$startDate}).";
            } elseif ($progStart && ($startDate < $progStart || $endDate < $progStart)) {
                $dateReason = "Tanggal kelas ({$startDate}) di luar periode awal program ({$progStart}).";
            } elseif ($progEnd && ($endDate > $progEnd || $startDate > $progEnd)) {
                $dateReason = "Tanggal kelas ({$endDate}) melebihi periode akhir program ({$progEnd}).";
            }

            if (! isset($classesPreviewMap[$targetKey])) {
                $classesPreviewMap[$targetKey] = [
                    'target_key' => $targetKey,
                    'existing_class_id' => $matchedClass?->id,
                    'class_code' => $resolvedClassCode,
                    'batch_name' => $resolvedBatchName,
                    'method' => trim((string) ($raw['method'] ?? '')) ?: ($matchedClass?->method ?: ($program->method ?: 'In-Classroom')),
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'daily_schedule' => trim((string) ($raw['daily_schedule'] ?? '')) ?: ($matchedClass?->daily_schedule ?: '08:30 - 16:30 WIB'),
                    'location_or_url' => trim((string) ($raw['location_or_url'] ?? '')) ?: ($matchedClass?->location_or_url ?: ($program->location ?: 'BWS Corporate Learning Center')),
                    'trainer_name' => trim((string) ($raw['trainer_name'] ?? '')) ?: ($matchedClass?->trainer_name ?: ($program->facilitator ?: 'Tim Fasilitator BWS')),
                    'passing_grade' => is_numeric($raw['passing_grade'] ?? null) ? (int) $raw['passing_grade'] : ($matchedClass?->passing_grade ?? ($program->passing_grade ?? ParticipantScoringService::DEFAULT_PASSING_GRADE)),
                    'max_quota' => $isOpenForAll ? null : (is_numeric($raw['max_quota'] ?? null) && (int) $raw['max_quota'] > 0 ? (int) $raw['max_quota'] : ($matchedClass?->max_quota ?? max(25, (int) ($program->target_participants_count ?? 25)))),
                    'date_error' => $dateReason,
                    'has_class_only_row' => false,
                    'valid_participants' => [],
                ];
            }

            // Class header without participant info
            if ($nik === '' && $rawName === '') {
                if ($dateReason) {
                    $rejectedRows++;
                    $invalidDateCount++;
                    $rowsPreview[] = [
                        'row_no' => $rowNo,
                        'target_key' => $targetKey,
                        'class_label' => $resolvedClassCode ? "{$resolvedClassCode} — {$resolvedBatchName}" : $resolvedBatchName,
                        'nik' => '-',
                        'name' => '-',
                        'position' => '-',
                        'department' => '-',
                        'placement' => '-',
                        'master_matched' => false,
                        'status' => 'REJECTED',
                        'reason_code' => 'INVALID_DATE',
                        'reason' => $dateReason,
                    ];
                } else {
                    $classesPreviewMap[$targetKey]['has_class_only_row'] = true;
                    $classOnlyRows++;
                    $rowsPreview[] = [
                        'row_no' => $rowNo,
                        'target_key' => $targetKey,
                        'class_label' => $resolvedClassCode ? "{$resolvedClassCode} — {$resolvedBatchName}" : $resolvedBatchName,
                        'nik' => '-',
                        'name' => '(Header Kelas Tanpa Peserta)',
                        'position' => '-',
                        'department' => '-',
                        'placement' => '-',
                        'master_matched' => false,
                        'status' => 'CLASS_ONLY',
                        'reason_code' => 'CLASS_ONLY',
                        'reason' => 'Membuat / memperbarui metadata kelas.',
                    ];
                }
                continue;
            }

            $kar = $this->findActiveKaryawan($karByNik, $nik, $rawName);
            $karNikKey = $kar ? strtolower(trim((string) $kar->nik)) : strtolower($nik);

            $status = 'VALID';
            $reasonCode = 'OK';
            $reason = $matchedClass ? 'Peserta valid — ditambahkan ke kelas ini.' : 'Peserta valid — masuk ke kelas baru.';

            if ($dateReason) {
                $status = 'REJECTED';
                $reasonCode = 'INVALID_DATE';
                $reason = $dateReason;
                $invalidDateCount++;
            } elseif (! $kar) {
                $status = 'REJECTED';
                $reasonCode = 'NOT_FOUND_IN_MASTER';
                $reason = $nik !== ''
                    ? "NIK '{$nik}' tidak ditemukan atau tidak aktif di Master Karyawan."
                    : "Karyawan '{$rawName}' tidak ditemukan di Master Karyawan (NIK wajib valid).";
                $notFoundInMasterCount++;
            } else {
                // Check already enrolled in DB
                $dbMatch = $dbEnrolledByNik[$karNikKey] ?? null;
                if ($dbMatch) {
                    if ($matchedClass && (int) $dbMatch['class_id'] === (int) $matchedClass->id) {
                        $status = 'REJECTED';
                        $reasonCode = 'ALREADY_IN_TARGET_CLASS';
                        $reason = "Karyawan sudah terdaftar di kelas ini ({$dbMatch['class_label']}).";
                        $duplicateCount++;
                    } elseif (! $isOpenForAll) {
                        $status = 'REJECTED';
                        $reasonCode = 'ALREADY_IN_OTHER_BATCH';
                        $reason = "Karyawan sudah mengikuti batch sebelumnya ({$dbMatch['class_label']}) pada program ini.";
                        $alreadyInOtherBatchCount++;
                    }
                }

                // Check within uploaded Excel file
                if ($status === 'VALID') {
                    if (isset($seenInTargetClass[$targetKey][$karNikKey])) {
                        $status = 'REJECTED';
                        $reasonCode = 'DUPLICATE_IN_EXCEL';
                        $reason = 'NIK duplikat dalam batch yang sama pada file Excel.';
                        $duplicateCount++;
                    } elseif (! $isOpenForAll && isset($excelEnrolledByNik[$karNikKey]) && $excelEnrolledByNik[$karNikKey]['target_key'] !== $targetKey) {
                        $status = 'REJECTED';
                        $reasonCode = 'ALREADY_IN_OTHER_BATCH';
                        $reason = "NIK ganda lintas batch pada file Excel (sudah di {$excelEnrolledByNik[$karNikKey]['batch_label']}).";
                        $alreadyInOtherBatchCount++;
                    }
                }
            }

            if ($status === 'VALID') {
                $validParticipantRows++;
                $seenInTargetClass[$targetKey][$karNikKey] = true;
                $excelEnrolledByNik[$karNikKey] = [
                    'target_key' => $targetKey,
                    'batch_label' => $resolvedBatchName,
                ];
                $linkedUser = ! empty($kar->email) ? $usersByEmail->get(strtolower(trim((string) $kar->email))) : null;
                $classesPreviewMap[$targetKey]['valid_participants'][] = [
                    'user_id' => $linkedUser?->id,
                    'nik' => $kar->nik,
                    'name' => $kar->nama,
                    'department' => trim((string) ($raw['department'] ?? '')) ?: ($kar->departemen ?: 'Operations'),
                    'position' => trim((string) ($raw['position'] ?? '')) ?: ($kar->jabatan ?: 'Staff'),
                    'branch' => trim((string) ($raw['placement'] ?? '')) ?: ($kar->kantor_cabang ?: 'Kantor Pusat'),
                    'grade' => $kar->golongan,
                ];
            } else {
                $rejectedRows++;
            }

            $rowsPreview[] = [
                'row_no' => $rowNo,
                'target_key' => $targetKey,
                'class_label' => $resolvedClassCode ? "{$resolvedClassCode} — {$resolvedBatchName}" : $resolvedBatchName,
                'nik' => $kar ? $kar->nik : ($nik ?: '-'),
                'name' => $kar ? $kar->nama : ($rawName ?: '-'),
                'position' => $kar?->jabatan ?: ($raw['position'] ?? '-'),
                'department' => $kar?->departemen ?: ($raw['department'] ?? '-'),
                'placement' => $kar?->kantor_cabang ?: ($raw['placement'] ?? '-'),
                'master_matched' => (bool) $kar,
                'status' => $status,
                'reason_code' => $reasonCode,
                'reason' => $reason,
            ];
        }

        $classesPreview = array_values(array_map(fn ($c) => [
            'target_key' => $c['target_key'],
            'existing_class_id' => $c['existing_class_id'],
            'class_code' => $c['class_code'],
            'batch_name' => $c['batch_name'],
            'method' => $c['method'],
            'start_date' => $c['start_date'],
            'end_date' => $c['end_date'],
            'valid_count' => count($c['valid_participants']),
            'date_error' => $c['date_error'],
        ], $classesPreviewMap));

        $summary = [
            'total_rows' => count($rowsPreview),
            'valid_rows' => $validParticipantRows,
            'class_only_rows' => $classOnlyRows,
            'rejected_rows' => $rejectedRows,
            'classes_count' => count(array_filter($classesPreview, fn ($c) => empty($c['date_error']))),
            'not_found_in_master_count' => $notFoundInMasterCount,
            'already_in_other_batch_count' => $alreadyInOtherBatchCount,
            'duplicate_count' => $duplicateCount,
            'invalid_date_count' => $invalidDateCount,
        ];

        if ($mode !== 'commit') {
            return [
                'mode' => 'preview',
                'summary' => $summary,
                'classes_preview' => $classesPreview,
                'rows_preview' => $rowsPreview,
            ];
        }

        $createdClassesCount = 0;
        $updatedClassesCount = 0;
        $importedParticipantsCount = 0;

        DB::transaction(function () use (
            $program,
            $classesPreviewMap,
            $isOpenForAll,
            $actor,
            $rejectedRows,
            &$createdClassesCount,
            &$updatedClassesCount,
            &$importedParticipantsCount
        ) {
            $isApproverRole = in_array($actor->role_name ?? '', ['Super Admin', 'HC Learning Head (Checker)', 'Executive', 'Dept Head'], true);
            $progMaterials = is_array($program->materials) ? $this->materialSync->normalizeProgramMaterials($program->materials) : [];

            foreach ($classesPreviewMap as $group) {
                if (! empty($group['date_error'])) {
                    continue;
                }
                if (empty($group['valid_participants']) && empty($group['has_class_only_row']) && empty($group['existing_class_id'])) {
                    continue;
                }

                $class = null;
                if (! empty($group['existing_class_id'])) {
                    $class = TrainingClass::where('program_id', $program->id)->find($group['existing_class_id']);
                    if ($class) {
                        $updatedClassesCount++;
                    }
                }

                if (! $class) {
                    $classCode = trim((string) ($group['class_code'] ?? ''));
                    if ($classCode === '' || TrainingClass::where('class_code', $classCode)->exists()) {
                        $classCode = $this->generateNextClassCode($program);
                    }
                    $days = max(1, Carbon::parse($group['start_date'])->diffInDays(Carbon::parse($group['end_date'])) + 1);
                    $class = TrainingClass::create([
                        'program_id' => $program->id,
                        'tna_proposal_id' => $program->tna_proposal_id,
                        'class_code' => $classCode,
                        'pic_name' => $actor->name ?? 'Staff HC Training',
                        'batch_name' => $group['batch_name'],
                        'method' => $group['method'],
                        'start_date' => $group['start_date'],
                        'end_date' => $group['end_date'],
                        'daily_schedule' => $group['daily_schedule'],
                        'duration_hours' => (float) ($program->duration_hours ?? ($days * 8)),
                        'duration_days' => $days,
                        'location_or_url' => $group['location_or_url'],
                        'max_quota' => $isOpenForAll ? null : max((int) ($group['max_quota'] ?? 25), count($group['valid_participants'])),
                        'is_unlimited' => $isOpenForAll,
                        'enrolled_count' => 0,
                        'trainer_name' => $group['trainer_name'],
                        'passing_grade' => $group['passing_grade'],
                        'description' => "Batch pelaksanaan untuk program {$program->title}",
                        'dual_control_status' => $isApproverRole ? 'APPROVED' : 'PENDING_CHECKER',
                        'maker_id' => $actor->id,
                        'checker_id' => $isApproverRole ? $actor->id : null,
                        'approved_at' => $isApproverRole ? now() : null,
                        'is_attendance_open' => true,
                    ]);

                    if (! $isOpenForAll && ! empty($progMaterials)) {
                        $this->materialSync->syncClassSessionsToMaterials($class, $progMaterials);
                    }
                    $createdClassesCount++;
                }

                foreach ($group['valid_participants'] as $p) {
                    ClassEnrollment::create([
                        'participant_code' => $this->scoring->generateParticipantCode(),
                        'training_class_id' => $class->id,
                        'user_id' => $p['user_id'] ?? null,
                        'nik' => $p['nik'],
                        'participant_name' => $p['name'],
                        'department' => $p['department'],
                        'branch' => $p['branch'],
                        'position' => $p['position'],
                        'grade' => $p['grade'] ?? null,
                        'attendance_status' => 'REGISTERED',
                        'completion_status' => 'NOT_STARTED',
                        'attendance_percentage' => 0,
                        'imported_at' => now(),
                    ]);
                    $importedParticipantsCount++;
                }

                $newTotal = $class->enrollments()->count();
                $updates = ['enrolled_count' => $newTotal];
                if (! $class->is_unlimited && $class->max_quota !== null && $newTotal > (int) $class->max_quota) {
                    $updates['max_quota'] = $newTotal;
                }
                $class->update($updates);
            }

            AuditLog::record('IMPORT_PROGRAM_CLASSES', $program, null, [
                'program_code' => $program->program_code,
                'created_classes' => $createdClassesCount,
                'updated_classes' => $updatedClassesCount,
                'imported_participants' => $importedParticipantsCount,
                'rejected_rows' => $rejectedRows,
            ]);
        });

        return [
            'mode' => 'commit',
            'message' => "Import kelas selesai: {$createdClassesCount} kelas baru, {$importedParticipantsCount} peserta berhasil di-import, {$rejectedRows} baris ditolak.",
            'summary' => $summary,
            'created_classes' => $createdClassesCount,
            'updated_classes' => $updatedClassesCount,
            'imported_participants' => $importedParticipantsCount,
            'rejected_rows' => $rejectedRows,
        ];
    }

    /**
     * Import #1 (3-Sheet Format): Single Class per Excel workbook.
     * Sheet 1: General Class Info (vertical key-value)
     * Sheet 2: Materials (per-class for OPEN_FOR_ALL, synced for BATCH)
     * Sheet 3: Participants (locked to active Master Karyawan + cross-batch lock for BATCH)
     *
     * @param  array<string, mixed>  $classInfo
     * @param  array<int, array<string, mixed>>  $materialsRaw
     * @param  array<int, array<string, mixed>>  $participantsRaw
     * @return array<string, mixed>
     */
    public function processStructuredClassImport(
        TrainingProgram $program,
        array $classInfo,
        array $materialsRaw,
        array $participantsRaw,
        string $mode,
        User $actor
    ): array {
        $program->load(['classes.enrollments']);

        $activeKaryawans = Karyawan::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('st_kerja')->orWhere('st_kerja', '!=', 'NONAKTIF');
            })
            ->get();

        $karByNik = $activeKaryawans->keyBy(fn ($k) => strtolower(trim((string) $k->nik)));
        $usersByEmail = User::whereNotNull('email')->get()->keyBy(fn ($u) => strtolower(trim((string) $u->email)));
        $masterMaterials = TrainingMaterial::all();

        $isOpenForAll = $program->isOpenForAll();
        $progStart = $program->start_date?->toDateString();
        $progEnd = $program->end_date?->toDateString();

        $classCode = trim((string) ($classInfo['class_code'] ?? ''));
        $batchName = trim((string) ($classInfo['batch_name'] ?? ''));

        $matchedClass = null;
        foreach ($program->classes as $cls) {
            if ($classCode !== '' && strcasecmp((string) $cls->class_code, $classCode) === 0) {
                $matchedClass = $cls;
                break;
            }
            if ($batchName !== '' && strcasecmp((string) $cls->batch_name, $batchName) === 0) {
                $matchedClass = $cls;
                break;
            }
        }

        $resolvedBatchName = $batchName !== ''
            ? $batchName
            : ($matchedClass?->batch_name ?: ($program->title.' — Batch '.($program->classes->count() + 1)));
        $resolvedClassCode = $matchedClass?->class_code ?: $classCode;

        $startDate = $this->normalizeDateString($classInfo['start_date'] ?? null) ?? ($matchedClass?->start_date?->toDateString() ?? $progStart ?? now()->toDateString());
        $endDate = $this->normalizeDateString($classInfo['end_date'] ?? null) ?? ($matchedClass?->end_date?->toDateString() ?? $progEnd ?? $startDate);

        $dateError = null;
        if ($endDate < $startDate) {
            $dateError = "Tanggal selesai ({$endDate}) lebih awal dari tanggal mulai ({$startDate}).";
        } elseif ($progStart && ($startDate < $progStart || $endDate < $progStart)) {
            $dateError = "Tanggal kelas ({$startDate}) di luar periode awal program ({$progStart}).";
        } elseif ($progEnd && ($endDate > $progEnd || $startDate > $progEnd)) {
            $dateError = "Tanggal kelas ({$endDate}) melebihi periode akhir program ({$progEnd}).";
        }

        // Parse Sheet 2: Materials
        $materialsPreview = [];
        foreach ($materialsRaw as $idx => $m) {
            $topic = trim((string) ($m['material_name'] ?? $m['topic'] ?? $m['session_name'] ?? ''));
            $matCode = trim((string) ($m['material_code'] ?? ''));
            if ($topic === '' && $matCode === '') {
                continue;
            }
            $matchedMat = $masterMaterials->first(fn ($mm) => ($matCode !== '' && strcasecmp((string) $mm->code, $matCode) === 0)
                || ($topic !== '' && strcasecmp((string) $mm->name, $topic) === 0));

            $materialsPreview[] = [
                'row_no' => (int) ($m['row_no'] ?? ($idx + 2)),
                'training_material_id' => $matchedMat?->id,
                'material_code' => $matCode !== '' ? $matCode : ($matchedMat?->code ?: 'MAT-'.str_pad((string) (count($materialsPreview) + 1), 3, '0', STR_PAD_LEFT)),
                'topic' => $topic !== '' ? $topic : ($matchedMat?->name ?: 'Materi '.(count($materialsPreview) + 1)),
                'day' => max(1, (int) ($m['day'] ?? 1)),
                'session_date' => $this->normalizeDateString($m['session_date'] ?? null) ?? $startDate,
                'duration_hours' => max(0.5, (float) ($m['duration_hours'] ?? 2)),
                'trainer_name' => trim((string) ($m['trainer_name'] ?? '')) ?: (trim((string) ($classInfo['trainer_name'] ?? '')) ?: ($program->facilitator ?: 'Tim Fasilitator BWS')),
            ];
        }

        // Build existing enrollment lookup across program batches
        $dbEnrolledByNik = [];
        foreach ($program->classes as $cls) {
            $label = trim(($cls->class_code ? $cls->class_code.' — ' : '').($cls->batch_name ?? 'Class #'.$cls->id));
            foreach ($cls->enrollments as $enr) {
                $nikKey = strtolower(trim((string) ($enr->nik ?? '')));
                if ($nikKey !== '') {
                    $dbEnrolledByNik[$nikKey] = [
                        'class_id' => (int) $cls->id,
                        'class_label' => $label,
                    ];
                }
            }
        }

        // Parse Sheet 3: Participants (Strictly locked to Master Karyawan)
        $rowsPreview = [];
        $validParticipants = [];
        $seenNiks = [];
        $rejectedRows = 0;
        $notFoundCount = 0;
        $otherBatchCount = 0;
        $dupCount = 0;
        $invalidDateCount = $dateError ? 1 : 0;

        foreach ($participantsRaw as $idx => $p) {
            $rowNo = (int) ($p['row_no'] ?? ($idx + 2));
            $nik = trim((string) ($p['nik'] ?? ''));
            $rawName = trim((string) ($p['name'] ?? ''));
            if ($nik === '' && $rawName === '') {
                continue;
            }

            // Strictly validate employee NIK against active Master Karyawan
            $kar = $this->findActiveKaryawanByNikStrict($karByNik, $nik);
            $karNikKey = $kar ? strtolower(trim((string) $kar->nik)) : strtolower($nik);

            $status = 'VALID';
            $reasonCode = 'OK';
            $reason = $matchedClass ? 'Pegawai aktif di Master Karyawan — ditambahkan ke kelas ini.' : 'Pegawai aktif di Master Karyawan — siap masuk kelas baru.';

            if ($dateError) {
                $status = 'REJECTED';
                $reasonCode = 'INVALID_DATE';
                $reason = $dateError;
            } elseif (! $kar) {
                $status = 'REJECTED';
                $reasonCode = 'NOT_FOUND_IN_MASTER';
                $reason = $nik !== ''
                    ? "NIK pegawai '{$nik}' tidak ditemukan atau tidak aktif di Master Karyawan."
                    : 'Kolom NIK pegawai wajib diisi dan terdaftar aktif di Master Karyawan.';
                $notFoundCount++;
            } else {
                $dbMatch = $dbEnrolledByNik[$karNikKey] ?? null;
                if ($dbMatch) {
                    if ($matchedClass && (int) $dbMatch['class_id'] === (int) $matchedClass->id) {
                        $status = 'REJECTED';
                        $reasonCode = 'ALREADY_IN_TARGET_CLASS';
                        $reason = "Karyawan sudah terdaftar di kelas ini ({$dbMatch['class_label']}).";
                        $dupCount++;
                    } elseif (! $isOpenForAll) {
                        $status = 'REJECTED';
                        $reasonCode = 'ALREADY_IN_OTHER_BATCH';
                        $reason = "Karyawan sudah terdaftar di batch sebelumnya ({$dbMatch['class_label']}).";
                        $otherBatchCount++;
                    }
                }

                if ($status === 'VALID' && isset($seenNiks[$karNikKey])) {
                    $status = 'REJECTED';
                    $reasonCode = 'DUPLICATE_IN_EXCEL';
                    $reason = 'NIK duplikat di Sheet Peserta.';
                    $dupCount++;
                }
            }

            if ($status === 'VALID') {
                $seenNiks[$karNikKey] = true;
                $linkedUser = ! empty($kar->email) ? $usersByEmail->get(strtolower(trim((string) $kar->email))) : null;
                $validParticipants[] = [
                    'user_id' => $linkedUser?->id,
                    'nik' => $kar->nik,
                    'name' => $kar->nama,
                    'department' => trim((string) ($p['department'] ?? '')) ?: ($kar->departemen ?: 'Operations'),
                    'position' => trim((string) ($p['position'] ?? '')) ?: ($kar->jabatan ?: 'Staff'),
                    'branch' => trim((string) ($p['placement'] ?? '')) ?: ($kar->kantor_cabang ?: 'Kantor Pusat'),
                    'grade' => $kar->golongan,
                ];
            } else {
                $rejectedRows++;
            }

            $rowsPreview[] = [
                'row_no' => $rowNo,
                'class_label' => $resolvedClassCode ? "{$resolvedClassCode} — {$resolvedBatchName}" : $resolvedBatchName,
                'nik' => $kar ? $kar->nik : ($nik ?: '-'),
                'name' => $kar ? $kar->nama : ($rawName ?: '-'),
                'position' => $kar?->jabatan ?: ($p['position'] ?? '-'),
                'department' => $kar?->departemen ?: ($p['department'] ?? '-'),
                'placement' => $kar?->kantor_cabang ?: ($p['placement'] ?? '-'),
                'master_matched' => (bool) $kar,
                'status' => $status,
                'reason_code' => $reasonCode,
                'reason' => $reason,
            ];
        }

        $maxQuota = $isOpenForAll
            ? null
            : (is_numeric($classInfo['max_quota'] ?? null) && (int) $classInfo['max_quota'] > 0
                ? (int) $classInfo['max_quota']
                : ($matchedClass?->max_quota ?? max(25, count($validParticipants), (int) ($program->target_participants_count ?? 25))));

        $classPreview = [
            'existing_class_id' => $matchedClass?->id,
            'class_code' => $resolvedClassCode,
            'batch_name' => $resolvedBatchName,
            'method' => trim((string) ($classInfo['method'] ?? '')) ?: ($matchedClass?->method ?: ($program->method ?: 'In-Classroom')),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'daily_schedule' => trim((string) ($classInfo['daily_schedule'] ?? '')) ?: ($matchedClass?->daily_schedule ?: '08:30 - 16:30 WIB'),
            'location_or_url' => trim((string) ($classInfo['location_or_url'] ?? '')) ?: ($matchedClass?->location_or_url ?: ($program->location ?: 'BWS Corporate Learning Center')),
            'trainer_name' => trim((string) ($classInfo['trainer_name'] ?? '')) ?: ($matchedClass?->trainer_name ?: ($program->facilitator ?: 'Tim Fasilitator BWS')),
            'max_quota' => $maxQuota,
            'is_unlimited' => $isOpenForAll,
            'passing_grade' => is_numeric($classInfo['passing_grade'] ?? null) ? (int) $classInfo['passing_grade'] : ($matchedClass?->passing_grade ?? ($program->passing_grade ?? ParticipantScoringService::DEFAULT_PASSING_GRADE)),
            'notes' => trim((string) ($classInfo['notes'] ?? '')) ?: $matchedClass?->notes,
            'valid_count' => count($validParticipants),
            'date_error' => $dateError,
        ];

        $summary = [
            'total_rows' => count($rowsPreview),
            'valid_rows' => count($validParticipants),
            'class_only_rows' => count($rowsPreview) === 0 && ! $dateError ? 1 : 0,
            'rejected_rows' => $rejectedRows,
            'classes_count' => $dateError ? 0 : 1,
            'materials_count' => count($materialsPreview),
            'not_found_in_master_count' => $notFoundCount,
            'already_in_other_batch_count' => $otherBatchCount,
            'duplicate_count' => $dupCount,
            'invalid_date_count' => $invalidDateCount,
        ];

        if ($mode !== 'commit') {
            return [
                'mode' => 'preview',
                'structured' => true,
                'summary' => $summary,
                'class_preview' => $classPreview,
                'classes_preview' => [$classPreview],
                'materials_preview' => $materialsPreview,
                'rows_preview' => $rowsPreview,
            ];
        }

        if ($dateError) {
            return [
                'mode' => 'commit',
                'message' => $dateError,
                'summary' => $summary,
                'created_classes' => 0,
                'updated_classes' => 0,
                'imported_participants' => 0,
                'rejected_rows' => $rejectedRows,
            ];
        }

        $createdClassesCount = 0;
        $updatedClassesCount = 0;
        $importedParticipantsCount = 0;

        DB::transaction(function () use (
            $program,
            $matchedClass,
            $classPreview,
            $materialsPreview,
            $validParticipants,
            $isOpenForAll,
            $actor,
            $rejectedRows,
            &$createdClassesCount,
            &$updatedClassesCount,
            &$importedParticipantsCount
        ) {
            $isApproverRole = in_array($actor->role_name ?? '', ['Super Admin', 'HC Learning Head (Checker)', 'Executive', 'Dept Head'], true);
            $class = $matchedClass;

            if ($class) {
                $class->update([
                    'batch_name' => $classPreview['batch_name'],
                    'method' => $classPreview['method'],
                    'start_date' => $classPreview['start_date'],
                    'end_date' => $classPreview['end_date'],
                    'daily_schedule' => $classPreview['daily_schedule'],
                    'location_or_url' => $classPreview['location_or_url'],
                    'trainer_name' => $classPreview['trainer_name'],
                    'passing_grade' => $classPreview['passing_grade'],
                    'notes' => $classPreview['notes'],
                ]);
                $updatedClassesCount++;
            } else {
                $code = trim((string) ($classPreview['class_code'] ?? ''));
                if ($code === '' || TrainingClass::where('class_code', $code)->exists()) {
                    $code = $this->generateNextClassCode($program);
                }
                $days = max(1, Carbon::parse($classPreview['start_date'])->diffInDays(Carbon::parse($classPreview['end_date'])) + 1);
                $class = TrainingClass::create([
                    'program_id' => $program->id,
                    'tna_proposal_id' => $program->tna_proposal_id,
                    'class_code' => $code,
                    'pic_name' => $actor->name ?? 'Staff HC Training',
                    'batch_name' => $classPreview['batch_name'],
                    'method' => $classPreview['method'],
                    'start_date' => $classPreview['start_date'],
                    'end_date' => $classPreview['end_date'],
                    'daily_schedule' => $classPreview['daily_schedule'],
                    'duration_hours' => (float) ($program->duration_hours ?? ($days * 8)),
                    'duration_days' => $days,
                    'location_or_url' => $classPreview['location_or_url'],
                    'max_quota' => $isOpenForAll ? null : max((int) ($classPreview['max_quota'] ?? 25), count($validParticipants)),
                    'is_unlimited' => $isOpenForAll,
                    'enrolled_count' => 0,
                    'trainer_name' => $classPreview['trainer_name'],
                    'passing_grade' => $classPreview['passing_grade'],
                    'notes' => $classPreview['notes'],
                    'description' => "Batch pelaksanaan untuk program {$program->title}",
                    'dual_control_status' => $isApproverRole ? 'APPROVED' : 'PENDING_CHECKER',
                    'maker_id' => $actor->id,
                    'checker_id' => $isApproverRole ? $actor->id : null,
                    'approved_at' => $isApproverRole ? now() : null,
                    'is_attendance_open' => true,
                ]);
                $createdClassesCount++;
            }

            // Sheet 2 Materials: apply strictly per-class for OPEN_FOR_ALL, or two-way sync for BATCH
            if (! empty($materialsPreview)) {
                $class->sessions()->delete();
                $sessionPayloads = [];
                foreach ($materialsPreview as $idx => $mat) {
                    ClassSession::create([
                        'training_class_id' => $class->id,
                        'training_material_id' => $mat['training_material_id'] ?? null,
                        'material_code' => $mat['material_code'],
                        'session_number' => $idx + 1,
                        'session_name' => $mat['topic'],
                        'topic' => $mat['topic'],
                        'day' => $mat['day'],
                        'session_date' => $mat['session_date'],
                        'duration_hours' => $mat['duration_hours'],
                        'trainer_name' => $mat['trainer_name'],
                        'location_or_url' => $class->location_or_url,
                    ]);
                    $sessionPayloads[] = [
                        'training_material_id' => $mat['training_material_id'] ?? null,
                        'material_code' => $mat['material_code'],
                        'topic' => $mat['topic'],
                        'day' => $mat['day'],
                        'trainer_name' => $mat['trainer_name'],
                    ];
                }
                if (! $isOpenForAll) {
                    $this->materialSync->syncFromClass($class, $sessionPayloads);
                }
            } elseif (! $isOpenForAll && $class->sessions()->count() === 0 && ! empty($program->materials) && is_array($program->materials)) {
                $normalized = $this->materialSync->normalizeProgramMaterials($program->materials);
                $this->materialSync->syncClassSessionsToMaterials($class, $normalized);
            }

            // Sheet 3 Participants
            foreach ($validParticipants as $p) {
                ClassEnrollment::create([
                    'participant_code' => $this->scoring->generateParticipantCode(),
                    'training_class_id' => $class->id,
                    'user_id' => $p['user_id'] ?? null,
                    'nik' => $p['nik'],
                    'participant_name' => $p['name'],
                    'department' => $p['department'],
                    'branch' => $p['branch'],
                    'position' => $p['position'],
                    'grade' => $p['grade'] ?? null,
                    'attendance_status' => 'REGISTERED',
                    'completion_status' => 'NOT_STARTED',
                    'attendance_percentage' => 0,
                    'imported_at' => now(),
                ]);
                $importedParticipantsCount++;
            }

            $newTotal = $class->enrollments()->count();
            $updates = ['enrolled_count' => $newTotal];
            if (! $class->is_unlimited && $class->max_quota !== null && $newTotal > (int) $class->max_quota) {
                $updates['max_quota'] = $newTotal;
            }
            $class->update($updates);

            AuditLog::record('IMPORT_PROGRAM_CLASSES', $program, null, [
                'program_code' => $program->program_code,
                'class_code' => $class->class_code,
                'created_classes' => $createdClassesCount,
                'updated_classes' => $updatedClassesCount,
                'materials_count' => count($materialsPreview),
                'imported_participants' => $importedParticipantsCount,
                'rejected_rows' => $rejectedRows,
            ]);
        });

        return [
            'mode' => 'commit',
            'structured' => true,
            'message' => ($createdClassesCount > 0
                ? "Kelas {$classPreview['batch_name']} berhasil dibuat"
                : "Kelas {$classPreview['batch_name']} berhasil diperbarui")
                ." (".count($materialsPreview)." materi, {$importedParticipantsCount} peserta di-import, {$rejectedRows} baris ditolak).",
            'summary' => $summary,
            'created_classes' => $createdClassesCount,
            'updated_classes' => $updatedClassesCount,
            'materials_count' => count($materialsPreview),
            'imported_participants' => $importedParticipantsCount,
            'rejected_rows' => $rejectedRows,
        ];
    }

    /**
     * Import #2: Preview or commit SS2 Budget Excel into EMPLOYEE (Participants + Internal Facilitators)
     * and BULKY (PIC/Vendor + External Facilitators).
     *
     * @param  array<int, array<string, mixed>>  $rawRows
     * @param  array<int|string, string>  $rowOverrides  Map of row_index => 'EMPLOYEE' | 'BULKY'
     * @return array<string, mixed>
     */
    public function processBudgetImport(
        TrainingProgram $program,
        array $rawRows,
        string $mode,
        string $replaceStrategy,
        string $mealsPackageTarget,
        bool $autoEnrollMissing,
        array $rowOverrides,
        User $actor
    ): array {
        $program->load(['classes.enrollments', 'budgetItems']);
        $schema = collect($this->budgetSync->getBudgetSchema($program))->keyBy('key');

        $activeKaryawans = Karyawan::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('st_kerja')->orWhere('st_kerja', '!=', 'NONAKTIF');
            })
            ->get();
        $karByNik = $activeKaryawans->keyBy(fn ($k) => strtolower(trim((string) $k->nik)));
        $usersByEmail = User::whereNotNull('email')->get()->keyBy(fn ($u) => strtolower(trim((string) $u->email)));

        $classesByCode = [];
        $classesByName = [];
        $enrollByClassAndNik = [];
        $enrollByNikProgram = [];
        foreach ($program->classes as $cls) {
            if (! empty($cls->class_code)) {
                $classesByCode[strtolower(trim((string) $cls->class_code))] = $cls;
            }
            if (! empty($cls->batch_name)) {
                $classesByName[strtolower(trim((string) $cls->batch_name))] = $cls;
            }
            foreach ($cls->enrollments as $enr) {
                $nikKey = strtolower(trim((string) ($enr->nik ?? '')));
                if ($nikKey !== '') {
                    $enrollByClassAndNik[$cls->id][$nikKey] = $enr;
                    $enrollByNikProgram[$nikKey] = [
                        'class_id' => (int) $cls->id,
                        'class_label' => $cls->class_code ?: $cls->batch_name,
                        'enrollment' => $enr,
                    ];
                }
            }
        }

        $resolvedMealsPackageKey = $mealsPackageTarget === 'budget_meeting_package' ? 'budget_meeting_package' : 'budget_meals';
        $isOpenForAll = $program->isOpenForAll();

        $rowsPreview = [];
        $validRows = [];
        $totalEmployeeAmount = 0.0;
        $totalBulkyAmount = 0.0;
        $rejectedCount = 0;
        $participantCount = 0;
        $internalFacilitatorCount = 0;
        $picVendorCount = 0;
        $externalFacilitatorCount = 0;
        $autoEnrollQueued = []; // "{$classId}|{$nikKey}" => true

        foreach ($rawRows as $idx => $raw) {
            $rowNo = (int) ($raw['row_no'] ?? ($idx + 2));
            $classIdent = trim((string) ($raw['class_code'] ?? ''));
            $progIdent = trim((string) ($raw['program_code'] ?? ''));
            $rawNik = trim((string) ($raw['nik'] ?? ''));
            $rawName = trim((string) ($raw['name'] ?? ''));
            $rawItem = trim((string) ($raw['item'] ?? ''));
            $rawMethod = trim((string) ($raw['payment_method'] ?? $raw['allocation_scope'] ?? ''));

            // Extract component amounts
            $rawAmounts = is_array($raw['amounts'] ?? null) ? $raw['amounts'] : [];
            $resolvedAmounts = [];
            $rowTotal = 0.0;
            foreach ($rawAmounts as $k => $v) {
                $num = max(0.0, (float) ($v ?? 0));
                if ($num <= 0) {
                    continue;
                }
                if ($k === 'meals_meeting_package') {
                    $resolvedAmounts[$resolvedMealsPackageKey] = ($resolvedAmounts[$resolvedMealsPackageKey] ?? 0.0) + $num;
                    $rowTotal += $num;
                } elseif ($schema->has($k)) {
                    $resolvedAmounts[$k] = ($resolvedAmounts[$k] ?? 0.0) + $num;
                    $rowTotal += $num;
                }
            }

            if ($rawNik === '' && $rawName === '' && $rawItem === '' && $rawMethod === '' && $rowTotal <= 0) {
                continue;
            }

            // Match Class under Program
            $matchedClass = null;
            if ($classIdent !== '') {
                $lc = strtolower($classIdent);
                $matchedClass = $classesByCode[$lc] ?? $classesByName[$lc] ?? null;
            } elseif ($program->classes->count() === 1) {
                $matchedClass = $program->classes->first();
            }

            // Determine whether NIK matches an active Karyawan in Master Karyawan
            $kar = $this->findActiveKaryawanByNikStrict($karByNik, $rawNik);
            $hasExplicitEmployeeNikInput = $rawNik !== '' && ! $this->isPlaceholderNik(strtolower($rawNik));

            $resolvedName = $kar
                ? $kar->nama
                : ($rawName !== '' ? $rawName : 'To Be Discuss');
            $resolvedNik = $kar ? $kar->nik : $rawNik;
            $resolvedPosition = $kar ? ($kar->jabatan ?: trim((string) ($raw['position'] ?? ''))) : trim((string) ($raw['position'] ?? ''));
            $resolvedPlacement = $kar ? ($kar->kantor_cabang ?: trim((string) ($raw['placement'] ?? ''))) : trim((string) ($raw['placement'] ?? ''));
            $resolvedGrade = $kar ? ($kar->golongan ?: trim((string) ($raw['grade'] ?? ''))) : trim((string) ($raw['grade'] ?? ''));

            $methodLower = strtolower($rawMethod);
            $itemLower = strtolower($rawItem);
            $explicitBulky = str_contains($methodLower, 'pic') || str_contains($methodLower, 'vendor') || str_contains($methodLower, 'bulky');
            $explicitEmployee = str_contains($methodLower, 'reimburse') || str_contains($methodLower, 'mandiri') || str_contains($methodLower, 'employee');

            $isParticipantItem = str_contains($itemLower, 'participant') || str_contains($itemLower, 'peserta');
            $isFacilitatorItem = str_contains($itemLower, 'facilitator') || str_contains($itemLower, 'fasilitator') || str_contains($itemLower, 'trainer') || str_contains($itemLower, 'pengajar');
            $isPicVendorItem = str_contains($itemLower, 'pic') || str_contains($itemLower, 'observer') || str_contains($itemLower, 'support') || str_contains($itemLower, 'vendor') || str_contains($itemLower, 'panitia');

            $roleType = 'PIC_VENDOR';
            $defaultScope = 'BULKY';
            if ($explicitBulky) {
                $roleType = $isFacilitatorItem ? 'EXTERNAL_FACILITATOR' : ($kar ? 'PARTICIPANT' : 'PIC_VENDOR');
                $defaultScope = 'BULKY';
            } elseif ($explicitEmployee) {
                $roleType = $isFacilitatorItem ? 'INTERNAL_FACILITATOR' : 'PARTICIPANT';
                $defaultScope = 'EMPLOYEE';
            } elseif ($isFacilitatorItem) {
                if ($kar) {
                    $roleType = 'INTERNAL_FACILITATOR';
                    $defaultScope = 'EMPLOYEE';
                } else {
                    $roleType = 'EXTERNAL_FACILITATOR';
                    $defaultScope = 'BULKY';
                }
            } elseif ($isPicVendorItem) {
                $roleType = 'PIC_VENDOR';
                $defaultScope = 'BULKY';
            } elseif ($isParticipantItem || $hasExplicitEmployeeNikInput || $kar) {
                $roleType = 'PARTICIPANT';
                $defaultScope = 'EMPLOYEE';
            }

            $overrideKey = (string) ($raw['row_key'] ?? $idx);
            $overrideScope = isset($rowOverrides[$overrideKey]) ? strtoupper((string) $rowOverrides[$overrideKey]) : null;
            $finalScope = in_array($overrideScope, ['EMPLOYEE', 'BULKY'], true) ? $overrideScope : $defaultScope;

            $status = 'VALID';
            $reasonCode = 'OK';
            $reason = '';
            $matchedEnrollment = null;
            $willAutoEnroll = false;

            if ($progIdent !== '' && strcasecmp($progIdent, (string) $program->program_code) !== 0) {
                $status = 'REJECTED';
                $reasonCode = 'PROGRAM_MISMATCH';
                $reason = "Program ID '{$progIdent}' tidak cocok dengan program ini ({$program->program_code}).";
            } elseif ($classIdent !== '' && ! $matchedClass && $program->classes->count() > 0) {
                $status = 'REJECTED';
                $reasonCode = 'CLASS_NOT_FOUND';
                $reason = "Class ID '{$classIdent}' tidak ditemukan pada program {$program->program_code}.";
            } elseif ($rowTotal <= 0) {
                $status = 'REJECTED';
                $reasonCode = 'ZERO_AMOUNT';
                $reason = 'Nominal anggaran pada semua komponen bernilai Rp 0.';
            } elseif ($finalScope === 'EMPLOYEE') {
                // Reimburse Mandiri MUST lock & validate active employee NIK against Master Karyawan
                if (! $kar) {
                    $status = 'REJECTED';
                    $reasonCode = 'NOT_FOUND_IN_MASTER';
                    $reason = $rawNik !== ''
                        ? "NIK pegawai '{$rawNik}' tidak ditemukan atau tidak aktif di Master Karyawan."
                        : 'NIK pegawai wajib diisi dan terdaftar aktif di Master Karyawan untuk Reimburse Mandiri.';
                } elseif ($roleType === 'INTERNAL_FACILITATOR') {
                    $reason = 'Karyawan BWS (Reimburse Mandiri / Fasilitator Internal).';
                } elseif (! $matchedClass) {
                    $status = 'REJECTED';
                    $reasonCode = 'CLASS_REQUIRED_FOR_PARTICIPANT';
                    $reason = 'Peserta wajib terhubung ke sebuah Class. Import / buat Class terlebih dahulu.';
                } else {
                    $karNikLower = strtolower(trim((string) $kar->nik));
                    $matchedEnrollment = $enrollByClassAndNik[$matchedClass->id][$karNikLower] ?? null;
                    if ($matchedEnrollment) {
                        $reason = 'Pegawai terdaftar -> Reimburse Mandiri (EMPLOYEE).';
                    } else {
                        $otherBatch = $enrollByNikProgram[$karNikLower] ?? null;
                        if (! $isOpenForAll && $otherBatch && (int) $otherBatch['class_id'] !== (int) $matchedClass->id) {
                            $status = 'REJECTED';
                            $reasonCode = 'ALREADY_IN_OTHER_BATCH';
                            $reason = "Pegawai sudah terdaftar di batch lain ({$otherBatch['class_label']}).";
                        } elseif ($autoEnrollMissing) {
                            $willAutoEnroll = true;
                            $reason = 'Pegawai valid -> Auto-Enroll ke kelas & Reimburse Mandiri.';
                        } else {
                            $status = 'REJECTED';
                            $reasonCode = 'NOT_ENROLLED_IN_CLASS';
                            $reason = "Pegawai belum terdaftar di kelas {$matchedClass->class_code}.";
                        }
                    }
                }
            } else {
                // Payment via PIC / Vendor (BULKY): unlocked (allows To Be Discuss / non-NIK)
                // If an employee NIK happens to be provided here, verify it's not an unknown employee code UNLESS placeholder
                if ($matchedClass && $kar) {
                    $matchedEnrollment = $enrollByClassAndNik[$matchedClass->id][strtolower(trim((string) $kar->nik))] ?? null;
                }
                if ($hasExplicitEmployeeNikInput && ! $kar) {
                    $status = 'REJECTED';
                    $reasonCode = 'NOT_FOUND_IN_MASTER';
                    $reason = "NIK '{$rawNik}' tidak ditemukan di Master Karyawan. Kosongkan NIK atau isi 'To Be Discuss' jika belum ditentukan.";
                } else {
                    $reason = $kar
                        ? 'Payment via PIC / Vendor (BULKY) atas nama pegawai terkait.'
                        : 'Payment via PIC / Vendor (BULKY) — fleksibel (To Be Discuss / Vendor).';
                }
            }

            if ($status === 'VALID') {
                if ($finalScope === 'EMPLOYEE') {
                    $totalEmployeeAmount += $rowTotal;
                } else {
                    $totalBulkyAmount += $rowTotal;
                }

                match ($roleType) {
                    'PARTICIPANT' => $participantCount++,
                    'INTERNAL_FACILITATOR' => $internalFacilitatorCount++,
                    'EXTERNAL_FACILITATOR' => $externalFacilitatorCount++,
                    default => $picVendorCount++,
                };

                $validRows[] = [
                    'row_index' => $idx,
                    'class' => $matchedClass,
                    'karyawan' => $kar,
                    'enrollment' => $matchedEnrollment,
                    'will_auto_enroll' => $willAutoEnroll,
                    'nik' => $resolvedNik,
                    'name' => $resolvedName,
                    'position' => $resolvedPosition ?: null,
                    'placement' => $resolvedPlacement ?: null,
                    'grade' => $resolvedGrade ?: null,
                    'role_type' => $roleType,
                    'allocation_scope' => $finalScope,
                    'amounts' => $resolvedAmounts,
                    'item_raw' => $rawItem,
                ];
            } else {
                $rejectedCount++;
            }

            $rowsPreview[] = [
                'row_no' => $rowNo,
                'row_key' => $overrideKey,
                'class_code' => $matchedClass?->class_code ?: ($classIdent ?: '-'),
                'batch_name' => $matchedClass?->batch_name ?: ($classIdent ?: '-'),
                'nik' => $resolvedNik ?: '-',
                'name' => $resolvedName,
                'item' => $rawItem ?: 'Participants',
                'role_type' => $roleType,
                'allocation_scope' => $finalScope,
                'position' => $resolvedPosition ?: '-',
                'placement' => $resolvedPlacement ?: '-',
                'grade' => $resolvedGrade ?: '-',
                'master_matched' => (bool) $kar,
                'will_auto_enroll' => $willAutoEnroll,
                'amounts' => $resolvedAmounts,
                'total_amount' => $rowTotal,
                'status' => $status,
                'reason_code' => $reasonCode,
                'reason' => $reason,
            ];
        }

        $summary = [
            'total_rows' => count($rowsPreview),
            'valid_rows' => count($validRows),
            'rejected_rows' => $rejectedCount,
            'employee_total' => $totalEmployeeAmount,
            'bulky_total' => $totalBulkyAmount,
            'grand_total' => $totalEmployeeAmount + $totalBulkyAmount,
            'participant_count' => $participantCount,
            'internal_facilitator_count' => $internalFacilitatorCount,
            'external_facilitator_count' => $externalFacilitatorCount,
            'pic_vendor_count' => $picVendorCount,
        ];

        if ($mode !== 'commit') {
            return [
                'mode' => 'preview',
                'summary' => $summary,
                'rows_preview' => $rowsPreview,
            ];
        }

        DB::transaction(function () use (
            $program,
            $schema,
            $validRows,
            $replaceStrategy,
            $usersByEmail,
            $rejectedCount,
            &$autoEnrollQueued,
            $actor
        ) {
            if ($replaceStrategy === 'replace') {
                ProgramEmployeeBudget::where('training_program_id', $program->id)->delete();

                $newBulky = [];
                foreach (ProgramBudgetSyncService::STANDARD_COMPONENTS as $comp) {
                    $newBulky[$comp['key']] = 0.0;
                }
                foreach ($program->budgetItems as $bi) {
                    $bi->bulky_amount = 0.0;
                    $bi->save();
                }
                $program->bulky_budgets = $newBulky;
                $program->save();
            }

            $bulkyAdditions = [];

            foreach ($validRows as $vr) {
                /** @var TrainingClass|null $cls */
                $cls = $vr['class'];
                /** @var Karyawan|null $kar */
                $kar = $vr['karyawan'];
                /** @var ClassEnrollment|null $enrollment */
                $enrollment = $vr['enrollment'];

                // Auto-enroll valid Participant if requested & not yet in Class
                if (! $enrollment && $vr['will_auto_enroll'] && $cls && $kar) {
                    $existing = ClassEnrollment::where('training_class_id', $cls->id)
                        ->whereRaw('LOWER(nik) = ?', [strtolower(trim((string) $kar->nik))])
                        ->first();
                    if (! $existing) {
                        $linkedUser = ! empty($kar->email) ? $usersByEmail->get(strtolower(trim((string) $kar->email))) : null;
                        $existing = ClassEnrollment::create([
                            'participant_code' => $this->scoring->generateParticipantCode(),
                            'training_class_id' => $cls->id,
                            'user_id' => $linkedUser?->id,
                            'nik' => $kar->nik,
                            'participant_name' => $kar->nama,
                            'department' => $kar->departemen ?: 'Operations',
                            'branch' => $kar->kantor_cabang ?: 'Kantor Pusat',
                            'position' => $kar->jabatan ?: 'Staff',
                            'grade' => $kar->golongan,
                            'attendance_status' => 'REGISTERED',
                            'completion_status' => 'NOT_STARTED',
                            'attendance_percentage' => 0,
                            'imported_at' => now(),
                        ]);
                        $autoEnrollQueued[$cls->id] = true;
                    }
                    $enrollment = $existing;
                }

                if ($enrollment) {
                    $oppositeScope = $vr['allocation_scope'] === 'BULKY' ? 'EMPLOYEE' : 'BULKY';
                    ProgramEmployeeBudget::where('class_enrollment_id', $enrollment->id)
                        ->where('allocation_scope', $oppositeScope)
                        ->delete();
                }

                $classId = $cls?->id ?? $enrollment?->training_class_id;
                $payeeKey = $enrollment
                    ? 'enroll:'.$enrollment->id
                    : implode('|', [
                        $vr['role_type'],
                        (int) $classId,
                        strtolower(trim((string) $vr['nik'])),
                        strtolower(trim((string) $vr['name'])),
                    ]);

                foreach ($vr['amounts'] as $budgetKey => $amount) {
                    $colMeta = $schema->get($budgetKey);
                    if (! $colMeta || $amount <= 0) {
                        continue;
                    }

                    if ($vr['allocation_scope'] === 'BULKY') {
                        $bulkyAdditions[$budgetKey] = ($bulkyAdditions[$budgetKey] ?? 0.0) + (float) $amount;
                    }

                    $matchAttrs = $enrollment
                        ? [
                            'training_program_id' => $program->id,
                            'class_enrollment_id' => $enrollment->id,
                            'allocation_scope' => $vr['allocation_scope'],
                            'budget_key' => $budgetKey,
                        ]
                        : [
                            'training_program_id' => $program->id,
                            'payee_key' => $payeeKey,
                            'allocation_scope' => $vr['allocation_scope'],
                            'budget_key' => $budgetKey,
                        ];

                    ProgramEmployeeBudget::updateOrCreate(
                        $matchAttrs,
                        [
                            'training_class_id' => $classId ?: TrainingClass::where('program_id', $program->id)->value('id'),
                            'class_enrollment_id' => $enrollment?->id,
                            'karyawan_id' => $kar?->karyawan_id,
                            'nik' => $vr['nik'] ?: null,
                            'employee_name' => $vr['name'],
                            'role_type' => $vr['role_type'],
                            'allocation_scope' => $vr['allocation_scope'],
                            'payee_key' => $payeeKey,
                            'position' => $vr['position'],
                            'placement' => $vr['placement'],
                            'grade' => $vr['grade'],
                            'program_budget_item_id' => $colMeta['program_budget_item_id'] ?? null,
                            'amount' => $amount,
                            'notes' => $vr['item_raw'] ?: null,
                        ]
                    );
                }
            }

            // Update class enrolled_count if auto-enroll added participants
            foreach (array_keys($autoEnrollQueued) as $touchedClassId) {
                $cls = TrainingClass::find($touchedClassId);
                if ($cls) {
                    $cnt = $cls->enrollments()->count();
                    $upd = ['enrolled_count' => $cnt];
                    if (! $cls->is_unlimited && $cls->max_quota !== null && $cnt > (int) $cls->max_quota) {
                        $upd['max_quota'] = $cnt;
                    }
                    $cls->update($upd);
                }
            }

            // Sync BULKY additions into bulky_budgets & ProgramBudgetItem.bulky_amount
            if (! empty($bulkyAdditions)) {
                $bulkyMap = is_array($program->bulky_budgets) ? $program->bulky_budgets : [];
                $customItems = $program->budgetItems()->get()->keyBy('id');

                foreach ($bulkyAdditions as $bKey => $addAmt) {
                    $colMeta = $schema->get($bKey);
                    if ($colMeta && ! empty($colMeta['is_custom']) && ! empty($colMeta['program_budget_item_id'])) {
                        $bi = $customItems->get($colMeta['program_budget_item_id']);
                        if ($bi) {
                            $base = $replaceStrategy === 'replace' ? 0.0 : (float) ($bi->bulky_amount ?? $bi->subtotal ?? 0);
                            $bi->bulky_amount = $base + $addAmt;
                            $bi->save();
                        }
                    } else {
                        $base = $replaceStrategy === 'replace' ? 0.0 : (float) ($bulkyMap[$bKey] ?? 0);
                        $bulkyMap[$bKey] = $base + $addAmt;
                    }
                }
                $program->bulky_budgets = $bulkyMap;
                $program->save();
            }

            AuditLog::record('IMPORT_PROGRAM_BUDGETS', $program, null, [
                'program_code' => $program->program_code,
                'strategy' => $replaceStrategy,
                'valid_rows' => count($validRows),
                'rejected_rows' => $rejectedCount,
                'actor' => $actor->name,
            ]);
        });

        $freshProgram = $this->budgetSync->recalculateProgramBudgets($program);
        $payload = $this->budgetSync->getEmployeeBudgetPayload($freshProgram);

        return array_merge($payload, [
            'mode' => 'commit',
            'message' => 'Import budget Excel berhasil diproses dan dirangkum ke RAB Program.',
            'import_summary' => $summary,
            'program' => $freshProgram,
        ]);
    }

    private function findActiveKaryawan(Collection $karByNik, string $nik, string $rawName): ?Karyawan
    {
        $nikKey = strtolower(trim($nik));
        if ($nikKey !== '' && ! $this->isPlaceholderNik($nikKey)) {
            $match = $karByNik->get($nikKey);
            if ($match) {
                return $match;
            }

            return null;
        }

        if ($rawName !== '') {
            $nameLower = strtolower(trim($rawName));

            return $karByNik->first(fn ($k) => strtolower(trim((string) $k->nama)) === $nameLower);
        }

        return null;
    }

    private function findActiveKaryawanByNikStrict(Collection $karByNik, string $nik): ?Karyawan
    {
        $nikKey = strtolower(trim($nik));
        if ($nikKey === '' || $this->isPlaceholderNik($nikKey)) {
            return null;
        }

        return $karByNik->get($nikKey);
    }

    private function isPlaceholderNik(string $nikLower): bool
    {
        return in_array($nikLower, ['-', 'tbd', 'to be discuss', 'to be discussed', 'tobediscuss', 'facilitator', 'fasilitator', 'pic', 'vendor', 'external', 'eksternal', 'n/a', 'na'], true);
    }

    private function normalizeDateString(mixed $val): ?string
    {
        if ($val === null || $val === '') {
            return null;
        }
        if (is_numeric($val) && (float) $val > 25000 && (float) $val < 90000) {
            // Excel serial date number
            try {
                $unix = ((float) $val - 25569) * 86400;

                return Carbon::createFromTimestampUTC((int) round($unix))->toDateString();
            } catch (\Throwable $e) {
                return null;
            }
        }
        $str = trim((string) $val);
        if ($str === '') {
            return null;
        }
        try {
            return Carbon::parse($str)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function generateNextClassCode(TrainingProgram $program): string
    {
        $existingClassesCount = TrainingClass::where('program_id', $program->id)->count();
        $batchNumber = $existingClassesCount + 1;
        $progCodeClean = preg_replace('/[^A-Za-z0-9]/', '', (string) $program->program_code);
        $suffix = $program->isOpenForAll()
            ? ($batchNumber === 1 ? 'ALL' : 'C'.$batchNumber)
            : 'B'.$batchNumber;
        $classCode = 'CLS-'.date('Y').'-'.substr($progCodeClean, -6).'-'.$suffix;
        while (TrainingClass::where('class_code', $classCode)->exists()) {
            $batchNumber++;
            $nextSuffix = $program->isOpenForAll() ? 'C'.$batchNumber : 'B'.$batchNumber;
            $classCode = 'CLS-'.date('Y').'-'.substr($progCodeClean, -6).'-'.$nextSuffix;
        }

        return $classCode;
    }
}
