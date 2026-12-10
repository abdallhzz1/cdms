<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClinicalAssessment;
use App\Models\ClinicalAssessmentTemplate;
use App\Models\ClinicalQrAttendanceSession;
use App\Models\ClinicalSession;
use App\Models\ClinicalUniversityLecture;
use App\Models\GradeEntry;
use App\Models\StudentCourseEnrollment;
use App\Models\DistributionVersion;
use App\Models\Person;
use App\Models\StudentClinicalAssignment;
use App\Models\SupervisorStudentNote;
use App\Models\WorkflowTransitionLog;
use App\Services\Distribution\SupervisorReassignmentService;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Services\SupervisorWorkScheduleService;
use App\Services\ClinicalAssessmentPeriods;
use App\Services\ClinicalAssessmentContinuity;
use App\Services\ClinicalAttendance\UniversityLectureSchedule;
use App\Services\WorkflowTransitionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use App\Traits\ScopesByDepartmentAndLevel;

/**
 * SupervisorController — Phase 5C
 *
 * Exposes two groups of endpoints:
 *
 * 1. POST-PUBLICATION SUPERVISOR MANAGEMENT
 *    PUT /api/v1/operational/assignments/{assignment}/supervisor
 *      - Requires permission:distribution.update
 *      - ONLY modifies supervisor_id on a published assignment.
 *
 * 2. SUPERVISOR PORTAL VIEW
 *    GET /api/v1/operational/my-supervisor-assignments
 *      - Resolves authenticated User -> Person -> supervisor assignments
 *        in the current published distribution.
 *      - Requires permission:distribution.view
 */
class SupervisorController extends Controller
{
    use ScopesByDepartmentAndLevel;

    public function __construct(
        private SupervisorReassignmentService $reassignmentService,
        private SupervisorWorkScheduleService $workScheduleService,
        private ClinicalAssessmentContinuity $assessmentContinuity,
        private ClinicalScheduleDateCalculator $dateCalculator,
    ) {}

    /**
     * PUT /api/v1/operational/assignments/{assignment}/supervisor
     *
     * Post-publication supervisor reassignment.
     * Only supervisor_id may be modified on a published assignment.
     */
    public function reassign(Request $request, StudentClinicalAssignment $assignment): JsonResponse
    {
        $scope = app(\App\Services\DepartmentHeadCourseScope::class);
        $scope->authorizeRecord($scope->assignments(StudentClinicalAssignment::query()), $assignment->id);
        $validated = $request->validate([
            'supervisor_id' => ['nullable', 'integer'],
        ]);

        // Resolve the version for this published assignment
        $version = $assignment->distributionVersion;

        if (!$version) {
            return response()->json([
                'success' => false,
                'message' => 'Distribution version not found for this assignment.',
                'errors'  => ['assignment' => ['Assignment does not belong to any distribution version.']],
            ], 404);
        }

        try {
            $updated = $this->reassignmentService->reassign(
                $version,
                $assignment,
                $validated['supervisor_id'] ?? null,
                $request->user()
            );
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Supervisor reassignment failed.',
                'errors'  => $e->errors(),
            ], 422);
        }

        $response = [
            'success' => true,
            'message' => 'Supervisor reassigned successfully.',
            'data'    => $updated,
        ];

        // Surface soft workload warning if present
        $warning = $updated->getAttribute('workload_warning');
        if ($warning) {
            $response['warning'] = $warning;
        }

        return response()->json($response);
    }

    /**
     * GET /api/v1/operational/my-supervisor-assignments
     *
     * Returns the authenticated user's supervisor portal view —
     * all assignments from the current published distribution where
     * the user is the assigned supervisor.
     *
     * Resolves: User -> Person (via people.user_id) -> assigned assignments.
     */
    public function myAssignments(Request $request): JsonResponse
    {
        $user = $request->user();

        // Resolve or auto-link Person record for the authenticated user
        $person = Person::where('user_id', $user->id)->first()
            ?? Person::where('email', $user->email)->first();

        if ($person && !$person->user_id) {
            $person->user_id = $user->id;
            $person->save();
        }

        if (!$person && ($user->hasRole('CLINICAL_SUPERVISOR') || $user->hasRole('RTA'))) {
            $person = Person::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'full_name_ar' => $user->name,
                    'full_name_en' => $user->name,
                    'email'        => $user->email,
                    'is_active'    => true,
                ]
            );
        }

        if (!$person) {
            return response()->json([
                'success' => true,
                'message' => 'Supervisor profile ready.',
                'data'    => [],
                'meta'    => [
                    'person_id'    => null,
                    'full_name_ar' => $user->name,
                    'full_name_en' => $user->name,
                    'total'        => 0,
                    'is_supervisor' => false,
                ],
            ]);
        }

        $assignments = $this->reassignmentService->getSupervisorAssignments($person);

        return response()->json([
            'success' => true,
            'message' => 'Supervisor clinical assignments retrieved successfully.',
            'data'    => $assignments,
            'meta'    => [
                'person_id'    => $person->id,
                'full_name_ar' => $person->full_name_ar ?: $user->name,
                'full_name_en' => $person->full_name_en ?: $user->name,
                'total'        => $assignments->count(),
                'is_supervisor' => true,
            ],
        ]);
    }

    /**
     * GET /api/v1/operational/supervisors/{person}/assignments
     *
     * Administrative view — view any supervisor's current assignments.
     * Requires permission:distribution.view (broader admin permission).
     */
    public function supervisorAssignments(Person $person): JsonResponse
    {
        $assignments = $this->reassignmentService->getSupervisorAssignments($person, true);

        return response()->json([
            'success' => true,
            'message' => 'Supervisor assignments retrieved successfully.',
            'data'    => $assignments,
            'meta'    => [
                'person_id'    => $person->id,
                'full_name_ar' => $person->full_name_ar,
                'full_name_en' => $person->full_name_en,
                'total'        => $assignments->count(),
                'is_active'    => $person->is_active,
            ],
        ]);
    }

    /** Personal, normalized workspace for users who explicitly hold the clinical-supervisor role. */
    public function workspace(Request $request): JsonResponse
    {
        [$user, $person] = $this->supervisorIdentity($request);
        $person->loadMissing('availabilities');
        $assignments = $this->currentAssignments($person);
        $miniEligible = collect();
        foreach ($assignments->groupBy(fn ($a) => $a->rotationBlock?->rotation?->course_id.':'.$a->rotationBlock?->rotation?->academic_year_id) as $items) {
            $rotation = $items->first()->rotationBlock?->rotation;
            if (! $rotation?->course_id || ! $rotation->academic_year_id) continue;
            $service = app(\App\Services\CourseMiniOsce::class);
            $current = $service->assignments($rotation->course_id, $rotation->academic_year_id, $items->pluck('student_id')->all());
            $component = $rotation->course?->assessmentComponents?->firstWhere('code', 'clinical');
            $eligible = $component?->mini_osce_mode === 'direct'
                ? $service->checkpointAssignments($current)
                : $service->assignmentsAtWeek($current, 12);
            $miniEligible = $miniEligible->concat($eligible->pluck('id'));
        }
        $assignments->each(fn ($a) => $a->setAttribute('mini_osce_eligible', $miniEligible->contains($a->id)));
        $periods = app(ClinicalAssessmentPeriods::class)->groups($assignments);
        $ranges = $assignments->map(fn (StudentClinicalAssignment $assignment) => $this->assignmentDateRange($assignment, true));
        $universityDates = app(UniversityLectureSchedule::class)->datesByGroup(
            $assignments->pluck('studentSubgroup.student_group_id')->filter()->unique(),
            $ranges->pluck(0)->filter()->map(fn ($date) => $date->toDateString())->min(),
            $ranges->pluck(1)->filter()->map(fn ($date) => $date->toDateString())->max(),
        );
        $assignments->each(function (StudentClinicalAssignment $assignment) use ($person, $universityDates): void {
            [$start, $end] = $this->assignmentDateRange($assignment, true);
            $assignment->setAttribute('session_start_date', $start?->toDateString());
            $assignment->setAttribute('session_end_date', $end?->toDateString());
            $groupId = (int) ($assignment->studentSubgroup?->student_group_id ?? 0);
            $blockedDates = $universityDates->get($groupId, collect())->all();
            $assignment->setAttribute('scheduled_dates', $this->scheduledDates($person, $assignment, $blockedDates));
            $assignment->setAttribute('training_sites', app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->assignmentLocations($assignment));
            $assignment->setAttribute('evaluation_weeks', $this->evaluationWeeks($assignment));
        });
        foreach ($periods as $period) {
            foreach ($period['assignments'] as $assignment) {
                $assignment->setAttribute('assessment_period_block_id', $period['primary_block_id']);
                $assignment->setAttribute('assessment_period_start_week', $period['start_week']);
                $assignment->setAttribute('assessment_period_end_week', $period['end_week']);
            }
        }
        $studentIds = $assignments->pluck('student_id')->unique();
        $blockIds = $assignments->pluck('rotation_block_id')->filter()->unique();

        $attendance = AttendanceRecord::query()
            ->with(['student:id,university_number,full_name_ar,full_name_en', 'session:id,rotation_block_id,training_site_id,session_date,title'])
            ->whereIn('student_id', $studentIds)
            ->when($blockIds->isNotEmpty(), fn ($query) => $query->whereHas('session', fn ($session) => $session->whereIn('rotation_block_id', $blockIds)))
            ->latest('id')->limit(100)->get();

        $assessments = $this->assessmentContinuity->forAssignments($assignments)
            ->with(['student:id,university_number,full_name_ar,full_name_en', 'session:id,rotation_block_id,training_site_id,session_date,title', 'session.rotationBlock:id,rotation_id', 'clinicalAssignment:id,rotation_block_id', 'clinicalAssignment.rotationBlock:id,rotation_id', 'template.criteria', 'workflowTransitions'])
            ->where('evaluator_person_id', $person->id)
            ->latest('id')->get();
        $assessments = $this->assessmentContinuity->distinctForReview($assessments);
        $assessments->each(function (ClinicalAssessment $assessment): void {
            $assessment->setAttribute('return_reason', $assessment->workflowTransitions->firstWhere('to_state', 'returned')?->reason);
            $assessment->setAttribute('assessment_rotation_id', $assessment->clinicalAssignment?->rotationBlock?->rotation_id
                ?? $assessment->session?->rotationBlock?->rotation_id);
        });
        $studentNotes = SupervisorStudentNote::query()
            ->where('supervisor_person_id', $person->id)
            ->whereIn('student_id', $studentIds)
            ->latest('note_date')->latest('id')->get();
        $miniOsce = $this->assessmentContinuity->miniScoresForAssignments($assignments);
        $universityLectures = ClinicalUniversityLecture::query()
            ->where('supervisor_person_id', $person->id)->where('is_active', true)
            ->with('group.academicYear:id,code')->orderBy('starts_on')->orderBy('starts_at')->get()
            ->map(fn (ClinicalUniversityLecture $lecture) => [
                'id' => $lecture->id,
                'title' => $lecture->title,
                'starts_at' => $lecture->starts_at,
                'ends_at' => $lecture->ends_at,
                'scheduled_dates' => $lecture->scheduledDates(),
                'group' => $lecture->group,
            ]);
        $noticeRanges = [];
        foreach ($assignments as $assignment) {
            $groupId = (int) ($assignment->studentSubgroup?->student_group_id ?? 0);
            [$start, $end] = $this->assignmentDateRange($assignment, true);
            if ($groupId && $start && $end) {
                $noticeRanges[$groupId][] = [$start->toDateString(), $end->toDateString()];
            }
        }
        $universityLectureNotices = ClinicalUniversityLecture::query()
            ->whereIn('student_group_id', array_keys($noticeRanges))
            ->where('is_active', true)
            ->where('supervisor_person_id', '!=', $person->id)
            ->with('group:id,name')
            ->orderBy('starts_on')->orderBy('starts_at')->get()
            ->map(function (ClinicalUniversityLecture $lecture) use ($noticeRanges) {
                $ranges = $noticeRanges[$lecture->student_group_id] ?? [];
                $dates = collect($lecture->scheduledDates())->filter(fn (string $date) => collect($ranges)
                    ->contains(fn (array $range) => $date >= $range[0] && $date <= $range[1]))->values();
                if ($dates->isEmpty()) return null;

                return [
                    'id' => $lecture->id,
                    'title' => $lecture->title,
                    'starts_at' => $lecture->starts_at,
                    'ends_at' => $lecture->ends_at,
                    'scheduled_dates' => $dates,
                    'group' => $lecture->group,
                ];
            })->filter()->values();

        return ApiResponse::success([
            'supervisor' => [
                'person_id' => $person->id,
                'user_id' => $user->id,
                'full_name_ar' => $person->full_name_ar ?: $user->name,
                'full_name_en' => $person->full_name_en ?: $user->name,
            ],
            'assignments' => $assignments,
            'work_schedules' => $this->workScheduleService->schedules($person),
            'university_lectures' => $universityLectures,
            'university_lecture_notices' => $universityLectureNotices,
            'attendance_records' => $attendance,
            'assessments' => $assessments,
            'student_notes' => $studentNotes,
            'mini_osce_scores' => $miniOsce,
            'assessment_templates' => ClinicalAssessmentTemplate::query()
                ->where('is_active', true)->with('criteria')->orderByRaw('course_id IS NULL DESC')->get(),
            'schedule_configured' => $person->availabilities()->exists() || $assignments->contains(fn ($assignment)=>(bool)$assignment->courseScheduleRow?->workplace_schedule),
        ]);
    }

    /** The complete official register for one of this supervisor's scheduled groups. */
    public function attendanceDay(Request $request): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'session_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $assignment = $this->ownedCurrentAssignment($person, (int) $data['assignment_id']);
        $this->ensureScheduledSession($person, $assignment, $data['session_date']);
        $assignment = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->forDate($assignment, $data['session_date']);
        $studentIds = $this->assignmentGroupQuery($assignment)->pluck('student_id');
        $session = ClinicalSession::query()
            ->where('rotation_block_id', $assignment->rotation_block_id)
            ->where('training_site_id', $assignment->training_site_id)
            ->whereDate('session_date', $data['session_date'])->first();
        $records = $session
            ? AttendanceRecord::query()->where('clinical_session_id', $session->id)
                ->whereIn('student_id', $studentIds)->get(['id', 'student_id', 'status', 'excuse_note', 'recording_source', 'recorded_by_user_id', 'updated_at'])
            : collect();
        $qr = $this->attendanceQrSession($assignment, $data['session_date']);

        return ApiResponse::success([
            'records' => $records,
            'qr_session' => $qr ? ['id' => $qr->id, 'state' => $qr->state] : null,
        ]);
    }

    /** Manual entry is the primary workflow; QR sessions are mutually exclusive for the same group/day. */
    public function recordAttendance(Request $request): JsonResponse
    {
        [$user, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'session_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'records' => ['required', 'array', 'min:1', 'max:250'],
            'records.*.student_id' => ['required', 'integer', 'distinct', 'exists:students,id'],
            'records.*.status' => ['required', Rule::in(AttendanceRecord::STATUSES)],
            'records.*.excuse_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $assignment = $this->ownedCurrentAssignment($person, (int) $data['assignment_id']);
        $this->ensureScheduledSession($person, $assignment, $data['session_date']);
        $assignment = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->forDate($assignment, $data['session_date']);
        foreach ($data['records'] as $index => $row) {
            if ($row['status'] === 'excused' && ! filled(trim((string) ($row['excuse_note'] ?? '')))) {
                throw ValidationException::withMessages(["records.$index.excuse_note" => ['سبب العذر مطلوب عند اختيار «بعذر».']]);
            }
        }

        $result = DB::transaction(function () use ($assignment, $data, $user) {
            // QR opening takes the same group lock. Only one method can claim this group/day.
            $groupAssignments = $this->assignmentGroupQuery($assignment)->orderBy('id')->lockForUpdate()->get();
            $allowed = $groupAssignments->pluck('student_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $submitted = collect($data['records'])->pluck('student_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($allowed !== $submitted) {
                throw ValidationException::withMessages(['records' => ['يجب تحديد حالة لكل طالب في المجموعة مرة واحدة قبل الحفظ.']]);
            }
            abort_if($this->attendanceQrSession($assignment, $data['session_date']), 409, 'توجد جلسة QR لهذه المجموعة واليوم؛ راجع نتائجها من شاشة QR.');

            $session = $this->resolveSession($assignment, $data['session_date']);
            $existing = AttendanceRecord::query()->where('clinical_session_id', $session->id)
                ->whereIn('student_id', $allowed)->lockForUpdate()->get()->keyBy('student_id');
            abort_if($existing->contains(fn (AttendanceRecord $record) => $record->clinical_qr_attendance_roster_id !== null), 409, 'لا يمكن استبدال سجلات QR بالتسجيل اليدوي.');

            foreach ($data['records'] as $row) {
                $before = $existing->get((int) $row['student_id']);
                $note = trim((string) ($row['excuse_note'] ?? '')) ?: null;
                $record = AttendanceRecord::updateOrCreate(
                    ['clinical_session_id' => $session->id, 'student_id' => (int) $row['student_id']],
                    [
                        'status' => $row['status'],
                        'excuse_note' => $note,
                        'recording_source' => 'manual',
                        'recorded_by_user_id' => $user->id,
                    ],
                );
                if (! $before || $before->status !== $row['status'] || $before->excuse_note !== $note) {
                    AuditLog::create([
                        'user_id' => $user->id,
                        'action' => 'clinical_attendance.manual_recorded',
                        'entity_type' => AttendanceRecord::class,
                        'entity_id' => $record->id,
                        'student_id' => (int) $row['student_id'],
                        'changes' => [
                            'previous_status' => $before?->status,
                            'status' => $row['status'],
                            'previous_note' => $before?->excuse_note,
                            'note' => $note,
                            'session_date' => $data['session_date'],
                        ],
                    ]);
                }
            }
            return $session;
        });

        return ApiResponse::success(['session_id' => $result->id], 'تم حفظ حضور المجموعة وملاحظاتها في السجل الرسمي.');
    }

    public function storeStudentNote(Request $request): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'note' => ['required', 'string', 'max:5000'],
        ]);
        $assignment = $this->ownedCurrentAssignment($person, (int) $data['assignment_id']);
        $noteDate = now()->toDateString();
        $studentAssignment = $this->assignmentGroupQuery($assignment)->where('student_id', $data['student_id'])->first();
        abort_unless($studentAssignment, 403, 'You may only add private notes for students assigned to you.');

        $note = SupervisorStudentNote::create([
            'supervisor_person_id' => $person->id,
            'student_id' => $data['student_id'],
            'student_clinical_assignment_id' => $studentAssignment->id,
            'rotation_block_id' => $assignment->rotation_block_id,
            'training_site_id' => $assignment->training_site_id,
            'note_date' => $noteDate,
            'note' => trim($data['note']),
        ]);

        return ApiResponse::success($note, 'Private supervisor note saved.', [], 201);
    }

    public function updateStudentNote(Request $request, SupervisorStudentNote $note): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        abort_unless((int) $note->supervisor_person_id === (int) $person->id, 404);
        $data = $request->validate(['note' => ['required', 'string', 'max:5000']]);
        if ($note->student_clinical_assignment_id) {
            $this->ownedCurrentAssignment($person, (int) $note->student_clinical_assignment_id);
        }
        $note->update(['note' => trim($data['note'])]);
        return ApiResponse::success($note->fresh(), 'Private supervisor note updated.');
    }

    public function destroyStudentNote(Request $request, SupervisorStudentNote $note): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        abort_unless((int) $note->supervisor_person_id === (int) $person->id, 404);
        $note->delete();
        return ApiResponse::success(null, 'Private supervisor note deleted.');
    }

    public function storeAssessment(Request $request, WorkflowTransitionService $workflow): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'evaluation_week' => ['nullable', 'integer', 'min:1'],
            'template_id' => ['required', 'integer', 'exists:clinical_assessment_templates,id'],
            'score' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);
        $assignment = $this->ownedCurrentAssignment($person, (int) $data['assignment_id']);
        $kind = $this->assessmentKind($assignment, $data['evaluation_week'] ?? null);
        $available = $kind === 'period' ? $this->periodAssignments($assignment) : $this->assignmentGroupQuery($assignment)->get();
        $studentAssignment = $available
            ->where('student_id', $data['student_id'])->sortBy('rotationBlock.from_week')->first();
        abort_unless($studentAssignment, 403, 'You may only assess students assigned to you.');
        if ($kind === 'period') {
            $previousId = ClinicalAssessment::query()->where('student_id', $data['student_id'])
                ->where('evaluator_person_id', $person->id)->where('assessment_kind', 'period')
                ->whereIn('student_clinical_assignment_id', $available->pluck('id'))
                ->latest('id')->value('student_clinical_assignment_id');
            $studentAssignment = $available->firstWhere('id', $previousId) ?? $studentAssignment;
        }
        $week = $kind === 'weekly' ? (int) $data['evaluation_week'] : null;
        [$weekStart, $weekEnd] = $kind === 'weekly' ? $this->assignmentWeek($assignment, $week) : $this->assignmentPeriod($assignment);
        [$template, $snapshot, $score, $entryMax] = $this->validatedTotalScore($studentAssignment, (int) $data['template_id'], $data['score'], $week, $person->id, $kind, $weekStart, $weekEnd);

        $assessment = DB::transaction(function () use ($studentAssignment, $person, $template, $weekStart, $weekEnd, $snapshot, $score, $entryMax, $data, $workflow, $kind, $week) {
            $this->lockCurrentAssessmentVersion($studentAssignment->distribution_version_id);
            return $this->persistWeeklyAssessment(
                $studentAssignment, $person, $template, $week, $weekStart, $weekEnd,
                $snapshot, $score, $entryMax, $data['notes'] ?? null, (string) Str::uuid(), $workflow, $kind,
            );
        });

        return ApiResponse::success($assessment->load('student', 'session', 'template.criteria'), 'Clinical assessment saved successfully.');
    }

    public function storeAssessmentBatch(Request $request, WorkflowTransitionService $workflow): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'evaluation_week' => ['nullable', 'integer', 'min:1'],
            'template_id' => ['required', 'integer', 'exists:clinical_assessment_templates,id'],
            'assessments' => ['required', 'array', 'min:1'],
            'assessments.*.student_id' => ['required', 'integer', 'distinct', 'exists:students,id'],
            'assessments.*.template_id' => ['sometimes', 'integer', 'exists:clinical_assessment_templates,id'],
            'assessments.*.score' => ['required', 'numeric', 'min:0'],
            'assessments.*.notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $assignment = $this->ownedCurrentAssignment($person, (int) $data['assignment_id']);
        $kind = $this->assessmentKind($assignment, $data['evaluation_week'] ?? null);
        $week = $kind === 'weekly' ? (int) $data['evaluation_week'] : null;
        $periodAssignments = $kind === 'period' ? $this->periodAssignments($assignment) : $this->assignmentGroupQuery($assignment)->get();
        $groupAssignments = $periodAssignments->sortBy('rotationBlock.from_week')->unique('student_id')->keyBy('student_id');
        if ($kind === 'period') {
            $previous = ClinicalAssessment::query()->where('evaluator_person_id', $person->id)
                ->where('assessment_kind', 'period')
                ->whereIn('student_clinical_assignment_id', $periodAssignments->pluck('id'))
                ->latest('id')->get()->unique('student_id');
            foreach ($previous as $record) {
                $savedAssignment = $periodAssignments->firstWhere('id', $record->student_clinical_assignment_id);
                if ($savedAssignment) $groupAssignments->put($record->student_id, $savedAssignment);
            }
        }
        [$weekStart, $weekEnd] = $kind === 'weekly' ? $this->assignmentWeek($assignment, $week) : $this->assignmentPeriod($assignment);
        $lockedAssessments = $this->assessmentContinuity->forAssignments($periodAssignments)
            ->where('evaluator_person_id', $person->id)
            ->where('assessment_kind', $kind)
            ->where('evaluation_week', $week)
            ->whereIn('status', ['submitted', 'approved'])
            ->when($kind === 'period', fn ($query) => $query
                ->whereDate('week_start', '<=', $weekEnd->toDateString())
                ->whereDate('week_end', '>=', $weekStart->toDateString()))
            ->pluck('student_id');
        $allowedIds = $groupAssignments
            ->reject(fn (StudentClinicalAssignment $item) => $lockedAssessments->contains($item->student_id))
            ->keys()->map(fn ($id) => (int) $id)->sort()->values();
        $submittedIds = collect($data['assessments'])->pluck('student_id')->map(fn ($id) => (int) $id)->sort()->values();
        if ($allowedIds->all() !== $submittedIds->all()) {
            throw ValidationException::withMessages(['assessments' => [app()->getLocale() === 'ar'
                ? 'يجب تقييم كل طالب غير مرسل في المجموعة مرة واحدة، دون إعادة إرسال التقييمات المرسلة أو المعتمدة.'
                : 'Every pending student in the group must be evaluated exactly once; submitted or approved assessments must not be resent.']]);
        }

        $batchUuid = (string) Str::uuid();
        $items = DB::transaction(function () use ($assignment, $groupAssignments, $data, $person, $workflow, $batchUuid, $weekStart, $weekEnd, $kind, $week) {
            $this->lockCurrentAssessmentVersion($assignment->distribution_version_id);
            return collect($data['assessments'])->map(function (array $row) use ($assignment, $groupAssignments, $data, $person, $workflow, $batchUuid, $weekStart, $weekEnd, $kind, $week) {
                $studentAssignment = $groupAssignments->get($row['student_id']);
                [$template, $snapshot, $score, $entryMax] = $this->validatedTotalScore($studentAssignment, (int) ($row['template_id'] ?? $data['template_id']), $row['score'], $week, $person->id, $kind, $weekStart, $weekEnd);
                return $this->persistWeeklyAssessment(
                    $studentAssignment, $person, $template, $week,
                    $weekStart, $weekEnd, $snapshot, $score, $entryMax, $row['notes'] ?? null, $batchUuid, $workflow, $kind,
                );
            });
        });

        return ApiResponse::success(
            ['batch_uuid' => $batchUuid, 'assessments' => $items],
            app()->getLocale() === 'ar'
                ? 'تم إرسال التقييم السريري إلى مساعد البحث والتدريس وإتاحته في كشف العلامات.'
                : 'The clinical assessment was sent to the research and teaching assistant and is now available in the grade sheet.'
        );
    }

    /** Record a current clinical assessment on behalf of its assigned supervisor. */
    public function storeReviewAssessment(Request $request, WorkflowTransitionService $workflow): JsonResponse
    {
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'evaluation_week' => ['nullable', 'integer', 'min:1'],
            'clear' => ['sometimes', 'boolean'],
            'correction_reason' => ['nullable', 'string', 'min:10', 'max:1000'],
            'score' => ['required_unless:clear,true', 'prohibited_if:clear,true', 'nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'assessment_id' => ['required_if:clear,true', 'nullable', 'integer', 'min:1'],
            'revision' => ['required_with:assessment_id', 'nullable', 'string', 'size:64'],
        ]);

        $assignment = $this->reviewScopedAssignments($request)
            ->with(['student:id,batch_year', 'supervisor', 'rotationBlock.rotation.course.assessmentComponents', 'distributionVersion.breaks'])
            ->whereKey((int) $data['assignment_id'])
            ->where('student_id', (int) $data['student_id'])
            ->firstOrFail();
        abort_unless($assignment->supervisor_id && $assignment->supervisor, 422, 'The current assignment has no clinical supervisor.');

        $person = $assignment->supervisor;
        $kind = $this->assessmentKind($assignment, $data['evaluation_week'] ?? null);
        $week = $kind === 'weekly' ? (int) $data['evaluation_week'] : null;
        [$weekStart, $weekEnd] = $kind === 'weekly'
            ? $this->assignmentWeek($assignment, $week)
            : $this->assignmentPeriod($assignment);
        $template = ClinicalAssessmentTemplate::currentForCourse(
            $assignment->rotationBlock?->rotation?->course_id,
            $assignment->student?->batch_year,
        );
        if (! $template && ! ($data['clear'] ?? false)) {
            throw ValidationException::withMessages(['assignment_id' => ['لا يوجد نموذج تقييم معتمد لهذا المساق والدفعة.']]);
        }

        $assessment = DB::transaction(function () use ($assignment, $person, $template, $week, $weekStart, $weekEnd, $data, $workflow, $kind) {
            $this->lockCurrentAssessmentVersion((int) $assignment->distribution_version_id);
            DB::table('students')->where('id', $assignment->student_id)->lockForUpdate()->first();
            $this->assertReviewGradeOpen($assignment);
            if (! empty($data['assessment_id'])) {
                $slot = $this->assessmentContinuity->forSlot($assignment, (int) $assignment->student_id, (int) $person->id, $kind, $week, $weekStart, $weekEnd);
                $existing = (clone $slot)->whereKey($data['assessment_id'])->lockForUpdate()->firstOrFail();
                $entryPolicy = app(\App\Services\ClinicalReviewEntry::class);
                $entryPolicy->assertEditable($existing, auth()->id(), $data['revision'] ?? null, ! ($data['clear'] ?? false) && $entryPolicy->mayCorrectSupervisor(auth()->user()));
                $entryPolicy->assertCorrectionReason($existing, auth()->id(), $data['correction_reason'] ?? null);
                if ($data['clear'] ?? false) {
                    abort_if($existing->score === null, 409);
                    $before = $existing->toArray();
                    // Keep the record and any feedback references; an empty score is never an official zero.
                    if ($existing->status === 'submitted') $workflow->transition($existing, 'returned', 'assessment.review.cleared');
                    $existing->update(['score' => null, 'submitted_at' => null]);
                    AuditLog::create(['user_id' => auth()->id(), 'action' => 'assessment.review.cleared', 'entity_type' => ClinicalAssessment::class,
                        'entity_id' => $existing->id, 'changes' => ['before' => $before, 'after' => $existing->fresh()->toArray()]]);
                    return $existing->fresh();
                }
                // An overlapping official mark must be resolved rather than overwritten.
                abort_if(ClinicalAssessment::query()->where('student_id', $assignment->student_id)
                    ->whereHas('clinicalAssignment', fn ($q) => $q->where('distribution_version_id', $assignment->distribution_version_id)
                        ->whereHas('rotationBlock', fn ($block) => $block->where('rotation_id', $assignment->rotationBlock->rotation_id)))
                    ->where('assessment_kind', $kind)->where('evaluation_week', $week)->whereKeyNot($existing->id)
                    ->whereIn('status', ['submitted', 'approved'])->when($kind === 'period', fn ($q) => $q
                        ->whereDate('week_start', '<=', $weekEnd->toDateString())->whereDate('week_end', '>=', $weekStart->toDateString()))->exists(), 409);
                $score = round((float) $data['score'], 2);
                if ((float) $existing->max_score <= 0 || $score > (float) $existing->max_score) {
                    throw ValidationException::withMessages(['score' => [app()->getLocale() === 'ar' ? 'العلامة خارج الحد المسموح للتقييم.' : 'The score exceeds the assessment maximum.']]);
                }
                $before = $existing->only(['score', 'max_score', 'status', 'notes', 'recorded_by_user_id', 'recording_source']);
                $resubmit = $existing->score === null && in_array($existing->status, ['draft', 'returned'], true);
                $existing->update(['score' => $score]);
                if ($resubmit) {
                    $workflow->transition($existing->fresh(), 'submitted');
                    $existing->update(['submitted_at' => now()]);
                }
                AuditLog::create(['user_id' => auth()->id(), 'action' => 'assessment.review.corrected', 'entity_type' => ClinicalAssessment::class,
                    'entity_id' => $existing->id, 'changes' => ['before' => $before, 'after' => $existing->fresh()->only(array_keys($before)), 'correction_reason' => $data['correction_reason'] ?? null]]);
                return $existing->fresh();
            }
            $pending = $this->assessmentContinuity->forSlot($assignment, (int) $assignment->student_id, (int) $person->id, $kind, $week, $weekStart, $weekEnd)
                ->whereIn('status', ['draft', 'returned'])->exists();
            abort_if($pending, 409, app()->getLocale() === 'ar' ? 'يوجد تقييم سابق. حدّث الصفحة ولا تعدّل إلا التقييم الذي أدخلته أنت.' : 'An assessment already exists. Reload and edit only your own entry.');
            [, $snapshot, $score, $entryMax] = $this->validatedTotalScore(
                $assignment, (int) $template->id, $data['score'], $week, (int) $person->id, $kind, $weekStart, $weekEnd,
            );

            return $this->persistWeeklyAssessment(
                $assignment, $person, $template, $week, $weekStart, $weekEnd,
                $snapshot, $score, $entryMax, $data['notes'] ?? null, (string) Str::uuid(), $workflow, $kind, 'review',
            );
        });

        return ApiResponse::success(
            $assessment->load('student', 'session', 'template.criteria', 'evaluator'),
            ($data['clear'] ?? false) ? (app()->getLocale() === 'ar' ? 'تم تفريغ العلامة.' : 'The score was cleared.') : (app()->getLocale() === 'ar'
                ? 'تم حفظ التقييم باسم المشرف السريري المكلّف وإتاحته في سجل العلامات.'
                : 'The assessment was recorded for the assigned clinical supervisor and is available in the grade sheet.')
        );
    }

    public function storeReviewMiniOsce(Request $request): JsonResponse
    {
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'clear' => ['sometimes', 'boolean'],
            'correction_reason' => ['nullable', 'string', 'min:10', 'max:1000'],
            'score' => ['required_unless:clear,true', 'prohibited_if:clear,true', 'nullable', 'numeric', 'min:0'],
            'mini_score_id' => ['required_if:clear,true', 'nullable', 'integer', 'min:1'],
            'revision' => ['required_with:mini_score_id', 'nullable', 'string', 'size:64'],
        ]);
        $assignment = $this->reviewScopedAssignments($request)->whereKey($data['assignment_id'])
            ->where('student_id', $data['student_id'])->with(['supervisor', 'rotationBlock.rotation.course.assessmentComponents'])->firstOrFail();
        abort_unless($assignment->supervisor, 422);
        $component = $assignment->rotationBlock?->rotation?->course?->assessmentComponents?->firstWhere('code', 'clinical');
        abort_unless(in_array($component?->mini_osce_mode, ['weekly_average', 'direct'], true), 422);
        return ApiResponse::success($this->saveMiniOsceMark($assignment->supervisor, $data, $assignment));
    }

    private function assertReviewGradeOpen(StudentClinicalAssignment $assignment): void
    {
        $rotation = $assignment->rotationBlock->rotation;
        if (GradeEntry::whereHas('enrollment', fn ($q) => $q->where('student_id', $assignment->student_id)
            ->where('course_id', $rotation->course_id)->where('academic_year_id', $rotation->academic_year_id))
            ->lockForUpdate()->get()->contains(fn ($entry) => in_array($entry->status, ['submitted', 'approved', 'published', 'locked'], true))) {
            throw ValidationException::withMessages(['score' => [app()->getLocale() === 'ar'
                ? 'لا يمكن تعديل التقييم بعد إرسال كشف العلامات.' : 'Assessments cannot be changed after the grade sheet is submitted.']]);
        }
    }

    private function reviewScopedAssignments(Request $request)
    {
        $query = app(\App\Services\DepartmentHeadCourseScope::class)->assignments(StudentClinicalAssignment::query())
            ->whereHas('distributionVersion', fn ($version) => $version->where('status', 'published')->where('is_current', true))
            ->whereIn('student_id', $this->applyStudentAccessScope(\App\Models\Student::query())->select('students.id'));

        $departmentId = $this->getClinicalOperationsDepartmentId();
        if ($departmentId) $query->where('department_id', $departmentId);

        $levels = $this->getEffectiveAcademicLevelScope();
        if ($levels !== null) {
            empty($levels)
                ? $query->whereRaw('1 = 0')
                : $query->whereHas('student', fn ($student) => $student->whereIn('academic_level', $levels));
        }

        $roles = $request->user()?->roles()->pluck('code') ?? collect();
        if ($roles->contains('CLINICAL_SUPERVISOR')
            && $roles->intersect(['SYS_ADMIN', 'CLINICAL_DIRECTOR', 'DEPARTMENT_HEAD', 'DEAN', 'VICE_DEAN', 'RTA', 'ADMIN_ASSISTANT'])->isEmpty()) {
            $query->where('supervisor_id', $request->user()?->person?->id ?: 0);
        }

        return $query;
    }

    /** Read-after-write receipt: only the evaluator's marks still visible in the current distribution. */
    public function showAssessmentBatch(Request $request, string $batchUuid): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        if (! Str::isUuid($batchUuid)) abort(404);

        $rows = ClinicalAssessment::query()
            ->where('assessment_batch_uuid', $batchUuid)
            ->where('evaluator_person_id', $person->id)
            ->whereHas('clinicalAssignment', fn ($assignment) => $assignment
                ->where('supervisor_id', $person->id)
                ->whereHas('distributionVersion', fn ($version) => $version
                    ->where('status', 'published')->where('is_current', true)))
            ->orderBy('id')->get(['id', 'student_id', 'student_clinical_assignment_id',
                'assessment_batch_uuid', 'evaluation_week', 'assessment_kind', 'score', 'status', 'submitted_at']);

        return ApiResponse::success(['batch_uuid' => $batchUuid, 'assessments' => $rows]);
    }

    public function recordMiniOsce(Request $request): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'score' => ['required', 'numeric', 'min:0'],
        ]);

        return ApiResponse::success($this->saveMiniOsceMark($person, $data));
    }

    public function recordMiniOsceBatch(Request $request): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'scores' => ['required', 'array', 'min:1', 'max:200'],
            'scores.*.assignment_id' => ['required', 'integer'],
            'scores.*.student_id' => ['required', 'integer', 'distinct', 'exists:students,id'],
            'scores.*.score' => ['required', 'numeric', 'decimal:0,2', 'min:0'],
        ]);
        $reference = $this->ownedCurrentAssignment($person, (int) $data['assignment_id']);
        $reference->loadMissing('rotationBlock.rotation.course.assessmentComponents');
        $component = $reference->rotationBlock?->rotation?->course?->assessmentComponents?->firstWhere('code', 'clinical');
        $scores = DB::transaction(function () use ($reference, $component, $data, $person) {
            $this->lockCurrentAssessmentVersion($reference->distribution_version_id);
            $candidates = $component?->assessment_frequency === 'period'
                ? $this->periodAssignments($reference) : $this->assignmentGroupQuery($reference)->get();
            if (in_array($component?->mini_osce_mode, ['weekly_average', 'direct'], true)) {
                $rotation = $reference->rotationBlock->rotation;
                $service = app(\App\Services\CourseMiniOsce::class);
                $current = $service->assignments($rotation->course_id, $rotation->academic_year_id, $candidates->pluck('student_id')->unique()->all());
                $eligible = $component->mini_osce_mode === 'direct' ? $service->checkpointAssignments($current)
                    : $service->assignmentsAtWeek($current, 12)->unique('student_id');
                $candidates = $candidates->whereIn('id', $eligible->pluck('id'));
            }
            $expected = $candidates->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $received = collect($data['scores'])->pluck('student_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if (! $expected || $expected !== $received) {
                throw ValidationException::withMessages(['scores' => [__('mini_osce_group.complete_group')]]);
            }
            // All students are locked in a consistent order; nested single-mark
            // transactions and their audits roll back with the entire batch.
            DB::table('students')->whereIn('id', $expected)->orderBy('id')->lockForUpdate()->get();

            return collect($data['scores'])->sortBy('student_id')->map(function ($row) use ($candidates, $person) {
                abort_unless($candidates->contains(fn ($candidate) => (int) $candidate->id === (int) $row['assignment_id']
                    && (int) $candidate->student_id === (int) $row['student_id']), 403);

                return ['student_id' => (int) $row['student_id'], 'assignment_id' => (int) $row['assignment_id'],
                    ...$this->saveMiniOsceMark($person, $row)];
            })->values();
        });

        return ApiResponse::success(['scores' => $scores]);
    }

    private function saveMiniOsceMark(Person $person, array $data, ?StudentClinicalAssignment $reviewAssignment = null): array
    {
        $assignment = $reviewAssignment ?? $this->ownedCurrentAssignment($person, (int) $data['assignment_id']);
        $assignment->loadMissing('rotationBlock.rotation.course.assessmentComponents');
        $miniComponent = $assignment->rotationBlock?->rotation?->course?->assessmentComponents?->firstWhere('code', 'clinical');
        if (in_array($miniComponent?->mini_osce_mode, ['weekly_average', 'direct'], true)) {
            $rotation = $assignment->rotationBlock->rotation;
            $service = app(\App\Services\CourseMiniOsce::class);
            return DB::transaction(function () use ($assignment, $data, $person, $rotation, $service, $miniComponent, $reviewAssignment) {
                $this->lockCurrentAssessmentVersion($assignment->distribution_version_id);
                DB::table('students')->where('id', $data['student_id'])->lockForUpdate()->first();
                $current = $service->assignments($rotation->course_id, $rotation->academic_year_id, [(int) $data['student_id']]);
                $checkpoint = $miniComponent->mini_osce_mode === 'direct'
                    ? $service->checkpointAssignments($current)->firstWhere('id', $assignment->id)
                    : $service->assignmentsAtWeek($current, 12)->first();
                abort_unless($checkpoint && (int) $checkpoint->supervisor_id === (int) $person->id
                    && (int) $checkpoint->id === (int) $assignment->id, 403, 'Only the assigned checkpoint supervisor may record Mini OSCE.');
                $week = $miniComponent->mini_osce_mode === 'direct'
                    ? (in_array(6, range((int) $checkpoint->rotationBlock->from_week, (int) $checkpoint->rotationBlock->to_week), true) ? 6 : 12)
                    : 12;
                $this->assignmentWeek($checkpoint, $week);
                $max = (float) $miniComponent->mini_osce_max_score;
                if ($max <= 0) throw ValidationException::withMessages(['score' => ["علامة الميني أوسكي يجب أن تكون بين 0 و {$max}."]]);
                $this->assertReviewGradeOpen($assignment);
                $key = ['student_id' => $data['student_id'], 'rotation_block_id' => $checkpoint->rotation_block_id, 'distribution_version_id' => $checkpoint->distribution_version_id];
                $old = DB::table('clinical_mini_osce_scores')->where($key)->lockForUpdate()->first();
                $max = (float) ($old?->max_score ?? $max);
                if (! ($data['clear'] ?? false) && (float) $data['score'] > $max) {
                    throw ValidationException::withMessages(['score' => [app()->getLocale() === 'ar' ? 'العلامة خارج الحد المسموح للميني أوسكي.' : 'The score exceeds the Mini OSCE maximum.']]);
                }
                if ($reviewAssignment) {
                    if ($old) {
                        abort_unless((int) ($data['mini_score_id'] ?? 0) === (int) $old->id, 409, app()->getLocale() === 'ar' ? 'توجد علامة مسبقة. حدّث الصفحة قبل التعديل.' : 'A score already exists. Reload before editing.');
                        $entryPolicy = app(\App\Services\ClinicalReviewEntry::class);
                        $entryPolicy->assertEditable($old, auth()->id(), $data['revision'] ?? null, ! ($data['clear'] ?? false) && $entryPolicy->mayCorrectSupervisor(auth()->user()));
                        $entryPolicy->assertCorrectionReason($old, auth()->id(), $data['correction_reason'] ?? null);
                    } else {
                        abort_if(! empty($data['mini_score_id']), 409);
                    }
                }
                if ($old && ($old->superseded_at || (int) $old->entered_by_person_id !== (int) $person->id)) throw ValidationException::withMessages(['score' => ['توجد علامة سابقة تتطلب مراجعة إدارة التقييمات.']]);
                if ($reviewAssignment && ($data['clear'] ?? false)) {
                    // The complete prior row remains in the audit; remove only this owned checkpoint from calculation.
                    AuditLog::create(['user_id' => auth()->id(), 'action' => 'grade.mini_osce.review.cleared',
                        'entity_type' => \App\Models\Course::class, 'entity_id' => $rotation->course_id,
                        'changes' => ['before' => (array) $old, 'after' => null, 'mode' => $miniComponent->mini_osce_mode]]);
                    DB::table('clinical_mini_osce_scores')->where('id', $old->id)->delete();
                    return ['score' => null, 'max_score' => $max];
                }
                DB::table('clinical_mini_osce_scores')->updateOrInsert($key, ['entered_by_person_id' => $person->id,
                    'recorded_by_user_id' => $old && $reviewAssignment ? $old->recorded_by_user_id : auth()->id(),
                    'recording_source' => $old && $reviewAssignment ? $old->recording_source : ($reviewAssignment && (int) $person->user_id !== (int) auth()->id() ? 'review' : 'supervisor'),
                    'score' => round((float) $data['score'], 2), 'max_score' => $old?->max_score ?? $max, 'created_at' => $old?->created_at ?? now(), 'updated_at' => now()]);
                AuditLog::create(['user_id' => auth()->id(), 'action' => 'grade.mini_osce.recorded', 'entity_type' => \App\Models\Course::class, 'entity_id' => $rotation->course_id, 'changes' => [...$key, 'previous' => $old?->score, 'current' => $data['score'], 'mode' => $miniComponent->mini_osce_mode, 'recorded_by_user_id' => $old?->recorded_by_user_id, 'recording_source' => $old?->recording_source, 'mini_score_id' => $old?->id, 'correction_reason' => $data['correction_reason'] ?? null]]);
                return ['score' => round((float) $data['score'], 2), 'max_score' => $max];
            });
        }
        $periodAssignments = $this->periodAssignments($assignment);
        abort_unless($assignment->rotation_block_id && $periodAssignments->contains('student_id', (int) $data['student_id']), 403);
        $assignment->loadMissing('rotationBlock.rotation.course.assessmentComponents');
        $rotation = $assignment->rotationBlock?->rotation;
        $course = $rotation?->course;
        $max = (float) ($course?->assessmentComponents?->firstWhere('code', 'clinical')?->mini_osce_max_score ?? 0);
        if ($max <= 0 || (float) $data['score'] > $max) {
            throw ValidationException::withMessages(['score' => ["علامة الميني أوسكي يجب أن تكون بين 0 و {$max}."]]);
        }
        $this->assignmentPeriod($assignment);
        DB::transaction(function () use ($data, $assignment, $periodAssignments, $person, $course, $rotation, $max) {
            $this->lockCurrentAssessmentVersion($assignment->distribution_version_id);
            $locked = GradeEntry::query()->whereHas('enrollment', fn ($query) => $query
                ->where('student_id', $data['student_id'])->where('course_id', $course->id)
                ->where('academic_year_id', $rotation->academic_year_id))
                ->whereIn('status', ['submitted', 'approved', 'published', 'locked'])->exists();
            if ($locked) throw ValidationException::withMessages(['score' => ['لا يمكن تعديل الميني أوسكي بعد إرسال كشف العلامات.']]);
            DB::table('students')->where('id', $data['student_id'])->lockForUpdate()->first();
            $startWeek = (int) $periodAssignments->min(fn (StudentClinicalAssignment $item) => $item->rotationBlock?->from_week);
            $endWeek = (int) $periodAssignments->max(fn (StudentClinicalAssignment $item) => $item->rotationBlock?->to_week);
            $periodScores = DB::table('clinical_mini_osce_scores as score')
                ->join('rotation_blocks as block', 'block.id', '=', 'score.rotation_block_id')
                ->where('score.student_id', $data['student_id'])
                ->where('score.distribution_version_id', $assignment->distribution_version_id)
                ->whereNull('score.superseded_at')
                ->where('block.rotation_id', $rotation->id)
                ->where('block.from_week', '<=', $endWeek)
                ->where('block.to_week', '>=', $startWeek)
                ->get(['score.*']);
            if ($periodScores->count() > 1 || ($periodScores->count() === 1
                && (int) $periodScores->first()->entered_by_person_id !== (int) $person->id)) {
                throw ValidationException::withMessages(['score' => ['يوجد تعارض في علامة الميني أوسكي لهذه الفترة. يجب حسمه من شاشة إدارة التقييمات قبل الرصد.']]);
            }
            $previous = $periodScores->first();
            $key = [
                'student_id' => $data['student_id'],
                'rotation_block_id' => $previous?->rotation_block_id ?: $periodAssignments->first()->rotation_block_id,
                'distribution_version_id' => $assignment->distribution_version_id,
                'entered_by_person_id' => $person->id,
            ];
            $old = DB::table('clinical_mini_osce_scores')->where($key)->lockForUpdate()->first();
            if ($old?->superseded_at) {
                throw ValidationException::withMessages(['score' => ['هذه العلامة متجاوزة بقرار إداري. راجع إدارة التقييمات بدل تعديلها.']]);
            }
            if ($old && (float) $data['score'] > (float) $old->max_score) {
                throw ValidationException::withMessages(['score' => ['العلامة تتجاوز سقف الميني أوسكي المحفوظ لهذه الفترة.']]);
            }
            DB::table('clinical_mini_osce_scores')->updateOrInsert($key, [
                'recorded_by_user_id' => auth()->id(),
                'recording_source' => 'supervisor',
                'score' => round((float) $data['score'], 2),
                'max_score' => $old?->max_score ?? $max,
                'created_at' => $old?->created_at ?? now(),
                'updated_at' => now(),
            ]);
            AuditLog::create([
                'user_id' => auth()->id(), 'action' => 'grade.mini_osce.recorded',
                'entity_type' => \App\Models\Course::class, 'entity_id' => $course->id,
                'changes' => ['student_id' => $data['student_id'], 'rotation_block_id' => $key['rotation_block_id'],
                    'distribution_version_id' => $key['distribution_version_id'],
                    'previous' => $old?->score, 'current' => round((float) $data['score'], 2)],
            ]);
        });

        return ['score' => round((float) $data['score'], 2), 'max_score' => $max];
    }

    /** A final OSCE mark belongs to a course/year grade entry, never to a weekly assessment. */
    public function osceGroups(Request $request): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $assignments = StudentClinicalAssignment::query()
            ->where('supervisor_id', $person->id)
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,batch_year,photo_url',
                'studentSubgroup.group', 'rotationBlock.rotation.academicYear',
                'rotationBlock.rotation.course.assessmentComponents', 'rotationBlock.rotation.clinicalPeriod', 'trainingSite:id,name_ar,name_en',
            ])->orderByDesc('id')->get()->filter(function (StudentClinicalAssignment $assignment) {
                $osce = $assignment->rotationBlock?->rotation?->course?->assessmentComponents?->firstWhere('code', 'osce');
                return $osce && (float) $osce->max_score > 0 && $osce->osce_entry_mode !== 'assistant';
            })->values();

        return ApiResponse::success(['assignments' => $assignments]);
    }

    public function osceRoster(Request $request): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate(['assignment_id' => ['required', 'integer']]);
        $assignment = $this->ownedPublishedAssignment($person, (int) $data['assignment_id']);
        [$course, $yearId, $maxScore] = $this->osceContext($assignment);
        $students = $this->osceAssignmentGroupQuery($assignment, $course->id, $yearId)
            ->with('student:id,university_number,full_name_ar,full_name_en,photo_url')
            ->orderBy('student_id')->get()->pluck('student')->filter()->unique('id')->values();
        $entries = GradeEntry::query()->with('enrollment:id,student_id,course_id,academic_year_id')
            ->whereHas('enrollment', fn ($query) => $query->where('course_id', $course->id)
                ->where('academic_year_id', $yearId)->whereIn('student_id', $students->pluck('id')))
            ->get()->keyBy(fn (GradeEntry $entry) => $entry->enrollment->student_id);

        return ApiResponse::success([
            'course' => $course->only(['id', 'code', 'name_ar', 'name_en']),
            'academic_year_id' => $yearId,
            'max_score' => $maxScore,
            'entry_mode' => $course->assessmentComponents->firstWhere('code', 'osce')?->osce_entry_mode ?: 'legacy_shared',
            'students' => $students->map(fn ($student) => [
                'student' => $student,
                'osce_score' => $entries->get($student->id)?->osce_score,
                'grade_status' => $entries->get($student->id)?->status,
            ])->values(),
        ]);
    }

    public function recordOsce(Request $request): JsonResponse
    {
        [, $person] = $this->supervisorIdentity($request);
        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'osce_score' => ['required', 'numeric', 'min:0'],
        ]);
        $assignment = $this->ownedPublishedAssignment($person, (int) $data['assignment_id']);
        [$course, $yearId, $maxScore] = $this->osceContext($assignment);
        abort_unless($this->osceAssignmentGroupQuery($assignment, $course->id, $yearId)
            ->where('student_id', $data['student_id'])->exists(), 403);
        if ((float) $data['osce_score'] > $maxScore) {
            throw ValidationException::withMessages(['osce_score' => ["علامة OSCE لهذا المساق يجب أن تكون من 0 إلى {$maxScore}."]]);
        }

        $grade = DB::transaction(function () use ($course, $yearId, $data, $person) {
            $enrollment = StudentCourseEnrollment::firstOrCreate(
                ['student_id' => $data['student_id'], 'course_id' => $course->id, 'academic_year_id' => $yearId, 'semester' => 'FIRST'],
                ['status' => 'enrolled'],
            );
            $grade = GradeEntry::query()->where('student_course_enrollment_id', $enrollment->id)->lockForUpdate()->first();
            if ($grade && in_array($grade->status, ['submitted', 'approved', 'published', 'locked'], true)) {
                throw ValidationException::withMessages(['osce_score' => ['لا يمكن تغيير OSCE بعد إرسال كشف العلامات أو اعتماده.']]);
            }

            $old = $grade?->osce_score;
            $osce = round((float) $data['osce_score'], 2);
            $grade ??= new GradeEntry(['student_course_enrollment_id' => $enrollment->id, 'max_score' => 100, 'status' => 'draft', 'prepared_by_user_id' => auth()->id()]);
            $grade->osce_score = $osce;
            $mode = $course->assessmentComponents->firstWhere('code', 'osce')?->osce_entry_mode;
            $committee = $mode === 'committee'
                ? Person::query()->whereIn('id', StudentClinicalAssignment::query()
                    ->where('student_id', $data['student_id'])
                    ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
                    ->whereHas('rotationBlock.rotation', fn ($query) => $query->where('course_id', $course->id)->where('academic_year_id', $yearId))
                    ->whereNotNull('supervisor_id')->distinct()->pluck('supervisor_id'))
                    ->get(['id', 'full_name_ar', 'full_name_en'])->toArray()
                : null;
            $grade->osce_recorded_by_user_id = auth()->id();
            $grade->osce_committee_snapshot = $committee;
            $grade->score = $grade->clinical_score !== null && $grade->written_score !== null
                ? round((float) $grade->clinical_score + $osce + (float) $grade->written_score, 2)
                : null;
            $grade->save();
            AuditLog::create([
                'user_id' => auth()->id(), 'action' => 'grade.osce.recorded',
                'entity_type' => GradeEntry::class, 'entity_id' => $grade->id,
                'changes' => ['previous' => $old, 'current' => $osce, 'course_id' => $course->id, 'academic_year_id' => $yearId,
                    'entry_mode' => $mode ?: 'legacy_shared', 'committee' => $committee, 'recorder_person_id' => $person->id],
            ]);

            return $grade;
        });

        return ApiResponse::success(['osce_score' => $grade->osce_score, 'grade_status' => $grade->status], 'Final OSCE score saved.');
    }

    private function osceContext(StudentClinicalAssignment $assignment): array
    {
        $assignment->loadMissing('rotationBlock.rotation.course.assessmentComponents');
        $course = $assignment->rotationBlock?->rotation?->course;
        $yearId = $assignment->rotationBlock?->rotation?->academic_year_id;
        abort_unless($course && $yearId, 422, 'The assignment must have a course and academic year.');
        $component = $course->assessmentComponents->firstWhere('code', 'osce');
        abort_unless($component && (float) $component->max_score > 0 && $component->osce_entry_mode !== 'assistant', 403, 'OSCE entry is not assigned to this supervisor.');

        return [$course, (int) $yearId, (float) $component->max_score];
    }

    private function ownedPublishedAssignment(Person $person, int $assignmentId): StudentClinicalAssignment
    {
        return StudentClinicalAssignment::query()->whereKey($assignmentId)
            ->where('supervisor_id', $person->id)
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
            ->firstOrFail();
    }

    /** Final OSCE spans the supervisor's current course/subgroup assignment, not one weekly rotation block. */
    private function osceAssignmentGroupQuery(StudentClinicalAssignment $assignment, int $courseId, int $yearId)
    {
        $periodId = $assignment->rotationBlock?->rotation?->clinical_period_id;
        return StudentClinicalAssignment::query()
            ->where('supervisor_id', $assignment->supervisor_id)
            ->where('student_subgroup_id', $assignment->student_subgroup_id)
            ->when($assignment->student_subgroup_id === null, fn ($query) => $query->where('training_site_id', $assignment->training_site_id))
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
            ->whereHas('rotationBlock.rotation', fn ($query) => $query->where('course_id', $courseId)->where('academic_year_id', $yearId)
                ->when($periodId, fn ($q) => $q->where('clinical_period_id', $periodId), fn ($q) => $q->whereNull('clinical_period_id')));
    }

    private function persistWeeklyAssessment(
        StudentClinicalAssignment $studentAssignment,
        Person $person,
        ClinicalAssessmentTemplate $template,
        ?int $week,
        Carbon $weekStart,
        Carbon $weekEnd,
        array $snapshot,
        float $score,
        float $entryMax,
        ?string $notes,
        string $batchUuid,
        WorkflowTransitionService $workflow,
        string $kind = 'weekly',
        string $recordingSource = 'supervisor',
    ): ClinicalAssessment {
        // The assessment covers the full period, while its session must stay
        // inside the canonical distribution block used for persistence.
        [, $blockEnd] = $this->assignmentDateRange($studentAssignment);
        $session = $this->resolveSession($studentAssignment, $kind === 'period' && $blockEnd
            ? $blockEnd->toDateString() : $weekEnd->toDateString());
        // Serialize writes for a student, including requests arriving against
        // different distribution revisions at nearly the same time.
        DB::table('students')->where('id', $studentAssignment->student_id)->lockForUpdate()->first();
        $currentAssignmentIds = StudentClinicalAssignment::query()
            ->where('distribution_version_id', $studentAssignment->distribution_version_id)
            ->where('student_id', $studentAssignment->student_id)
            ->whereHas('rotationBlock', fn ($query) => $query
                ->where('rotation_id', $studentAssignment->rotationBlock?->rotation_id))
            ->pluck('id');
        $otherOfficial = ClinicalAssessment::query()
            ->whereIn('student_clinical_assignment_id', $currentAssignmentIds)
            ->where('student_id', $studentAssignment->student_id)
            ->where('assessment_kind', $kind)->where('evaluation_week', $week)
            ->whereIn('status', ['submitted', 'approved'])
            ->when($kind === 'period', fn ($query) => $query
                ->whereDate('week_start', '<=', $weekEnd->toDateString())
                ->whereDate('week_end', '>=', $weekStart->toDateString()))
            ->exists();
        if ($otherOfficial) {
            throw ValidationException::withMessages(['assessments' => ['يوجد تقييم مرسل أو معتمد لهذا الطالب في هذا الموعد، وقد يكون من مشرف آخر. راجع سجل التقييمات قبل الرصد.']]);
        }
        $slot = $this->assessmentContinuity->forSlot(
            $studentAssignment, (int) $studentAssignment->student_id, (int) $person->id,
            $kind, $week, $weekStart, $weekEnd,
        );
        if ((clone $slot)->whereIn('status', ['submitted', 'approved'])->exists()) {
            throw ValidationException::withMessages(['assessments' => ['يوجد تقييم مرسل أو معتمد مسبقاً لهذا الطالب في الموعد المحدد.']]);
        }
        $assessment = $slot->whereIn('status', ['draft', 'returned'])->latest('id')->lockForUpdate()->first();

        $values = [
            'student_id' => $studentAssignment->student_id,
            'clinical_session_id' => $session->id,
            'evaluator_person_id' => $person->id,
            'assessment_template_id' => $template->id,
            'student_clinical_assignment_id' => $studentAssignment->id,
            'evaluation_week' => $week,
            'assessment_kind' => $kind,
            'period_guard' => $kind === 'period' ? 1 : null,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'assessment_batch_uuid' => $batchUuid,
            'score' => $score,
            'max_score' => $entryMax,
            'criteria_scores' => $snapshot,
            'notes' => $notes,
            'status' => 'submitted',
            'submitted_at' => now(),
            'recorded_by_user_id' => auth()->id(),
            'recording_source' => (int) $person->user_id === (int) auth()->id() ? 'supervisor' : $recordingSource,
        ];

        if ($assessment) {
            // Keep the current workflow state until the transition service has
            // recorded the returned/draft -> submitted transition. Updating
            // status first makes the service see submitted -> submitted and
            // rejects legitimate resubmissions.
            $assessment->update(collect($values)->except(['status', 'submitted_at'])->all());
            $workflow->transition($assessment->fresh(), 'submitted');
            $assessment->newQuery()->whereKey($assessment->id)->update(['submitted_at' => now()]);
            return $assessment->fresh();
        }

        $assessment = ClinicalAssessment::create($values);
        WorkflowTransitionLog::create([
            'entity_type' => ClinicalAssessment::class,
            'entity_id' => $assessment->id,
            'from_state' => null,
            'to_state' => 'submitted',
            'user_id' => auth()->id(),
        ]);
        return $assessment;
    }

    private function validatedTotalScore(StudentClinicalAssignment $assignment, int $templateId, mixed $rawScore, ?int $week, int $evaluatorPersonId, string $kind, Carbon $weekStart, Carbon $weekEnd): array
    {
        $assignment->loadMissing('rotationBlock.rotation.course.assessmentComponents', 'student');
        $courseId = $assignment->rotationBlock?->rotation?->course_id;
        $batchYear = $assignment->student?->batch_year;
        $template = ClinicalAssessmentTemplate::query()->whereKey($templateId)->where('is_active', true)->with('criteria')->firstOrFail();
        $expected = ClinicalAssessmentTemplate::currentForCourse($courseId, $batchYear);
        if (! $expected || (int) $expected->id !== (int) $template->id) {
            throw ValidationException::withMessages(['template_id' => ['نموذج التقييم المحدد ليس النموذج المعتمد لهذا المساق والدفعة. حدّث الصفحة ثم أعد المحاولة.']]);
        }
        $score = round((float) $rawScore, 2);
        $component = $assignment->rotationBlock?->rotation?->course?->assessmentComponents?->firstWhere('code', 'clinical');
        $existingMax = $this->assessmentContinuity->forSlot(
            $assignment, (int) $assignment->student_id, $evaluatorPersonId,
            $kind, $week, $weekStart, $weekEnd,
        )->latest('id')
            ->value('max_score');
        $entryMax = (float) ($existingMax ?? $component?->entry_max_score ?? $template->total_score);
        if ($entryMax <= 0 || $score < 0 || $score > $entryMax) {
            throw ValidationException::withMessages(['score' => ["يجب أن تكون العلامة بين 0 و {$entryMax}."]]);
        }
        $snapshot = $template->criteria->map(fn ($criterion) => [
                'criterion_id' => $criterion->id,
                'code' => $criterion->code,
                'name_ar' => $criterion->name_ar,
                'name_en' => $criterion->name_en,
                'max_score' => (float) $criterion->max_score,
            ])->values()->all();

        return [$template, $snapshot, $score, $entryMax];
    }

    private function assessmentKind(StudentClinicalAssignment $assignment, mixed $week): string
    {
        $assignment->loadMissing('rotationBlock.rotation.course.assessmentComponents');
        $clinical = $assignment->rotationBlock?->rotation?->course?->assessmentComponents?->firstWhere('code', 'clinical');
        $kind = $clinical?->assessment_frequency === 'period' ? 'period' : 'weekly';
        if (($kind === 'weekly' && ! $week) || ($kind === 'period' && $week !== null)) {
            throw ValidationException::withMessages(['evaluation_week' => ['اختيار الأسبوع لا يطابق طريقة التقييم المحددة في خطة المساق.']]);
        }
        return $kind;
    }

    private function assignmentPeriod(StudentClinicalAssignment $assignment): array
    {
        [$start, $end] = $this->assignmentDateRange($assignment);
        $periodAssignments = $this->periodAssignments($assignment);
        foreach ($periodAssignments as $item) {
            [$itemStart, $itemEnd] = $this->assignmentDateRange($item);
            if ($itemStart && (! $start || $itemStart->lt($start))) $start = $itemStart;
            if ($itemEnd && (! $end || $itemEnd->gt($end))) $end = $itemEnd;
        }
        if (! $start || ! $end || $start->isFuture()) {
            throw ValidationException::withMessages(['assignment_id' => ['فترة التدريب لم تبدأ بعد أو لا تحتوي تواريخ معتمدة.']]);
        }
        return [$start, $end];
    }

    private function assignmentWeek(StudentClinicalAssignment $assignment, int $week): array
    {
        $assignment->loadMissing('rotationBlock.rotation', 'distributionVersion.breaks');
        $block = $assignment->rotationBlock;
        $rotation = $block?->rotation;
        if (! $rotation?->start_date || $week < (int) $block->from_week || $week > (int) $block->to_week) {
            throw ValidationException::withMessages(['evaluation_week' => ['الأسبوع المحدد ليس ضمن فترة تكليف المجموعة.']]);
        }
        $start = Carbon::parse($this->dateCalculator->calculateBlockStartDate($rotation->start_date, $week, $assignment->distributionVersion?->breaks ?? []))->startOfDay();
        $clinicalStart = Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, $week, $assignment->distributionVersion?->breaks ?? []))->startOfDay();
        if ($clinicalStart->isFuture()) {
            throw ValidationException::withMessages(['evaluation_week' => ['لا يمكن رصد تقييم لأسبوع لم يبدأ بعد.']]);
        }
        return [$start, $start->copy()->addDays(6)->endOfDay()];
    }

    private function scheduledDates(Person $person, StudentClinicalAssignment $assignment, ?array $universityDates = null): array
    {
        [$start, $end] = $this->assignmentDateRange($assignment, true);
        if ($universityDates === null) {
            $groupId = (int) ($assignment->studentSubgroup?->student_group_id ?? 0);
            $universityDates = app(UniversityLectureSchedule::class)->datesByGroup(
                [$groupId], $start?->toDateString(), $end?->toDateString(),
            )->get($groupId, collect())->all();
        }
        if ($start && $end) {
            $planned = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->scheduledDates($assignment, $start->toDateString(), $end->toDateString());
            if ($planned !== null) return array_values(array_diff($planned, $universityDates));
        }
        if (! $start || ! $end || ! $assignment->training_site_id || $person->availabilities->isEmpty()) return [];
        $records = $person->availabilities->filter(fn ($row) =>
            (int) $row->training_site_id === (int) $assignment->training_site_id
            && ($row->status ?: 'work') === 'work'
            && (! $row->available_until || $row->available_until->gte($start))
            && (! $row->available_from || $row->available_from->lte($end))
        );
        $dates = [];
        for ($date = $start->copy()->startOfDay(); $date->lte($end); $date->addDay()) {
            if ($this->dateCalculator->isBreakDate($date, $assignment->distributionVersion?->breaks ?? [])) continue;
            if ($records->contains(fn ($row) =>
                $row->day === strtolower($date->format('l'))
                && (! $row->available_from || $row->available_from->lte($date))
                && (! $row->available_until || $row->available_until->gte($date))
            )) $dates[] = $date->toDateString();
        }
        return array_values(array_diff($dates, $universityDates));
    }

    private function evaluationWeeks(StudentClinicalAssignment $assignment): array
    {
        $assignment->loadMissing('rotationBlock.rotation', 'distributionVersion.breaks');
        $block = $assignment->rotationBlock;
        $rotation = $block?->rotation;
        if (! $rotation?->start_date || ! $block?->from_week || ! $block?->to_week) return [];
        $breaks = $assignment->distributionVersion?->breaks ?? [];
        return collect(range((int) $block->from_week, (int) $block->to_week))->map(function (int $week) use ($rotation, $breaks) {
            $start = Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, $week, $breaks));
            return ['number' => $week, 'start_date' => $start->toDateString(), 'end_date' => $start->copy()->addDays(6)->toDateString()];
        })->all();
    }

    private function ensureScheduledSession(Person $person, StudentClinicalAssignment $assignment, string $date): void
    {
        $this->ensureSessionDateWithinAssignment($assignment, $date);
        $groupId = (int) ($assignment->studentSubgroup?->student_group_id ?? 0);
        if (app(UniversityLectureSchedule::class)->hasUniversityLectureOrSession($groupId, $date)) {
            throw ValidationException::withMessages(['session_date' => ['هذا اليوم مخصص لمحاضرة جامعة للمجموعة الرئيسية، ولا يوجد فيه دوام سريري للمجموعة الفرعية.']]);
        }
        if (! in_array(Carbon::parse($date)->toDateString(), $this->scheduledDates($person, $assignment), true)) {
            throw ValidationException::withMessages(['session_date' => ['التاريخ المحدد ليس يوم تدريب معتمداً لهذا المشرف في موقع المجموعة.']]);
        }
    }

    private function supervisorIdentity(Request $request): array
    {
        $user = $request->user();
        abort_unless($user && $user->hasRole('CLINICAL_SUPERVISOR'), 403, 'The clinical supervisor role is required.');

        $person = Person::query()->where('user_id', $user->id)->first()
            ?? Person::query()->where('email', $user->email)->whereNull('user_id')->first();

        if (! $person) {
            $person = Person::create([
                'user_id' => $user->id,
                'full_name_ar' => $user->name,
                'full_name_en' => $user->name,
                'email' => $user->email,
                'is_active' => true,
            ]);
        } elseif (! $person->user_id) {
            $person->update(['user_id' => $user->id]);
        }

        return [$user, $person];
    }

    private function currentAssignments(Person $person)
    {
        return StudentClinicalAssignment::query()
            ->where('supervisor_id', $person->id)
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,academic_level,batch_year,photo_url',
                'studentSubgroup.group',
                'rotationBlock.rotation.academicYear',
                'rotationBlock.rotation.course.assessmentComponents',
                'rotationBlock.rotation.clinicalPeriod',
                'trainingSite:id,name_ar,name_en',
                'department:id,name_ar,name_en',
                'distributionVersion:id,rotation_id,status,is_current',
                'distributionVersion.rotation',
                'distributionVersion.breaks',
                'courseScheduleRow',
            ])->orderBy('rotation_block_id')->orderBy('student_subgroup_id')->orderBy('student_id')->get();
    }

    private function ownedCurrentAssignment(Person $person, int $assignmentId): StudentClinicalAssignment
    {
        return StudentClinicalAssignment::query()
            ->whereKey($assignmentId)->where('supervisor_id', $person->id)
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
            ->firstOrFail();
    }

    private function lockCurrentAssessmentVersion(int $versionId): void
    {
        $version = DistributionVersion::query()->whereKey($versionId)->lockForUpdate()->first();
        if (! $version || $version->status !== 'published' || ! $version->is_current) {
            throw ValidationException::withMessages(['assignment_id' => [
                'تغيّر التوزيع أثناء إرسال العلامات. حدّث الصفحة وتحقق من التكليف قبل إعادة الإرسال.',
            ]]);
        }
    }

    private function assignmentGroupQuery(StudentClinicalAssignment $assignment)
    {
        return StudentClinicalAssignment::query()
            ->where('distribution_version_id', $assignment->distribution_version_id)
            ->where('supervisor_id', $assignment->supervisor_id)
            ->where('rotation_block_id', $assignment->rotation_block_id)
            ->where('training_site_id', $assignment->getRawOriginal('training_site_id'))
            ->where('student_subgroup_id', $assignment->student_subgroup_id);
    }

    private function periodAssignments(StudentClinicalAssignment $assignment): \Illuminate\Support\Collection
    {
        $assignment->loadMissing('rotationBlock.rotation', 'distributionVersion.breaks');
        $candidates = StudentClinicalAssignment::query()
            ->where('distribution_version_id', $assignment->distribution_version_id)
            ->where('supervisor_id', $assignment->supervisor_id)
            ->where('training_site_id', $assignment->training_site_id)
            ->where('student_subgroup_id', $assignment->student_subgroup_id)
            ->whereHas('rotationBlock', fn ($query) => $query->where('rotation_id', $assignment->rotationBlock?->rotation_id))
            ->with(['rotationBlock', 'student:id,batch_year'])->get();
        $period = app(ClinicalAssessmentPeriods::class)->groups($candidates)
            ->first(fn (array $group) => $group['block_ids']->contains((int) $assignment->rotation_block_id));

        return $period['assignments'] ?? collect();
    }

    private function resolveSession(StudentClinicalAssignment $assignment, string $date): ClinicalSession
    {
        $session = ClinicalSession::query()
            ->where('rotation_block_id', $assignment->rotation_block_id)
            ->where('training_site_id', $assignment->training_site_id)
            ->whereDate('session_date', $date)->first();

        return $session ?: ClinicalSession::create([
            'rotation_block_id' => $assignment->rotation_block_id,
            'training_site_id' => $assignment->training_site_id,
            'session_date' => $date,
            'title' => 'Clinical training session',
        ]);
    }

    private function attendanceQrSession(StudentClinicalAssignment $assignment, string $date): ?ClinicalQrAttendanceSession
    {
        $key = implode('|', [
            $assignment->distribution_version_id,
            $assignment->rotation_block_id,
            $assignment->training_site_id,
            $assignment->supervisor_id,
            $assignment->student_subgroup_id ?? 0,
        ]);
        return ClinicalQrAttendanceSession::query()
            ->where('assignment_key', $key)->whereDate('session_date', $date)->first();
    }

    private function ensureSessionDateWithinAssignment(StudentClinicalAssignment $assignment, string $date): void
    {
        [$start, $end] = $this->assignmentDateRange($assignment, true);
        if (! $start || ! $end) {
            return;
        }
        $selected = Carbon::parse($date);

        if ($selected->lt($start) || $selected->gt($end)) {
            throw ValidationException::withMessages([
                'session_date' => [sprintf(
                    'تاريخ الجلسة يجب أن يكون ضمن فترة تكليف المجموعة من %s إلى %s.',
                    $start->toDateString(),
                    $end->toDateString(),
                )],
            ]);
        }
    }

    /** Academic assessment bounds by default; physical duty bounds for the calendar and attendance. */
    private function assignmentDateRange(StudentClinicalAssignment $assignment, bool $clinicalCalendar = false): array
    {
        $assignment->loadMissing('rotationBlock.rotation');
        $block = $assignment->rotationBlock;
        $rotation = $block?->rotation;
        if (! $rotation?->start_date || ! $block?->from_week || ! $block?->to_week) {
            return [null, null];
        }

        $breaks = $assignment->distributionVersion?->breaks ?? [];
        $start = Carbon::parse($clinicalCalendar
            ? $this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks)
            : $this->dateCalculator->calculateBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks))->startOfDay();
        $end = Carbon::parse($clinicalCalendar
            ? $this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks)
            : $this->dateCalculator->calculateBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks))->endOfDay();

        return [$start, $end];
    }
}
