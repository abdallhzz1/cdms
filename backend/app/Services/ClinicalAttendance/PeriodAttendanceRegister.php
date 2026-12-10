<?php

namespace App\Services\ClinicalAttendance;

use App\Models\ClinicalFieldAttendanceObservation;
use App\Models\ClinicalPeriod;
use App\Models\ClinicalUniversityAttendanceRecord;
use App\Models\ClinicalUniversityLecture;
use App\Models\StudentGroupAssignment;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use Illuminate\Support\Collection;

/** Read projection: never copies, changes or approves an underlying register. */
class PeriodAttendanceRegister
{
    public function __construct(private ClinicalScheduleDateCalculator $dates) {}

    public function periods(Collection $assignments): Collection
    {
        $rotations = $assignments->pluck('rotationBlock.rotation')->filter()->unique('id');
        $group = $assignments->first()?->studentSubgroup?->group;
        $configured = ClinicalPeriod::whereIn('academic_year_id', $rotations->pluck('academic_year_id'))->with('levelDates')->orderBy('sequence')->get();
        $result = collect();
        foreach ($configured as $period) {
            $level = $period->datesForLevel($group?->academic_level ?: ($rotations->first()?->academic_level ?? ''));
            $start = $level?->start_date ?? $period->start_date;
            $end = $level?->end_date ?? $period->end_date;
            if (! $start || ! $end) {
                continue;
            }
            $linked = $rotations->filter(fn ($r) => (int) $r->clinical_period_id === (int) $period->id);
            $annual = $rotations->filter(fn ($r) => ! $r->clinical_period_id && $r->start_date && $r->end_date && $r->start_date->lte($end) && $r->end_date->gte($start));
            if ($linked->isEmpty() && $annual->isEmpty()) {
                continue;
            }
            // Published dates survive later edits to the setup period envelope.
            $publishedStart = $linked->pluck('start_date')->filter()->sort()->first();
            $origin = $publishedStart ?? $start;
            $ids = $linked->merge($annual)->pluck('id')->unique()->values();
            $reference = $assignments->first(fn ($a) => $ids->contains($a->rotationBlock?->rotation_id));
            $weeks = (int) ($level?->weeks_count ?: $period->weeks_count ?: 12);
            $last = $this->dates->calculateClinicalBlockEndDate($origin, $weeks, $reference?->distributionVersion?->breaks ?? []);
            $result->push(['key' => 'period:'.$period->id, 'id' => $period->id, 'name_ar' => $period->name_ar, 'name_en' => $period->name_en,
                'academic_year_id' => $period->academic_year_id, 'sequence' => $period->sequence, 'start_date' => $origin->toDateString(),
                'end_date' => $last, 'weeks_count' => $weeks, 'rotation_ids' => $ids->all(), 'reference_assignment_id' => $reference?->id]);
        }
        foreach ($rotations as $rotation) {
            if ($result->contains(fn ($p) => in_array($rotation->id, $p['rotation_ids'], true)) || ! $rotation->start_date) {
                continue;
            }
            $reference = $assignments->first(fn ($a) => $a->rotationBlock?->rotation_id === $rotation->id);
            $weeks = max(1, (int) ($rotation->duration_weeks ?: 12));
            $key = 'legacy:'.$rotation->academic_year_id.':'.$rotation->start_date->toDateString().':'.$weeks;
            $index = $result->search(fn ($p) => $p['key'] === $key);
            if ($index !== false) {
                $item = $result[$index];
                $item['rotation_ids'][] = $rotation->id;
                $result[$index] = $item;

                continue;
            }
            $result->push(['key' => $key, 'id' => null, 'name_ar' => 'توزيع سابق دون فترة محددة', 'name_en' => 'Legacy schedule without a configured period',
                'academic_year_id' => $rotation->academic_year_id, 'sequence' => 99, 'start_date' => $rotation->start_date->toDateString(),
                'end_date' => $this->dates->calculateClinicalBlockEndDate($rotation->start_date, $weeks, $reference?->distributionVersion?->breaks ?? []),
                'weeks_count' => $weeks, 'rotation_ids' => [$rotation->id], 'reference_assignment_id' => $reference?->id]);
        }

        return $result->sortBy('start_date')->values();
    }

    public function build(Collection $assignments, array $legacy, array $period, ?int $subgroupId): array
    {
        $reference = $assignments->firstWhere('id', $period['reference_assignment_id']);
        $breaks = $reference?->distributionVersion?->breaks ?? [];
        $slots = collect(range(1, $period['weeks_count']))->map(fn ($week) => [
            'number' => $week, 'start_date' => $this->dates->calculateClinicalBlockStartDate($period['start_date'], $week, $breaks),
            'end_date' => $this->dates->calculateClinicalBlockEndDate($period['start_date'], $week, $breaks),
        ]);
        $rangeStart = $slots->first()['start_date'];
        $visibleIds = $assignments->pluck('student_id')->unique();
        $groupId = $legacy['student_group_id'];
        $lectures = ClinicalUniversityLecture::where('student_group_id', $groupId)->with('supervisor:id,full_name_ar,full_name_en')->get();
        $university = ClinicalUniversityAttendanceRecord::whereIn('student_id', $visibleIds)
            ->whereHas('session', fn ($q) => $q->whereIn('clinical_university_lecture_id', $lectures->pluck('id'))->whereBetween('session_date', [$rangeStart, $period['end_date']]))
            ->with(['session', 'recorder:id,name'])->withCount('absenceNotes')->get()
            ->keyBy(fn ($r) => $r->student_id.'|'.$r->session->clinical_university_lecture_id.'|'.$r->session->session_date->toDateString());
        $universityByStudent = $university->groupBy('student_id');
        $assignmentsByStudent = $assignments->groupBy('student_id');
        $memberships = StudentGroupAssignment::where('student_group_id', $groupId)->whereIn('student_id', $visibleIds)->orderByDesc('id')->get()->groupBy('student_id');
        $observations = ClinicalFieldAttendanceObservation::whereIn('student_id', $visibleIds)->whereIn('rotation_id', $period['rotation_ids'])
            ->whereBetween('visit_date', [$rangeStart, $period['end_date']])
            ->whereHas('form', fn ($q) => $q->whereNotNull('submitted_at')->whereColumn('clinical_field_forms.revision', 'clinical_field_attendance_observations.revision'))
            ->with(['recorder:id,name', 'trainingSite:id,name_ar,name_en'])->orderBy('id')->get()->groupBy(['student_subgroup_id', 'student_id']);
        $subgroups = collect($legacy['subgroups'])->filter(fn ($s) => ! $subgroupId || (int) $s['id'] === $subgroupId)->map(function ($subgroup) use ($period, $slots, $assignments, $assignmentsByStudent, $lectures, $university, $universityByStudent, $memberships, $observations) {
            $rotations = collect($subgroup['rotations'])->whereIn('id', $period['rotation_ids']);
            $groupAssignments = $assignments->where('student_subgroup_id', $subgroup['id'])->filter(fn ($a) => in_array($a->rotationBlock?->rotation_id, $period['rotation_ids'], true));
            $ids = $groupAssignments->pluck('student_id')->unique();
            $students = collect($subgroup['students'])->whereIn('id', $ids)->values();
            $allWeeks = $rotations->flatMap(fn ($r) => collect($r['weeks'])->map(fn ($w) => $w + ['course' => $r['course'], 'rotation_id' => $r['id']]));
            $weeks = $slots->map(function ($slot) use ($allWeeks, $students, $subgroup, $lectures, $university, $universityByStudent, $memberships, $observations, $assignments, $assignmentsByStudent) {
                $matchingWeeks = $allWeeks->filter(fn ($w) => $w['start_date'] <= $slot['end_date'] && $w['end_date'] >= $slot['start_date']);
                $courses = $matchingWeeks->pluck('course')->filter()->unique('id')->values();
                $rows = $students->map(function ($student) use ($slot, $matchingWeeks, $subgroup, $lectures, $university, $universityByStudent, $memberships, $observations, $assignments, $assignmentsByStudent) {
                    $studentUniversity = $universityByStudent->get($student['id']) ?? collect();
                    $studentAssignments = $assignmentsByStudent->get($student['id']) ?? collect();
                    $oldRows = $matchingWeeks->flatMap(fn ($w) => collect($w['students'])->where('student_id', $student['id']));
                    $days = $oldRows->flatMap(fn ($r) => $r['days'])->filter(fn ($d) => ($d['record_type'] ?? '') !== 'university'
                        && (($d['date'] >= $slot['start_date'] && $d['date'] <= $slot['end_date']) || (! empty($d['record_id']) && ! empty($d['outside_current_schedule']))))
                        ->map(function ($d) {
                            $d['occurrence_key'] = 'clinical:'.$d['date'].'|'.($d['rotation_block_id'] ?? 0).'|'.($d['training_site']['id'] ?? 0);
                            $d['field_observations'] = [];

                            return $d;
                        })
                        ->unique('occurrence_key')->values();
                    foreach ($lectures as $lecture) {
                        $lectureRecords = $studentUniversity->filter(fn ($r) => (int) $r->session->clinical_university_lecture_id === $lecture->id);
                        $recordDates = $lectureRecords->map(fn ($r) => $r->session->session_date->toDateString());
                        $dates = collect($lecture->is_active ? $lecture->scheduledDates() : [])->merge($recordDates)->unique()->filter(fn ($d) => $d >= $slot['start_date'] && $d <= $slot['end_date']);
                        foreach ($dates as $date) {
                            if (! $studentAssignments->contains(fn ($a) => $this->covers($a, $date))) {
                                continue;
                            }
                            $record = $university->get($student['id'].'|'.$lecture->id.'|'.$date);
                            $member = ($memberships->get($student['id']) ?? collect())->first(fn ($m) => (! $m->valid_from || $m->valid_from->toDateString() <= $date) && (! $m->valid_until || $m->valid_until->toDateString() >= $date));
                            $recordedSubgroup = $record?->student_subgroup_id;
                            $targetSubgroup = $recordedSubgroup ?: $member?->student_subgroup_id;
                            if ($targetSubgroup && (int) $targetSubgroup !== (int) $subgroup['id']) {
                                continue;
                            }
                            if (! $targetSubgroup) {
                                if (! $record) {
                                    continue;
                                }
                                $possible = $studentAssignments->filter(fn ($a) => $this->covers($a, $date))->pluck('student_subgroup_id')->filter()->unique();
                                if ($possible->count() !== 1 || (int) $possible->first() !== (int) $subgroup['id']) {
                                    continue;
                                }
                            }
                            $approved = $record?->session?->isApproved() ?? false;
                            $days->push(['date' => $date, 'occurrence_key' => 'university:'.$lecture->id.':'.$date, 'record_type' => 'university',
                                'record_id' => $record?->id, 'absence_notes_count' => (int) ($record?->absence_notes_count ?? 0), 'lecture_id' => $lecture->id,
                                'lecture_title' => $lecture->title, 'starts_at' => $lecture->starts_at, 'scheduled' => true,
                                'status' => $approved ? $record->status : null, 'is_approved' => $approved, 'pending_approval' => (bool) $record && ! $approved,
                                'note' => $record?->excuse_note, 'recorded_by' => $record?->recorder?->name, 'recording_source' => 'university',
                                'supervisor' => $lecture->supervisor, 'training_site' => ['name_ar' => 'الجامعة', 'name_en' => 'University'], 'field_observations' => []]);
                        }
                    }
                    foreach (($observations->get($subgroup['id'])?->get($student['id']) ?? collect())->filter(fn ($o) => $o->visit_date->toDateString() >= $slot['start_date'] && $o->visit_date->toDateString() <= $slot['end_date']) as $observation) {
                        $date = $observation->visit_date->toDateString();
                        $item = ['id' => $observation->id, 'status' => $observation->status, 'recorded_by' => $observation->recorder?->name, 'reference' => $observation->source_reference, 'recorded_at' => $observation->recorded_at?->toISOString()];
                        $matching = $days->filter(fn ($d) => $d['record_type'] === 'clinical' && $d['date'] === $date && (int) ($d['training_site']['id'] ?? 0) === (int) $observation->training_site_id);
                        if ($matching->count() === 1) {
                            $key = $matching->keys()->first();
                            $day = $days[$key];
                            $day['field_observations'][] = $item;
                            $day['field_conflict'] = ($day['field_conflict'] ?? false) || (! empty($day['status']) && $day['status'] !== $observation->status);
                            $days[$key] = $day;
                        } else {
                            $key = 'field:'.$date.':'.$observation->training_site_id;
                            $index = $days->search(fn ($d) => $d['occurrence_key'] === $key);
                            if ($index === false) {
                                $days->push(['date' => $date, 'occurrence_key' => $key, 'record_type' => 'field', 'record_id' => null, 'status' => null,
                                    'scheduled' => false, 'recorded_by' => null, 'training_site' => $observation->trainingSite, 'field_observations' => [$item]]);
                            } else {
                                $day = $days[$index];
                                $day['field_observations'][] = $item;
                                $days[$index] = $day;
                            }
                        }
                    }
                    $weekAssignments = $studentAssignments->filter(fn ($a) => $this->covers($a, $slot['start_date']) || $this->covers($a, $slot['end_date']));
                    $universityOnly = $days->contains('record_type', 'university') && $weekAssignments->isNotEmpty()
                        && $weekAssignments->every(fn ($a) => $a->courseScheduleRow?->row_type === 'vacancy');

                    return ['student_id' => $student['id'], 'assigned' => $oldRows->contains('assigned', true) || $days->isNotEmpty(),
                        'schedule_issue' => $universityOnly ? null : $oldRows->pluck('schedule_issue')->filter()->first(), 'days' => $days->sortBy(fn ($d) => $d['date'].'|'.($d['starts_at'] ?? ''))->values()];
                });

                return $slot + ['courses' => $courses, 'students' => $rows];
            });

            return ['id' => $subgroup['id'], 'name' => $subgroup['name'], 'students' => $students, 'weeks' => $weeks];
        })->filter(fn ($s) => $s['students']->isNotEmpty())->values();

        return ['student_group_id' => $groupId, 'period' => $period, 'subgroups' => $subgroups];
    }

    private function covers($assignment, string $date): bool
    {
        $block = $assignment->rotationBlock;
        if (! $block?->rotation?->start_date || ! $block->from_week || ! $block->to_week) {
            return false;
        }
        $breaks = $assignment->distributionVersion?->breaks ?? [];

        return ! $this->dates->isBreakDate($date, $breaks)
            && $date >= $this->dates->calculateClinicalBlockStartDate($block->rotation->start_date, $block->from_week, $breaks)
            && $date <= $this->dates->calculateClinicalBlockEndDate($block->rotation->start_date, $block->to_week, $breaks);
    }
}
