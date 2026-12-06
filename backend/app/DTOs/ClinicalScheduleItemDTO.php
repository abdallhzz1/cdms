<?php

namespace App\DTOs;

use App\Models\StudentClinicalAssignment;
use App\Services\Distribution\ClinicalScheduleDateCalculator;

class ClinicalScheduleItemDTO
{
    /**
     * Transforms a StudentClinicalAssignment into a clinical schedule DTO representation.
     * 
     * @param StudentClinicalAssignment $assignment
     * @param ClinicalScheduleDateCalculator $dateCalculator
     * @return array
     */
    public static function fromAssignment(
        StudentClinicalAssignment $assignment,
        ClinicalScheduleDateCalculator $dateCalculator
    ): array {
        $block = $assignment->rotationBlock;
        $rotation = $block?->rotation;
        $student = $assignment->student;
        $course = $rotation?->course;
        $academicYear = $rotation?->academicYear;
        $subgroup = $assignment->studentSubgroup;
        $group = $subgroup?->group;
        $site = $assignment->trainingSite;
        $department = $assignment->department ?? $block?->department;
        $supervisor = $assignment->supervisor;
        $version = $assignment->distributionVersion;
        $version?->loadMissing('breaks');
        $breaks = $version?->breaks ?? [];

        $rotationStartDate = $rotation?->start_date?->toDateString();
        $rotationEndDate = $rotationStartDate && $rotation?->duration_weeks
            ? $dateCalculator->calculateClinicalBlockEndDate($rotationStartDate, (int) $rotation->duration_weeks, $breaks)
            : $rotation?->end_date?->toDateString();

        $blockStartDate = null;
        $blockEndDate = null;

        if ($rotationStartDate && $block && (int) $block->from_week >= 1 && (int) $block->to_week >= (int) $block->from_week) {
            $blockStartDate = $dateCalculator->calculateClinicalBlockStartDate($rotationStartDate, $block->from_week, $breaks);
            $blockEndDate = $dateCalculator->calculateClinicalBlockEndDate($rotationStartDate, $block->to_week, $breaks);
        }
        $workSchedule = $supervisor ? $supervisor->availabilities
            ->filter(fn ($entry) => (int) $entry->training_site_id === (int) $assignment->training_site_id
                && (!$blockStartDate || !$entry->available_until || $entry->available_until->toDateString() >= $blockStartDate)
                && (!$blockEndDate || !$entry->available_from || $entry->available_from->toDateString() <= $blockEndDate))
            ->map(fn ($entry) => ['day' => $entry->day, 'status' => $entry->status ?: 'work', 'note' => $entry->notes ?: $entry->reason])
            ->values()->all() : [];
        $workLocations = $supervisor ? $supervisor->availabilities
            ->filter(fn ($entry) => (int) $entry->training_site_id === (int) $assignment->training_site_id
                && (!$blockStartDate || !$entry->available_until || $entry->available_until->toDateString() >= $blockStartDate)
                && (!$blockEndDate || !$entry->available_from || $entry->available_from->toDateString() <= $blockEndDate))
            ->groupBy('training_site_id')
            ->map(function ($entries) {
                $first = $entries->first();
                return [
                    'training_site' => $first->trainingSite ? [
                        'id' => $first->trainingSite->id,
                        'name_ar' => $first->trainingSite->name_ar,
                        'name_en' => $first->trainingSite->name_en,
                    ] : null,
                    'days' => $entries->map(fn ($entry) => [
                        'day' => $entry->day,
                        'status' => $entry->status ?: 'work',
                        'note' => $entry->notes ?: $entry->reason,
                    ])->values()->all(),
                ];
            })->values()->all() : [];

        $workplaces = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class);
        if ($workplaces->follows($assignment)) {
            $workLocations = array_map(fn ($location) => [
                'training_site' => $location['training_site'],
                'valid_from' => $location['valid_from'], 'valid_until' => $location['valid_until'],
                'scheduled_dates' => $location['scheduled_dates'],
                'days' => array_map(fn ($day) => ['day' => $day, 'status' => 'work', 'note' => null], $location['days']),
            ], $workplaces->assignmentLocations($assignment));
            $workSchedule = collect($workLocations)->flatMap(fn ($location) => $location['days'])->unique('day')->values()->all();
        }

        return [
            'assignment_id' => $assignment->id,
            'follows_supervisor_workplaces' => $workplaces->follows($assignment),
            'training_sites' => $workplaces->follows($assignment) ? $workLocations : [],
            'distribution_version_id' => $assignment->distribution_version_id,
            'student' => $student ? [
                'id' => $student->id,
                'university_number' => $student->university_number,
                'full_name_ar' => $student->full_name_ar,
                'full_name_en' => $student->full_name_en,
                'full_name' => $student->full_name_en ?? $student->full_name_ar,
                'registration_status' => $student->registration_status,
                'photo_url' => $student->photo_url,
            ] : null,
            'group' => $group ? [
                'id' => $group->id,
                'name' => $group->name,
            ] : null,
            'subgroup' => $subgroup ? [
                'id' => $subgroup->id,
                'name' => $subgroup->name,
                'group' => $group ? [
                    'id' => $group->id,
                    'name' => $group->name,
                ] : null,
            ] : null,
            'rotation' => $rotation ? [
                'id' => $rotation->id,
                'code' => $rotation->code,
                'name' => $rotation->name,
                'academic_year_id' => $rotation->academic_year_id,
                'academic_level' => $rotation->academic_level,
                'start_date' => $rotationStartDate,
                'end_date' => $rotationEndDate,
                'schedule_scope' => $rotation->schedule_scope,
            ] : null,
            'clinical_period' => $rotation?->clinicalPeriod ? [
                'id' => $rotation->clinicalPeriod->id,
                'code' => $rotation->clinicalPeriod->code,
                'name_ar' => $rotation->clinicalPeriod->name_ar,
                'name_en' => $rotation->clinicalPeriod->name_en,
                'sequence' => $rotation->clinicalPeriod->sequence,
            ] : null,
            'course' => $course ? [
                'id' => $course->id,
                'code' => $course->code,
                'name_ar' => $course->name_ar,
                'name_en' => $course->name_en,
            ] : null,
            'academic_year' => $academicYear ? [
                'id' => $academicYear->id,
                'code' => $academicYear->code,
                'name' => $academicYear->name,
            ] : null,
            'block' => $block ? [
                'id' => $block->id,
                'block_code' => $block->block_code,
                'from_week' => $block->from_week,
                'to_week' => $block->to_week,
                'start_date' => $blockStartDate,
                'end_date' => $blockEndDate,
            ] : null,
            'training_site' => $site ? [
                'id' => $site->id,
                'name' => $site->name_en ?? $site->name_ar,
                'name_en' => $site->name_en,
                'name_ar' => $site->name_ar,
            ] : null,
            'department' => $department ? [
                'id' => $department->id,
                'name' => $department->name_en ?? $department->name_ar,
                'name_en' => $department->name_en,
                'name_ar' => $department->name_ar,
            ] : null,
            'supervisor' => $supervisor ? [
                'id' => $supervisor->id,
                'full_name_ar' => $supervisor->full_name_ar,
                'full_name_en' => $supervisor->full_name_en,
                'name' => $supervisor->full_name_en ?? $supervisor->full_name_ar,
                'email' => $supervisor->email,
                'avatar_url' => $supervisor->photo_url
                    ?: $supervisor->user?->userProfile?->avatar_url
                    ?: $supervisor->user?->clinicalSupervisorProfile?->avatar_url,
                'work_schedule' => $workSchedule,
                'work_locations' => $workLocations,
            ] : null,
        ];
    }
}
