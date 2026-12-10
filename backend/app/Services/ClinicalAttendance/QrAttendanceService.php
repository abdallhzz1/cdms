<?php

namespace App\Services\ClinicalAttendance;

use App\Models\AttendanceRecord;
use App\Models\ClinicalQrAttendanceRoster;
use App\Models\ClinicalQrAttendanceSession;
use App\Models\ClinicalQrScanEvent;
use App\Models\ClinicalSession;
use App\Models\Person;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Services\Distribution\ClinicalScheduleDateCalculator;

class QrAttendanceService
{
    public function __construct(private QrTokenService $tokens, private ClinicalScheduleDateCalculator $dateCalculator) {}

    public function open(User $actor, int $assignmentId, string $date): ClinicalQrAttendanceSession
    {
        $person = $actor->person; abort_unless($person, 403, 'لا يوجد ملف مشرف سريري مرتبط بالحساب.');
        return DB::transaction(function () use ($person, $assignmentId, $date) {
            $assignment = $this->ownedAssignment($person, $assignmentId);
            $this->ensureScheduledDate($person, $assignment, $date);
            $assignment = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->forDate($assignment, $date);
            $groupAssignments = $this->groupAssignments($assignment)->orderBy('id')->lockForUpdate()->get(['id', 'student_id']);
            $key = $this->assignmentKey($assignment);
            $existing = ClinicalQrAttendanceSession::where(['assignment_key' => $key, 'session_date' => $date])
                ->orderByDesc('active_guard')->latest('id')->lockForUpdate()->first();
            if ($existing) return $existing->load('roster.student', 'trainingSite');
            $manualRecords = AttendanceRecord::query()
                ->whereIn('student_id', $groupAssignments->pluck('student_id'))
                ->whereHas('session', fn ($query) => $query
                    ->where('rotation_block_id', $assignment->rotation_block_id)
                    ->where('training_site_id', $assignment->training_site_id)
                    ->whereDate('session_date', $date))
                ->whereNull('clinical_qr_attendance_roster_id')->exists();
            abort_if($manualRecords, 409, 'حُفظ الحضور اليدوي لهذه المجموعة واليوم؛ لا يمكن فتح QR فوق السجل المعتمد.');
            $session = ClinicalQrAttendanceSession::create(['public_id' => (string) Str::uuid(), 'assignment_key' => $key, 'student_clinical_assignment_id' => $assignment->id, 'rotation_block_id' => $assignment->rotation_block_id, 'training_site_id' => $assignment->training_site_id, 'supervisor_id' => $person->id, 'session_date' => $date, 'state' => 'check_in_open', 'active_guard' => 1, 'check_in_opened_at' => now()]);
            $groupAssignments->pluck('student_id')->unique()->each(fn ($studentId) => $session->roster()->create(['student_id' => $studentId]));
            $this->event($session, null, 'check_in', 'session_opened', null, request());
            return $session->load('roster.student', 'trainingSite');
        });
    }

    public function transition(User $actor, ClinicalQrAttendanceSession $session, string $action, ?string $reason = null): ClinicalQrAttendanceSession
    {
        if ((int) $session->supervisor_id !== (int) $actor->person?->id) {
            $scope = app(\App\Services\DepartmentHeadCourseScope::class);
            $scope->authorizeRecord($scope->throughRotation(ClinicalQrAttendanceSession::query(), 'assignment.rotationBlock.rotation'), $session->id);
        }
        return DB::transaction(function () use ($actor, $session, $action, $reason) {
            $session = ClinicalQrAttendanceSession::lockForUpdate()->findOrFail($session->id);
            abort_unless((int) $session->supervisor_id === (int) $actor->person?->id || $actor->can('permission', ['attendance.qr.reopen_finalized']), 403);
            $allowed = match ($action) {
                'close_check_in' => $session->state === 'check_in_open',
                'reopen_check_in' => $session->state === 'check_in_closed' && filled($reason),
                'open_check_out' => $session->state === 'check_in_closed',
                'close_check_out' => $session->state === 'check_out_open' && filled($reason),
                'finalize' => $session->state === 'check_out_open',
                default => false,
            };
            abort_unless($allowed, 422, 'لا يمكن تنفيذ هذا الإجراء في حالة الجلسة الحالية.');
            if ($action === 'finalize') return $this->finalizeLocked($actor, $session);
            $update = match ($action) {
                'close_check_in' => ['state' => 'check_in_closed', 'check_in_closed_at' => now()],
                'reopen_check_in' => ['state' => 'check_in_open', 'check_in_closed_at' => null],
                'open_check_out' => ['state' => 'check_out_open', 'check_out_opened_at' => now()],
                'close_check_out' => ['state' => 'check_in_closed', 'check_out_closed_at' => now()],
            };
            $session->update($update + ['version' => $session->version + 1]);
            $this->event($session, null, null, $action, null, request());
            return $session->fresh()->load('roster.student', 'trainingSite');
        });
    }

    public function scan(Request $request, Student $student, string $token, bool $allowExpired = false): array
    {
        abort_unless(config('clinical_attendance.enabled'), 403, 'تسجيل الحضور عبر الكاميرا متوقف حالياً.');
        $claims = $this->tokens->validate($token, $allowExpired);
        if (isset($claims['u'])) return app(UniversityQrAttendanceService::class)->scan($request, $student, $claims);
        $result = DB::transaction(function () use ($request, $student, $claims) {
            $session = ClinicalQrAttendanceSession::where('public_id', $claims['s'])->lockForUpdate()->first();
            if (!$session) abort(422, 'رمز الحضور غير صالح.');
            $expectedState = $claims['p'] === 'check_in' ? 'check_in_open' : 'check_out_open';
            if ($session->state !== $expectedState) { $this->event($session, $student, $claims['p'], 'phase_closed', $claims['n'], $request); return ['rejection' => [422, 'هذه المرحلة مغلقة حالياً.']]; }
            $roster = ClinicalQrAttendanceRoster::where('clinical_qr_attendance_session_id', $session->id)->where('student_id', $student->id)->lockForUpdate()->first();
            if (!$roster) { $this->event($session, $student, $claims['p'], 'not_in_roster', $claims['n'], $request); return ['rejection' => [422, 'لم يُسجّل حضورك: رقمك الجامعي غير موجود في كشف المجموعة لهذه الجلسة. راجع المشرف إذا كنت تتبع هذه المجموعة.'], 'roster_rejection' => true]; }
            $column = $claims['p'] === 'check_in' ? 'checked_in_at' : 'checked_out_at';
            if ($roster->{$column}) return $this->scanResponse($session, $roster, $claims['p'], true);
            if ($claims['p'] === 'check_out' && !$roster->checked_in_at) { $this->event($session, $student, 'check_out', 'missing_check_in', $claims['n'], $request); return ['rejection' => [422, 'لا يمكن تسجيل الخروج قبل تسجيل الدخول.']]; }
            $recordedAt = now();
            $roster->update($claims['p'] === 'check_in'
                ? [$column => $recordedAt, 'outcome' => $this->isLate($session, $recordedAt) ? 'late' : 'present', 'recording_source' => 'qr']
                : [$column => $recordedAt, 'is_incomplete' => false]);
            $this->event($session, $student, $claims['p'], 'accepted', $claims['n'], $request);
            return $this->scanResponse($session, $roster->fresh(), $claims['p'], false);
        });
        if (isset($result['roster_rejection'])) throw ValidationException::withMessages(['qr_token' => [$result['rejection'][1]]]);
        if (isset($result['rejection'])) abort($result['rejection'][0], $result['rejection'][1]);
        return $result;
    }

    public function payload(ClinicalQrAttendanceSession $session): array
    {
        abort_unless(in_array($session->state, ['check_in_open', 'check_out_open'], true), 422, 'لا يوجد رمز نشط في هذه المرحلة.');
        return $this->tokens->issue($session);
    }

    private function finalizeLocked(User $actor, ClinicalQrAttendanceSession $session): ClinicalQrAttendanceSession
    {
        $clinical = ClinicalSession::firstOrCreate(['rotation_block_id' => $session->rotation_block_id, 'training_site_id' => $session->training_site_id, 'session_date' => $session->session_date->toDateString()], ['title' => 'QR clinical attendance']);
        foreach ($session->roster()->lockForUpdate()->get() as $roster) {
            $status = $roster->recording_source === 'manual_override' && $roster->outcome === 'excused' ? 'excused'
                : ($roster->checked_in_at
                    ? ($roster->outcome === 'late' || ($roster->recording_source !== 'manual_override' && $this->isLate($session, $roster->checked_in_at)) ? 'late' : 'present')
                    : 'absent');
            $roster->update(['outcome' => $status, 'is_incomplete' => (bool) $roster->checked_in_at && ! $roster->checked_out_at]);
            AttendanceRecord::updateOrCreate(['clinical_session_id' => $clinical->id, 'student_id' => $roster->student_id], ['clinical_qr_attendance_roster_id' => $roster->id, 'status' => $status, 'excuse_note' => $roster->manual_reason, 'check_in_at' => $roster->checked_in_at, 'check_out_at' => $roster->checked_out_at, 'recording_source' => $roster->recording_source, 'is_incomplete' => (bool) $roster->checked_in_at && !$roster->checked_out_at, 'recorded_by_user_id' => $actor->id]);
        }
        $session->update(['clinical_session_id' => $clinical->id, 'state' => 'finalized', 'active_guard' => null, 'finalized_at' => now(), 'finalized_by_user_id' => $actor->id, 'version' => $session->version + 1]);
        $this->event($session, null, null, 'finalized', null, request());
        return $session->fresh()->load('roster.student', 'trainingSite');
    }

    private function ownedAssignment(Person $person, int $id): StudentClinicalAssignment { return StudentClinicalAssignment::whereKey($id)->where('supervisor_id', $person->id)->whereHas('distributionVersion', fn ($q) => $q->where('status', 'published')->where('is_current', true))->firstOrFail(); }
    private function isLate(ClinicalQrAttendanceSession $session, Carbon $checkedInAt): bool
    {
        return $session->check_in_opened_at && $checkedInAt->gt($session->check_in_opened_at->copy()->addMinutes(max(0, (int) config('clinical_attendance.late_after_minutes', 15))));
    }
    private function ensureScheduledDate(Person $person, StudentClinicalAssignment $assignment, string $date): void
    {
        $assignment->loadMissing('rotationBlock.rotation', 'distributionVersion.breaks');
        $groupId = (int) $assignment->studentSubgroup?->student_group_id;
        abort_if(app(UniversityLectureSchedule::class)->hasUniversityLectureOrSession($groupId, $date), 422,
            'هذا اليوم مخصص لمحاضرة جامعة للمجموعة الرئيسية، ولا يوجد فيه دوام سريري للمجموعة الفرعية.');
        $block = $assignment->rotationBlock;
        $rotation = $block?->rotation;
        abort_unless($rotation?->start_date && $block?->from_week && $block?->to_week, 422, 'لا يوجد جدول منشور صالح لهذه المجموعة.');
        $day = Carbon::parse($date)->startOfDay();
        $breaks = $assignment->distributionVersion?->breaks ?? [];
        abort_if($this->dateCalculator->isBreakDate($day, $breaks), 422, 'اليوم المحدد يقع ضمن عطلة الجدول السريري.');
        $start = Carbon::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $block->from_week, $breaks))->startOfDay();
        $end = Carbon::parse($this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $block->to_week, $breaks))->endOfDay();
        abort_unless($day->gte($start) && $day->lte($end), 422, 'اليوم المحدد خارج فترة تكليف المجموعة.');
        $planned = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->scheduledDates($assignment, $date, $date);
        if ($planned !== null) { abort_unless(count($planned), 422, 'اليوم المحدد ليس يوم تدريب معتمدًا للمجموعة.'); return; }
        $scheduled = $person->availabilities()->where('training_site_id', $assignment->training_site_id)
            ->where('day', strtolower($day->format('l')))
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'work'))
            ->where(fn ($query) => $query->whereNull('available_from')->orWhereDate('available_from', '<=', $day->toDateString()))
            ->where(fn ($query) => $query->whereNull('available_until')->orWhereDate('available_until', '>=', $day->toDateString()))
            ->exists();
        abort_unless($scheduled, 422, 'اليوم المحدد ليس يوم دوام مجدول للمشرف في موقع المجموعة.');
    }
    private function groupAssignments(StudentClinicalAssignment $a) { return StudentClinicalAssignment::query()->where('distribution_version_id', $a->distribution_version_id)->where('rotation_block_id', $a->rotation_block_id)->where('training_site_id', $a->getRawOriginal('training_site_id'))->where('supervisor_id', $a->supervisor_id)->where('student_subgroup_id', $a->student_subgroup_id); }
    private function assignmentKey(StudentClinicalAssignment $a): string { return implode('|', [$a->distribution_version_id, $a->rotation_block_id, $a->training_site_id, $a->supervisor_id, $a->student_subgroup_id ?? 0]); }
    private function scanResponse(ClinicalQrAttendanceSession $session, ClinicalQrAttendanceRoster $roster, string $phase, bool $idempotent): array { return ['operation' => $phase, 'recorded_at' => $phase === 'check_in' ? $roster->checked_in_at?->toIso8601String() : $roster->checked_out_at?->toIso8601String(), 'group' => $session->assignment?->studentSubgroup?->name, 'training_site' => $session->trainingSite?->name_ar, 'idempotent' => $idempotent]; }
    private function event(?ClinicalQrAttendanceSession $s, ?Student $student, ?string $phase, string $result, ?string $nonce, Request $request): void { ClinicalQrScanEvent::create(['clinical_qr_attendance_session_id' => $s?->id, 'student_id' => $student?->id, 'phase' => $phase, 'result_code' => $result, 'qr_nonce_hash' => $nonce ? hash('sha256', $nonce) : null, 'ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 'user_agent' => Str::limit((string) $request->userAgent(), 500, ''), 'occurred_at' => now()]); }
}
