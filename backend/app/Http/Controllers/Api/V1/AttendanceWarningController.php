<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AttendanceRecord;
use App\Models\AttendanceWarningNotification;
use App\Models\AuditLog;
use App\Models\ClinicalFieldAttendanceObservation;
use App\Models\ClinicalUniversityAttendanceRecord;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Services\DepartmentHeadCourseScope;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Traits\ScopesByDepartmentAndLevel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

class AttendanceWarningController extends Controller
{
    use ScopesByDepartmentAndLevel;

    public function __construct(private ClinicalScheduleDateCalculator $dateCalculator) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'student_id' => ['nullable', 'integer', 'exists:students,id'],
            'clinical_period_id' => ['nullable', 'integer', 'exists:clinical_periods,id'],
            'student_group_id' => ['nullable', 'integer', 'exists:student_groups,id'],
            'student_subgroup_id' => ['nullable', 'integer', 'exists:student_subgroups,id'],
            'rotation_ids' => ['nullable', 'array'],
            'rotation_ids.*' => ['integer', 'exists:rotations,id'],
        ]);

        $warnings = $this->summaries($request)
            ->filter(fn (array $summary) => $summary['current_threshold'] !== null)
            ->sortByDesc('absence_percentage')
            ->values();

        return ApiResponse::success($warnings, null, [
            'policy' => [
                'days_per_credit_hour' => 5,
                'warning_thresholds' => [10, 20],
                'counted_status' => 'absent',
                'comparison' => 'greater_than',
            ],
        ]);
    }

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'rotation_id' => ['required', 'integer', 'exists:rotations,id'],
            'threshold_percent' => ['required', 'integer', Rule::in([10, 20])],
            'resend' => ['sometimes', 'boolean'],
        ]);

        $scopeRequest = Request::create('', 'GET', [
            'student_id' => $data['student_id'],
        ]);
        $scopeRequest->setUserResolver(fn () => $request->user());

        $summary = $this->summaries($scopeRequest)
            ->first(fn (array $item) => (int) $item['student']['id'] === (int) $data['student_id']
                && (int) $item['rotation_id'] === (int) $data['rotation_id']);

        if (! $summary) {
            return ApiResponse::error($this->tr('لم يتم العثور على سجل حضور متاح ضمن نطاق صلاحياتك.', 'No attendance record was found within your access scope.'), [], [], 404);
        }

        if ((float) $summary['absence_percentage'] <= (int) $data['threshold_percent']) {
            return ApiResponse::error($this->tr('لا يمكن إرسال الإنذار لأن نسبة الغياب لم تتجاوز الحد المحدد.', 'The warning cannot be sent because the absence rate has not exceeded the selected threshold.'), [], [
                'absence_percentage' => $summary['absence_percentage'],
                'threshold_percent' => (int) $data['threshold_percent'],
            ], 422);
        }

        $alreadySent = AttendanceWarningNotification::query()
            ->where('student_id', $data['student_id'])
            ->where('rotation_id', $data['rotation_id'])
            ->where('threshold_percent', $data['threshold_percent'])
            ->where('delivery_status', 'sent')
            ->exists();

        if ($alreadySent && ! ($data['resend'] ?? false)) {
            return ApiResponse::error($this->tr('سبق إرسال هذا الإنذار. اختر إعادة الإرسال فقط عند الحاجة.', 'This warning was already sent. Use resend only when needed.'), [], [], 409);
        }

        $recipient = $summary['student']['email'];
        $notification = AttendanceWarningNotification::create([
            'student_id' => $data['student_id'],
            'rotation_id' => $data['rotation_id'],
            'academic_year_id' => $summary['academic_year']['id'] ?? null,
            'course_id' => $summary['course']['id'] ?? null,
            'threshold_percent' => $data['threshold_percent'],
            'absent_days' => $summary['absent_days'],
            'total_required_days' => $summary['total_required_days'],
            'absence_percentage' => $summary['absence_percentage'],
            'recipient_email' => $recipient,
            'delivery_status' => 'sending',
            'sent_by_user_id' => $request->user()?->id,
        ]);

        try {
            $subject = (int) $data['threshold_percent'] === 20
                ? 'إنذار غياب سريري عاجل | Urgent Clinical Attendance Warning'
                : 'تنبيه غياب سريري | Clinical Attendance Warning';
            $body = $this->messageBody($summary, (int) $data['threshold_percent']);

            Mail::raw($body, function (Message $message) use ($recipient, $subject) {
                $message->to($recipient)->subject($subject);
            });

            $notification->update([
                'delivery_status' => 'sent',
                'failure_code' => null,
                'sent_at' => now(),
            ]);

            $this->audit($request, $notification, 'attendance_warning.sent');

            return ApiResponse::success([
                'id' => $notification->id,
                'recipient_email' => $recipient,
                'threshold_percent' => (int) $data['threshold_percent'],
                'sent_at' => $notification->fresh()->sent_at?->toIso8601String(),
            ], $this->tr('تم إرسال إنذار الغياب إلى البريد الجامعي للطالب.', 'The attendance warning was sent to the student university email.'));
        } catch (Throwable $exception) {
            report($exception);
            $notification->update([
                'delivery_status' => 'failed',
                'failure_code' => 'mail_transport_failed',
            ]);
            $this->audit($request, $notification, 'attendance_warning.failed');

            return ApiResponse::error(
                $this->tr('تعذر إرسال الإنذار عبر البريد الجامعي. لم يتم اعتبار الإنذار مرسلاً؛ تحقق من إعدادات البريد أو حاول لاحقاً.', 'The warning could not be delivered by email and was not marked as sent. Check the mail configuration or try again later.'),
                [],
                [],
                502,
            );
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private function summaries(Request $request): Collection
    {
        $query = app(DepartmentHeadCourseScope::class)->throughRotation(AttendanceRecord::query(), 'session.rotationBlock.rotation')
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,university_email,academic_level',
                'session:id,rotation_block_id,training_site_id,session_date',
                'session.trainingSite:id,name_ar,name_en',
                'session.rotationBlock:id,rotation_id,department_id',
                'session.rotationBlock.rotation:id,academic_year_id,course_id,academic_level,name,code',
                'session.rotationBlock.rotation.course:id,code,name_ar,name_en,credit_hours',
                'session.rotationBlock.rotation.academicYear:id,code,start_date,end_date',
                'session.rotationBlock.rotation.clinicalPeriod:id,academic_year_id,code,name_ar,name_en,sequence',
            ])
            ->whereHas('session.rotationBlock.rotation.course');

        $query->whereIn('student_id', $this->applyStudentAccessScope(Student::query())->select('students.id'));

        $departmentId = $this->getClinicalOperationsDepartmentId();
        if ($departmentId) {
            $query->whereHas('session.rotationBlock', fn ($block) => $block->where('department_id', $departmentId));
        }

        $user = $request->user();
        $roles = $user?->roles()->pluck('code') ?? collect();
        if ($this->isSupervisorOnly($roles)) {
            $personId = $user?->person?->id;
            $studentIds = StudentClinicalAssignment::query()
                ->where('supervisor_id', $personId ?: 0)
                ->whereHas('distributionVersion', fn ($distribution) => $distribution->where('status', 'published')->where('is_current', true))
                ->pluck('student_id');
            $query->whereIn('student_id', $studentIds);
        }

        $query
            ->when($request->filled('student_id'), fn ($q) => $q->where('student_id', $request->integer('student_id')))
            ->when($request->filled('course_id'), fn ($q) => $q->whereHas('session.rotationBlock.rotation', fn ($rotation) => $rotation->where('course_id', $request->integer('course_id'))))
            ->when($request->filled('academic_year_id'), fn ($q) => $q->whereHas('session.rotationBlock.rotation', fn ($rotation) => $rotation->where('academic_year_id', $request->integer('academic_year_id'))));
        $query->when($request->filled('clinical_period_id'), fn ($q) => $q->whereHas('session.rotationBlock.rotation', fn ($rotation) => $rotation->where('clinical_period_id', $request->integer('clinical_period_id'))));
        $query->when($request->filled('rotation_ids'), fn ($q) => $q->whereHas('session.rotationBlock', fn ($block) => $block->whereIn('rotation_id', $request->input('rotation_ids', []))));

        $records = $query->get()->filter(fn (AttendanceRecord $record) => $record->student
            && $record->session?->session_date
            && $record->session?->rotationBlock?->rotation?->course);

        $recordKeys = $records->map(function (AttendanceRecord $record) {
            $rotation = $record->session->rotationBlock->rotation;

            return [(int) $record->student_id, (int) $rotation->id];
        });

        // Campus attendance may be a student's first recorded session in a rotation.
        // Seed the summary from the authoritative current assignments, not hospital records alone.
        $assignmentQuery = StudentClinicalAssignment::query()
            ->whereIn('student_id', $this->applyStudentAccessScope(Student::query())->select('students.id'))
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
            ->whereHas('rotationBlock.rotation.course')
            ->with([
                'student:id,university_number,full_name_ar,full_name_en,university_email,academic_level',
                'studentSubgroup:id,student_group_id',
                'rotationBlock:id,rotation_id,department_id,from_week,to_week',
                'rotationBlock.rotation:id,academic_year_id,course_id,clinical_period_id,name,start_date',
                'rotationBlock.rotation.course:id,code,name_ar,name_en,credit_hours',
                'rotationBlock.rotation.academicYear:id,code,start_date,end_date',
                'rotationBlock.rotation.clinicalPeriod:id,academic_year_id,code,name_ar,name_en,sequence',
                'distributionVersion.breaks',
            ]);
        if ($departmentId) {
            $assignmentQuery->whereHas('rotationBlock', fn ($block) => $block->where('department_id', $departmentId));
        }
        if ($this->isSupervisorOnly($roles)) {
            $assignmentQuery->where('supervisor_id', $user?->person?->id ?: 0);
        }
        $assignmentQuery
            ->when($request->filled('student_group_id'), fn ($q) => $q->whereHas('studentSubgroup', fn ($subgroup) => $subgroup->where('student_group_id', $request->integer('student_group_id'))))
            ->when($request->filled('student_subgroup_id'), fn ($q) => $q->where('student_subgroup_id', $request->integer('student_subgroup_id')))
            ->when($request->filled('rotation_ids'), fn ($q) => $q->whereHas('rotationBlock', fn ($block) => $block->whereIn('rotation_id', $request->input('rotation_ids', []))));
        $assignmentQuery
            ->when($request->filled('student_id'), fn ($q) => $q->where('student_id', $request->integer('student_id')))
            ->when($request->filled('course_id'), fn ($q) => $q->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation->where('course_id', $request->integer('course_id'))))
            ->when($request->filled('academic_year_id'), fn ($q) => $q->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation->where('academic_year_id', $request->integer('academic_year_id'))))
            ->when($request->filled('clinical_period_id'), fn ($q) => $q->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation->where('clinical_period_id', $request->integer('clinical_period_id'))));
        $currentAssignments = $assignmentQuery->get();
        if ($request->filled('student_group_id') || $request->filled('student_subgroup_id')) {
            $visiblePairs = $currentAssignments->map(fn (StudentClinicalAssignment $assignment) => $assignment->student_id.'|'.$assignment->rotationBlock?->rotation_id)->flip();
            $records = $records->filter(fn (AttendanceRecord $record) => $visiblePairs->has($record->student_id.'|'.$record->session?->rotationBlock?->rotation_id))->values();
            $recordKeys = $records->map(fn (AttendanceRecord $record) => [(int) $record->student_id, (int) $record->session->rotationBlock->rotation_id]);
        }
        // Resolve every current assignment for only the students in this filtered view.
        // Keeping all of a visible student's assignments still prevents misattribution when rotations overlap.
        $mappingAssignments = StudentClinicalAssignment::query()
            ->whereIn('student_id', $records->pluck('student_id')->merge($currentAssignments->pluck('student_id'))->unique())
            ->whereIn('student_id', $this->applyStudentAccessScope(Student::query())->select('students.id'))
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true))
            ->with(['studentSubgroup:id,student_group_id', 'rotationBlock:id,rotation_id,from_week,to_week',
                'rotationBlock.rotation:id,academic_year_id,start_date', 'distributionVersion.breaks'])
            ->get()->groupBy('student_id');
        $assignmentByPair = $currentAssignments->filter(fn (StudentClinicalAssignment $assignment) => $assignment->student && $assignment->rotationBlock?->rotation?->course)
            ->keyBy(fn (StudentClinicalAssignment $assignment) => $assignment->student_id.'|'.$assignment->rotationBlock->rotation_id);
        $keys = collect($recordKeys->all())->merge($assignmentByPair->map(fn (StudentClinicalAssignment $assignment) => [
            (int) $assignment->student_id, (int) $assignment->rotationBlock->rotation_id,
        ])->values());
        $allowedPairs = $keys->map(fn (array $pair) => implode('|', $pair))->unique()->flip();
        $campusRecords = ClinicalUniversityAttendanceRecord::query()
            ->whereIn('student_id', $keys->pluck(0)->unique())->whereNotNull('status')
            ->whereHas('session', fn ($session) => $session->approved())
            ->whereHas('session.lecture')
            ->when($request->filled('student_group_id'), fn ($q) => $q->whereHas('session.lecture', fn ($lecture) => $lecture->where('student_group_id', $request->integer('student_group_id'))))
            ->with(['session.lecture:id,student_group_id,title,starts_at', 'session.lecture.group:id,academic_year_id'])
            ->get()->map(function (ClinicalUniversityAttendanceRecord $record) use ($mappingAssignments, $allowedPairs) {
                $lecture = $record->session?->lecture;
                $date = $record->session?->session_date?->toDateString();
                if (! $lecture || ! $date) {
                    return null;
                }
                $matching = ($mappingAssignments->get($record->student_id) ?? collect())->filter(function (StudentClinicalAssignment $assignment) use ($lecture, $date) {
                    $block = $assignment->rotationBlock;
                    $rotation = $block?->rotation;
                    if (! $rotation?->start_date || ! $block?->from_week || ! $block?->to_week
                        || (int) $assignment->studentSubgroup?->student_group_id !== (int) $lecture->student_group_id
                        || (int) $rotation->academic_year_id !== (int) $lecture->group?->academic_year_id) {
                        return false;
                    }
                    $breaks = $assignment->distributionVersion?->breaks ?? [];
                    if ($this->dateCalculator->isBreakDate($date, $breaks)) {
                        return false;
                    }
                    $start = $this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks);
                    $end = $this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks);

                    return $date >= $start && $date <= $end;
                })->map(fn (StudentClinicalAssignment $assignment) => $assignment->rotationBlock->rotation_id)->unique()->values();
                // Never attribute a lecture to the wrong course when an assignment is ambiguous.
                if ($matching->count() !== 1) {
                    return null;
                }
                $key = $record->student_id.'|'.$matching->first();

                return $allowedPairs->has($key) ? ['key' => $key, 'record' => $record] : null;
            })->filter()->groupBy('key')->map(fn (Collection $items) => $items->pluck('record'));

        $fieldObservations = ClinicalFieldAttendanceObservation::query()
            ->whereIn('student_id', $keys->pluck(0)->unique())
            ->whereIn('student_subgroup_id', $currentAssignments->pluck('student_subgroup_id')->unique())
            ->whereIn('rotation_id', $keys->pluck(1)->unique())
            ->whereHas('form', fn ($form) => $form->whereNotNull('submitted_at')->whereColumn('clinical_field_forms.revision', 'clinical_field_attendance_observations.revision'))
            ->with(['trainingSite:id,name_ar,name_en', 'form:id,reference_number'])
            ->orderBy('visit_date')->get()
            ->groupBy(fn (ClinicalFieldAttendanceObservation $observation) => $observation->student_id.'|'.$observation->rotation_id);

        $history = AttendanceWarningNotification::query()
            ->whereIn('student_id', $keys->pluck(0)->unique())
            ->whereIn('rotation_id', $keys->pluck(1)->unique())
            ->where('delivery_status', 'sent')
            ->latest('sent_at')
            ->get()
            ->groupBy(fn (AttendanceWarningNotification $item) => $item->student_id.'|'.$item->rotation_id.'|'.$item->threshold_percent)
            ->map(fn (Collection $items) => $items->first());

        $hospitalGroups = $records->groupBy(function (AttendanceRecord $record) {
            $rotation = $record->session->rotationBlock->rotation;

            return $record->student_id.'|'.$rotation->id;
        });

        return $hospitalGroups->keys()->merge($campusRecords->keys())->unique()
            ->map(function (string $key) use ($history, $campusRecords, $hospitalGroups, $assignmentByPair, $fieldObservations) {
                $group = $hospitalGroups->get($key) ?? collect();
                /** @var AttendanceRecord $first */
                $first = $group->first();
                $assignment = $assignmentByPair->get($key);
                $student = $first?->student ?? $assignment?->student;
                $rotation = $first?->session?->rotationBlock?->rotation ?? $assignment?->rotationBlock?->rotation;
                if (! $student || ! $rotation?->course) {
                    return null;
                }
                $course = $rotation->course;
                $campus = $campusRecords->get($key) ?? collect();
                $requiredDays = max(0, (int) $course->credit_hours * 5);

                if ($requiredDays === 0) {
                    return null;
                }

                $dailyRecords = $group->map(fn (AttendanceRecord $record) => [
                    'date' => $record->session->session_date->toDateString(),
                    'status' => $record->status,
                    'note' => $record->excuse_note,
                    'source' => 'clinical',
                    'lecture_title' => null,
                    'location' => $record->session?->trainingSite ? ['name_ar' => $record->session->trainingSite->name_ar, 'name_en' => $record->session->trainingSite->name_en] : null,
                ])->merge($campus->map(fn (ClinicalUniversityAttendanceRecord $record) => [
                    'date' => $record->session->session_date->toDateString(),
                    'status' => $record->status,
                    'note' => $record->excuse_note,
                    'source' => 'university',
                    'lecture_title' => $record->session->lecture?->title,
                    'location' => ['name_ar' => 'الجامعة', 'name_en' => 'University'],
                ]))->groupBy('date')->map(function (Collection $items, string $date) {
                    $statuses = $items->pluck('status')->filter()->unique();
                    // A date is one attendance day: unexcused absence takes precedence over other lecture records that day.
                    $status = $statuses->contains('absent') ? 'absent'
                        : ($statuses->contains('excused') ? 'excused'
                            : ($statuses->contains('late') ? 'late'
                                : ($statuses->contains('present') ? 'present' : null)));

                    return ['date' => $date, 'status' => $status, 'records' => $items->values()];
                })->sortKeys()->values();

                $statusDates = fn (string $status) => $dailyRecords->where('status', $status)->count();
                $excuseReasons = $dailyRecords->flatMap(fn (array $day) => $day['records']
                    ->filter(fn (array $record) => filled($record['note'])
                        && in_array($record['status'], ['absent', 'excused'], true))
                    ->map(fn (array $record) => [
                        'date' => $day['date'],
                        'status' => $record['status'],
                        'reason' => $record['note'],
                        'lecture_title' => $record['lecture_title'],
                    ]))->unique(fn (array $item) => implode('|', [$item['date'], $item['status'], $item['reason'], $item['lecture_title'] ?? '']))->values();

                $absentDays = $statusDates('absent');
                $attendanceDetails = $dailyRecords->groupBy('status')->map(fn (Collection $days) => $days->map(fn (array $day) => [
                    'date' => $day['date'],
                    'events' => $day['records']->map(fn (array $record) => [
                        'source' => $record['source'], 'status' => $record['status'], 'lecture_title' => $record['lecture_title'],
                        'location' => $record['location'], 'note' => $record['note'],
                    ])->values(),
                ])->values());
                $fieldDetails = ($fieldObservations->get($key) ?? collect())->map(fn (ClinicalFieldAttendanceObservation $observation) => [
                    'date' => $observation->visit_date?->toDateString(), 'status' => $observation->status,
                    'location' => $observation->trainingSite ? ['name_ar' => $observation->trainingSite->name_ar, 'name_en' => $observation->trainingSite->name_en] : null,
                    'reference' => $observation->source_reference ?: $observation->form?->reference_number,
                ])->values();
                $percentage = round(($absentDays / $requiredDays) * 100, 2);
                $currentThreshold = $percentage > 20 ? 20 : ($percentage > 10 ? 10 : null);
                $email = $student->resolvedUniversityEmail();
                $historyKey = fn (int $threshold) => $student->id.'|'.$rotation->id.'|'.$threshold;

                return [
                    'student' => [
                        'id' => $student->id,
                        'university_number' => $student->university_number,
                        'full_name_ar' => $student->full_name_ar,
                        'full_name_en' => $student->full_name_en,
                        'academic_level' => $student->academic_level,
                        'email' => $email,
                    ],
                    'rotation_id' => $rotation->id,
                    'rotation_name' => $rotation->name,
                    'course' => [
                        'id' => $course->id,
                        'code' => $course->code,
                        'name_ar' => $course->name_ar,
                        'name_en' => $course->name_en,
                        'credit_hours' => (int) $course->credit_hours,
                    ],
                    'academic_year' => $rotation->academicYear ? [
                        'id' => $rotation->academicYear->id,
                        'name' => $rotation->academicYear->code,
                    ] : null,
                    'clinical_period' => $rotation->clinicalPeriod ? [
                        'id' => $rotation->clinicalPeriod->id,
                        'code' => $rotation->clinicalPeriod->code,
                        'name_ar' => $rotation->clinicalPeriod->name_ar,
                        'name_en' => $rotation->clinicalPeriod->name_en,
                        'sequence' => $rotation->clinicalPeriod->sequence,
                    ] : null,
                    'total_required_days' => $requiredDays,
                    'recorded_days' => $dailyRecords->whereNotNull('status')->count(),
                    'present_days' => $statusDates('present'),
                    'absent_days' => $absentDays,
                    'late_days' => $statusDates('late'),
                    'excused_days' => $statusDates('excused'),
                    'clinical_absent_days' => $dailyRecords->filter(fn (array $day) => $day['records']->contains(fn (array $record) => $record['source'] === 'clinical' && $record['status'] === 'absent'))->count(),
                    'university_absent_days' => $dailyRecords->filter(fn (array $day) => $day['records']->contains(fn (array $record) => $record['source'] === 'university' && $record['status'] === 'absent'))->count(),
                    'attendance_details' => $attendanceDetails,
                    'field_observations' => $fieldDetails,
                    'excuse_reasons' => $excuseReasons,
                    'absence_percentage' => $percentage,
                    'current_threshold' => $currentThreshold,
                    'last_sent' => [
                        '10' => $this->historyPayload($history->get($historyKey(10))),
                        '20' => $this->historyPayload($history->get($historyKey(20))),
                    ],
                ];
            })
            ->filter()
            ->values();
    }

    private function historyPayload(?AttendanceWarningNotification $notification): ?array
    {
        return $notification ? [
            'id' => $notification->id,
            'sent_at' => $notification->sent_at?->toIso8601String(),
            'sent_by_user_id' => $notification->sent_by_user_id,
        ] : null;
    }

    private function messageBody(array $summary, int $threshold): string
    {
        $studentName = $summary['student']['full_name_ar'];
        $courseName = $summary['course']['name_ar'];
        $courseNameEn = $summary['course']['name_en'] ?: $courseName;

        if ($threshold === 20) {
            return <<<TEXT
الطالب/ة {$studentName} المحترم/ة،

الموضوع: إنذار رسمي بسبب تجاوز نسبة الغياب المسموح بها

تشير سجلات الحضور في مساق {$courseName} ({$summary['course']['code']}) إلى أن نسبة غيابك بلغت {$summary['absence_percentage']}%، بواقع {$summary['absent_days']} أيام غياب من أصل {$summary['total_required_days']} يوم حضور معتمد للمساق (الساعات المعتمدة × 5). وعند تعدد محاضرات الجامعة في اليوم نفسه، يُحتسب الغياب يومًا واحدًا.

نظراً لتجاوز نسبة الغياب 20%، يرجى مراجعة عمادة كلية الطب في أقرب وقت ممكن للتحقق من السجل واستكمال الإجراءات الأكاديمية اللازمة.

Dear Student,

Subject: Formal warning for exceeding the permitted absence rate

Your recorded absence in {$courseNameEn} ({$summary['course']['code']}) has reached {$summary['absence_percentage']}% ({$summary['absent_days']} absence days out of {$summary['total_required_days']} required days). Multiple university lectures on the same day count as one absence day.

As your absence rate has exceeded 20%, please visit the Dean's Office of the Faculty of Medicine as soon as possible to review your attendance record and complete the required academic procedures.

Clinical Department Management System
Hebron University
TEXT;
        }

        return <<<TEXT
الطالب/ة {$studentName} المحترم/ة،

الموضوع: تنبيه أولي بخصوص نسبة الغياب

نود تنبيهك إلى أن نسبة غيابك المسجلة في مساق {$courseName} ({$summary['course']['code']}) بلغت {$summary['absence_percentage']}%.
عدد أيام الغياب: {$summary['absent_days']} من أصل {$summary['total_required_days']} يوم حضور معتمد للمساق (الساعات المعتمدة × 5). وعند تعدد محاضرات الجامعة في اليوم نفسه، يُحتسب الغياب يومًا واحدًا.

هذا تنبيه أولي بعد تجاوز نسبة 10%. يرجى الالتزام بالدوام ومراجعة سجل حضورك مع مساعد البحث والتدريس أو إدارة الدائرة السريرية لتجنب الوصول إلى مرحلة الإنذار الرسمي.

Dear Student,

Subject: Initial attendance notice

Your recorded absence in {$courseNameEn} ({$summary['course']['code']}) is currently {$summary['absence_percentage']}% ({$summary['absent_days']} absence days out of {$summary['total_required_days']} required days), which exceeds the 10% initial-notice threshold. Multiple university lectures on the same day count as one absence day.

Please maintain regular attendance and review your record with the Research and Teaching Assistant or the Clinical Department administration to avoid reaching the formal-warning stage.

Clinical Department Management System
Hebron University
TEXT;
    }

    private function audit(Request $request, AttendanceWarningNotification $notification, string $action): void
    {
        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => $action,
            'entity_type' => AttendanceWarningNotification::class,
            'entity_id' => $notification->id,
            'student_id' => $notification->student_id,
            'changes' => [
                'rotation_id' => $notification->rotation_id,
                'threshold_percent' => $notification->threshold_percent,
                'absence_percentage' => $notification->absence_percentage,
                'recipient_email' => $notification->recipient_email,
                'delivery_status' => $notification->delivery_status,
                'failure_code' => $notification->failure_code,
            ],
        ]);
    }

    private function isSupervisorOnly(Collection $roles): bool
    {
        return $roles->contains('CLINICAL_SUPERVISOR')
            && ! $roles->intersect(['SYS_ADMIN', 'CLINICAL_DIRECTOR', 'DEPARTMENT_HEAD', 'DEAN', 'VICE_DEAN'])->count();
    }

    private function tr(string $arabic, string $english): string
    {
        return app()->getLocale() === 'ar' ? $arabic : $english;
    }
}
