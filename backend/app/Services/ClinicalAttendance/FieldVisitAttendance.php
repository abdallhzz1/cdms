<?php

namespace App\Services\ClinicalAttendance;

use App\Models\ClinicalFieldAttendanceObservation;
use App\Models\ClinicalFieldForm;
use App\Services\ClinicalFieldFormSchema;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class FieldVisitAttendance
{
    /** Normalize against the server-resolved daily roster, never client names/counts. */
    public function normalize(array $payload, Collection $groups, string $date): array
    {
        $enabled = filter_var($payload['attendance_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $rows = validator(['attendance' => $payload['attendance'] ?? []], [
            'attendance' => ['array', 'max:2000'],
            'attendance.*.group_key' => ['required', 'string', 'max:100'],
            'attendance.*.student_id' => ['required', 'integer'],
            'attendance.*.status' => ['nullable', 'in:present,absent'],
        ])->validate()['attendance'];
        $allowed = $groups->flatMap(fn ($group) => collect($group['students'])->map(fn ($student) => $group['key'].'|'.$student['id']))->flip();
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['group_key'].'|'.$row['student_id'];
            if (! $allowed->has($key) || isset($seen[$key])) {
                throw ValidationException::withMessages(['payload.attendance' => [__('attendance_register.invalid_visit_roster')]]);
            }
            $seen[$key] = true;
        }
        if ($enabled && $date > today()->toDateString() && collect($rows)->contains(fn ($row) => ! empty($row['status']))) {
            throw ValidationException::withMessages(['payload.attendance' => [__('attendance_register.future_visit')]]);
        }
        $payload['attendance_enabled'] = $enabled;
        $payload['attendance'] = $enabled ? array_values($rows) : [];
        $recorded = collect($payload['attendance']);
        $payload['context']['students_present'] = $recorded->where('status', 'present')->count();
        $payload['context']['students_absent'] = $recorded->where('status', 'absent')->count();
        $payload['context']['attendance_source'] = $enabled ? 'field_visit' : 'not_recorded';

        return $payload;
    }

    /** Called inside the form submission transaction. Drafts never become attendance. */
    public function publish(ClinicalFieldForm $form, ?int $actorId = null): void
    {
        if ($form->type !== ClinicalFieldFormSchema::ASSISTANT_FOLLOW_UP || ! ($form->payload['attendance_enabled'] ?? false)) {
            return;
        }
        $groups = collect($form->payload['context']['schedule_groups'] ?? []);
        if ($groups->isEmpty()) {
            throw ValidationException::withMessages(['payload.attendance' => [__('attendance_register.invalid_visit_roster')]]);
        }
        $payload = $this->normalize($form->payload, $groups->map(fn ($g) => ['key' => $g['key'], 'students' => $g['students'] ?? []]), $form->activity_date->toDateString());
        $rows = collect($payload['attendance'])->keyBy(fn ($row) => $row['group_key'].'|'.$row['student_id']);
        foreach ($groups as $group) {
            [$rotationId, , $subgroupId] = explode(':', $group['key']);
            foreach ($group['students'] as $student) {
                $row = $rows->get($group['key'].'|'.$student['id']);
                if (! in_array($row['status'] ?? null, ['present', 'absent'], true)) {
                    throw ValidationException::withMessages(['payload.attendance' => [__('attendance_register.incomplete_visit')]]);
                }
                ClinicalFieldAttendanceObservation::firstOrCreate([
                    'clinical_field_form_id' => $form->id, 'revision' => $form->revision,
                    'schedule_group_key' => $group['key'], 'student_id' => $student['id'],
                ], [
                    'source_reference' => $form->reference_number, 'student_subgroup_id' => $subgroupId,
                    'rotation_id' => $rotationId, 'training_site_id' => $form->training_site_id,
                    'recorded_by_user_id' => $actorId ?? $form->creator_user_id, 'visit_date' => $form->activity_date->toDateString(),
                    'status' => $row['status'], 'recorded_at' => now(),
                ]);
            }
        }
    }
}
