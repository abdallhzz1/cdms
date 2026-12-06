<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\ClinicalAssessment;
use App\Models\ClinicalAssessmentTemplate;
use App\Models\GradeEntry;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroupAssignment;
use App\Models\StudentSubgroup;
use App\Services\ClinicalAssessmentContinuity;
use App\Services\ClinicalAssessmentPeriods;
use App\Services\CourseMiniOsce;
use App\Services\DepartmentHeadCourseScope;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Traits\ScopesByDepartmentAndLevel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ClinicalAssessmentReviewController extends Controller
{
    use ScopesByDepartmentAndLevel;

    public function __construct(private ClinicalScheduleDateCalculator $dateCalculator) {}

    public function groups(Request $request): JsonResponse
    {
        $assignments = $this->scopedAssignments($request)
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,photo_url,batch_year',
                'studentSubgroup.group.academicYear:id,code',
                'rotationBlock.rotation.course.assessmentComponents',
                'rotationBlock.rotation.clinicalPeriod:id,code,name_ar,name_en,sequence',
                'distributionVersion.breaks',
            ])->orderBy('id')->get();

        $groupIds = $assignments->pluck('studentSubgroup.student_group_id')->filter()->unique()->values();
        $registeredSubgroups = app(DepartmentHeadCourseScope::class)->subgroups(StudentSubgroup::query())->whereIn('student_group_id', $groupIds)->get()->groupBy('student_group_id');
        $memberships = StudentGroupAssignment::query()->current()
            ->whereIn('student_group_id', $groupIds)
            ->whereIn('student_id', $this->reviewRosterStudents($request)->select('students.id'))
            ->with('student:id,university_number,full_name_ar,full_name_en,photo_url,batch_year')
            ->get()->groupBy('student_subgroup_id');

        $groups = $assignments->filter(fn (StudentClinicalAssignment $assignment) => $assignment->studentSubgroup?->student_group_id)
            ->groupBy(fn (StudentClinicalAssignment $assignment) => (string) $assignment->studentSubgroup->student_group_id)
            ->map(function (Collection $items, string $groupId) use ($registeredSubgroups, $memberships) {
                /** @var StudentClinicalAssignment $first */
                $first = $items->first();
                $group = $first->studentSubgroup->group;
                $subgroups = $registeredSubgroups->get((int) $groupId, collect())->map(function (StudentSubgroup $subgroup) use ($items, $memberships) {
                    $clinical = $items->where('student_subgroup_id', $subgroup->id);
                    $students = $clinical->pluck('student')->concat($memberships->get($subgroup->id, collect())->pluck('student'))
                        ->filter()->unique('id')->sortBy('university_number')->values();

                    return [
                        'id' => $subgroup->id,
                        'name' => $subgroup->name,
                        'student_count' => $students->count(),
                        'students' => $students,
                        'week_count' => $clinical->groupBy(fn (StudentClinicalAssignment $assignment) => $assignment->rotationBlock?->rotation_id)
                            ->sum(fn (Collection $rotationAssignments) => $this->weekNumbers($rotationAssignments)->count()),
                    ];
                })->sortBy('name')->values();

                return [
                    'key' => (string) $groupId,
                    'clinical_periods' => $items->groupBy(fn ($assignment) => $assignment->rotationBlock?->rotation_id)
                        ->filter(fn ($scope) => $this->weekNumbers($scope)->isNotEmpty())
                        ->map(function ($scope) {
                            $rotation = $scope->first()->rotationBlock->rotation;
                            $period = $rotation->clinicalPeriod;

                            return ['key' => $period ? 'period:'.$period->id : 'period:none', 'period' => $period,
                                'startDate' => $rotation->start_date?->toDateString() ?? ''];
                        })->unique('key')->values(),
                    'academic_year' => $group?->academicYear,
                    'group_name' => $group?->name,
                    'academic_level' => $group?->academic_level,
                    'batch_year' => $first->student?->batch_year,
                    'student_count' => $subgroups->flatMap(fn (array $subgroup) => $subgroup['students'])->unique('id')->count(),
                    'subgroups' => $subgroups,
                ];
            })->sortBy(fn (array $group) => implode('|', [
                $group['academic_year']?->code ?? '',
                $group['academic_level'] ?? '',
                $group['group_name'] ?? '',
            ]))->values();

        return ApiResponse::success(['groups' => $groups]);
    }

    public function subgroup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subgroup_id' => ['required', 'integer', 'exists:student_subgroups,id'],
        ]);

        $subgroup = StudentSubgroup::query()->with('group.academicYear:id,code')->findOrFail($data['subgroup_id']);
        abort_unless($this->scopedAssignments($request)
            ->whereHas('studentSubgroup', fn (Builder $query) => $query->where('student_group_id', $subgroup->student_group_id))
            ->exists(), 404);

        $assignments = $this->scopedAssignments($request)
            ->where('student_subgroup_id', $subgroup->id)
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,photo_url,batch_year',
                'studentSubgroup.group',
                'rotationBlock.rotation.course.assessmentComponents',
                'rotationBlock.rotation.academicYear:id,code',
                'rotationBlock.rotation.clinicalPeriod:id,code,name_ar,name_en,sequence',
                'trainingSite:id,name_ar,name_en',
                'supervisor:id,full_name_ar,full_name_en',
                'distributionVersion.breaks',
            ])->get();

        // Resolve a course/cohort template once per request, including misses.
        // No shared cache: changes and permission checks remain immediately fresh.
        $templates = [];
        foreach ($assignments as $assignment) {
            $courseId = $assignment->rotationBlock?->rotation?->course_id;
            $batch = $assignment->student?->batch_year;
            $scope = json_encode([$courseId, $batch]);
            if (! array_key_exists($scope, $templates)) {
                $templates[$scope] = ClinicalAssessmentTemplate::currentForCourse($courseId, $batch);
            }
            $assignment->setRelation('reviewTemplate', $templates[$scope]);
        }

        $roster = StudentGroupAssignment::query()->current()
            ->where('student_subgroup_id', $subgroup->id)
            ->where('academic_year_id', $subgroup->group->academic_year_id)
            ->whereIn('student_id', $this->reviewRosterStudents($request)->select('students.id'))
            ->with('student:id,university_number,full_name_ar,full_name_en,photo_url,batch_year')
            ->get()->pluck('student')->filter();
        $students = $roster->concat($assignments->pluck('student')->filter())
            ->unique('id')->sortBy('university_number')->values();

        $continuity = app(ClinicalAssessmentContinuity::class);
        $entryPolicy = app(\App\Services\ClinicalReviewEntry::class);
        $userId = (int) $request->user()->id;
        $correctSupervisor = $entryPolicy->mayCorrectSupervisor($request->user());
        $closedGradeKeys = GradeEntry::query()->whereIn('status', ['submitted', 'approved', 'published', 'locked'])
            ->whereHas('enrollment', fn ($q) => $q->whereIn('student_id', $assignments->pluck('student_id')->unique())
                ->whereIn('course_id', $assignments->pluck('rotationBlock.rotation.course_id')->unique())
                ->whereIn('academic_year_id', $assignments->pluck('rotationBlock.rotation.academic_year_id')->unique()))
            ->with('enrollment:id,student_id,course_id,academic_year_id')->get()->mapWithKeys(fn ($entry) => [
                $entry->enrollment->student_id.':'.$entry->enrollment->course_id.':'.$entry->enrollment->academic_year_id => true,
            ]);
        foreach ($assignments as $assignment) {
            $rotation = $assignment->rotationBlock->rotation;
            $assignment->setAttribute('review_grade_closed', $closedGradeKeys->has($assignment->student_id.':'.$rotation->course_id.':'.$rotation->academic_year_id));
        }
        $assessments = $continuity->forAssignments($assignments)
            ->where(fn ($query) => $query->whereNotNull('evaluation_week')->orWhere('assessment_kind', 'period'))
            ->with(['evaluator:id,full_name_ar,full_name_en', 'clinicalAssignment:id,rotation_block_id', 'clinicalAssignment.rotationBlock:id,rotation_id', 'session:id,rotation_block_id', 'session.rotationBlock:id,rotation_id'])
            ->orderBy('id')->get();
        $assessments = $continuity->distinctForReview($assessments);
        $miniScores = $continuity->miniScoresForAssignments($assignments);

        // Final OSCE belongs to the course and academic year, not to an
        // assessment week. Keep its roster limited to the already scoped,
        // currently published subgroup assignments.
        $osceAssignments = $assignments->filter(function (StudentClinicalAssignment $assignment) {
            $rotation = $assignment->rotationBlock?->rotation;
            $osce = $rotation?->course?->assessmentComponents?->firstWhere('code', 'osce');

            return $rotation?->academic_year_id && $osce && (float) $osce->max_score > 0;
        })->groupBy(fn (StudentClinicalAssignment $assignment) => $assignment->rotationBlock->rotation->course_id.':'.$assignment->rotationBlock->rotation->academic_year_id
        );
        $oscePairs = $osceAssignments->map(function (Collection $courseAssignments) {
            $rotation = $courseAssignments->first()->rotationBlock->rotation;

            return ['course_id' => (int) $rotation->course_id, 'academic_year_id' => (int) $rotation->academic_year_id];
        })->values();
        $osceEntries = $oscePairs->isEmpty() ? collect() : GradeEntry::query()
            ->with(['enrollment:id,student_id,course_id,academic_year_id', 'osceRecorder:id,name'])
            ->whereHas('enrollment', function (Builder $query) use ($oscePairs, $assignments) {
                $query->whereIn('student_id', $assignments->pluck('student_id')->unique())
                    ->where(function (Builder $pairs) use ($oscePairs) {
                        foreach ($oscePairs as $pair) {
                            $pairs->orWhere(fn (Builder $item) => $item
                                ->where('course_id', $pair['course_id'])
                                ->where('academic_year_id', $pair['academic_year_id']));
                        }
                    });
            })->orderBy('id')->get()->keyBy(fn (GradeEntry $entry) => implode(':', [
                $entry->enrollment->student_id,
                $entry->enrollment->course_id,
                $entry->enrollment->academic_year_id,
            ]));
        $finalOsce = $osceAssignments->map(function (Collection $courseAssignments) use ($osceEntries) {
            $rotation = $courseAssignments->first()->rotationBlock->rotation;
            $component = $rotation->course->assessmentComponents->firstWhere('code', 'osce');
            $rows = $courseAssignments->pluck('student')->filter()->unique('id')
                ->sortBy('university_number')->values()->map(function (Student $student) use ($rotation, $osceEntries) {
                    $entry = $osceEntries->get(implode(':', [$student->id, $rotation->course_id, $rotation->academic_year_id]));

                    return [
                        'student' => $student,
                        'osce_score' => $entry?->osce_score,
                        'grade_status' => $entry?->status,
                        'recorded_by' => $entry?->osceRecorder?->only(['id', 'name']),
                    ];
                });

            return [
                'course' => $rotation->course->only(['id', 'code', 'name_ar', 'name_en']),
                'academic_year' => $rotation->academicYear?->only(['id', 'code']),
                'max_score' => $component->max_score,
                'entry_mode' => $component->osce_entry_mode ?: 'legacy_shared',
                'student_count' => $rows->count(),
                'recorded_count' => $rows->whereNotNull('osce_score')->count(),
                'students' => $rows,
            ];
        })->sortBy(fn (array $item) => implode('|', [
            $item['academic_year']['code'] ?? '', $item['course']['name_ar'] ?? '', $item['course']['code'] ?? '',
        ]))->values();

        $rotations = $assignments->groupBy(fn (StudentClinicalAssignment $assignment) => (string) $assignment->rotationBlock?->rotation_id)
            ->map(function (Collection $rotationAssignments) use ($assessments, $miniScores, $entryPolicy, $userId, $correctSupervisor) {
                $rotation = $rotationAssignments->first()?->rotationBlock?->rotation;
                $breaks = $rotationAssignments->first()?->distributionVersion?->breaks ?? [];
                $weeks = $this->weekNumbers($rotationAssignments)->map(function (int $number) use ($rotationAssignments, $assessments, $rotation, $miniScores, $breaks, $entryPolicy, $userId, $correctSupervisor) {
                    $period = $number < 0 ? app(ClinicalAssessmentPeriods::class)->groups($rotationAssignments, false)
                        ->first(fn (array $item) => $item['primary_block_id'] === -$number) : null;
                    $active = $rotationAssignments->filter(fn (StudentClinicalAssignment $assignment) => $number < 0
                        ? $period && $period['block_ids']->contains((int) $assignment->rotation_block_id)
                        : ($assignment->rotationBlock
                        && (int) $assignment->rotationBlock->from_week <= $number
                        && (int) $assignment->rotationBlock->to_week >= $number)
                    );
                    $periodStart = $period && $rotation?->start_date
                        ? $this->dateCalculator->calculateBlockStartDate($rotation->start_date, $period['start_week'], $breaks) : null;
                    $periodEnd = $period && $rotation?->start_date
                        ? $this->dateCalculator->calculateBlockEndDate($rotation->start_date, $period['end_week'], $breaks) : null;
                    $weekAssessments = ($number < 0 ? $assessments->where('assessment_kind', 'period') : $assessments->where('evaluation_week', $number))
                        ->filter(fn (ClinicalAssessment $assessment) => (int) ($assessment->clinicalAssignment?->rotationBlock?->rotation_id
                            ?? $assessment->session?->rotationBlock?->rotation_id) === (int) $rotation?->id)
                        ->when($number < 0, fn (Collection $records) => $records->filter(fn (ClinicalAssessment $assessment) => ($period['block_ids'] ?? collect())->contains((int) ($assessment->clinicalAssignment?->rotation_block_id
                                ?? $assessment->session?->rotation_block_id))
                            || ($periodStart && $periodEnd && $assessment->week_start && $assessment->week_end
                                && $assessment->week_start->toDateString() <= $periodEnd
                                && $assessment->week_end->toDateString() >= $periodStart)));
                    $students = $active->unique('student_id')->sortBy(fn (StudentClinicalAssignment $assignment) => $assignment->student?->university_number ?? '')
                        ->map(function (StudentClinicalAssignment $assignment) use ($active, $weekAssessments, $miniScores, $rotation, $period, $number, $entryPolicy, $userId, $correctSupervisor) {
                            $studentAssignments = $active->where('student_id', $assignment->student_id);
                            $records = $weekAssessments->where('student_id', $assignment->student_id)->map(fn (ClinicalAssessment $assessment) => [
                                'id' => $assessment->id,
                                'status' => $assessment->status,
                                'score' => $assessment->score,
                                'max_score' => $assessment->max_score,
                                'notes' => $assessment->notes,
                                'submitted_at' => $assessment->submitted_at,
                                'evaluator' => $assessment->evaluator,
                                'can_edit' => ! $assignment->review_grade_closed && $entryPolicy->canEdit($assessment, $userId, $correctSupervisor),
                                'can_clear' => ! $assignment->review_grade_closed && $entryPolicy->canEdit($assessment, $userId),
                                'requires_correction_reason' => ! $entryPolicy->canEdit($assessment, $userId),
                                'revision' => $entryPolicy->revision($assessment),
                            ])->values();

                            $assessmentAssignments = $studentAssignments->map(function (StudentClinicalAssignment $studentAssignment) {
                                $clinical = $studentAssignment->rotationBlock?->rotation?->course?->assessmentComponents?->firstWhere('code', 'clinical');
                                $template = $studentAssignment->getRelation('reviewTemplate');

                                return [
                                    'id' => (int) $studentAssignment->id,
                                    'supervisor' => $studentAssignment->supervisor,
                                    'training_site' => $studentAssignment->trainingSite,
                                    'template_id' => $template?->id,
                                    'max_score' => (float) ($clinical?->entry_max_score ?: $template?->total_score ?: 0),
                                ];
                            })->values();

                            return [
                                'student' => $assignment->student,
                                'can_enter' => ! $assignment->review_grade_closed,
                                'supervisors' => $studentAssignments->pluck('supervisor')->filter()->unique('id')->values(),
                                'training_sites' => $studentAssignments->pluck('trainingSite')->filter()->unique('id')->values(),
                                'assessment_assignments' => $assessmentAssignments,
                                'assessments' => $records,
                                'mini_osce' => app(ClinicalAssessmentContinuity::class)->miniForPeriod(
                                    $miniScores, (int) $assignment->student_id, (int) $rotation?->id,
                                    $period['start_week'] ?? $number, $period['end_week'] ?? $number,
                                ),
                                'ready' => $records->contains(fn (array $record) => in_array($record['status'], ['submitted', 'approved'], true)),
                            ];
                        })->values();
                    $periodBlock = $period ? $rotationAssignments->firstWhere('rotation_block_id', $period['primary_block_id'])?->rotationBlock : null;
                    $rangeStartWeek = $period ? $period['start_week'] : $number;
                    $rangeEndWeek = $period ? $period['end_week'] : $number;
                    $start = $rotation?->start_date ? Carbon::parse($this->dateCalculator->calculateBlockStartDate($rotation->start_date, $rangeStartWeek, $breaks)) : null;
                    $end = $rotation?->start_date ? Carbon::parse($this->dateCalculator->calculateBlockEndDate($rotation->start_date, $rangeEndWeek, $breaks)) : null;

                    return [
                        'number' => $number,
                        'start_week' => $rangeStartWeek,
                        'block_code' => $period && $period['block_ids']->count() > 1
                            ? 'W'.$period['start_week'].'–W'.$period['end_week'] : $periodBlock?->block_code,
                        'start_date' => $start?->toDateString(),
                        'end_date' => $end?->toDateString(),
                        'student_count' => $students->count(),
                        'ready_count' => $students->where('ready', true)->count(),
                        'students' => $students,
                    ];
                })->values();

                return [
                    'id' => $rotation?->id,
                    'start_date' => $rotation?->start_date,
                    'course' => $rotation?->course,
                    'clinical_period' => $rotation?->clinicalPeriod,
                    'rotation_code' => $rotation?->code,
                    'weeks' => $weeks,
                ];
            })->sortBy(fn (array $rotation) => (string) ($rotation['start_date'] ?? ''))->values();

        $miniExams = $assignments->groupBy(fn ($a) => $a->rotationBlock->rotation->course_id.':'.$a->rotationBlock->rotation->academic_year_id)
            ->map(function ($items) use ($entryPolicy, $userId, $correctSupervisor, $closedGradeKeys) {
                $rotation = $items->first()->rotationBlock->rotation;
                $component = $rotation->course?->assessmentComponents?->firstWhere('code', 'clinical');
                if (! in_array($component?->mini_osce_mode, ['weekly_average', 'direct'], true) || (float) $component->mini_osce_max_score <= 0) {
                    return null;
                }
                $service = app(CourseMiniOsce::class);
                $all = $service->assignments($rotation->course_id, $rotation->academic_year_id, $items->pluck('student_id')->unique()->all());
                $selected = $component->mini_osce_mode === 'direct' ? $service->checkpointAssignments($all) : $service->assignmentsAtWeek($all, 12);
                $scores = $service->checkpointScores($selected);

                return [
                    'course' => $rotation->course->only(['id', 'code', 'name_ar', 'name_en']),
                    'academic_year' => $rotation->academicYear?->only(['id', 'code']),
                    'mode' => $component->mini_osce_mode,
                    'max_score' => $component->mini_osce_max_score,
                    'students' => $selected->map(function ($a) use ($scores, $component, $entryPolicy, $userId, $correctSupervisor, $closedGradeKeys) {
                        $score = $scores->get($a->student_id, collect())->first(fn ($row) => (int) $row->rotation_block_id === (int) $a->rotation_block_id && (int) $row->distribution_version_id === (int) $a->distribution_version_id);
                        $rotation = $a->rotationBlock->rotation;
                        $closed = $closedGradeKeys->has($a->student_id.':'.$rotation->course_id.':'.$rotation->academic_year_id);

                        return [
                            'student' => $a->student->only(['id', 'university_number', 'full_name_ar', 'full_name_en', 'photo_url']),
                            'rotation_id' => $a->rotationBlock->rotation_id,
                            'assignment_id' => (int) $a->id,
                            'mini_score_id' => $score?->id,
                            'can_edit' => ! $closed && $score && $entryPolicy->canEdit($score, $userId, $correctSupervisor),
                            'can_clear' => ! $closed && $score && $entryPolicy->canEdit($score, $userId),
                            'requires_correction_reason' => $score && ! $entryPolicy->canEdit($score, $userId),
                            'can_enter' => ! $closed,
                            'revision' => $score ? $entryPolicy->revision($score) : null,
                            'checkpoint_week' => $component->mini_osce_mode === 'direct' && (int) $a->rotationBlock->to_week <= 6 ? 6 : ($component->mini_osce_mode === 'direct' ? 12 : null),
                            'supervisor' => $a->supervisor?->only(['id', 'full_name_ar', 'full_name_en']),
                            'score' => $score?->score,
                            'max_score' => $score?->max_score ?? $component->mini_osce_max_score,
                        ];
                    })->values(),
                ];
            })->filter()->values();

        return ApiResponse::success([
            'mini_osce' => $miniExams,
            'subgroup_id' => $subgroup->id,
            'academic_year' => $subgroup->group?->academicYear,
            'group_name' => $subgroup->group?->name,
            'subgroup_name' => $subgroup->name,
            'student_count' => $students->count(),
            'students' => $students,
            'rotations' => $rotations,
            'final_osce' => $finalOsce,
        ]);
    }

    private function scopedAssignments(Request $request): Builder
    {
        $query = app(DepartmentHeadCourseScope::class)->assignments(StudentClinicalAssignment::query())
            ->whereHas('distributionVersion', fn (Builder $version) => $version->where('status', 'published')->where('is_current', true))
            ->whereIn('student_id', $this->applyStudentAccessScope(Student::query())->select('students.id'));

        $departmentId = $this->getClinicalOperationsDepartmentId();
        if ($departmentId) {
            $query->where('department_id', $departmentId);
        }

        $levels = $this->getEffectiveAcademicLevelScope();
        if ($levels !== null) {
            empty($levels)
                ? $query->whereRaw('1 = 0')
                : $query->whereHas('student', fn (Builder $student) => $student->whereIn('academic_level', $levels));
        }

        $roles = $request->user()?->roles()->pluck('code') ?? collect();
        if ($roles->contains('CLINICAL_SUPERVISOR')
            && $roles->intersect(['SYS_ADMIN', 'CLINICAL_DIRECTOR', 'DEPARTMENT_HEAD', 'DEAN', 'VICE_DEAN', 'RTA', 'ADMIN_ASSISTANT'])->isEmpty()) {
            $query->where('supervisor_id', $request->user()?->person?->id ?: 0);
        }

        return $query;
    }

    private function reviewRosterStudents(Request $request): Builder
    {
        $query = $this->applyStudentAccessScope(Student::query());
        $roles = $request->user()?->roles()->pluck('code') ?? collect();

        // Cohort reviewers may see registered students before the first rotation;
        // other reviewers may only see students within their clinical scope.
        if ($roles->intersect(['SYS_ADMIN', 'DEAN', 'VICE_DEAN', 'CLINICAL_DIRECTOR', 'RTA'])->isEmpty()) {
            $query->whereIn('students.id', $this->scopedAssignments($request)->select('student_id'));
        }

        return $query;
    }

    private function weekNumbers(Collection $assignments): Collection
    {
        $course = $assignments->first()?->rotationBlock?->rotation?->course;
        if ($course?->assessmentComponents?->firstWhere('code', 'clinical')?->assessment_frequency === 'period') {
            return app(ClinicalAssessmentPeriods::class)->groups($assignments, false)
                ->pluck('primary_block_id')->map(fn ($id) => -(int) $id)->values();
        }

        return $assignments->flatMap(function (StudentClinicalAssignment $assignment) {
            $block = $assignment->rotationBlock;

            return $block && $block->from_week && $block->to_week
                && $block->from_week >= 1 && $block->from_week <= 60 && $block->from_week <= $block->to_week
                ? range((int) $block->from_week, min((int) $block->to_week, 60))
                : [];
        })->unique()->sort()->values();
    }
}
