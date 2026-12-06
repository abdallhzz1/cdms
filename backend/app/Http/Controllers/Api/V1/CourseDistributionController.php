<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\ClinicalPeriod;
use App\Models\ClinicalAssessment;
use App\Models\CourseScheduleCell;
use App\Models\CourseScheduleBlockActivity;
use App\Models\CourseScheduleRow;
use App\Models\CourseScheduleRowSupervisor;
use App\Models\DistributionVersion;
use App\Models\DistributionVersionBreak;
use App\Models\Person;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\RotationBlock;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroup;
use App\Services\Distribution\ClinicalPeriodGroupMembershipService;
use App\Models\StudentSubgroup;
use App\Models\TrainingSite;
use App\Models\User;
use App\Services\Distribution\DistributionApprovalService;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Services\SupervisorWorkScheduleService;
use App\Traits\ScopesByDepartmentAndLevel;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class CourseDistributionController extends Controller
{
    use ScopesByDepartmentAndLevel;

    public function __construct(
        private readonly DistributionApprovalService $approvalService,
        private readonly SupervisorWorkScheduleService $workSchedules,
        private readonly ClinicalScheduleDateCalculator $dateCalculator,
    ) {}

    public function options(): JsonResponse
    {
        $directory = $this->doctorDirectory();
        $levelScope = $this->getEffectiveAcademicLevelScope();

        return ApiResponse::success([
            'academic_years' => AcademicYear::query()->active()
                ->orderByDesc('is_current')->orderByDesc('start_date')
                ->get(['id', 'code', 'start_date', 'end_date', 'is_current']),
            'clinical_periods' => $this->clinicalPeriods(),
            'courses' => $this->applyCourseAccessScope(Course::query())->where('is_active', true)
                ->whereIn('academic_level', ['fourth', 'fifth', 'sixth'])
                ->when($levelScope !== null, fn ($query) => $query->whereIn('academic_level', $levelScope))
                ->orderBy('academic_level')->orderBy('semester')->orderBy('code')
                ->get(['id', 'code', 'name_ar', 'name_en', 'academic_level', 'semester']),
            'hospitals' => $this->hospitals($directory),
            'unassigned_doctors' => $directory->filter(fn ($doctor) => count($doctor['training_site_ids']) === 0)->values(),
        ]);
    }

    public function clinicalWorkforce(): JsonResponse
    {
        $allowedUsers = app(\App\Services\ClinicalSupervisorAccess::class)->users()->pluck('users.id');
        $directory = $this->doctorDirectory()->filter(fn ($doctor) => $allowedUsers->contains($doctor['user_id']))->values();

        return ApiResponse::success([
            'academic_years' => AcademicYear::query()->active()
                ->orderByDesc('is_current')->orderByDesc('start_date')
                ->get(['id', 'code', 'start_date', 'end_date', 'is_current']),
            'clinical_periods' => $this->clinicalPeriods(true),
            'hospitals' => $this->hospitals($directory),
            'unassigned_doctors' => $directory->filter(fn ($doctor) => count($doctor['training_site_ids']) === 0)->values(),
        ]);
    }

    public function schedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'academic_level' => ['required', 'in:fourth,fifth,sixth'],
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'clinical_period_id' => ['nullable', 'integer', 'exists:clinical_periods,id'],
            'schedule_scope' => ['nullable', 'in:period,annual'],
        ]);
        $this->ensureAcademicLevelInUserScope($data['academic_level']);
        $this->authorizeCourseAccess(Course::findOrFail($data['course_id']));

        $directory = $this->doctorDirectory();
        $rotation = Rotation::query()
            ->with(['academicYear', 'course', 'clinicalPeriod', 'blocks'])
            ->where('academic_year_id', $data['academic_year_id'])
            ->where('academic_level', $data['academic_level'])
            ->where('course_id', $data['course_id'])
            ->when(($data['schedule_scope'] ?? null) === 'annual', fn ($query) => $query->where('schedule_scope', 'annual')->whereNull('clinical_period_id'))
            ->when(!empty($data['clinical_period_id']), fn ($query) => $query->where('clinical_period_id', $data['clinical_period_id']))
            ->first();

        if (! $rotation) {
            return ApiResponse::success([
                'rotation' => null,
                'version' => null,
                'current_published_version' => null,
                'blocks' => [],
                'subgroups' => $this->subgroups((int) $data['academic_year_id'], $data['academic_level']),
                'hospitals' => $this->hospitals($directory),
                'unassigned_doctors' => $directory->filter(fn ($doctor) => count($doctor['training_site_ids']) === 0)->values(),
                'rows' => [],
                'cells' => [],
            ]);
        }

        $currentPublishedVersion = DistributionVersion::query()
            ->where('rotation_id', $rotation->id)
            ->where('status', 'published')->where('is_current', true)
            ->latest('id')->first();
        $version = DistributionVersion::query()
            ->where('rotation_id', $rotation->id)
            ->orderByRaw("CASE WHEN status IN ('draft', 'suggested', 'manual') THEN 0 WHEN status = 'published' AND is_current = 1 THEN 1 WHEN status = 'published' THEN 2 ELSE 3 END")
            ->latest('id')
            ->first();

        $cells = collect();
        $rows = collect();
        $approvalState = null;
        if ($version) {
            $version->load('breaks');
            $rows = CourseScheduleRow::query()
                ->where('distribution_version_id', $version->id)
                ->with([
                    'person:id,full_name_ar,full_name_en,email,specialty,primary_site_id',
                    'person.availabilities.trainingSite:id,name_ar,name_en',
                    'supervisorLinks.person:id,full_name_ar,full_name_en,email,specialty,primary_site_id',
                    'supervisorLinks.person.availabilities.trainingSite:id,name_ar,name_en',
                    'trainingSite:id,name_ar,name_en,site_code',
                ])
                ->orderBy('sort_order')->orderBy('id')->get();
            $rows->each(function (CourseScheduleRow $row) {
                if ($row->person) {
                    $row->person->setAttribute('work_schedules', $this->workSchedules->schedules($row->person));
                }
                $row->supervisorLinks->each(function (CourseScheduleRowSupervisor $link) {
                    if ($link->person) {
                        $link->person->setAttribute('work_schedules', $this->workSchedules->schedules($link->person));
                    }
                });
                $row->setAttribute('supervisors', $row->supervisorLinks->map(fn (CourseScheduleRowSupervisor $link) => [
                    'person_id' => $link->person_id,
                    'weekdays' => $link->weekdays,
                    'person' => $link->person,
                ])->values());
                $row->makeHidden('supervisorLinks');
            });
            $cells = CourseScheduleCell::query()
                ->where('distribution_version_id', $version->id)
                ->with(['studentSubgroup:id,name,student_group_id', 'studentSubgroup.group:id,name', 'trainingSite:id,name_ar,name_en', 'courseScheduleRow:id,training_site_id'])
                ->get()
                ->map(fn ($cell) => [
                    'course_schedule_row_id' => $cell->course_schedule_row_id,
                    'rotation_block_id' => $cell->rotation_block_id,
                    'training_site_id' => $cell->training_site_id ?: $cell->courseScheduleRow?->training_site_id,
                    'training_site' => $cell->trainingSite,
                    'subgroup_id' => $cell->student_subgroup_id,
                    'subgroup_name' => $cell->studentSubgroup?->name,
                    'main_group_name' => $cell->studentSubgroup?->group?->name,
                ])->values();
            $approvalState = $this->approvalService->getApprovalState($version, $request->user());
        }

        $breaks = $version?->breaks ?? collect();
        $blocks = $rotation->blocks->sortBy('from_week')->values();
        $blocks->each(function (RotationBlock $block) use ($rotation, $breaks) {
            $block->setAttribute('start_date', $this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks));
            $block->setAttribute('end_date', $this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks));
        });
        if ($blocks->isNotEmpty()) {
            $rotation->setAttribute('effective_end_date', $blocks->last()->end_date);
        }
        if ($version) {
            $activities = CourseScheduleBlockActivity::where('distribution_version_id', $version->id)->get()->keyBy('rotation_block_id');
            $blocks->each(function (RotationBlock $block) use ($activities) {
                $activity = $activities->get($block->id);
                $block->setAttribute('activity_type', $activity?->activity_type ?? 'clinical');
                $block->setAttribute('activity_label', $activity?->activity_label);
                $block->setAttribute('activity_scope', $activity?->activity_scope ?? 'all');
                $block->setAttribute('main_group_codes', $activity?->main_group_codes);
            });
        }

        return ApiResponse::success([
            'rotation' => $rotation,
            'version' => $version,
            'current_published_version' => $currentPublishedVersion,
            'approval_state' => $approvalState,
            'blocks' => $blocks,
            'breaks' => $breaks->values(),
            'subgroups' => $this->subgroups($rotation->academic_year_id, $rotation->academic_level),
            'hospitals' => $this->hospitals($directory),
            'unassigned_doctors' => $directory->filter(fn ($doctor) => count($doctor['training_site_ids']) === 0)->values(),
            'rows' => $rows,
            'cells' => $cells,
        ]);
    }

    public function createSchedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'academic_level' => ['required', 'in:fourth,fifth,sixth'],
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'clinical_period_id' => ['nullable', 'integer', 'exists:clinical_periods,id', 'required_if:schedule_scope,period'],
            'schedule_scope' => ['nullable', 'in:period,annual'],
            'start_date' => ['required', 'date'],
            'weeks_count' => ['required', 'integer', 'min:1', 'max:52'],
        ]);
        $data['schedule_scope'] = $data['schedule_scope'] ?? 'annual';
        $this->ensureAcademicLevelInUserScope($data['academic_level']);
        $course = Course::findOrFail($data['course_id']);
        $this->authorizeCourseAccess($course);
        if ($course->academic_level !== $data['academic_level']) {
            throw ValidationException::withMessages(['course_id' => ['المساق لا يتبع الدفعة المحددة.']]);
        }
        $period = null;
        $periodDates = null;
        if ($data['schedule_scope'] === 'period') {
            $period = ClinicalPeriod::where('academic_year_id', $data['academic_year_id'])
                ->with('levelDates')->findOrFail($data['clinical_period_id']);
            $periodDates = $period->datesForLevel($data['academic_level']);
            if (! $periodDates) {
                throw ValidationException::withMessages([
                    'clinical_period_id' => ['لم يتم تحديد تواريخ هذه الفترة للسنة الدراسية المختارة. حدّث التقويم الأكاديمي أولاً.'],
                ]);
            }
        }
        $duplicate = Rotation::where('academic_year_id', $data['academic_year_id'])
            ->where('course_id', $course->id)
            ->when($period, fn ($query) => $query->where('clinical_period_id', $period->id), fn ($query) => $query->where('schedule_scope', 'annual')->whereNull('clinical_period_id'))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['course_id' => ['يوجد جدول منشأ مسبقًا لهذا المساق ضمن الفترة المحددة.']]);
        }

        $year = AcademicYear::findOrFail($data['academic_year_id']);
        $scheduleStart = Carbon::parse($data['start_date'])->startOfDay();
        $scheduleEnd = $scheduleStart->copy()->addWeeks($data['weeks_count'])->subDay();
        if ($scheduleStart->lt(Carbon::parse($year->start_date)) || $scheduleEnd->gt(Carbon::parse($year->end_date)->endOfDay())) {
            throw ValidationException::withMessages([
                'start_date' => ['يجب أن يقع الجدول كاملًا ضمن بداية ونهاية العام الأكاديمي المحدد.'],
            ]);
        }
        if ($periodDates && ($scheduleStart->lt($periodDates->start_date) || $scheduleEnd->gt($periodDates->end_date->copy()->endOfDay()))) {
            throw ValidationException::withMessages(['start_date' => ['يجب أن يقع الجدول كاملًا ضمن تواريخ الفترة المحددة لهذه السنة الدراسية.']]);
        }

        [$rotation, $version] = DB::transaction(function () use ($data, $course, $year, $period) {
            $rotation = Rotation::create([
                'academic_year_id' => $year->id,
                'course_id' => $course->id,
                'clinical_period_id' => $period?->id,
                'schedule_scope' => $data['schedule_scope'],
                'code' => 'COURSE-'.$course->id.'-YEAR-'.$year->id.'-'.($period?->code ?? 'ANNUAL'),
                'name' => $course->name_ar.' - '.($period?->name_ar ?? 'الجدول السنوي'),
                'academic_level' => $data['academic_level'],
                'duration_weeks' => $data['weeks_count'],
                'start_date' => $data['start_date'],
                'end_date' => Carbon::parse($data['start_date'])->addWeeks($data['weeks_count'])->subDay()->toDateString(),
                'status' => 'active',
            ]);
            $rotation->blocks()->createMany(collect(range(1, $data['weeks_count']))->map(fn ($week) => [
                'block_code' => 'W'.$week,
                'from_week' => $week,
                'to_week' => $week,
            ])->all());
            $version = DistributionVersion::create([
                'rotation_id' => $rotation->id,
                'name' => 'جدول '.$course->name_ar.' - '.($period?->name_ar ?? 'السنة كاملة').' - '.$year->code,
                'status' => 'manual',
            ]);
            return [$rotation, $version];
        });

        return ApiResponse::success(['rotation' => $rotation, 'version' => $version], 'تم إنشاء جدول المساق.', [], 201);
    }

    public function assignCell(Request $request, DistributionVersion $version): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        if (in_array($version->status, ['published', 'withdrawn'], true)) {
            throw ValidationException::withMessages(['version' => ['أنشئ نسخة تعديل قبل تغيير جدول منشور أو ملغى النشر.']]);
        }
        $data = $request->validate([
            'rotation_block_id' => ['required', 'integer', 'exists:rotation_blocks,id'],
            'course_schedule_row_id' => ['required', 'integer', 'exists:course_schedule_rows,id'],
            'subgroup_ids' => ['required_without:subgroup_id', 'array', 'min:1'],
            'subgroup_ids.*' => ['integer', 'distinct', 'exists:student_subgroups,id'],
            'subgroup_id' => ['required_without:subgroup_ids', 'integer', 'exists:student_subgroups,id'],
            'training_site_id' => ['nullable', 'integer', 'exists:training_sites,id'],
        ]);
        $subgroupIds = collect($data['subgroup_ids'] ?? [$data['subgroup_id']])->map(fn ($id) => (int) $id)->unique()->values();
        $version->loadMissing('rotation');
        $block = RotationBlock::where('rotation_id', $version->rotation_id)->findOrFail($data['rotation_block_id']);
        $row = CourseScheduleRow::where('distribution_version_id', $version->id)->findOrFail($data['course_schedule_row_id']);
        $row->loadMissing('supervisorLinks.person');
        $doctor = $row->person;
        $siteId = (int) ($data['training_site_id'] ?? $row->training_site_id);
        if ($row->workplace_schedule && $siteId !== (int) $row->training_site_id) {
            throw ValidationException::withMessages(['training_site_id' => ['هذا الصف يتبع أماكن وأيام دوام المشرف؛ عدّل إعداد الصف لتغيير نمط التوزيع.']]);
        }
        $rowSupervisors = $row->supervisorLinks->isNotEmpty()
            ? $row->supervisorLinks
            : collect($doctor ? [(object) ['person' => $doctor, 'weekdays' => null]] : []);
        foreach ($rowSupervisors as $link) {
            if ($row->workplace_schedule) continue;
            $rowDoctor = $link->person;
            if (! $this->workSchedules->isLinkedToSite($rowDoctor, $siteId)) {
                throw ValidationException::withMessages(['training_site_id' => ["المشرف {$rowDoctor->full_name_ar} غير مرتبط بالمستشفى المحدد."]]);
            }
            $workingDays = $this->workSchedules->workingDays($rowDoctor, $siteId, $this->blockStartDate($version, $block), $this->blockEndDate($version, $block));
            $configuredDays = $link->weekdays ?: $workingDays;
            if (! array_intersect($workingDays, $configuredDays)) {
                throw ValidationException::withMessages(['course_schedule_row_id' => ["لا يوجد يوم دوام مطابق للمشرف {$rowDoctor->full_name_ar} خلال الأسبوع المحدد."]]);
            }
        }
        $subgroups = StudentSubgroup::with('group')->whereIn('id', $subgroupIds)->get();
        $scope = app(\App\Services\DepartmentHeadCourseScope::class);
        abort_if($scope->departmentIds() !== null && $scope->subgroups(StudentSubgroup::query())->whereIn('id', $subgroupIds)->count() !== count($subgroupIds), 403);
        foreach ($subgroups as $subgroup) {
            if (! $subgroup->is_active || ! $subgroup->group
                || $subgroup->group->academic_year_id !== $version->rotation->academic_year_id
                || $subgroup->group->academic_level !== $version->rotation->academic_level) {
                throw ValidationException::withMessages(['subgroup_ids' => ['إحدى المجموعات لا تتبع الدفعة والعام المحددين.']]);
            }
            if ($this->blockExcludesGroup($version, $block, $subgroup->group->name)) {
                throw ValidationException::withMessages(['subgroup_ids' => ["المجموعة {$subgroup->name} مشمولة بنشاط غير سريري في هذا الأسبوع ولا يمكن توزيعها على طبيب."]]);
            }
        }

        $conflict = CourseScheduleCell::query()
            ->where('distribution_version_id', $version->id)
            ->where('rotation_block_id', $block->id)
            ->whereIn('student_subgroup_id', $subgroupIds)
            ->where('course_schedule_row_id', '!=', $row->id)
            ->with('studentSubgroup:id,name')
            ->first();
        if ($conflict) {
            throw ValidationException::withMessages(['subgroup_ids' => ["المجموعة {$conflict->studentSubgroup?->name} موزعة على طبيب آخر في الأسبوع نفسه."]]);
        }

        foreach ($rowSupervisors as $link) {
            if ($row->workplace_schedule) continue;
            $this->ensureNoCrossSiteScheduleConflict($link->person, $row, $version, $block, $siteId, $link->weekdays);
        }
        if ($row->workplace_schedule) $this->ensureFollowingWorkplaces($row, $version, $block);

        DB::transaction(function () use ($version, $block, $row, $doctor, $subgroupIds, $siteId) {
            $lockedVersion = DistributionVersion::whereKey($version->id)->lockForUpdate()->firstOrFail();
            $this->ensureEditableVersion($lockedVersion);
            if (CourseScheduleCell::where('distribution_version_id', $version->id)
                ->where('rotation_block_id', $block->id)->whereIn('student_subgroup_id', $subgroupIds)
                ->where('course_schedule_row_id', '!=', $row->id)->exists()) {
                throw ValidationException::withMessages(['subgroup_ids' => ['إحدى المجموعات موزعة على صف آخر في الأسبوع نفسه. حدّث الجدول ثم أعد المحاولة.']]);
            }
            $memberships = app(ClinicalPeriodGroupMembershipService::class)
                ->membershipsForRotation($version->rotation, $subgroupIds->all())->keyBy('student_id');
            $assignments = StudentClinicalAssignment::query()
                ->where('distribution_version_id', $version->id)
                ->where('rotation_block_id', $block->id)
                ->where(fn ($query) => $query->where('course_schedule_row_id', $row->id)
                    ->orWhereIn('student_id', $memberships->keys()))
                ->lockForUpdate()->get();
            foreach ($assignments as $assignment) {
                $membership = $memberships->get($assignment->student_id);
                if ($membership && $assignment->course_schedule_row_id !== null
                    && (int) $assignment->course_schedule_row_id !== (int) $row->id) {
                    throw ValidationException::withMessages(['subgroup_ids' => [
                        'يوجد طالب من المجموعة لديه تكليف على صف آخر في الأسبوع نفسه. راجع عضويته وتوزيعه قبل الحفظ؛ لم يتغير الجدول.',
                    ]]);
                }
                $changed = ! $membership
                    || (int) $assignment->student_subgroup_id !== (int) $membership->student_subgroup_id
                    || (int) $assignment->supervisor_id !== (int) $doctor?->id
                    || (int) $assignment->department_id !== (int) $doctor?->department_id
                    || (int) $assignment->training_site_id !== $siteId;
                if ($changed && $this->assignmentHasRecordedScore($assignment)) {
                    throw ValidationException::withMessages(['subgroup_ids' => [
                        'لا يمكن تغيير أو حذف تكليف سريري له تقييمات محفوظة. راجع العلامات والتوزيع أولاً؛ لم يتغير الجدول.',
                    ]]);
                }
            }

            CourseScheduleCell::where([
                'distribution_version_id' => $version->id,
                'rotation_block_id' => $block->id,
                'course_schedule_row_id' => $row->id,
            ])->whereNotIn('student_subgroup_id', $subgroupIds)->delete();
            foreach ($subgroupIds as $subgroupId) {
                CourseScheduleCell::updateOrCreate([
                    'distribution_version_id' => $version->id,
                    'rotation_block_id' => $block->id,
                    'course_schedule_row_id' => $row->id,
                    'student_subgroup_id' => $subgroupId,
                ], ['training_site_id' => $siteId]);
            }

            foreach ($assignments as $assignment) {
                if (! $memberships->has($assignment->student_id)) $assignment->delete();
            }
            foreach ($memberships as $membership) {
                StudentClinicalAssignment::updateOrCreate([
                    'distribution_version_id' => $version->id,
                    'rotation_block_id' => $block->id,
                    'student_id' => $membership->student_id,
                ], [
                    'course_schedule_row_id' => $row->id,
                    'student_subgroup_id' => $membership->student_subgroup_id,
                    'training_site_id' => $siteId,
                    'department_id' => $doctor?->department_id,
                    'supervisor_id' => $doctor?->id,
                ]);
            }
        });

        $this->recordCellChange($request, $version, 'course_schedule.cell_saved', [
            ...$data,
            'subgroup_ids' => $subgroupIds->all(),
        ]);

        return ApiResponse::success(null, 'تم حفظ خلية الجدول.');
    }

    public function clearCell(Request $request, DistributionVersion $version): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        if (in_array($version->status, ['published', 'withdrawn'], true)) {
            throw ValidationException::withMessages(['version' => ['أنشئ نسخة تعديل قبل تغيير جدول منشور أو ملغى النشر.']]);
        }
        $data = $request->validate([
            'rotation_block_id' => ['required', 'integer', 'exists:rotation_blocks,id'],
            'course_schedule_row_id' => ['required', 'integer', 'exists:course_schedule_rows,id'],
        ]);
        $version->loadMissing('rotation');
        RotationBlock::where('rotation_id', $version->rotation_id)->findOrFail($data['rotation_block_id']);
        CourseScheduleRow::where('distribution_version_id', $version->id)->findOrFail($data['course_schedule_row_id']);
        DB::transaction(function () use ($version, $data) {
            CourseScheduleCell::where([
                'distribution_version_id' => $version->id,
                'rotation_block_id' => $data['rotation_block_id'],
                'course_schedule_row_id' => $data['course_schedule_row_id'],
            ])->delete();
            StudentClinicalAssignment::where([
                'distribution_version_id' => $version->id,
                'rotation_block_id' => $data['rotation_block_id'],
                'course_schedule_row_id' => $data['course_schedule_row_id'],
            ])->delete();
        });
        $this->recordCellChange($request, $version, 'course_schedule.cell_cleared', $data);
        return ApiResponse::success(null, 'تم تفريغ خلية الجدول.');
    }

    public function copyPeriodDistribution(Request $request, DistributionVersion $version): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        $data = $request->validate([
            'source_version_id' => ['required', 'integer', 'exists:distribution_versions,id'],
            'copy_group_distribution' => ['sometimes', 'boolean'],
            'source_student_group_id' => ['required_if:copy_group_distribution,true', 'nullable', 'integer', 'exists:student_groups,id'],
            'target_student_group_id' => ['required_if:copy_group_distribution,true', 'nullable', 'integer', 'exists:student_groups,id'],
        ]);
        $version->loadMissing('rotation');
        $source = DistributionVersion::with('rotation')->findOrFail($data['source_version_id']);
        $this->ensureVersionInUserScope($source);
        if ((int) $source->rotation->academic_year_id !== (int) $version->rotation->academic_year_id
            || $source->rotation->academic_level !== $version->rotation->academic_level
            || (int) $source->rotation->course_id !== (int) $version->rotation->course_id
            || (int) $source->rotation->id === (int) $version->rotation->id) {
            throw ValidationException::withMessages(['source_version_id' => ['اختر توزيعًا لمساق ودفعة وعام مطابقين ومن فترة مختلفة.']]);
        }

        $sourceRows = CourseScheduleRow::where('distribution_version_id', $source->id)
            ->with(['person', 'supervisorLinks.person'])->orderBy('sort_order')->orderBy('id')->get();
        $targetRows = CourseScheduleRow::where('distribution_version_id', $version->id)
            ->with(['person', 'supervisorLinks.person'])->get();
        $rowSupervisorIds = fn (CourseScheduleRow $row): array => $row->supervisorLinks->pluck('person_id')->map(fn ($id) => (int) $id)->sort()->values()->all()
            ?: ($row->person_id ? [(int) $row->person_id] : []);
        $rowSignature = function (CourseScheduleRow $row) use ($rowSupervisorIds): string {
            return implode('|', [$row->row_type, (int) $row->training_site_id,
                $row->row_type === 'vacancy' ? (string) $row->label : implode(',', $rowSupervisorIds($row))]);
        };
        $existingSignatures = $targetRows->mapWithKeys(fn (CourseScheduleRow $row) => [$rowSignature($row) => true]);
        $reservedDoctorIdsBySite = [];
        foreach ($targetRows->where('row_type', 'doctor') as $row) {
            $siteId = (int) $row->training_site_id;
            $reservedDoctorIdsBySite[$siteId] = array_values(array_unique([
                ...($reservedDoctorIdsBySite[$siteId] ?? []), ...$rowSupervisorIds($row),
            ]));
        }

        $rowsToCopy = [];
        $skippedExistingRows = 0;
        foreach ($sourceRows as $row) {
            $signature = $rowSignature($row);
            if ($existingSignatures->has($signature)) {
                $skippedExistingRows++;
                continue;
            }
            if ($row->row_type === 'doctor') {
                $siteId = (int) $row->training_site_id;
                $doctorIds = $rowSupervisorIds($row);
                if (array_intersect($reservedDoctorIdsBySite[$siteId] ?? [], $doctorIds)) {
                    throw ValidationException::withMessages(['source_version_id' => ['يوجد في الفترة المستهدفة صف للمشرفين بتركيبة مختلفة. وحّد صفوف المشرفين قبل النسخ؛ لم يُحفظ أي تغيير.']]);
                }
                $reservedDoctorIdsBySite[$siteId] = array_values(array_unique([
                    ...($reservedDoctorIdsBySite[$siteId] ?? []), ...$doctorIds,
                ]));
            }
            $existingSignatures->put($signature, true);
            $rowsToCopy[] = $row;
        }

        $createdRows = 0;
        $copyGroupDistribution = (bool) ($data['copy_group_distribution'] ?? false);
        $sourceCells = collect();
        $subgroupMap = [];
        $sourceGroup = null;
        $targetGroup = null;
        $targetBlocksByRange = RotationBlock::query()->where('rotation_id', $version->rotation_id)
            ->get()->keyBy(fn (RotationBlock $block) => $block->from_week.':'.$block->to_week);

        if ($copyGroupDistribution) {
            $sourceGroup = StudentGroup::with('subgroups')->findOrFail((int) $data['source_student_group_id']);
            $targetGroup = StudentGroup::with('subgroups')->findOrFail((int) $data['target_student_group_id']);
            foreach ([$sourceGroup, $targetGroup] as $group) {
                if ((int) $group->academic_year_id !== (int) $version->rotation->academic_year_id
                    || $group->academic_level !== $version->rotation->academic_level) {
                    throw ValidationException::withMessages(['target_student_group_id' => ['المجموعة الرئيسية لا تتبع العام والدفعة المحددين.']]);
                }
            }
            if ((int) $sourceGroup->id === (int) $targetGroup->id) {
                throw ValidationException::withMessages(['target_student_group_id' => ['اختر مجموعة رئيسية مختلفة عن مجموعة المصدر.']]);
            }

            $sourceCells = CourseScheduleCell::query()
                ->where('distribution_version_id', $source->id)
                ->whereHas('studentSubgroup', fn ($query) => $query->where('student_group_id', $sourceGroup->id))
                ->with(['studentSubgroup', 'rotationBlock', 'courseScheduleRow'])
                ->get();
            if ($sourceCells->isEmpty()) {
                throw ValidationException::withMessages(['source_student_group_id' => ['لا توجد خلايا موزعة للمجموعة المصدر في الفترة المختارة.']]);
            }

            $groupScope = app(\App\Services\DepartmentHeadCourseScope::class);
            if ($groupScope->departmentIds() !== null) {
                $sourceSubgroupIds = $sourceCells->pluck('student_subgroup_id')->unique()->values();
                abort_if($groupScope->subgroups(StudentSubgroup::query())->whereIn('id', $sourceSubgroupIds)->count() !== $sourceSubgroupIds->count(), 403);
            }

            $targetSubgroups = $targetGroup->subgroups->where('is_active', true)->keyBy('name');
            foreach ($sourceCells->pluck('studentSubgroup')->unique('id') as $subgroup) {
                $prefix = (string) $sourceGroup->name;
                if ($prefix === '' || ! str_starts_with((string) $subgroup->name, $prefix)) {
                    throw ValidationException::withMessages(['source_student_group_id' => ['تعذر تحديد لاحقة إحدى المجموعات الفرعية لمطابقتها بالمجموعة الهدف.']]);
                }
                $targetSubgroupName = (string) $targetGroup->name.substr((string) $subgroup->name, strlen($prefix));
                $targetSubgroup = $targetSubgroups->get($targetSubgroupName);
                if (! $targetSubgroup) {
                    throw ValidationException::withMessages(['target_student_group_id' => ["لا توجد مجموعة فرعية نشطة باسم {$targetSubgroupName} في المجموعة الهدف. أُلغيت العملية دون حفظ تغييرات."]]);
                }
                $subgroupMap[(int) $subgroup->id] = $targetSubgroup;
            }
            if ($groupScope->departmentIds() !== null) {
                abort_if($groupScope->subgroups(StudentSubgroup::query())->whereIn('id', collect($subgroupMap)->map(fn ($subgroup) => $subgroup->id))->count() !== count($subgroupMap), 403);
            }

            foreach ($sourceCells as $cell) {
                if (! $cell->rotationBlock || ! $targetBlocksByRange->has($cell->rotationBlock->from_week.':'.$cell->rotationBlock->to_week)) {
                    throw ValidationException::withMessages(['source_version_id' => ['ترتيب الأسابيع مختلف بين الفترتين؛ لم يتم نسخ أي خلايا.']]);
                }
            }
        }

        $createdCells = 0;
        $skippedExistingCells = 0;
        DB::transaction(function () use ($rowsToCopy, $version, $copyGroupDistribution, $sourceCells, $subgroupMap, $sourceRows, $targetBlocksByRange, $targetGroup, $rowSignature, &$createdRows, &$createdCells, &$skippedExistingCells) {
            $nextSortOrder = (int) CourseScheduleRow::where('distribution_version_id', $version->id)->max('sort_order');
            foreach ($rowsToCopy as $sourceRow) {
                $siteId = (int) $sourceRow->training_site_id;
                if (! TrainingSite::query()->active()->whereKey($siteId)->exists()) {
                    throw ValidationException::withMessages(['source_version_id' => ['أحد المراكز التدريبية في الفترة المصدر غير نشط. لم تُحفظ أي تغييرات.']]);
                }
                $supervisors = $sourceRow->supervisorLinks->isNotEmpty()
                    ? $sourceRow->supervisorLinks
                    : collect($sourceRow->person ? [(object) ['person' => $sourceRow->person]] : []);
                foreach ($supervisors as $link) {
                    $doctor = $link->person;
                    if (! $doctor || ! Person::active()->whereKey($doctor->id)->exists()
                        || ! $this->workSchedules->isLinkedToSite($doctor, $siteId)) {
                        throw ValidationException::withMessages(['source_version_id' => ['أحد المشرفين في الفترة المصدر غير نشط أو غير مرتبط بالمركز المحدد. لم تُحفظ أي تغييرات.']]);
                    }
                }
                $copy = $sourceRow->replicate();
                $copy->distribution_version_id = $version->id;
                if ($copy->workplace_schedule) $copy->workplace_schedule = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->snapshot($sourceRow->person, $version);
                $copy->sort_order = ++$nextSortOrder;
                $copy->save();
                foreach ($sourceRow->supervisorLinks as $link) {
                    $copy->supervisorLinks()->create(['person_id' => $link->person_id, 'weekdays' => $link->weekdays]);
                }
                $createdRows++;
            }

            if (! $copyGroupDistribution) return;

            $targetRows = CourseScheduleRow::query()->where('distribution_version_id', $version->id)
                ->with(['person', 'supervisorLinks.person'])->get()->keyBy(fn (CourseScheduleRow $row) => $rowSignature($row));
            $plan = [];
            $plannedStudentBlocks = [];
            $plannedSupervisorDays = [];
            foreach ($sourceCells as $cell) {
                $sourceRow = $sourceRows->firstWhere('id', $cell->course_schedule_row_id);
                $targetRow = $sourceRow ? $targetRows->get($rowSignature($sourceRow)) : null;
                $targetBlock = $targetBlocksByRange->get($cell->rotationBlock->from_week.':'.$cell->rotationBlock->to_week);
                $targetSubgroup = $subgroupMap[(int) $cell->student_subgroup_id] ?? null;
                if (! $targetRow || ! $targetBlock || ! $targetSubgroup) {
                    throw ValidationException::withMessages(['source_version_id' => ['تعذر مطابقة أحد صفوف أو أسابيع التوزيع؛ لم يُحفظ أي تغيير.']]);
                }
                if ($this->blockExcludesGroup($version, $targetBlock, $targetGroup->name)) {
                    throw ValidationException::withMessages(['target_student_group_id' => ['المجموعة الهدف مستثناة من نشاط هذا الأسبوع؛ لم يتم نسخ الخلايا.']]);
                }

                $siteId = (int) ($cell->training_site_id ?: $targetRow->training_site_id);
                $existing = CourseScheduleCell::query()->where('distribution_version_id', $version->id)
                    ->where('rotation_block_id', $targetBlock->id)->where('student_subgroup_id', $targetSubgroup->id)->first();
                if ($existing) {
                    if ((int) $existing->course_schedule_row_id === (int) $targetRow->id) {
                        $skippedExistingCells++;
                        continue;
                    }
                    throw ValidationException::withMessages(['target_student_group_id' => ['إحدى المجموعات الفرعية موزعة مسبقًا على صف آخر في الفترة الهدف؛ لم يُحفظ أي تغيير.']]);
                }

                $rowSupervisors = $targetRow->supervisorLinks->isNotEmpty()
                    ? $targetRow->supervisorLinks
                    : collect($targetRow->person ? [(object) ['person' => $targetRow->person, 'weekdays' => null]] : []);
                foreach ($rowSupervisors as $link) {
                    $doctor = $link->person;
                    if (! $doctor || ! Person::active()->whereKey($doctor->id)->exists()
                        || ! $this->workSchedules->isLinkedToSite($doctor, $siteId)) {
                        throw ValidationException::withMessages(['source_version_id' => ['أحد المشرفين غير نشط أو غير مرتبط بمركز التدريب المحدد؛ لم يُحفظ أي تغيير.']]);
                    }
                    if ($targetRow->workplace_schedule) continue;
                    $workingDays = $this->workSchedules->workingDays($doctor, $siteId, $this->blockStartDate($version, $targetBlock), $this->blockEndDate($version, $targetBlock));
                    if (! array_intersect($workingDays, $link->weekdays ?: $workingDays)) {
                        throw ValidationException::withMessages(['target_student_group_id' => ['أيام دوام أحد المشرفين لا تتطابق مع الأسبوع في الفترة الهدف؛ لم تُنسخ الخلايا.']]);
                    }
                    $this->ensureNoCrossSiteScheduleConflict($doctor, $targetRow, $version, $targetBlock, $siteId, $link->weekdays);
                    foreach (array_intersect($workingDays, $link->weekdays ?: $workingDays) as $day) {
                        $scheduleKey = $doctor->id.':'.$targetBlock->id.':'.$day;
                        if (isset($plannedSupervisorDays[$scheduleKey]) && $plannedSupervisorDays[$scheduleKey] !== $siteId) {
                            throw ValidationException::withMessages(['target_student_group_id' => ['سيؤدي النسخ إلى توزيع المشرف في مركزين في يوم عمل واحد؛ لم يُحفظ أي تغيير.']]);
                        }
                        $plannedSupervisorDays[$scheduleKey] = $siteId;
                    }
                }

                if ($targetRow->workplace_schedule) $this->ensureFollowingWorkplaces($targetRow, $version, $targetBlock);
                $memberships = app(ClinicalPeriodGroupMembershipService::class)
                    ->membershipsForRotation($version->rotation, [$targetSubgroup->id]);
                $existingStudentAssignment = StudentClinicalAssignment::query()
                    ->where('distribution_version_id', $version->id)->where('rotation_block_id', $targetBlock->id)
                    ->whereIn('student_id', $memberships->pluck('student_id'))->first();
                if ($existingStudentAssignment) {
                    throw ValidationException::withMessages(['target_student_group_id' => ['توجد تكليفات محفوظة مسبقًا لأحد طلبة المجموعة الهدف في هذا الأسبوع؛ لم يُحفظ أي تغيير.']]);
                }
                foreach ($memberships as $membership) {
                    $studentBlock = $membership->student_id.':'.$targetBlock->id;
                    if (isset($plannedStudentBlocks[$studentBlock])) {
                        throw ValidationException::withMessages(['target_student_group_id' => ['يوجد طالب مسجل في أكثر من مجموعة فرعية للهدف في الأسبوع نفسه؛ راجع تسجيل المجموعات قبل النسخ.']]);
                    }
                    $plannedStudentBlocks[$studentBlock] = true;
                }

                $plan[] = compact('targetRow', 'targetBlock', 'targetSubgroup', 'siteId', 'memberships');
            }

            foreach ($plan as $item) {
                /** @var CourseScheduleRow $targetRow */
                $targetRow = $item['targetRow'];
                /** @var RotationBlock $targetBlock */
                $targetBlock = $item['targetBlock'];
                /** @var StudentSubgroup $targetSubgroup */
                $targetSubgroup = $item['targetSubgroup'];
                $siteId = $item['siteId'];
                $memberships = $item['memberships'];
                CourseScheduleCell::create([
                    'distribution_version_id' => $version->id,
                    'course_schedule_row_id' => $targetRow->id,
                    'rotation_block_id' => $targetBlock->id,
                    'student_subgroup_id' => $targetSubgroup->id,
                    'training_site_id' => $siteId,
                ]);
                $now = now();
                if ($memberships->isNotEmpty()) {
                    StudentClinicalAssignment::insert($memberships->map(fn ($membership) => [
                        'distribution_version_id' => $version->id,
                        'course_schedule_row_id' => $targetRow->id,
                        'student_id' => $membership->student_id,
                        'student_subgroup_id' => $targetSubgroup->id,
                        'rotation_block_id' => $targetBlock->id,
                        'training_site_id' => $siteId,
                        'department_id' => $targetRow->person?->department_id,
                        'supervisor_id' => $targetRow->person_id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                }
                $createdCells++;
            }
        });

        if ($createdRows > 0 || $createdCells > 0) {
            $this->recordCellChange($request, $version, 'course_schedule.period_rows_copied', [
                'source_version_id' => $source->id,
                'created_rows' => $createdRows,
                'skipped_existing_rows' => $skippedExistingRows,
                'copied_cells' => $createdCells,
                'skipped_existing_cells' => $skippedExistingCells,
            ]);
        }

        return ApiResponse::success([
            'created_rows' => $createdRows,
            'skipped_existing_rows' => $skippedExistingRows,
            'copied_cells' => $createdCells,
            'skipped_existing_cells' => $skippedExistingCells,
        ], 'تم نسخ التوزيع المطلوب.');
    }

    public function updateBlockActivity(Request $request, DistributionVersion $version, RotationBlock $block): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        abort_unless((int) $block->rotation_id === (int) $version->rotation_id, 404);

        $data = $request->validate([
            'activity_type' => ['required', 'in:clinical,lectures,break,exam'],
            'activity_label' => ['nullable', 'string', 'max:255'],
            'activity_scope' => ['required', 'in:all,main_groups'],
            'main_group_codes' => ['nullable', 'array'],
            'main_group_codes.*' => ['string', 'max:50'],
        ]);

        if ($data['activity_type'] === 'clinical') {
            $data['activity_label'] = null;
            $data['activity_scope'] = 'all';
            $data['main_group_codes'] = null;
        } else {
            $data['activity_label'] = trim($data['activity_label'] ?? '') ?: match ($data['activity_type']) {
                'lectures' => 'محاضرات',
                'break' => 'إجازة',
                'exam' => 'امتحانات',
            };
            $codes = collect($data['main_group_codes'] ?? [])->map(fn ($code) => trim($code))->filter()->unique()->values();
            if ($data['activity_scope'] === 'main_groups' && $codes->isEmpty()) {
                throw ValidationException::withMessages(['main_group_codes' => ['اختر مجموعة رئيسية واحدة على الأقل.']]);
            }
            $validCodes = \App\Models\StudentGroup::query()
                ->where('academic_year_id', $version->rotation->academic_year_id)
                ->where('academic_level', $version->rotation->academic_level)
                ->whereIn('name', $codes)->pluck('name');
            if ($data['activity_scope'] === 'main_groups' && $validCodes->count() !== $codes->count()) {
                throw ValidationException::withMessages(['main_group_codes' => ['إحدى المجموعات الرئيسية المحددة لا تتبع الدفعة الحالية.']]);
            }
            $data['main_group_codes'] = $data['activity_scope'] === 'all' ? null : $validCodes->values()->all();
        }

        DB::transaction(function () use ($block, $version, $data) {
            CourseScheduleBlockActivity::updateOrCreate([
                'distribution_version_id' => $version->id,
                'rotation_block_id' => $block->id,
            ], $data);
            if ($data['activity_type'] === 'clinical') {
                return;
            }

            $cells = CourseScheduleCell::query()
                ->where('distribution_version_id', $version->id)
                ->where('rotation_block_id', $block->id)
                ->when($data['activity_scope'] === 'main_groups', fn ($query) => $query->whereHas(
                    'studentSubgroup.group',
                    fn ($group) => $group->whereIn('name', $data['main_group_codes'])
                ));
            $cellIds = (clone $cells)->pluck('id');
            StudentClinicalAssignment::query()
                ->where('distribution_version_id', $version->id)
                ->where('rotation_block_id', $block->id)
                ->when($data['activity_scope'] === 'main_groups', fn ($query) => $query->whereHas(
                    'studentSubgroup.group',
                    fn ($group) => $group->whereIn('name', $data['main_group_codes'])
                ))->delete();
            CourseScheduleCell::whereIn('id', $cellIds)->delete();
        });

        $this->recordCellChange($request, $version, 'course_schedule.block_activity_updated', [
            'rotation_block_id' => $block->id,
        ] + $data);

        return ApiResponse::success(null, 'تم تحديث نوع الأسبوع ونطاقه.');
    }

    public function storeBreak(Request $request, DistributionVersion $version): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        $data = $this->validateBreak($request, $version);

        $break = DB::transaction(function () use ($request, $version, $data) {
            $break = $version->breaks()->create($data);
            $this->recordCellChange($request, $version, 'course_schedule.break_created', ['break_id' => $break->id] + $data);
            return $break;
        });

        return ApiResponse::success($break, 'تمت إضافة العطلة وتحديث تواريخ الأسابيع اللاحقة.', [], 201);
    }

    public function updateBreak(Request $request, DistributionVersion $version, DistributionVersionBreak $break): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        abort_unless((int) $break->distribution_version_id === (int) $version->id, 404);
        $data = $this->validateBreak($request, $version, $break);

        DB::transaction(function () use ($request, $version, $break, $data) {
            $break->update($data);
            $this->recordCellChange($request, $version, 'course_schedule.break_updated', ['break_id' => $break->id] + $data);
        });

        return ApiResponse::success($break->fresh(), 'تم تحديث العطلة وتواريخ الأسابيع اللاحقة.');
    }

    public function destroyBreak(Request $request, DistributionVersion $version, DistributionVersionBreak $break): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        abort_unless((int) $break->distribution_version_id === (int) $version->id, 404);
        $breakId = $break->id;

        DB::transaction(function () use ($request, $version, $break, $breakId) {
            $break->delete();
            $this->recordCellChange($request, $version, 'course_schedule.break_deleted', ['break_id' => $breakId]);
        });

        return ApiResponse::success(null, 'تم حذف العطلة وإعادة احتساب تواريخ الأسابيع.');
    }

    public function storeScheduleRow(Request $request, DistributionVersion $version): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        [$data, $supervisors] = $this->validateScheduleRow($request);
        $data['distribution_version_id'] = $version->id;
        $data['sort_order'] = (int) CourseScheduleRow::where('distribution_version_id', $version->id)->max('sort_order') + 1;
        $row = DB::transaction(function () use ($data, $supervisors) {
            $row = CourseScheduleRow::create($data);
            $this->syncRowSupervisors($row, $supervisors);

            return $row;
        });
        $this->recordCellChange($request, $version, 'course_schedule.row_created', ['row_id' => $row->id] + $data);

        return ApiResponse::success($row->load(['person', 'trainingSite', 'supervisorLinks.person']), 'تمت إضافة صف الجدول.', [], 201);
    }

    public function updateScheduleRow(Request $request, DistributionVersion $version, CourseScheduleRow $row): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        abort_unless((int) $row->distribution_version_id === (int) $version->id, 404);
        [$data, $supervisors] = $this->validateScheduleRow($request, $row);

        DB::transaction(function () use ($row, $data, $supervisors, $version) {
            $lockedVersion = DistributionVersion::whereKey($version->id)->lockForUpdate()->firstOrFail();
            $this->ensureEditableVersion($lockedVersion);
            $row = CourseScheduleRow::whereKey($row->id)->lockForUpdate()->firstOrFail();
            $oldSiteId = (int) $row->training_site_id;
            $newSiteId = (int) $data['training_site_id'];
            $cells = CourseScheduleCell::where('course_schedule_row_id', $row->id)->with('rotationBlock')->lockForUpdate()->get();
            $sitesByBlock = $cells->groupBy('rotation_block_id')->map(function ($items) use ($oldSiteId, $newSiteId, $data) {
                $siteId = $items->first()->training_site_id;
                return ! empty($data['workplace_schedule']) || ! $siteId || (int) $siteId === $oldSiteId ? $newSiteId : (int) $siteId;
            });
            $assignments = StudentClinicalAssignment::where('course_schedule_row_id', $row->id)->lockForUpdate()->get();
            foreach ($assignments as $assignment) {
                $changesPlacement = (int) $assignment->training_site_id !== ($sitesByBlock[$assignment->rotation_block_id] ?? $newSiteId)
                    || (int) $assignment->supervisor_id !== (int) $data['person_id'];
                $changesWorkplaces = ($row->workplace_schedule ?? null) != ($data['workplace_schedule'] ?? null);
                if (($changesPlacement || $changesWorkplaces) && $this->assignmentHasRecordedScore($assignment)) {
                    throw ValidationException::withMessages(['training_site_id' => ['لا يمكن تغيير مستشفى أو مشرف تكليف له تقييمات محفوظة. راجع التقييمات أولاً؛ لم يتغير الجدول.']]);
                }
            }
            foreach ($cells->groupBy('rotation_block_id') as $blockCells) {
                if (! empty($data['workplace_schedule'])) {
                    $candidate = clone $row;
                    $candidate->fill($data)->unsetRelation('person');
                    $this->ensureFollowingWorkplaces($candidate, $version, $blockCells->first()->rotationBlock);
                    continue;
                }
                foreach ($blockCells->map(fn ($cell) => ! $cell->training_site_id || (int) $cell->training_site_id === $oldSiteId ? $newSiteId : (int) $cell->training_site_id)->unique() as $siteId) {
                    $block = $blockCells->first()->rotationBlock;
                    foreach ($supervisors as $supervisor) {
                        $doctor = Person::findOrFail($supervisor['person_id']);
                        $days = $this->workSchedules->workingDays($doctor, $siteId, $this->blockStartDate($version, $block), $this->blockEndDate($version, $block));
                        if (! $this->workSchedules->isLinkedToSite($doctor, $siteId) || ! array_intersect($days, $supervisor['weekdays'])) {
                            throw ValidationException::withMessages(['training_site_id' => ['لا يمكن تغيير الصف لأن أحد الأسابيع الموزعة لا يوافق مستشفى المشرف وأيام عمله. عدّل الخلايا أو أيام الدوام أولاً.']]);
                        }
                        $this->ensureNoCrossSiteScheduleConflict($doctor, $row, $version, $block, $siteId, $supervisor['weekdays']);
                    }
                }
            }
            if (! empty($data['workplace_schedule'])) {
                CourseScheduleCell::where('course_schedule_row_id', $row->id)->update(['training_site_id' => $newSiteId]);
            } elseif ($oldSiteId !== $newSiteId) {
                CourseScheduleCell::where('course_schedule_row_id', $row->id)
                    ->where(fn ($query) => $query->whereNull('training_site_id')->orWhere('training_site_id', $oldSiteId))
                    ->update(['training_site_id' => $newSiteId]);
            }
            $row->update($data);
            $this->syncRowSupervisors($row, $supervisors);
            // Route-bound rows may already have cached relations. Reload them
            // after changing person/site so propagated assignments always use
            // the supervisor that was selected in this request.
            $row->unsetRelation('person')->unsetRelation('trainingSite')->refresh();
            $assignments->each(function ($assignment) use ($row, $sitesByBlock) {
                $assignment->update([
                    'supervisor_id' => $row->person_id,
                    'training_site_id' => $sitesByBlock[$assignment->rotation_block_id] ?? $row->training_site_id,
                    'department_id' => $row->person?->department_id,
                ]);
            });
        });
        $this->recordCellChange($request, $version, 'course_schedule.row_updated', ['row_id' => $row->id] + $data);

        return ApiResponse::success($row->fresh()->load(['person', 'trainingSite', 'supervisorLinks.person']), 'تم تعديل صف الجدول.');
    }

    public function destroyScheduleRow(Request $request, DistributionVersion $version, CourseScheduleRow $row): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $this->ensureEditableVersion($version);
        abort_unless((int) $row->distribution_version_id === (int) $version->id, 404);

        DB::transaction(function () use ($row) {
            StudentClinicalAssignment::where('course_schedule_row_id', $row->id)->delete();
            $row->delete();
        });
        $this->recordCellChange($request, $version, 'course_schedule.row_deleted', ['row_id' => $row->id]);

        return ApiResponse::success(null, 'تم حذف صف الجدول وما يحتويه من توزيعات.');
    }

    public function reviseSchedule(Request $request, DistributionVersion $version): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        if (! in_array($version->status, ['published', 'withdrawn'], true)) {
            throw ValidationException::withMessages(['version' => ['يمكن إنشاء نسخة تعديل من جدول منشور أو ملغى النشر فقط.']]);
        }

        $existing = DistributionVersion::query()
            ->where('source_version_id', $version->id)
            ->whereIn('status', ['draft', 'suggested', 'manual'])
            ->latest('id')->first();
        if ($existing) {
            return ApiResponse::success($existing, 'توجد نسخة تعديل مفتوحة مسبقاً.');
        }

        $revision = DB::transaction(function () use ($request, $version) {
            $revision = DistributionVersion::create([
                'rotation_id' => $version->rotation_id,
                'source_version_id' => $version->id,
                'name' => trim(($version->name ?: 'جدول سريري').' — نسخة تعديل'),
                'status' => 'manual',
                'is_current' => false,
            ]);

            $rowMap = [];
            foreach (CourseScheduleRow::where('distribution_version_id', $version->id)->orderBy('id')->get() as $row) {
                $copy = $row->replicate();
                $copy->distribution_version_id = $revision->id;
                $copy->save();
                $rowMap[$row->id] = $copy->id;
                foreach ($row->supervisorLinks()->get() as $link) {
                    $copy->supervisorLinks()->create([
                        'person_id' => $link->person_id,
                        'weekdays' => $link->weekdays,
                    ]);
                }
            }

            foreach (StudentClinicalAssignment::where('distribution_version_id', $version->id)->orderBy('id')->get() as $assignment) {
                $copy = $assignment->replicate();
                $copy->distribution_version_id = $revision->id;
                $copy->course_schedule_row_id = $assignment->course_schedule_row_id
                    ? ($rowMap[$assignment->course_schedule_row_id] ?? null)
                    : null;
                $copy->save();
            }

            foreach (CourseScheduleCell::where('distribution_version_id', $version->id)->orderBy('id')->get() as $cell) {
                $copy = $cell->replicate();
                $copy->distribution_version_id = $revision->id;
                $copy->course_schedule_row_id = $rowMap[$cell->course_schedule_row_id];
                $copy->save();
            }

            foreach (CourseScheduleBlockActivity::where('distribution_version_id', $version->id)->get() as $activity) {
                $copy = $activity->replicate();
                $copy->distribution_version_id = $revision->id;
                $copy->save();
            }

            foreach ($version->breaks()->get() as $break) {
                $copy = $break->replicate();
                $copy->distribution_version_id = $revision->id;
                $copy->save();
            }

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'version.revision_created',
                'entity_type' => DistributionVersion::class,
                'entity_id' => $revision->id,
                'distribution_version_id' => $revision->id,
                'changes' => ['source_version_id' => $version->id],
                'is_override' => false,
            ]);

            return $revision;
        });

        return ApiResponse::success($revision, 'تم إنشاء نسخة قابلة للتعديل مع إبقاء الجدول المنشور فعالاً.');
    }

    public function unpublishSchedule(Request $request, DistributionVersion $version): JsonResponse
    {
        $this->ensureVersionInUserScope($version);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);

        DB::transaction(function () use ($request, $version, $data) {
            $versions = DistributionVersion::query()
                ->where('rotation_id', $version->rotation_id)
                ->where('status', 'published')
                ->where('is_current', true)
                ->lockForUpdate()
                ->get();

            if (! $versions->contains('id', $version->id)) {
                throw ValidationException::withMessages(['version' => ['هذا الجدول ليس النسخة المنشورة الحالية.']]);
            }

            // Withdraw every current-published row for this rotation. Older data may
            // contain more than one current flag, and leaving one behind makes the
            // schedule appear published even after a successful unpublish request.
            foreach ($versions as $publishedVersion) {
                $hasAssessments = ClinicalAssessment::query()->whereNotNull('score')
                    ->whereHas('clinicalAssignment', fn ($query) => $query
                        ->where('distribution_version_id', $publishedVersion->id))->exists();
                $hasMini = DB::table('clinical_mini_osce_scores')
                    ->where('distribution_version_id', $publishedVersion->id)->exists();
                if ($hasAssessments || $hasMini) {
                    throw ValidationException::withMessages(['version' => [
                        'لا يمكن إلغاء نشر توزيع له تقييمات سريرية أو ميني أوسكي محفوظة؛ سيؤدي ذلك إلى إخفاء العلامات. راجع العلامات أولاً.',
                    ]]);
                }
                $publishedVersion->update(['status' => 'withdrawn', 'is_current' => false]);
                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'version.unpublished',
                    'entity_type' => DistributionVersion::class,
                    'entity_id' => $publishedVersion->id,
                    'distribution_version_id' => $publishedVersion->id,
                    'changes' => ['status' => ['from' => 'published', 'to' => 'withdrawn']],
                    'is_override' => false,
                    'override_reason' => $data['reason'],
                ]);
            }
        });

        return ApiResponse::success($version->fresh(), 'تم إلغاء نشر الجدول وإخفاؤه عن الطلبة والمشرفين.');
    }

    public function destroySchedule(Request $request, Rotation $rotation): JsonResponse
    {
        $this->ensureAcademicLevelInUserScope($rotation->academic_level);
        $this->authorizeRotationCourseAccess($rotation);
        app(\App\Services\ClinicalStudentFeedback::class)->assertRotationDeletable($rotation->id);
        if ($rotation->distributionVersions()->where('status', 'published')->where('is_current', true)->exists()) {
            throw ValidationException::withMessages(['rotation' => ['يجب إلغاء نشر الجدول قبل حذفه.']]);
        }

        if (ClinicalAssessment::query()->whereHas('clinicalAssignment.rotationBlock', fn ($query) => $query
            ->where('rotation_id', $rotation->id))->exists()
            || DB::table('clinical_mini_osce_scores')->join('rotation_blocks', 'rotation_blocks.id', '=', 'clinical_mini_osce_scores.rotation_block_id')
                ->where('rotation_blocks.rotation_id', $rotation->id)->exists()) {
            throw ValidationException::withMessages(['rotation' => [
                'لا يمكن حذف جدول له تقييمات سريرية أو ميني أوسكي محفوظة، حتى لو أُلغي نشره.',
            ]]);
        }

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'course_schedule.deleted',
            'entity_type' => Rotation::class,
            'entity_id' => $rotation->id,
            'changes' => ['name' => $rotation->name, 'course_id' => $rotation->course_id],
            'is_override' => false,
            'override_reason' => $data['reason'] ?? null,
        ]);
        $rotation->delete();

        return ApiResponse::success(null, 'تم حذف الجدول ومسوداته وتوزيعاته التابعة.');
    }

    public function storeDoctor(Request $request): JsonResponse
    {
        // Account creation and hospital reassignment affect every department.
        abort_if(app(\App\Services\DepartmentHeadCourseScope::class)->departmentIds() !== null, 403);
        $data = $request->validate([
            'full_name_ar' => ['required', 'string', 'max:255'],
            'full_name_en' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email', 'unique:people,email'],
            'password' => ['required', 'string', Password::min(12)->mixedCase()->numbers()->symbols()],
            'primary_site_id' => ['required', 'integer', 'exists:training_sites,id'],
            'specialty' => ['nullable', 'string', 'max:255'],
            'staff_code' => ['nullable', 'string', 'max:20', 'unique:people,staff_code'],
            'academic_degree' => ['nullable', 'string', 'max:255'],
            'license_number' => ['nullable', 'string', 'max:50'],
            'contract_type' => ['nullable', 'in:full_time,part_time,visiting,honorary'],
            'contract_start' => ['nullable', 'date'],
            'contract_end' => ['nullable', 'date', 'after_or_equal:contract_start'],
        ]);

        $person = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['full_name_ar'],
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'is_active' => true,
            ]);
            $role = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
            $user->roles()->attach($role->id);
            $person = Person::create([
                'full_name_ar' => $data['full_name_ar'],
                'full_name_en' => $data['full_name_en'] ?? null,
                'email' => strtolower($data['email']),
                'primary_site_id' => $data['primary_site_id'],
                'specialty' => $data['specialty'] ?? null,
                'staff_code' => $data['staff_code'] ?? null,
                'academic_degree' => $data['academic_degree'] ?? null,
                'license_number' => $data['license_number'] ?? null,
                'contract_type' => $data['contract_type'] ?? null,
                'contract_start' => $data['contract_start'] ?? null,
                'contract_end' => $data['contract_end'] ?? null,
                'is_active' => true,
                'user_id' => $user->id,
            ]);
            $person->trainingSites()->attach($data['primary_site_id'], ['is_primary' => true]);

            return $person;
        });

        return ApiResponse::success($person->load('primarySite'), 'تم إنشاء الطبيب وحساب المشرف السريري.', [], 201);
    }

    public function assignDoctorHospital(Request $request, User $user): JsonResponse
    {
        abort_if(app(\App\Services\DepartmentHeadCourseScope::class)->departmentIds() !== null, 403);
        $data = $request->validate([
            'primary_site_id' => ['nullable', 'integer', 'exists:training_sites,id'],
        ]);

        if (! $user->hasRole('CLINICAL_SUPERVISOR')) {
            throw ValidationException::withMessages([
                'user_id' => ['الحساب المحدد لا يحمل دور مشرف سريري.'],
            ]);
        }

        if (isset($data['primary_site_id']) && ! TrainingSite::query()->active()->whereKey($data['primary_site_id'])->exists()) {
            throw ValidationException::withMessages([
                'primary_site_id' => ['المستشفى المحدد غير فعال.'],
            ]);
        }

        $person = DB::transaction(function () use ($user, $data) {
            $person = Person::query()->where('user_id', $user->id)->first()
                ?? Person::query()->whereNull('user_id')->whereRaw('LOWER(email) = ?', [strtolower($user->email)])->first()
                ?? new Person();

            $person->fill([
                'full_name_ar' => $person->full_name_ar ?: $user->name,
                'email' => strtolower($user->email),
                'user_id' => $user->id,
                'primary_site_id' => $data['primary_site_id'] ?? null,
                'is_active' => $user->is_active,
            ])->save();

            if ($person->primary_site_id) {
                DB::table('person_training_site')->where('person_id', $person->id)->update(['is_primary' => false]);
                $person->trainingSites()->syncWithoutDetaching([
                    $person->primary_site_id => ['is_primary' => true],
                ]);
            } else {
                $person->trainingSites()->detach();
                $person->availabilities()->delete();
            }

            return $person;
        });

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'clinical_supervisor.hospital_assigned',
            'entity_type' => User::class,
            'entity_id' => $user->id,
            'changes' => ['primary_site_id' => $person->primary_site_id],
            'is_override' => false,
        ]);

        return ApiResponse::success(null, $person->primary_site_id ? 'تم ربط الطبيب بالمستشفى.' : 'تم إلغاء ربط الطبيب بالمستشفى.');
    }

    private function subgroups(int $academicYearId, string $academicLevel)
    {
        return app(\App\Services\DepartmentHeadCourseScope::class)->subgroups(StudentSubgroup::query())->with('group:id,name')
            ->withCount(['assignments as students_count' => fn ($query) => app(\App\Services\DepartmentHeadCourseScope::class)->rosters($query)->current()->where('academic_year_id', $academicYearId)])
            ->where('is_active', true)
            ->whereHas('group', fn ($query) => $query->where('academic_year_id', $academicYearId)->where('academic_level', $academicLevel))
            ->get(['id', 'student_group_id', 'name', 'capacity'])->sortBy(fn ($group) => ($group->group?->name ?? '').$group->name)->values();
    }

    private function validateScheduleRow(Request $request, ?CourseScheduleRow $row = null): array
    {
        $data = $request->validate([
            'row_type' => ['required', 'in:doctor,vacancy'],
            'person_id' => ['nullable', 'integer', 'exists:people,id'],
            'supervisors' => ['nullable', 'array', 'min:1'],
            'supervisors.*.person_id' => ['required', 'integer', 'distinct', 'exists:people,id'],
            'supervisors.*.weekdays' => ['required', 'array', 'min:1'],
            'supervisors.*.weekdays.*' => ['required', 'string', 'distinct', 'in:'.implode(',', SupervisorWorkScheduleService::DAYS)],
            'training_site_id' => ['required', 'integer', 'exists:training_sites,id'],
            'follow_supervisor_workplaces' => ['sometimes', 'boolean'],
            'label' => ['nullable', 'string', 'max:100', 'required_if:row_type,vacancy'],
        ]);

        if (! TrainingSite::query()->active()->whereKey($data['training_site_id'])->exists()) {
            throw ValidationException::withMessages(['training_site_id' => ['المستشفى المحدد غير فعال.']]);
        }

        $supervisors = [];
        if ($data['row_type'] === 'doctor') {
            $version = $row?->version ?? $request->route('version');
            $version?->loadMissing('rotation', 'breaks');
            $origin = $version?->rotation?->start_date;
            $rangeStart = $origin ? Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($origin, 1, $version->breaks)) : null;
            $rangeEnd = $origin
                ? Carbon::parse($this->dateCalculator->calculateClinicalBlockEndDate($origin, max(1, (int) $version->rotation->duration_weeks), $version->breaks))
                : null;

            $requested = collect($data['supervisors'] ?? []);
            if ($requested->isEmpty() && ! empty($data['person_id'])) {
                $doctor = Person::active()->findOrFail($data['person_id']);
                $requested = collect([[
                    'person_id' => $doctor->id,
                    'weekdays' => $this->workSchedules->workingDays($doctor, (int) $data['training_site_id'], $rangeStart, $rangeEnd),
                ]]);
            }
            if ($requested->isEmpty()) {
                throw ValidationException::withMessages(['supervisors' => ['اختر مشرفاً سريرياً واحداً على الأقل وحدد أيام دوامه.']]);
            }

            $follow = $request->boolean('follow_supervisor_workplaces', (bool) $row?->workplace_schedule);
            if ($follow && $requested->count() !== 1) {
                throw ValidationException::withMessages(['follow_supervisor_workplaces' => ['تتبع أماكن الدوام متاح لصف مشرف واحد.']]);
            }
            $data['workplace_schedule'] = $follow
                ? app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->snapshot(Person::findOrFail($requested->first()['person_id']), $version)
                : null;

            $claimedDays = [];
            foreach ($requested as $index => $item) {
                $doctor = Person::active()->findOrFail($item['person_id']);
                if (! $this->workSchedules->isLinkedToSite($doctor, (int) $data['training_site_id'])) {
                    throw ValidationException::withMessages(["supervisors.{$index}.person_id" => ['المشرف لا يتبع المستشفى المحدد.']]);
                }
                $availableDays = $this->workSchedules->workingDays($doctor, (int) $data['training_site_id'], $rangeStart, $rangeEnd);
                if ($follow) $availableDays = collect($data['workplace_schedule']['locations'])->flatMap(fn ($location) => $location['days'])->unique()->values()->all();
                $selectedDays = $follow ? $availableDays : collect($item['weekdays'] ?? [])->unique()->values()->all();
                if (! $selectedDays || array_diff($selectedDays, $availableDays)) {
                    throw ValidationException::withMessages(["supervisors.{$index}.weekdays" => ['اختر فقط أيام الدوام الفعلية لهذا المشرف في المستشفى المحدد.']]);
                }
                if (array_intersect($selectedDays, $claimedDays)) {
                    throw ValidationException::withMessages(["supervisors.{$index}.weekdays" => ['لا يمكن إسناد اليوم نفسه لأكثر من مشرف داخل الصف الواحد.']]);
                }
                $claimedDays = array_values(array_unique([...$claimedDays, ...$selectedDays]));

                $duplicate = CourseScheduleRow::query()
                    ->where('distribution_version_id', $row?->distribution_version_id ?? $request->route('version')->id)
                    ->when(! $follow, fn ($query) => $query->where(fn ($site) => $site->where('training_site_id', $data['training_site_id'])->orWhereNotNull('workplace_schedule')))
                    ->when($row, fn ($query) => $query->whereKeyNot($row->id))
                    ->where(fn ($query) => $query->where('person_id', $doctor->id)
                        ->orWhereHas('supervisorLinks', fn ($links) => $links->where('person_id', $doctor->id)))
                    ->exists();
                if ($duplicate) {
                    $siteName = TrainingSite::whereKey($data['training_site_id'])->value('name_ar');
                    throw ValidationException::withMessages([
                        "supervisors.{$index}.person_id" => ["المشرف {$doctor->full_name_ar} مضاف مسبقاً في صف تابع لمستشفى {$siteName}. عدّل الصف الموجود بدل إضافته مرة أخرى."],
                    ]);
                }
                $supervisors[] = ['person_id' => $doctor->id, 'weekdays' => $selectedDays];
            }

            $data['person_id'] = $supervisors[0]['person_id'];
            $data['label'] = null;
        } else {
            $data['person_id'] = null;
            $data['workplace_schedule'] = null;
            $data['label'] = trim($data['label'] ?? '') ?: 'شاغر';
        }

        unset($data['supervisors']);
        unset($data['follow_supervisor_workplaces']);

        return [$data, $supervisors];
    }

    private function syncRowSupervisors(CourseScheduleRow $row, array $supervisors): void
    {
        $row->supervisorLinks()->delete();
        foreach ($supervisors as $supervisor) {
            $row->supervisorLinks()->create($supervisor);
        }
    }

    private function clinicalPeriods(bool $includeAcademicYear = false): \Illuminate\Support\Collection
    {
        return ClinicalPeriod::query()
            ->with(array_values(array_filter([
                'levelDates',
                $includeAcademicYear ? 'academicYear:id,code' : null,
            ])))
            ->orderBy('academic_year_id')->orderBy('sequence')
            ->get()
            ->map(fn (ClinicalPeriod $period) => [
                'id' => $period->id,
                'academic_year_id' => $period->academic_year_id,
                'academic_year' => $includeAcademicYear ? $period->academicYear?->only(['id', 'code']) : null,
                'code' => $period->code,
                'name_ar' => $period->name_ar,
                'name_en' => $period->name_en,
                'sequence' => $period->sequence,
                'start_date' => $period->start_date?->toDateString(),
                'end_date' => $period->end_date?->toDateString(),
                'weeks_count' => $period->weeks_count,
                'status' => $period->status,
                'level_dates' => $period->levelDates->map(fn ($dates) => [
                    'academic_level' => $dates->academic_level,
                    'start_date' => $dates->start_date?->toDateString(),
                    'end_date' => $dates->end_date?->toDateString(),
                    'weeks_count' => $dates->weeks_count,
                ])->sortBy(fn ($dates) => array_search($dates['academic_level'], ['fourth', 'fifth', 'sixth'], true))->values(),
            ]);
    }

    private function ensureEditableVersion(DistributionVersion $version): void
    {
        if (in_array($version->status, ['published', 'withdrawn'], true)) {
            throw ValidationException::withMessages(['version' => ['أنشئ نسخة تعديل قبل تغيير جدول منشور أو ملغى النشر.']]);
        }
    }

    private function assignmentHasRecordedScore(StudentClinicalAssignment $assignment): bool
    {
        return ClinicalAssessment::where('student_clinical_assignment_id', $assignment->id)->exists()
            || DB::table('clinical_mini_osce_scores')
                ->where('distribution_version_id', $assignment->distribution_version_id)
                ->where('student_id', $assignment->student_id)
                ->where('rotation_block_id', $assignment->rotation_block_id)
                ->where('entered_by_person_id', $assignment->supervisor_id)->exists();
    }

    private function blockExcludesGroup(DistributionVersion $version, RotationBlock $block, string $mainGroupCode): bool
    {
        $activity = CourseScheduleBlockActivity::query()
            ->where('distribution_version_id', $version->id)
            ->where('rotation_block_id', $block->id)
            ->first();
        if (! $activity || $activity->activity_type === 'clinical') {
            return false;
        }

        return $activity->activity_scope === 'all'
            || in_array($mainGroupCode, $activity->main_group_codes ?? [], true);
    }

    private function ensureVersionInUserScope(DistributionVersion $version): void
    {
        $version->loadMissing('rotation');
        abort_unless($version->rotation, 404);
        $this->ensureAcademicLevelInUserScope($version->rotation->academic_level);
        $this->authorizeRotationCourseAccess($version->rotation);
    }

    private function ensureAcademicLevelInUserScope(string $academicLevel): void
    {
        $levelScope = $this->getEffectiveAcademicLevelScope();
        abort_if($levelScope !== null && ! in_array($academicLevel, $levelScope, true), 404);
    }

    private function syncStudentAssignmentsForCell(DistributionVersion $version, CourseScheduleRow $row, RotationBlock $block, StudentSubgroup $subgroup, int $siteId): void
    {
        StudentClinicalAssignment::query()
            ->where('distribution_version_id', $version->id)
            ->where('rotation_block_id', $block->id)
            ->where('student_subgroup_id', $subgroup->id)
            ->delete();

        $memberships = app(ClinicalPeriodGroupMembershipService::class)
            ->membershipsForRotation($version->rotation, [$subgroup->id]);
        if ($memberships->isEmpty()) return;

        $doctor = $row->person;
        $now = now();
        StudentClinicalAssignment::insert($memberships->map(fn ($membership) => [
            'distribution_version_id' => $version->id,
            'course_schedule_row_id' => $row->id,
            'student_id' => $membership->student_id,
            'student_subgroup_id' => $subgroup->id,
            'rotation_block_id' => $block->id,
            'training_site_id' => $siteId,
            'department_id' => $doctor?->department_id,
            'supervisor_id' => $doctor?->id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
    }

    private function doctorDirectory()
    {
        $activeSiteIds = TrainingSite::query()->active()->pluck('id');

        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('code', 'CLINICAL_SUPERVISOR'))
            ->with(['person.trainingSites:id', 'person.availabilities'])
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'is_active'])
            ->map(function (User $user) use ($activeSiteIds) {
                $person = $user->person;
                $siteId = $person?->primary_site_id;
                $siteIds = collect($person ? $this->workSchedules->linkedSiteIds($person) : [])
                    ->filter(fn ($id) => $activeSiteIds->contains($id))->values();

                return [
                    'id' => $person?->id,
                    'user_id' => $user->id,
                    'full_name_ar' => $person?->full_name_ar ?: $user->name,
                    'full_name_en' => $person?->full_name_en,
                    'email' => $user->email,
                    'specialty' => $person?->specialty,
                    'primary_site_id' => $siteId && $activeSiteIds->contains($siteId) ? $siteId : null,
                    'training_site_ids' => $siteIds->values(),
                    'work_schedules' => $person ? $this->workSchedules->schedules($person) : [],
                ];
            });
    }

    private function hospitals($directory)
    {
        return TrainingSite::query()->active()->orderBy('name_ar')
            ->get(['id', 'site_code', 'name_ar', 'name_en', 'site_type', 'city'])
            ->map(function (TrainingSite $site) use ($directory) {
                $site->setAttribute('supervisors', $directory
                    ->filter(fn ($doctor) => collect($doctor['training_site_ids'])->contains($site->id))
                    ->filter(fn ($doctor) => $doctor['id'] !== null)
                    ->values());

                return $site;
            });
    }

    private function recordCellChange(Request $request, DistributionVersion $version, string $action, array $data): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => DistributionVersion::class,
            'entity_id' => $version->id,
            'distribution_version_id' => $version->id,
            'changes' => $data,
            'is_override' => false,
        ]);
        $this->approvalService->invalidateApproval($version, $request->user());
    }

    private function blockStartDate(DistributionVersion $version, RotationBlock $block): Carbon
    {
        $version->loadMissing('breaks');
        return Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($version->rotation->start_date, (int) $block->from_week, $version->breaks));
    }

    private function blockEndDate(DistributionVersion $version, RotationBlock $block): Carbon
    {
        $version->loadMissing('breaks');
        return Carbon::parse($this->dateCalculator->calculateClinicalBlockEndDate($version->rotation->start_date, (int) $block->to_week, $version->breaks));
    }

    private function validateBreak(Request $request, DistributionVersion $version, ?DistributionVersionBreak $current = null): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);
        $version->loadMissing('rotation.academicYear', 'rotation.clinicalPeriod.levelDates', 'breaks');
        $rotation = $version->rotation;
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->endOfDay();

        if ($start->lte(Carbon::parse($rotation->start_date))) {
            throw ValidationException::withMessages(['start_date' => ['يجب أن تبدأ العطلة بعد بداية الأسبوع السريري الأول.']]);
        }
        if ($version->breaks->contains(fn ($break) => (int) $break->id !== (int) $current?->id
            && $start->lte($break->end_date->copy()->endOfDay()) && $end->gte($break->start_date->copy()->startOfDay()))) {
            throw ValidationException::withMessages(['start_date' => ['تتداخل هذه المدة مع عطلة مضافة مسبقاً. عدّل العطلة القائمة بدلاً من ذلك.']]);
        }

        $candidateBreaks = $version->breaks->reject(fn ($break) => (int) $break->id === (int) $current?->id)
            ->map(fn ($break) => ['start_date' => $break->start_date->toDateString(), 'end_date' => $break->end_date->toDateString()])
            ->push(['start_date' => $data['start_date'], 'end_date' => $data['end_date']]);
        $existingBreaks = $candidateBreaks->slice(0, -1);
        $currentScheduleEnd = Carbon::parse($this->dateCalculator->calculateClinicalBlockEndDate(
            $rotation->start_date,
            (int) $rotation->duration_weeks,
            $existingBreaks,
        ));
        if ($start->gt($currentScheduleEnd->endOfDay())) {
            throw ValidationException::withMessages(['start_date' => ['يجب أن تقع العطلة داخل مدة الجدول السريري الحالية.']]);
        }

        $effectiveEnd = Carbon::parse($this->dateCalculator->calculateClinicalBlockEndDate(
            $rotation->start_date,
            (int) $rotation->duration_weeks,
            $candidateBreaks,
        ));
        $allowedEnd = Carbon::parse($rotation->academicYear->end_date)->endOfDay();
        if ($rotation->schedule_scope === 'period' && $rotation->clinicalPeriod) {
            $levelDates = $rotation->clinicalPeriod->datesForLevel($rotation->academic_level);
            if ($levelDates) $allowedEnd = $levelDates->end_date->copy()->endOfDay();
        }
        if ($end->gt($allowedEnd) || $effectiveEnd->gt($allowedEnd)) {
            throw ValidationException::withMessages(['end_date' => ['ستجعل هذه العطلة نهاية الجدول تتجاوز نهاية الفترة المحددة. وسّع تاريخ نهاية الفترة من التقويم الأكاديمي أولاً.']]);
        }

        return [
            'label' => trim($data['label']) ?: 'عطلة',
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
        ];
    }

    private function ensureFollowingWorkplaces(CourseScheduleRow $row, DistributionVersion $version, RotationBlock $block): void
    {
        $locations = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->locations($row, $block, $version);
        if (! $locations) throw ValidationException::withMessages(['course_schedule_row_id' => ['لا يوجد دوام للمشرف ضمن الأسبوع المحدد في أماكن العمل المحفوظة لهذا الصف.']]);
        foreach ($locations as $location) $this->ensureNoCrossSiteScheduleConflict($row->person, $row, $version, $block, $location['training_site_id'], $location['days']);
    }

    private function ensureNoCrossSiteScheduleConflict(Person $doctor, CourseScheduleRow $row, DistributionVersion $version, RotationBlock $block, int $siteId, ?array $configuredDays = null): void
    {
        $workplaces = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class);
        $currentDates = $workplaces->rowSiteDates($row, $doctor, $version, $block, $siteId, $configuredDays);

        $cells = CourseScheduleCell::query()
            ->where(fn ($query) => $query->where('course_schedule_row_id', '!=', $row->id)->orWhere('rotation_block_id', '!=', $block->id))
            ->whereHas('courseScheduleRow', fn ($query) => $query->where('person_id', $doctor->id)
                ->orWhereHas('supervisorLinks', fn ($links) => $links->where('person_id', $doctor->id)))
            ->whereHas('distributionVersion', fn ($query) => $query->where('id', $version->id)
                ->orWhere(fn ($other) => $other->where('rotation_id','!=',$version->rotation_id)->whereNot('status','withdrawn')
                    ->where(fn ($live) => $live->whereNot('status','published')->orWhere('is_current',true))))
            ->with(['courseScheduleRow', 'courseScheduleRow.supervisorLinks', 'rotationBlock', 'distributionVersion.rotation', 'distributionVersion.breaks'])
            ->get();

        foreach ($cells as $cell) {
            $otherVersion = $cell->distributionVersion;
            $otherBlock = $cell->rotationBlock;
            if (! $otherVersion?->rotation || ! $otherBlock) continue;
            $otherLink = $cell->courseScheduleRow?->supervisorLinks?->firstWhere('person_id', $doctor->id);
            $otherSites = $cell->courseScheduleRow->workplace_schedule['site_ids'] ?? [(int) ($cell->training_site_id ?: $cell->courseScheduleRow->training_site_id)];
            foreach ($otherSites as $otherSiteId) {
                if ($otherSiteId === $siteId) continue;
                $otherDates = $workplaces->rowSiteDates($cell->courseScheduleRow,$doctor,$otherVersion,$otherBlock,$otherSiteId,$otherLink?->weekdays);
                if (array_intersect($currentDates, $otherDates)) {
                    throw ValidationException::withMessages(['course_schedule_row_id' => ['المشرف موزع في مستشفى آخر خلال يوم عمل متداخل في نفس المدة. عدّل أيام دوامه أو التوزيع الآخر أولاً.']]);
                }
            }
        }
    }
}
