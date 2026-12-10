<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AttendanceRecord;
use App\Models\ClinicalQrAttendanceSession;
use App\Models\ClinicalSession;
use App\Models\ClinicalFieldAttendanceObservation;
use App\Models\ClinicalUniversityAttendanceRecord;
use App\Models\ClinicalUniversityLecture;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroupAssignment;
use App\Models\StudentSubgroup;
use App\Services\ClinicalAttendance\PeriodAttendanceRegister;
use App\Services\DepartmentHeadCourseScope;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Services\Distribution\ClinicalWorkplaceSchedule;
use App\Traits\ScopesByDepartmentAndLevel;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AttendanceRecordController extends Controller
{
    use ScopesByDepartmentAndLevel;

    public function __construct(private ClinicalScheduleDateCalculator $dateCalculator) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'clinical_session_id' => ['nullable', 'integer', 'exists:clinical_sessions,id'],
            'clinical_period_id' => ['nullable', 'integer', 'exists:clinical_periods,id'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'training_site_id' => ['nullable', 'integer', 'exists:training_sites,id'],
            'status' => ['nullable', Rule::in(AttendanceRecord::STATUSES)],
            'date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'page_payload' => ['nullable', 'boolean'],
        ]);

        $query = AttendanceRecord::with(['student', 'session.trainingSite', 'session.rotationBlock.rotation.course', 'session.rotationBlock.rotation.clinicalPeriod', 'recorder:id,name,email']);
        app(DepartmentHeadCourseScope::class)->throughRotation($query, 'session.rotationBlock.rotation');

        $user = $request->user();
        $roles = $user?->roles()->pluck('code') ?? collect();
        $isSupervisorOnly = $this->isSupervisorOnly($roles);
        if ($isSupervisorOnly) {
            $personId = $user?->person?->id;
            $studentIds = StudentClinicalAssignment::query()
                ->where('supervisor_id', $personId ?: 0)
                ->whereHas('distributionVersion', fn ($distribution) => $distribution->where('status', 'published')->where('is_current', true))
                ->pluck('student_id');
            $query->whereIn('student_id', $studentIds);
        }

        $allowedStudentIds = $this->applyStudentAccessScope(Student::query())
            ->select('students.id');
        $query->whereIn('student_id', $allowedStudentIds);

        $userDeptId = $this->getClinicalOperationsDepartmentId();
        if ($userDeptId) {
            $query->whereHas('session.rotationBlock', function ($q) use ($userDeptId) {
                $q->where('department_id', $userDeptId);
            });
        }

        $records = $query
            ->when($request->filled('clinical_session_id'), fn ($q) => $q->where('clinical_session_id', $request->integer('clinical_session_id')))
            ->when($request->filled('student_id'), fn ($q) => $q->where('student_id', $request->integer('student_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('date'), fn ($q) => $q->whereHas('session', fn ($session) => $session->whereDate('session_date', $request->string('date'))))
            ->when($request->filled('clinical_period_id'), fn ($q) => $q->whereHas('session.rotationBlock.rotation', fn ($rotation) => $rotation->where('clinical_period_id', $request->integer('clinical_period_id'))))
            ->when($request->filled('academic_year_id'), fn ($q) => $q->whereHas('session.rotationBlock.rotation', fn ($rotation) => $rotation->where('academic_year_id', $request->integer('academic_year_id'))))
            ->when($request->filled('course_id'), fn ($q) => $q->whereHas('session.rotationBlock.rotation', fn ($rotation) => $rotation->where('course_id', $request->integer('course_id'))))
            ->when($request->filled('training_site_id'), fn ($q) => $q->whereHas('session', fn ($session) => $session->where('training_site_id', $request->integer('training_site_id'))))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = trim((string) $request->string('search'));
                $q->whereHas('student', fn ($student) => $student
                    ->where('university_number', 'like', "%{$search}%")
                    ->orWhere('full_name_ar', 'like', "%{$search}%")
                    ->orWhere('full_name_en', 'like', "%{$search}%"));
            });

        $summary = (clone $records)
            ->reorder()->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')->pluck('total', 'status');
        $records = $records
            ->orderByDesc(ClinicalSession::select('session_date')->whereColumn('clinical_sessions.id', 'attendance_records.clinical_session_id'))
            ->orderByDesc('attendance_records.id')
            ->paginate($request->integer('per_page', 25));

        $pagination = [
            'current_page' => $records->currentPage(),
            'last_page' => $records->lastPage(),
            'per_page' => $records->perPage(),
            'total' => $records->total(),
        ];

        if ($request->boolean('page_payload')) {
            return ApiResponse::success([
                'items' => $records->items(),
                'pagination' => $pagination,
                'summary' => collect(AttendanceRecord::STATUSES)->mapWithKeys(fn (string $status) => [$status => (int) ($summary[$status] ?? 0)]),
            ]);
        }

        return ApiResponse::success($records->items(), null, $pagination);
    }

    public function studentHistory(Request $request, Student $student): JsonResponse
    {
        abort_unless($this->applyStudentAccessScope(Student::query())->whereKey($student->id)->exists(), 404);

        $user = $request->user();
        $roles = $user?->roles()->pluck('code') ?? collect();
        $departmentId = $this->getClinicalOperationsDepartmentId();
        $assignments = app(DepartmentHeadCourseScope::class)->assignments(StudentClinicalAssignment::query())
            ->where('student_id', $student->id)
            ->whereHas('distributionVersion', fn ($version) => $version->where('status', 'published'))
            ->whereHas('rotationBlock.rotation.course')
            ->with([
                'studentSubgroup.group:id,name,academic_year_id,academic_level',
                'rotationBlock:id,rotation_id,from_week,to_week',
                'rotationBlock.rotation:id,academic_year_id,course_id,clinical_period_id,name,start_date',
                'rotationBlock.rotation.course:id,code,name_ar,name_en',
                'rotationBlock.rotation.academicYear:id,code',
                'rotationBlock.rotation.clinicalPeriod:id,name_ar,name_en,sequence',
                'trainingSite:id,name_ar,name_en',
                'distributionVersion.breaks',
            ]);
        if ($departmentId) {
            $assignments->where('department_id', $departmentId);
        }
        if ($this->isSupervisorOnly($roles)) {
            $assignments->where('supervisor_id', $user?->person?->id ?: 0);
        }
        $assignments = $assignments->get();
        $rotationIds = $assignments->pluck('rotationBlock.rotation_id')->filter()->unique()->values();
        $subgroupIds = $assignments->pluck('student_subgroup_id')->filter()->unique()->values();
        $groupIds = $assignments->pluck('studentSubgroup.group.id')->filter()->unique()->values();

        $clinicalQuery = app(DepartmentHeadCourseScope::class)->throughRotation(
            AttendanceRecord::query(), 'session.rotationBlock.rotation'
        )->where('student_id', $student->id)
            ->whereHas('session.rotationBlock', fn ($block) => $block->whereIn('rotation_id', $rotationIds))
            ->whereIn('student_id', $this->applyStudentAccessScope(Student::query())->select('students.id'))
            ->with(['session:id,rotation_block_id,training_site_id,session_date,title', 'session.trainingSite:id,name_ar,name_en',
                'session.rotationBlock.rotation:id,course_id,clinical_period_id,academic_year_id',
                'session.rotationBlock.rotation.course:id,code,name_ar,name_en',
                'session.rotationBlock.rotation.clinicalPeriod:id,name_ar,name_en,sequence',
                'session.rotationBlock.rotation.academicYear:id,code']);
        if ($departmentId) {
            $clinicalQuery->whereHas('session.rotationBlock', fn ($block) => $block->where('department_id', $departmentId));
        }
        $clinical = $clinicalQuery->orderByDesc(ClinicalSession::select('session_date')->whereColumn('clinical_sessions.id', 'attendance_records.clinical_session_id'))
            ->get()->map(fn (AttendanceRecord $record) => [
                'id' => 'clinical-'.$record->id, 'source' => 'clinical', 'date' => $record->session?->session_date?->toDateString(),
                'status' => $record->status, 'title' => $record->session?->title, 'course' => $record->session?->rotationBlock?->rotation?->course,
                'clinical_period' => $record->session?->rotationBlock?->rotation?->clinicalPeriod,
                'academic_year' => $record->session?->rotationBlock?->rotation?->academicYear,
                'location' => $record->session?->trainingSite, 'note' => $record->excuse_note,
                'check_in_at' => $record->check_in_at?->toIso8601String(), 'check_out_at' => $record->check_out_at?->toIso8601String(),
            ]);

        $university = $groupIds->isEmpty() || $rotationIds->isEmpty() ? collect() : ClinicalUniversityAttendanceRecord::query()
            ->where('student_id', $student->id)->whereNotNull('status')
            ->whereHas('session', fn ($session) => $session->approved())
            ->whereHas('session.lecture', fn ($lecture) => $lecture->whereIn('student_group_id', $groupIds))
            ->with(['session:id,clinical_university_lecture_id,session_date', 'session.lecture:id,student_group_id,title,starts_at',
                'session.lecture.group:id,academic_year_id,academic_level', 'session.lecture.supervisor:id,full_name_ar,full_name_en'])
            ->get()->map(function (ClinicalUniversityAttendanceRecord $record) use ($assignments) {
                $lecture = $record->session?->lecture;
                $date = $record->session?->session_date?->toDateString();
                $matching = $assignments->filter(function (StudentClinicalAssignment $assignment) use ($lecture, $date) {
                    $rotation = $assignment->rotationBlock?->rotation;
                    $block = $assignment->rotationBlock;
                    if (! $rotation || ! $block || ! $lecture || ! $date
                        || (int) $assignment->studentSubgroup?->student_group_id !== (int) $lecture->student_group_id
                        || (int) $rotation->academic_year_id !== (int) $lecture->group?->academic_year_id) return false;
                    $breaks = $assignment->distributionVersion?->breaks ?? [];
                    if ($this->dateCalculator->isBreakDate($date, $breaks)) return false;
                    $start = $this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks);
                    $end = $this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks);
                    return $date >= $start && $date <= $end;
                })->values();
                $matchingRotationIds = $matching->pluck('rotationBlock.rotation_id')->unique();
                $rotation = $matchingRotationIds->count() === 1 ? $matching->first()?->rotationBlock?->rotation : null;
                return [
                    'id' => 'university-'.$record->id, 'source' => 'university', 'date' => $date,
                    'status' => $record->status, 'title' => $lecture?->title, 'starts_at' => $lecture?->starts_at,
                    'course' => $rotation?->course, 'clinical_period' => $rotation?->clinicalPeriod,
                    'academic_year' => $rotation?->academicYear, 'location' => ['name_ar' => 'الجامعة', 'name_en' => 'University'],
                    'note' => $record->excuse_note,
                ];
            });

        $field = $subgroupIds->isEmpty() || $rotationIds->isEmpty() ? collect() : ClinicalFieldAttendanceObservation::query()
            ->where('student_id', $student->id)->whereIn('student_subgroup_id', $subgroupIds)->whereIn('rotation_id', $rotationIds)
            ->whereHas('form', fn ($form) => $form->whereNotNull('submitted_at')->whereColumn('clinical_field_forms.revision', 'clinical_field_attendance_observations.revision'))
            ->with(['trainingSite:id,name_ar,name_en', 'form:id,reference_number,type', 'rotation.course:id,code,name_ar,name_en'])
            ->orderByDesc('visit_date')->get()->map(fn (ClinicalFieldAttendanceObservation $observation) => [
                'id' => 'field-'.$observation->id, 'source' => 'field', 'date' => $observation->visit_date?->toDateString(),
                'status' => $observation->status, 'title' => null, 'course' => $observation->rotation?->course,
                'location' => $observation->trainingSite, 'reference' => $observation->source_reference ?: $observation->form?->reference_number,
            ]);

        $items = $clinical->concat($university)->concat($field)->sortByDesc('date')->values();
        $summary = collect(['clinical', 'university', 'field'])->mapWithKeys(fn (string $source) => [
            $source => collect(AttendanceRecord::STATUSES)->mapWithKeys(fn (string $status) => [
                $status => $items->where('source', $source)->where('status', $status)->count(),
            ]),
        ]);

        return ApiResponse::success(['items' => $items, 'summary' => $summary, 'total' => $items->count()]);
    }

    public function options(Request $request): JsonResponse
    {
        $allowedStudentIds = $this->applyStudentAccessScope(Student::query())->select('students.id');
        $query = app(DepartmentHeadCourseScope::class)->throughRotation(ClinicalSession::query(), 'rotationBlock.rotation')
            ->with([
                'trainingSite:id,name_ar,name_en',
                'rotationBlock.rotation:id,academic_year_id,course_id,clinical_period_id,academic_level',
                'rotationBlock.rotation.academicYear:id,code,is_current',
                'rotationBlock.rotation.course:id,code,name_ar,name_en',
                'rotationBlock.rotation.clinicalPeriod:id,code,name_ar,name_en,sequence',
            ])
            ->whereHas('attendanceRecords', fn ($records) => $records->whereIn('student_id', $allowedStudentIds));

        $departmentId = $this->getClinicalOperationsDepartmentId();
        if ($departmentId) {
            $query->whereHas('rotationBlock', fn ($block) => $block->where('department_id', $departmentId));
        }
        $levelScope = $this->getEffectiveAcademicLevelScope();
        if ($levelScope !== null) {
            empty($levelScope)
                ? $query->whereRaw('1 = 0')
                : $query->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation->whereIn('academic_level', $levelScope));
        }

        $sessions = $query->orderByDesc('session_date')->limit(250)->get();
        $rotations = $sessions->pluck('rotationBlock.rotation')->filter();

        return ApiResponse::success([
            'academic_years' => $rotations->pluck('academicYear')->filter()->unique('id')->sortByDesc('code')->values(),
            'courses' => $rotations->pluck('course')->filter()->unique('id')->sortBy('code')->values(),
            'clinical_periods' => $rotations->pluck('clinicalPeriod')->filter()->unique('id')->sortBy('sequence')->values(),
            'training_sites' => $sessions->pluck('trainingSite')->filter()->unique('id')->sortBy('name_ar')->values(),
            'sessions' => $sessions->map(fn (ClinicalSession $session) => [
                'id' => $session->id,
                'session_date' => $session->session_date?->toDateString(),
                'title' => $session->title,
                'clinical_period_id' => $session->rotationBlock?->rotation?->clinical_period_id,
            ])->values(),
        ]);
    }

    public function groups(Request $request): JsonResponse
    {
        $assignments = $this->scopedCurrentAssignments()
            ->with([
                'student:id,batch_year',
                'studentSubgroup.group',
                'rotationBlock.rotation.course:id,code,name_ar,name_en',
                'rotationBlock.rotation.academicYear:id,code,is_current',
                'rotationBlock.rotation.clinicalPeriod:id,code,name_ar,name_en,sequence',
                'trainingSite:id,name_ar,name_en',
                'supervisor:id,full_name_ar,full_name_en',
            ])->get();

        $groups = $assignments->groupBy(fn (StudentClinicalAssignment $assignment) => $this->assignmentGroupKey($assignment))
            ->map(function ($items) {
                /** @var StudentClinicalAssignment $first */
                $first = $items->first();
                $rotation = $first->rotationBlock?->rotation;

                return [
                    'assignment_id' => $first->id,
                    'student_group_id' => $first->studentSubgroup?->student_group_id,
                    'student_subgroup_id' => $first->student_subgroup_id,
                    'rotation_id' => $rotation?->id,
                    'academic_year' => $rotation?->academicYear,
                    'academic_level' => $first->studentSubgroup?->group?->academic_level,
                    'course' => $rotation?->course,
                    'clinical_period' => $rotation?->clinicalPeriod,
                    'block' => [
                        'code' => $first->rotationBlock?->block_code,
                        'from_week' => $first->rotationBlock?->from_week,
                        'to_week' => $first->rotationBlock?->to_week,
                    ],
                    'group_name' => $first->studentSubgroup?->group?->name,
                    'subgroup_name' => $first->studentSubgroup?->name,
                    'batch_year' => $items->pluck('student.batch_year')->unique()->count() === 1 ? $first->student?->batch_year : null,
                    'training_site' => $first->trainingSite,
                    'supervisor' => $first->supervisor,
                    'student_count' => $items->pluck('student_id')->unique()->count(),
                ];
            })->sortBy(fn (array $group) => implode('|', [
                $group['academic_year']?->code ?? '',
                $group['course']?->code ?? '',
                $group['subgroup_name'] ?? '',
            ]))->values();

        return ApiResponse::success($groups);
    }

    public function reviewGroup(Request $request): JsonResponse
    {
        return ApiResponse::success($this->reviewData($request));
    }

    public function periods(Request $request): JsonResponse
    {
        $request->validate([
            'student_group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'student_subgroup_id' => ['nullable', 'integer', 'exists:student_subgroups,id'],
        ]);
        $assignments = $this->periodAssignments($request->integer('student_group_id'), $request->integer('student_subgroup_id') ?: null);
        abort_if($assignments->isEmpty(), 404);

        return ApiResponse::success(app(PeriodAttendanceRegister::class)->periods($assignments));
    }

    public function periodRegister(Request $request): JsonResponse
    {
        $request->validate(['student_group_id' => ['required', 'integer', 'exists:student_groups,id'], 'period_key' => ['required', 'string', 'max:80'],
            'student_subgroup_id' => ['nullable', 'integer', 'exists:student_subgroups,id']]);
        $assignments = $this->periodAssignments($request->integer('student_group_id'), $request->integer('student_subgroup_id') ?: null);
        abort_if($assignments->isEmpty(), 404);
        $service = app(PeriodAttendanceRegister::class);
        $period = $service->periods($assignments)->firstWhere('key', $request->input('period_key'));
        abort_unless($period, 422, __('attendance_register.period_unavailable'));
        $assignments = $assignments->filter(fn ($assignment) => in_array((int) $assignment->rotationBlock?->rotation_id, $period['rotation_ids'], true))->values();

        $reference = $assignments->firstWhere('id', $period['reference_assignment_id']);
        $rangeStart = $this->dateCalculator->calculateClinicalBlockStartDate($period['start_date'], 1, $reference?->distributionVersion?->breaks ?? []);
        // Keep actual records made before the Saturday boundary correction,
        // including a former final Saturday. They are history, not new duty.
        $rangeEnd = max($period['end_date'], $this->dateCalculator->calculateBlockEndDate($period['start_date'], $period['weeks_count'], $reference?->distributionVersion?->breaks ?? []));
        return ApiResponse::success($service->build($assignments, json_decode(json_encode($this->reviewData($request, $period['rotation_ids'], false, [$rangeStart, $rangeEnd])), true), $period, $request->integer('student_subgroup_id') ?: null));
    }

    private function periodAssignments(int $groupId, ?int $subgroupId = null)
    {
        return $this->scopedCurrentAssignments()->whereHas('studentSubgroup', fn ($q) => $q->where('student_group_id', $groupId)->when($subgroupId, fn ($subgroups) => $subgroups->whereKey($subgroupId)))
            ->with(['studentSubgroup.group', 'rotationBlock.rotation.clinicalPeriod.levelDates', 'rotationBlock.rotation.academicYear', 'distributionVersion.breaks'])->get();
    }

    private function reviewData(Request $request, ?array $rotationIds = null, bool $includeUniversity = true, ?array $dateRange = null): array
    {
        $recordDateRange = $dateRange ? [Carbon::parse($dateRange[0])->startOfDay(), Carbon::parse($dateRange[1])->endOfDay()] : null;
        $data = $request->validate([
            'student_group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'student_subgroup_id' => ['nullable', 'integer', 'exists:student_subgroups,id'],
        ]);
        $groupId = (int) $data['student_group_id'];
        $subgroupId = isset($data['student_subgroup_id']) ? (int) $data['student_subgroup_id'] : null;
        $assignments = $this->scopedCurrentAssignments()
            ->whereHas('studentSubgroup', fn ($query) => $query->where('student_group_id', $groupId)->when($subgroupId, fn ($subgroups) => $subgroups->whereKey($subgroupId)))
            ->when($rotationIds !== null, fn ($q) => $q->whereHas('rotationBlock', fn ($block) => $block->whereIn('rotation_id', $rotationIds)))
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,photo_url,batch_year',
                'studentSubgroup.group',
                'rotationBlock.rotation.course:id,code,name_ar,name_en',
                'rotationBlock.rotation.clinicalPeriod:id,code,name_ar,name_en',
                'rotationBlock.rotation.academicYear:id,code',
                'trainingSite:id,name_ar,name_en',
                'supervisor.availabilities',
            ])->get();
        abort_if($assignments->isEmpty(), 404);
        $assignments = app(ClinicalWorkplaceSchedule::class)->expand($assignments);

        $subgroups = app(DepartmentHeadCourseScope::class)
            ->subgroups(StudentSubgroup::query())->where('student_group_id', $groupId)->when($subgroupId, fn ($query) => $query->whereKey($subgroupId))->get();
        $visibleStudentIds = $this->applyStudentAccessScope(Student::query())->select('students.id');
        $memberships = StudentGroupAssignment::query()->current()
            ->where('student_group_id', $groupId)
            ->when($subgroupId, fn ($query) => $query->where('student_subgroup_id', $subgroupId))
            ->whereIn('student_id', $visibleStudentIds)
            ->with('student:id,university_number,full_name_ar,full_name_en,photo_url,batch_year')->get()
            ->groupBy('student_subgroup_id');

        $records = AttendanceRecord::query()
            ->whereIn('student_id', $assignments->pluck('student_id')->unique())
            ->whereHas('session', fn ($query) => $query->whereIn('rotation_block_id', $assignments->pluck('rotation_block_id')->unique())->when($recordDateRange, fn ($q) => $q->whereBetween('session_date', $recordDateRange)))
            ->withCount('absenceNotes')
            ->with(['session:id,rotation_block_id,training_site_id,session_date', 'recorder:id,name'])->get()
            ->groupBy(fn (AttendanceRecord $row) => implode('|', [
                $row->student_id, $row->session?->rotation_block_id,
                $row->session?->training_site_id ?: 0, $row->session?->session_date?->toDateString(),
            ]));
        $qrSessions = ClinicalQrAttendanceSession::query()
            ->whereIn('student_clinical_assignment_id', $assignments->pluck('id'))
            ->when($recordDateRange, fn ($q) => $q->whereBetween('session_date', $recordDateRange))
            ->orderBy('id')->get()
            ->keyBy(fn (ClinicalQrAttendanceSession $session) => implode('|', [
                $session->rotation_block_id, $session->training_site_id ?: 0,
                $session->supervisor_id ?: 0, $session->session_date?->toDateString(),
            ]));

        $universityLectures = $includeUniversity ? ClinicalUniversityLecture::query()->where('student_group_id', $groupId)
            ->with('supervisor:id,full_name_ar,full_name_en')->get() : collect();
        $universityRecords = $includeUniversity ? ClinicalUniversityAttendanceRecord::query()
            ->whereIn('student_id', $assignments->pluck('student_id')->unique())
            ->whereHas('session.lecture', fn ($query) => $query->where('student_group_id', $groupId))
            ->withCount('absenceNotes')
            ->with(['session:id,clinical_university_lecture_id,session_date,qr_state,approved_at', 'recorder:id,name'])
            ->get()->keyBy(fn (ClinicalUniversityAttendanceRecord $record) => implode('|', [
                $record->student_id, $record->session?->clinical_university_lecture_id,
                $record->session?->session_date?->toDateString(),
            ])) : collect();
        $universityMemberships = $includeUniversity ? StudentGroupAssignment::query()->where('student_group_id', $groupId)
            ->whereIn('student_id', $assignments->pluck('student_id')->unique())->get()->groupBy('student_id') : collect();

        $recordsByPlacement = $records->flatten(1)->groupBy(fn ($record) => implode('|', [$record->student_id, $record->session?->rotation_block_id, $record->session?->training_site_id ?: 0]));
        $scheduledPlans = [];
        $scheduleFor = function ($assignment, $start, $end) use (&$scheduledPlans) {
            $key = json_encode([$assignment->rotation_block_id, $assignment->training_site_id, $assignment->supervisor_id, $assignment->course_schedule_row_id, $assignment->getAttribute('placement_dates'), $start->toDateString(), $end->toDateString()]);

            return $scheduledPlans[$key] ??= $this->scheduledDates($assignment, $start, $end);
        };
        $rows = $subgroups->map(function (StudentSubgroup $subgroup) use ($assignments, $memberships, $records, $recordsByPlacement, $scheduleFor, $qrSessions, $universityLectures, $universityRecords, $universityMemberships, $dateRange) {
            $subgroupAssignments = $assignments->where('student_subgroup_id', $subgroup->id);
            $students = $subgroupAssignments->pluck('student')->merge(
                ($memberships->get($subgroup->id) ?? collect())->pluck('student')
            )->filter()->unique('id')->sortBy('full_name_ar')->values();
            $rotations = $subgroupAssignments->groupBy(fn (StudentClinicalAssignment $row) => $row->rotationBlock?->rotation_id)
                ->filter(fn ($items, $rotationId) => (bool) $rotationId)
                ->map(function ($rotationAssignments) use ($students, $records, $recordsByPlacement, $scheduleFor, $qrSessions, $universityLectures, $universityRecords, $universityMemberships, $assignments, $dateRange) {
                    $rotation = $rotationAssignments->first()?->rotationBlock?->rotation;
                    if (! $rotation?->start_date) {
                        return null;
                    }
                    $referenceAssignment = $rotationAssignments->first();
                    $referenceAssignment?->loadMissing('distributionVersion.breaks');
                    $breaks = $referenceAssignment?->distributionVersion?->breaks ?? [];
                    $weekNumbers = $rotationAssignments->pluck('rotationBlock')->filter()
                        ->flatMap(fn ($block) => $block->from_week && $block->to_week
                            ? range((int) $block->from_week, (int) $block->to_week) : [])
                        ->unique()->sort()->filter(fn ($number) => ! $dateRange || ($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, $number, $breaks) <= $dateRange[1] && $this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, $number, $breaks) >= $dateRange[0]))->values();
                    $weeks = $weekNumbers->map(function ($number) use ($rotation, $breaks, $rotationAssignments, $students, $records, $recordsByPlacement, $scheduleFor, $qrSessions, $universityLectures, $universityRecords, $universityMemberships, $assignments) {
                        $start = Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, $number, $breaks))->startOfDay();
                        $end = $start->copy()->addDays(6)->endOfDay();
                        $recordStart = min($start->toDateString(), $this->dateCalculator->calculateBlockStartDate($rotation->start_date, $number, $breaks));
                        $recordEnd = max($end->toDateString(), $this->dateCalculator->calculateBlockEndDate($rotation->start_date, $number, $breaks));

                        return [
                            'number' => $number,
                            'start_date' => $start->toDateString(),
                            'end_date' => $end->toDateString(),
                            'students' => $students->map(function (Student $student) use ($rotation, $rotationAssignments, $number, $start, $end, $recordStart, $recordEnd, $records, $recordsByPlacement, $scheduleFor, $qrSessions, $universityLectures, $universityRecords, $universityMemberships, $assignments) {
                                $studentAssignments = $rotationAssignments->where('student_id', $student->id)
                                    ->filter(fn (StudentClinicalAssignment $assignment) => $assignment->rotationBlock
                                        && (int) $assignment->rotationBlock->from_week <= $number
                                        && (int) $assignment->rotationBlock->to_week >= $number);
                                $hospitalDays = $studentAssignments->flatMap(function (StudentClinicalAssignment $assignment) use ($start, $end, $recordStart, $recordEnd, $records, $recordsByPlacement, $scheduleFor, $qrSessions) {
                                    $scheduled = $scheduleFor($assignment, $start, $end);
                                    $matchingRecords = $recordsByPlacement->get(implode('|', [$assignment->student_id, $assignment->rotation_block_id, $assignment->training_site_id ?: 0]), collect())
                                        ->filter(fn (AttendanceRecord $record) => $record->session?->session_date?->toDateString() >= $recordStart && $record->session?->session_date?->toDateString() <= $recordEnd);
                                    $dates = collect($scheduled)->merge($matchingRecords->map(fn ($record) => $record->session->session_date->toDateString()))->unique();

                                    return $dates->map(function (string $date) use ($assignment, $scheduled, $start, $end, $records, $qrSessions) {
                                        $key = implode('|', [$assignment->student_id, $assignment->rotation_block_id, $assignment->training_site_id ?: 0, $date]);
                                        $record = $records->get($key)?->sortByDesc('id')->first();
                                        $qrKey = implode('|', [$assignment->rotation_block_id, $assignment->training_site_id ?: 0, $assignment->supervisor_id ?: 0, $date]);
                                        $qr = $qrSessions->get($qrKey);

                                        return [
                                            'date' => $date, 'rotation_block_id' => $assignment->rotation_block_id,
                                            'record_id' => $record?->id, 'record_type' => 'clinical', 'absence_notes_count' => (int) ($record?->absence_notes_count ?? 0),
                                            'scheduled' => in_array($date, $scheduled, true),
                                            'outside_current_schedule' => $date < $start->toDateString() || $date > $end->toDateString(),
                                            'status' => $record?->status, 'check_in_at' => $record?->check_in_at,
                                            'check_out_at' => $record?->check_out_at, 'recording_source' => $record?->recording_source,
                                            'is_incomplete' => (bool) $record?->is_incomplete, 'note' => $record?->excuse_note,
                                            'recorded_by' => $record?->recorder?->name,
                                            'qr_session' => $qr ? [
                                                'state' => $qr->state,
                                                'check_in_opened_at' => $qr->check_in_opened_at,
                                                'check_in_closed_at' => $qr->check_in_closed_at,
                                                'check_out_opened_at' => $qr->check_out_opened_at,
                                                'finalized_at' => $qr->finalized_at,
                                            ] : null,
                                            'supervisor' => $assignment->supervisor ? [
                                                'id' => $assignment->supervisor->id,
                                                'full_name_ar' => $assignment->supervisor->full_name_ar,
                                                'full_name_en' => $assignment->supervisor->full_name_en,
                                            ] : null,
                                            'training_site' => $assignment->trainingSite,
                                        ];
                                    });
                                });
                                $universityDays = $studentAssignments->isEmpty() ? collect() : $universityLectures->flatMap(function (ClinicalUniversityLecture $lecture) use ($student, $rotation, $start, $end, $universityRecords, $universityMemberships, $assignments) {
                                    $planned = $lecture->is_active ? $lecture->scheduledDates() : [];
                                    $recorded = $universityRecords->filter(fn (ClinicalUniversityAttendanceRecord $record) => (int) $record->student_id === (int) $student->id
                                        && (int) $record->session?->clinical_university_lecture_id === (int) $lecture->id)
                                        ->map(fn (ClinicalUniversityAttendanceRecord $record) => $record->session->session_date->toDateString())->all();

                                    return collect([...$planned, ...$recorded])->unique()->filter(fn (string $date) => $date >= $start->toDateString() && $date <= $end->toDateString())
                                        ->map(function (string $date) use ($lecture, $student, $rotation, $universityRecords, $universityMemberships, $assignments) {
                                            if (! $this->isUniqueRotationForDate($assignments, $student->id, $rotation->id, $date)) {
                                                return null;
                                            }
                                            $key = implode('|', [$student->id, $lecture->id, $date]);
                                            $record = $universityRecords->get($key);
                                            $member = ($universityMemberships->get($student->id) ?? collect())->contains(fn (StudentGroupAssignment $assignment) => (! $assignment->valid_from || $assignment->valid_from->toDateString() <= $date)
                                                && (! $assignment->valid_until || $assignment->valid_until->toDateString() >= $date));
                                            if (! $member && ! $record) {
                                                return null;
                                            }
                                            $approved = $record?->session?->isApproved() ?? false;

                                            return [
                                                'date' => $date, 'rotation_block_id' => null, 'lecture_id' => $lecture->id,
                                                'record_id' => $record?->id, 'record_type' => 'university', 'absence_notes_count' => (int) ($record?->absence_notes_count ?? 0),
                                                'lecture_title' => $lecture->title, 'starts_at' => $lecture->starts_at,
                                                'scheduled' => $member && in_array($date, $lecture->scheduledDates(), true),
                                                'status' => $approved ? $record?->status : null, 'is_approved' => $approved,
                                                'pending_approval' => (bool) $record && ! $approved, 'check_in_at' => null, 'check_out_at' => null,
                                                'recording_source' => $record ? ($record->session?->qr_state ? 'university_qr' : 'university_manual') : null,
                                                'is_incomplete' => false, 'note' => $record?->excuse_note,
                                                'recorded_by' => $record?->recorder?->name,
                                                'qr_session' => null,
                                                'supervisor' => $lecture->supervisor ? [
                                                    'id' => $lecture->supervisor->id,
                                                    'full_name_ar' => $lecture->supervisor->full_name_ar,
                                                    'full_name_en' => $lecture->supervisor->full_name_en,
                                                ] : null,
                                                'training_site' => ['name_ar' => 'الجامعة', 'name_en' => 'University'],
                                            ];
                                        })->filter();
                                });
                                $days = $hospitalDays->concat($universityDays)
                                    ->unique(fn ($day) => isset($day['lecture_id']) ? 'university|'.$day['lecture_id'].'|'.$day['date']
                                        : implode('|', [$day['date'], $day['rotation_block_id'], $day['training_site']?->id ?: 0, $day['supervisor']['id'] ?? 0]))
                                    ->sortBy(fn ($day) => $day['date'].'|'.($day['starts_at'] ?? ''))->values();
                                $scheduleIssue = null;
                                if ($studentAssignments->isNotEmpty() && $days->isEmpty()) {
                                    $scheduleIssue = $studentAssignments->every(fn ($assignment) => ! $assignment->supervisor_id)
                                        ? 'supervisor_missing'
                                        : ($studentAssignments->every(fn ($assignment) => ! $assignment->training_site_id)
                                            ? 'site_missing' : 'no_matching_availability');
                                }

                                return ['student_id' => $student->id, 'assigned' => $studentAssignments->isNotEmpty(),
                                    'schedule_issue' => $scheduleIssue, 'days' => $days];
                            })->values(),
                        ];
                    })->values();

                    return ['id' => $rotation->id, 'course' => $rotation->course,
                        'clinical_period' => $rotation->clinicalPeriod, 'weeks' => $weeks];
                })->filter()->values();

            return ['id' => $subgroup->id, 'name' => $subgroup->name,
                'students' => $students, 'rotations' => $rotations];
        })->sortBy('name', SORT_NATURAL)->values();

        return ['student_group_id' => $groupId, 'subgroups' => $rows];
    }

    public function groupSummary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'assignment_id' => ['required', 'integer', 'exists:student_clinical_assignments,id'],
            'week' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        /** @var StudentClinicalAssignment $reference */
        $reference = $this->scopedCurrentAssignments()
            ->with([
                'student:id,batch_year',
                'studentSubgroup.group',
                'rotationBlock.rotation.course',
                'rotationBlock.rotation.academicYear',
                'rotationBlock.rotation.clinicalPeriod',
                'trainingSite',
                'supervisor.availabilities',
            ])->findOrFail($data['assignment_id']);

        $assignments = $this->sameAttendanceGroupAssignments($reference)
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,photo_url,batch_year',
                'rotationBlock.rotation',
                'trainingSite:id,name_ar,name_en',
                'supervisor.availabilities',
            ])
            ->get();
        $assignments = app(ClinicalWorkplaceSchedule::class)->expand($assignments);
        $students = $assignments->pluck('student')->filter()->unique('id')->values();
        $rotation = $reference->rotationBlock?->rotation;
        $reference->loadMissing('distributionVersion.breaks');
        $breaks = $reference->distributionVersion?->breaks ?? [];
        $availableWeeks = $assignments->pluck('rotationBlock')->filter()
            ->flatMap(fn ($block) => ($block->from_week && $block->to_week)
                ? range((int) $block->from_week, (int) $block->to_week)
                : [])
            ->unique()->sort()->values();
        $currentWeek = $rotation?->start_date ? $availableWeeks->filter(fn ($week) => Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $week, $breaks))->lte(today())
        )->last() : null;
        $defaultWeek = $currentWeek === null ? $availableWeeks->first() : $availableWeeks->sortBy(fn ($week) => abs($week - $currentWeek))->first();
        $selectedWeek = $request->filled('week') ? $request->integer('week') : $defaultWeek;
        abort_unless($selectedWeek && $availableWeeks->contains($selectedWeek), 422, 'The selected week is outside this group schedule.');

        $weekStart = Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, $selectedWeek, $breaks))->startOfDay();
        $weekEnd = $weekStart->copy()->addDays(6)->endOfDay();
        $weekAssignments = $assignments->filter(fn (StudentClinicalAssignment $assignment) => $assignment->rotationBlock
            && (int) $assignment->rotationBlock->from_week <= $selectedWeek
            && (int) $assignment->rotationBlock->to_week >= $selectedWeek);

        $schedule = $weekAssignments->groupBy(fn (StudentClinicalAssignment $assignment) => implode('|', [
            $assignment->rotation_block_id, $assignment->training_site_id ?: 0, $assignment->supervisor_id ?: 0,
        ]))->map(function ($items) use ($weekStart, $weekEnd) {
            /** @var StudentClinicalAssignment $first */
            $first = $items->first();
            $dates = $this->scheduledDates($first, $weekStart, $weekEnd);

            return [
                'rotation_block_id' => $first->rotation_block_id,
                'block_code' => $first->rotationBlock?->block_code,
                'training_site' => $first->trainingSite,
                'supervisor' => $first->supervisor,
                'scheduled_dates' => $dates,
                'student_count' => $items->pluck('student_id')->unique()->count(),
            ];
        })->values();

        $blockIds = $weekAssignments->pluck('rotation_block_id')->filter()->unique();
        $records = AttendanceRecord::query()
            ->with(['session:id,rotation_block_id,training_site_id,session_date', 'recorder:id,name'])
            ->whereIn('student_id', $students->pluck('id'))
            ->whereHas('session', fn ($session) => $session->whereIn('rotation_block_id', $blockIds)->whereBetween('session_date', [$weekStart, $weekEnd]))
            ->get();

        $qrSessions = ClinicalQrAttendanceSession::query()
            ->whereIn('rotation_block_id', $weekAssignments->pluck('rotation_block_id')->unique())
            ->whereHas('assignment', fn ($query) => $query
                ->where('distribution_version_id', $reference->distribution_version_id)
                ->where('student_subgroup_id', $reference->student_subgroup_id))
            ->whereBetween('session_date', [$weekStart, $weekEnd])
            ->latest('id')->get()->keyBy(fn (ClinicalQrAttendanceSession $session) => implode('|', [
                $session->rotation_block_id, $session->training_site_id, $session->supervisor_id ?: 0, $session->session_date->toDateString(),
            ]));
        $daily = $schedule->flatMap(function (array $item) use ($weekAssignments, $students, $records, $qrSessions) {
            $assignedIds = $weekAssignments->filter(fn (StudentClinicalAssignment $assignment) => (int) $assignment->rotation_block_id === (int) $item['rotation_block_id']
                && (int) $assignment->training_site_id === (int) $item['training_site']?->id
                && (int) $assignment->supervisor_id === (int) $item['supervisor']?->id
            )->pluck('student_id')->unique();

            return collect($item['scheduled_dates'])->map(function (string $date) use ($item, $assignedIds, $students, $records, $qrSessions) {
                $qr = $qrSessions->get(implode('|', [$item['rotation_block_id'], $item['training_site']?->id ?: 0, $item['supervisor']?->id ?: 0, $date]));
                $rows = $students->whereIn('id', $assignedIds)->map(function (Student $student) use ($item, $date, $records) {
                    $record = $records->first(fn (AttendanceRecord $row) => (int) $row->student_id === (int) $student->id
                        && (int) $row->session?->rotation_block_id === (int) $item['rotation_block_id']
                        && (int) $row->session?->training_site_id === (int) $item['training_site']?->id
                        && $row->session?->session_date?->toDateString() === $date
                    );

                    return [
                        'student' => $student,
                        'status' => $record?->status,
                        'check_in_at' => $record?->check_in_at,
                        'check_out_at' => $record?->check_out_at,
                        'recording_source' => $record?->recording_source,
                        'is_incomplete' => (bool) $record?->is_incomplete,
                        'note' => $record?->excuse_note,
                        'recorded_by' => $record?->recorder?->name,
                    ];
                })->values();

                return [
                    'date' => $date,
                    'rotation_block_id' => $item['rotation_block_id'],
                    'training_site' => $item['training_site'],
                    'supervisor' => $item['supervisor'],
                    'qr_session' => $qr ? [
                        'state' => $qr->state,
                        'check_in_opened_at' => $qr->check_in_opened_at,
                        'check_in_closed_at' => $qr->check_in_closed_at,
                        'check_out_opened_at' => $qr->check_out_opened_at,
                        'finalized_at' => $qr->finalized_at,
                    ] : null,
                    'recorded_count' => $rows->whereNotNull('status')->count(),
                    'students' => $rows,
                ];
            });
        })->sortByDesc('date')->values();

        $studentRows = $students->map(function (Student $student) use ($records, $weekAssignments, $weekStart, $weekEnd) {
            $studentAssignments = $weekAssignments->where('student_id', $student->id);
            $plan = $studentAssignments->flatMap(function (StudentClinicalAssignment $assignment) use ($weekStart, $weekEnd) {
                return collect($this->scheduledDates($assignment, $weekStart, $weekEnd))->map(fn ($date) => implode('|', [
                    $assignment->rotation_block_id, $assignment->training_site_id ?: 0, $date,
                ]));
            })->unique()->values();
            $weekRecords = $records->where('student_id', $student->id)->filter(function (AttendanceRecord $record) use ($plan) {
                if (! $record->session?->session_date) {
                    return false;
                }
                $key = implode('|', [$record->session->rotation_block_id, $record->session->training_site_id ?: 0, $record->session->session_date->toDateString()]);

                return $plan->contains($key);
            });
            $elapsedRequired = $plan->filter(fn ($key) => Carbon::parse(substr(strrchr($key, '|'), 1))->lte(today()))->count();
            $absent = $weekRecords->where('status', 'absent')->count();
            $absencePercentage = $elapsedRequired > 0 ? round(($absent / $elapsedRequired) * 100, 2) : 0;

            return [
                'student' => $student,
                'attendance_notes' => $weekRecords->filter(fn (AttendanceRecord $record) => filled($record->excuse_note))
                    ->sortByDesc(fn (AttendanceRecord $record) => $record->session?->session_date?->toDateString() ?? '')
                    ->map(fn (AttendanceRecord $record) => [
                        'date' => $record->session?->session_date?->toDateString(),
                        'note' => $record->excuse_note,
                        'recorded_by' => $record->recorder?->name,
                    ])->values(),
                'totals' => [
                    'scheduled_days' => $plan->count(),
                    'elapsed_scheduled_days' => $elapsedRequired,
                    'recorded_days' => $weekRecords->pluck('session.session_date')->filter()->unique()->count(),
                    'present' => $weekRecords->where('status', 'present')->count(),
                    'absent' => $absent,
                    'late' => $weekRecords->where('status', 'late')->count(),
                    'excused' => $weekRecords->where('status', 'excused')->count(),
                    'absence_percentage' => $absencePercentage,
                    'warning_level' => $absencePercentage > 20 ? 20 : ($absencePercentage > 10 ? 10 : null),
                ],
            ];
        });

        return ApiResponse::success([
            'group' => [
                'assignment_id' => $reference->id,
                'academic_year' => $rotation?->academicYear,
                'course' => $rotation?->course,
                'clinical_period' => $rotation?->clinicalPeriod,
                'group_name' => $reference->studentSubgroup?->group?->name,
                'subgroup_name' => $reference->studentSubgroup?->name,
                'batch_year' => $reference->student?->batch_year,
                'student_count' => $students->count(),
            ],
            'weeks' => $availableWeeks->map(fn ($week) => [
                'number' => $week,
                'start_date' => $this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $week, $breaks),
                'end_date' => $this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $week, $breaks),
            ]),
            'selected_week' => ['number' => $selectedWeek, 'start_date' => $weekStart->toDateString(), 'end_date' => $weekEnd->toDateString()],
            'schedule' => $schedule,
            'daily' => $daily,
            'students' => $studentRows,
        ]);
    }

    public function gaps(Request $request): JsonResponse
    {
        $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'clinical_period_id' => ['nullable', 'integer', 'exists:clinical_periods,id'],
            'date' => ['nullable', 'date'],
            'include_complete' => ['nullable', 'boolean'],
        ]);

        $targetDate = $request->filled('date')
            ? Carbon::parse($request->string('date'))->startOfDay()
            : null;
        $includeComplete = $request->boolean('include_complete');

        $assignments = app(DepartmentHeadCourseScope::class)->assignments(StudentClinicalAssignment::query())
            ->whereHas('distributionVersion', fn ($version) => $version->where('status', 'published')->where('is_current', true))
            ->whereIn('student_id', $this->applyStudentAccessScope(Student::query())->select('students.id'))
            ->when($request->filled('academic_year_id'), fn ($query) => $query->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation->where('academic_year_id', $request->integer('academic_year_id'))))
            ->when($request->filled('course_id'), fn ($query) => $query->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation->where('course_id', $request->integer('course_id'))))
            ->when($request->filled('clinical_period_id'), fn ($query) => $query->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation->where('clinical_period_id', $request->integer('clinical_period_id'))))
            ->with([
                'student:id,university_number',
                'studentSubgroup.group',
                'rotationBlock.rotation.course:id,code,name_ar,name_en',
                'rotationBlock.rotation.clinicalPeriod:id,code,name_ar,name_en,sequence',
                'trainingSite:id,name_ar,name_en',
                'supervisor:id,full_name_ar,full_name_en',
                'supervisor.availabilities',
            ])->get();

        $departmentId = $this->getClinicalOperationsDepartmentId();
        if ($departmentId) {
            $assignments = $assignments->where('department_id', $departmentId);
        }

        $assignments = app(ClinicalWorkplaceSchedule::class)->expand($assignments);
        $blockIds = $assignments->pluck('rotation_block_id')->unique();
        $sessions = ClinicalSession::query()
            ->whereIn('rotation_block_id', $blockIds)
            ->when(
                $targetDate,
                fn ($query) => $query->whereDate('session_date', $targetDate),
                fn ($query) => $query->whereDate('session_date', '<=', today()),
            )
            ->with('attendanceRecords:id,clinical_session_id,student_id,status')
            ->get()->keyBy(fn (ClinicalSession $session) => $session->rotation_block_id.'|'.$session->training_site_id.'|'.$session->session_date->toDateString());

        $gaps = $assignments
            ->filter(fn (StudentClinicalAssignment $assignment) => $assignment->supervisor && $assignment->training_site_id)
            ->groupBy(fn (StudentClinicalAssignment $assignment) => implode('|', [
                $assignment->distribution_version_id, $assignment->supervisor_id, $assignment->rotation_block_id,
                $assignment->training_site_id, $assignment->student_subgroup_id ?: 0,
            ]))
            ->flatMap(function ($group) use ($sessions, $targetDate, $includeComplete) {
                /** @var StudentClinicalAssignment $first */
                $first = $group->first();
                $rotation = $first->rotationBlock?->rotation;
                $block = $first->rotationBlock;
                if (! $rotation?->start_date || ! $block?->from_week || ! $block?->to_week) {
                    return [];
                }
                $first->loadMissing('distributionVersion.breaks');
                $breaks = $first->distributionVersion?->breaks ?? [];

                $start = Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks))->startOfDay();
                $end = Carbon::parse($this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks))->min(today())->endOfDay();
                if ($targetDate) {
                    if ($targetDate->lt($start) || $targetDate->gt($end)) {
                        return [];
                    }
                    $start = $targetDate->copy();
                    $end = $targetDate->copy()->endOfDay();
                }
                if ($start->gt($end)) {
                    return [];
                }

                $availability = $first->supervisor->availabilities->filter(fn ($row) => (int) $row->training_site_id === (int) $first->training_site_id
                    && ($row->status ?: 'work') === 'work'
                    && (! $row->available_until || $row->available_until->gte($start))
                    && (! $row->available_from || $row->available_from->lte($end))
                );
                $planned = app(ClinicalWorkplaceSchedule::class)->scheduledDates($first, $start->toDateString(), $end->toDateString());
                if ($planned === null && $availability->isEmpty()) {
                    return [];
                }

                $studentIds = $group->pluck('student_id')->map(fn ($id) => (int) $id)->unique();
                $items = [];
                for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                    if ($this->dateCalculator->isBreakDate($date, $breaks)) {
                        continue;
                    }
                    if ($planned !== null ? ! in_array($date->toDateString(), $planned, true) : ! $availability->contains(fn ($row) => $row->day === strtolower($date->format('l'))
                        && (! $row->available_from || $row->available_from->lte($date))
                        && (! $row->available_until || $row->available_until->gte($date)))) {
                        continue;
                    }

                    $key = $first->rotation_block_id.'|'.$first->training_site_id.'|'.$date->toDateString();
                    $session = $sessions->get($key);
                    $attendance = $session?->attendanceRecords->whereIn('student_id', $studentIds) ?? collect();
                    $recorded = $attendance->count();
                    if (! $includeComplete && $recorded >= $studentIds->count()) {
                        continue;
                    }

                    $items[] = [
                        'date' => $date->toDateString(),
                        'expected_students' => $studentIds->count(),
                        'recorded_students' => $recorded,
                        'missing_students' => $studentIds->count() - $recorded,
                        'status_summary' => collect(AttendanceRecord::STATUSES)->mapWithKeys(
                            fn (string $status) => [$status => $attendance->where('status', $status)->count()]
                        ),
                        'course' => $rotation->course,
                        'clinical_period' => $rotation->clinicalPeriod,
                        'training_site' => $first->trainingSite,
                        'supervisor' => $first->supervisor,
                        'group_name' => $first->studentSubgroup?->name ?: $first->studentSubgroup?->group?->name,
                    ];
                }

                return $items;
            })->sortByDesc('date')->values();

        return ApiResponse::success($gaps->take(100)->values(), null, ['total' => $gaps->count(), 'limited' => $gaps->count() > 100]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'clinical_session_id' => ['required', 'exists:clinical_sessions,id'],
            'student_id' => ['required', 'exists:students,id'],
            'status' => ['required', Rule::in(AttendanceRecord::STATUSES)],
            'excuse_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $student = Student::findOrFail($data['student_id']);
        $this->authorizeStudentAccess($student);
        $session = ClinicalSession::with('rotationBlock.rotation')->findOrFail($data['clinical_session_id']);
        app(DepartmentHeadCourseScope::class)->authorizeRecord(
            app(DepartmentHeadCourseScope::class)->throughRotation(ClinicalSession::query(), 'rotationBlock.rotation'), $session->id,
        );
        $levelScope = $this->getEffectiveAcademicLevelScope();
        if ($levelScope !== null) {
            $sessionLevel = (string) $session->rotationBlock?->rotation?->academic_level;
            abort_unless(! empty($levelScope) && in_array($sessionLevel, $levelScope, true), 403, 'This session is outside your assigned cohort.');
        }

        $user = $request->user();
        $roles = $user?->roles()->pluck('code') ?? collect();
        if ($this->isSupervisorOnly($roles)) {
            abort(403, 'يسجل المشرف السريري الحضور عبر جلسة QR فقط.');
        }

        abort_if(AttendanceRecord::query()
            ->where('clinical_session_id', $data['clinical_session_id'])
            ->where('student_id', $data['student_id'])
            ->whereNotNull('clinical_qr_attendance_roster_id')->exists(), 409, 'هذا السجل معتمد من جلسة QR ولا يمكن استبداله عبر الرصد اليدوي.');

        $data['recorded_by_user_id'] = $user?->id;

        $record = AttendanceRecord::updateOrCreate(
            ['clinical_session_id' => $data['clinical_session_id'], 'student_id' => $data['student_id']],
            $data,
        );

        return ApiResponse::success($record, 'Attendance recorded.');
    }

    private function scopedCurrentAssignments()
    {
        $query = app(DepartmentHeadCourseScope::class)->assignments(StudentClinicalAssignment::query())
            ->whereHas('distributionVersion', fn ($version) => $version
                ->where('status', 'published')
                ->where('is_current', true))
            ->whereIn('student_id', $this->applyStudentAccessScope(Student::query())->select('students.id'))->with('courseScheduleRow');

        $departmentId = $this->getClinicalOperationsDepartmentId();
        if ($departmentId) {
            $query->where('department_id', $departmentId);
        }

        $levelScope = $this->getEffectiveAcademicLevelScope();
        if ($levelScope !== null) {
            empty($levelScope)
                ? $query->whereRaw('1 = 0')
                : $query->whereHas('student', fn ($student) => $student->whereIn('academic_level', $levelScope));
        }

        if ($this->isSupervisorOnly(auth()->user()?->roles()->pluck('code') ?? collect())) {
            $query->where('supervisor_id', auth()->user()?->person?->id ?: 0);
        }

        return $query;
    }

    private function isUniqueRotationForDate($assignments, int $studentId, int $rotationId, string $date): bool
    {
        $rotationIds = $assignments->where('student_id', $studentId)
            ->filter(function (StudentClinicalAssignment $assignment) use ($date): bool {
                $block = $assignment->rotationBlock;
                $startDate = $block?->rotation?->start_date;
                if (! $startDate || ! $block->from_week || ! $block->to_week) {
                    return false;
                }
                $assignment->loadMissing('distributionVersion.breaks');
                $breaks = $assignment->distributionVersion?->breaks ?? [];
                if ($this->dateCalculator->isBreakDate($date, $breaks)) {
                    return false;
                }
                $start = $this->dateCalculator->calculateClinicalBlockStartDate($startDate, (int) $block->from_week, $breaks);
                $end = $this->dateCalculator->calculateClinicalBlockEndDate($startDate, (int) $block->to_week, $breaks);

                return $date >= $start && $date <= $end;
            })
            ->map(fn (StudentClinicalAssignment $assignment) => (int) $assignment->rotationBlock->rotation_id)
            ->unique()->values();

        return $rotationIds->count() === 1 && $rotationIds->first() === $rotationId;
    }

    private function sameAttendanceGroupAssignments(StudentClinicalAssignment $reference)
    {
        return $this->scopedCurrentAssignments()
            ->where('distribution_version_id', $reference->distribution_version_id)
            ->where('student_subgroup_id', $reference->student_subgroup_id);
    }

    private function assignmentGroupKey(StudentClinicalAssignment $assignment): string
    {
        return implode('|', [
            $assignment->distribution_version_id,
            $assignment->student_subgroup_id ?: 0,
        ]);
    }

    /** @return array<string> */
    private function scheduledDates(StudentClinicalAssignment $assignment, Carbon $rangeStart, Carbon $rangeEnd): array
    {
        $planned = app(ClinicalWorkplaceSchedule::class)->scheduledDates($assignment, $rangeStart->toDateString(), $rangeEnd->toDateString());
        if ($planned !== null) {
            return $planned;
        }
        $assignment->loadMissing('supervisor.availabilities', 'rotationBlock.rotation', 'distributionVersion.breaks');
        $rotation = $assignment->rotationBlock?->rotation;
        $block = $assignment->rotationBlock;
        if (! $rotation?->start_date || ! $block?->from_week || ! $block?->to_week || ! $assignment->training_site_id || ! $assignment->supervisor) {
            return [];
        }

        $breaks = $assignment->distributionVersion?->breaks ?? [];
        $assignmentStart = Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks))->startOfDay();
        $assignmentEnd = Carbon::parse($this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks))->endOfDay();
        $start = $rangeStart->copy()->max($assignmentStart)->startOfDay();
        $end = $rangeEnd->copy()->min($assignmentEnd)->endOfDay();
        $availability = $assignment->supervisor->availabilities->filter(fn ($row) => (int) $row->training_site_id === (int) $assignment->training_site_id
            && ($row->status ?: 'work') === 'work'
            && (! $row->available_until || $row->available_until->gte($start))
            && (! $row->available_from || $row->available_from->lte($end)));

        $dates = [];
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            if ($this->dateCalculator->isBreakDate($date, $breaks)) {
                continue;
            }
            if ($availability->contains(fn ($row) => $row->day === strtolower($date->format('l'))
                && (! $row->available_from || $row->available_from->lte($date))
                && (! $row->available_until || $row->available_until->gte($date)))) {
                $dates[] = $date->toDateString();
            }
        }

        return $dates;
    }

    private function isSupervisorOnly($roles): bool
    {
        return $roles->contains('CLINICAL_SUPERVISOR')
            && ! $roles->intersect(['SYS_ADMIN', 'CLINICAL_DIRECTOR', 'DEPARTMENT_HEAD', 'DEAN', 'VICE_DEAN', 'RTA', 'ADMIN_ASSISTANT'])->count();
    }
}
