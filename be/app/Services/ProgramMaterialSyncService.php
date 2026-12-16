<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\TrainingClass;
use App\Models\TrainingMaterial;
use App\Models\TrainingProgram;
use Illuminate\Support\Collection;

class ProgramMaterialSyncService
{
    /**
     * Check whether a location_or_url value refers to an uploaded module file or URL rather than a room label.
     */
    public function isModuleLocation(?string $value): bool
    {
        $v = trim((string) $value);
        if ($v === '') {
            return false;
        }

        return str_contains($v, 'attachments') || str_starts_with($v, 'http://') || str_starts_with($v, 'https://');
    }

    /**
     * Normalize Program materials list (material_code, material_name, day, trainer_name, module file).
     *
     * @param  array<int, array<string, mixed>>  $materials
     * @return array<int, array<string, mixed>>
     */
    public function normalizeProgramMaterials(array $materials): array
    {
        return collect($materials)
            ->filter(fn ($m) => ! empty($m['material_name']) || ! empty($m['topic']) || ! empty($m['material_code']))
            ->values()
            ->map(function ($m, int $idx) {
                $matId = ! empty($m['training_material_id']) ? (int) $m['training_material_id'] : null;
                $masterMat = $matId ? TrainingMaterial::find($matId) : null;
                $name = trim((string) ($m['material_name'] ?? $m['topic'] ?? $masterMat?->name ?? ''));
                $code = trim((string) ($m['material_code'] ?? $masterMat?->code ?? ''));
                if ($code === '') {
                    $code = 'MAT-'.str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT);
                }
                $loc = isset($m['location_or_url']) ? trim((string) $m['location_or_url']) : '';
                if (! $this->isModuleLocation($loc)) {
                    $loc = '';
                }
                $fileName = isset($m['material_file_name']) ? trim((string) $m['material_file_name']) : '';
                if ($fileName === '' && $loc !== '') {
                    $fileName = basename($loc);
                }

                return [
                    'training_material_id' => $matId,
                    'material_code' => $code,
                    'material_name' => $name,
                    'day' => max(1, (int) ($m['day'] ?? 1)),
                    'trainer_name' => ! empty($m['trainer_name']) ? trim((string) $m['trainer_name']) : null,
                    'location_or_url' => $loc !== '' ? $loc : null,
                    'material_file_name' => $fileName !== '' ? $fileName : null,
                ];
            })
            ->all();
    }

    /**
     * Convert submitted class session rows into normalized Program materials payload.
     *
     * @param  array<int, array<string, mixed>>  $sessions
     * @return array<int, array<string, mixed>>
     */
    public function buildMaterialsFromSessions(array $sessions): array
    {
        $converted = collect($sessions)
            ->filter(fn ($s) => ! empty($s['topic']) || ! empty($s['session_name']) || ! empty($s['material_code']))
            ->values()
            ->map(function ($s) {
                $loc = trim((string) ($s['location_or_url'] ?? ''));
                $moduleLoc = $this->isModuleLocation($loc) ? $loc : null;

                return [
                    'training_material_id' => ! empty($s['training_material_id']) ? (int) $s['training_material_id'] : null,
                    'material_code' => $s['material_code'] ?? null,
                    'material_name' => $s['topic'] ?? ($s['session_name'] ?? ''),
                    'day' => max(1, (int) ($s['day'] ?? 1)),
                    'trainer_name' => ! empty($s['trainer_name']) ? trim((string) $s['trainer_name']) : null,
                    'location_or_url' => $moduleLoc,
                    'material_file_name' => $s['material_file_name'] ?? ($moduleLoc ? basename($moduleLoc) : null),
                ];
            })
            ->all();

        return $this->normalizeProgramMaterials($converted);
    }

    /**
     * Propagate updated Program materials to every Class batch under the Program,
     * preserving each class's own session_date and duration_hours.
     *
     * @param  array<int, array<string, mixed>>|null  $materials
     */
    public function syncFromProgram(TrainingProgram $program, ?array $materials = null): void
    {
        $normalized = $this->normalizeProgramMaterials($materials ?? (is_array($program->materials) ? $program->materials : []));
        $classes = TrainingClass::with(['sessions' => fn ($q) => $q->orderBy('session_number')])
            ->where('program_id', $program->id)
            ->get();

        foreach ($classes as $class) {
            // For Open for All, each class can customize its own materials independently;
            // only pre-fill if the class has no sessions configured yet.
            if ($program->isOpenForAll() && $class->sessions->isNotEmpty()) {
                continue;
            }
            $this->syncClassSessionsToMaterials($class, $normalized);
        }
    }

    /**
     * Sync changes made inside one Class batch's sessions back to the parent Program
     * AND out to all sibling Class batches under the same Program, while keeping
     * every sibling batch's own session_date and duration_hours intact.
     *
     * @param  array<int, array<string, mixed>>  $submittedSessions
     * @return array<int, array<string, mixed>>
     */
    public function syncFromClass(TrainingClass $sourceClass, array $submittedSessions): array
    {
        $program = $sourceClass->program ?: TrainingProgram::find($sourceClass->program_id);
        if (! $program) {
            return [];
        }

        $materials = $this->buildMaterialsFromSessions($submittedSessions);

        // Open for All classes have independent per-class curricula and must not overwrite siblings or parent Program.
        if ($program->isOpenForAll()) {
            return $materials;
        }

        $program->materials = $materials;
        $program->save();

        $siblingClasses = TrainingClass::with(['sessions' => fn ($q) => $q->orderBy('session_number')])
            ->where('program_id', $program->id)
            ->where('id', '!=', $sourceClass->id)
            ->get();

        foreach ($siblingClasses as $sibling) {
            $this->syncClassSessionsToMaterials($sibling, $materials);
        }

        return $materials;
    }

    /**
     * Synchronize a single class's sessions in-place against normalized program materials.
     * Preserves session IDs (attendance FKs), session_date, and duration_hours per batch.
     *
     * @param  array<int, array<string, mixed>>  $materials
     */
    public function syncClassSessionsToMaterials(TrainingClass $class, array $materials): void
    {
        /** @var Collection<int, ClassSession> $existing */
        $existing = $class->sessions()->orderBy('session_number')->get()->values();
        $claimedIds = [];
        $matchedByMaterialIdx = [];

        // Pass 1: Match by training_material_id, material_code, or exact topic/name
        foreach ($materials as $idx => $mat) {
            $found = $existing->first(function (ClassSession $sess) use ($mat, $claimedIds) {
                if (in_array($sess->id, $claimedIds, true)) {
                    return false;
                }
                if (! empty($mat['training_material_id']) && (int) $sess->training_material_id === (int) $mat['training_material_id']) {
                    return true;
                }
                if (! empty($mat['material_code']) && ! empty($sess->material_code)
                    && strcasecmp(trim((string) $sess->material_code), trim((string) $mat['material_code'])) === 0) {
                    return true;
                }
                $topicName = trim((string) ($sess->topic ?: $sess->session_name));

                return $topicName !== '' && ! empty($mat['material_name'])
                    && strcasecmp($topicName, trim((string) $mat['material_name'])) === 0;
            });

            if ($found) {
                $matchedByMaterialIdx[$idx] = $found;
                $claimedIds[] = $found->id;
            }
        }

        // Pass 2: Fallback positional match for renamed unlinked materials
        foreach ($materials as $idx => $mat) {
            if (isset($matchedByMaterialIdx[$idx])) {
                continue;
            }
            $positional = $existing->get($idx);
            if ($positional && ! in_array($positional->id, $claimedIds, true)) {
                $matchedByMaterialIdx[$idx] = $positional;
                $claimedIds[] = $positional->id;
            }
        }

        $keptSessionIds = [];
        foreach ($materials as $idx => $mat) {
            /** @var ClassSession|null $sess */
            $sess = $matchedByMaterialIdx[$idx] ?? null;

            $moduleLoc = ! empty($mat['location_or_url']) ? $mat['location_or_url'] : null;
            if (! $moduleLoc && $sess && $this->isModuleLocation($sess->location_or_url)) {
                // Keep synced state consistent: explicit null from normalized material clears removed modules
                $moduleLoc = null;
            }

            $payload = [
                'training_material_id' => $mat['training_material_id'] ?? null,
                'material_code' => $mat['material_code'] ?? ('MAT-'.str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT)),
                'session_number' => $idx + 1,
                'session_name' => $mat['material_name'] ?: 'Sesi '.($idx + 1),
                'topic' => $mat['material_name'] ?: 'Sesi '.($idx + 1),
                'day' => max(1, (int) ($mat['day'] ?? 1)),
                'trainer_name' => $mat['trainer_name'] ?? ($sess?->trainer_name ?: $class->trainer_name),
                'location_or_url' => $moduleLoc ?? $class->location_or_url,
                'material_file_name' => $mat['material_file_name'] ?? ($moduleLoc ? basename($moduleLoc) : null),
            ];

            if ($sess) {
                // Preserve batch-specific schedule & duration_hours
                $sess->update($payload);
                $keptSessionIds[] = $sess->id;
            } else {
                $created = ClassSession::create(array_merge($payload, [
                    'training_class_id' => $class->id,
                    'session_date' => $class->start_date ?: now()->toDateString(),
                    'start_time' => '08:30',
                    'end_time' => '16:30',
                    'duration_hours' => 2,
                ]));
                $keptSessionIds[] = $created->id;
            }
        }

        if (empty($keptSessionIds)) {
            $class->sessions()->delete();
        } else {
            $class->sessions()->whereNotIn('id', $keptSessionIds)->delete();
        }
    }
}
