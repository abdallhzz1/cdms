<?php

namespace App\Http\Controllers\Api\V1;

use App\DTOs\ClinicalScheduleItemDTO;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\CourseScheduleBlockActivity;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroupAssignment;
use App\Models\StudentScheduleOtpChallenge;
use App\Models\StudentSchedulePortalSetting;
use App\Models\StudentScheduleTrustedDevice;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Services\Distribution\ClinicalPeriodGroupMembershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PublicStudentScheduleController extends Controller
{
    private const TRUSTED_COOKIE = 'cdms_student_schedule';

    private const TRUSTED_DAYS = 30;

    public function __construct(private ClinicalScheduleDateCalculator $dateCalculator) {}

    public function requestOtp(Request $request): JsonResponse
    {
        $this->ensurePortalEnabled();
        $data = $request->validate([
            'university_number' => ['required', 'string', 'max:20', 'regex:/^[0-9]+$/'],
        ]);

        $student = Student::where('university_number', $data['university_number'])->first();
        if (!$student) {
            throw ValidationException::withMessages([
                'university_number' => ['تعذر متابعة الطلب. يرجى التواصل مع إدارة الدائرة السريرية للتحقق من بياناتك.'],
            ]);
        }
        if ($student->academic_registration_status !== 'registered') {
            return ApiResponse::error(
                'يجب أن تقوم بالتسجيل الأكاديمي أولاً قبل الاستعلام عن جدولك السريري.',
                ['code' => ['registration_required']],
                [],
                403
            );
        }

        if (! config('group_registration.otp_enabled')) {
            $accessToken = Str::random(80);
            StudentScheduleOtpChallenge::create([
                'student_id' => $student->id,
                'challenge_token_hash' => hash('sha256', Str::random(64)),
                'otp_hash' => Hash::make(Str::random(32)),
                'expires_at' => now()->addMinutes(config('group_registration.session_ttl_minutes')),
                'verified_at' => now(),
                'consumed_at' => now(),
                'access_token_hash' => hash('sha256', $accessToken),
                'access_expires_at' => now()->addMinutes(config('group_registration.session_ttl_minutes')),
                'request_ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')),
            ]);
            Log::warning('Student schedule OTP bypass used', ['student_id' => $student->id]);

            return ApiResponse::success([
                'otp_required' => false,
                'access_token' => $accessToken,
                'expires_in_seconds' => config('group_registration.session_ttl_minutes') * 60,
            ], 'تم فتح جلسة فحص مؤقتة دون إرسال رمز تحقق.');
        }

        $otp = (string) random_int(100000, 999999);
        $challengeToken = Str::random(64);
        $challenge = StudentScheduleOtpChallenge::create([
            'student_id' => $student->id,
            'challenge_token_hash' => hash('sha256', $challengeToken),
            'otp_hash' => Hash::make($otp),
            'expires_at' => now()->addMinutes(config('group_registration.otp_ttl_minutes')),
            'request_ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')),
        ]);

        $email = $student->university_number.'@'.config('group_registration.student_email_domain');
        try {
            Mail::raw(
                "رمز التحقق الخاص بعرض جدولك السريري هو: {$otp}\n\nصلاحية الرمز ".config('group_registration.otp_ttl_minutes')." دقائق. لا تشارك الرمز مع أي شخص.\n\nClinical Department - Hebron University",
                fn ($message) => $message->to($email)->subject('رمز التحقق لعرض الجدول السريري')
            );
        } catch (\Throwable $exception) {
            $challenge->delete();
            Log::error('Student schedule OTP delivery failed', [
                'student_id' => $student->id,
                'exception_class' => $exception::class,
            ]);
            return ApiResponse::error(
                'تعذر إرسال رمز التحقق. يرجى التواصل مع إدارة الدائرة السريرية للتحقق من بياناتك أو حالة حسابك.',
                ['code' => ['otp_delivery_failed']],
                [],
                503
            );
        }

        return ApiResponse::success([
            'otp_required' => true,
            'challenge_token' => $challengeToken,
            'email_hint' => substr($student->university_number, 0, 3)
                .str_repeat('*', max(0, strlen($student->university_number) - 3))
                .'@'.config('group_registration.student_email_domain'),
            'expires_in_seconds' => config('group_registration.otp_ttl_minutes') * 60,
        ], 'تم إرسال رمز التحقق إلى بريدك الجامعي.');
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $this->ensurePortalEnabled();
        $data = $request->validate([
            'challenge_token' => ['required', 'string', 'size:64'],
            'otp' => ['required', 'digits:6'],
        ]);

        [$accessToken, $error] = DB::transaction(function () use ($data): array {
            $challenge = StudentScheduleOtpChallenge::where(
                'challenge_token_hash',
                hash('sha256', $data['challenge_token'])
            )->lockForUpdate()->first();

            if (!$challenge || $challenge->consumed_at || $challenge->expires_at->isPast()
                || $challenge->attempts >= config('group_registration.max_otp_attempts')) {
                return [null, 'رمز التحقق غير صالح أو انتهت صلاحيته. اطلب رمزاً جديداً.'];
            }
            if (!Hash::check($data['otp'], $challenge->otp_hash)) {
                $challenge->increment('attempts');
                return [null, 'رمز التحقق غير صحيح.'];
            }

            $token = Str::random(80);
            $challenge->update([
                'verified_at' => now(),
                'consumed_at' => now(),
                'access_token_hash' => hash('sha256', $token),
                'access_expires_at' => now()->addMinutes(config('group_registration.session_ttl_minutes')),
            ]);

            return [$token, null];
        });

        if (!$accessToken) {
            throw ValidationException::withMessages(['otp' => [$error]]);
        }

        return ApiResponse::success([
            'access_token' => $accessToken,
            'expires_in_seconds' => config('group_registration.session_ttl_minutes') * 60,
        ], 'تم التحقق بنجاح.');
    }

    public function schedule(Request $request): JsonResponse
    {
        $this->ensurePortalEnabled();
        $data = $request->validate(['access_token' => ['nullable', 'string', 'size:80']]);
        if (!empty($data['access_token'])) {
            $student = StudentScheduleOtpChallenge::with('student')
                ->where('access_token_hash', hash('sha256', $data['access_token']))
                ->whereNotNull('verified_at')
                ->where('access_expires_at', '>', now())
                ->first()?->student;
        } else {
            $student = $this->trustedDevice($request)?->student;
        }

        if (!$student) {
            abort(401, 'انتهت جلسة التحقق. يرجى طلب رمز جديد.');
        }
        if ($student->academic_registration_status !== 'registered') {
            abort(403, 'لا يمكنك عرض الجدول. يرجى التواصل مع إدارة الدائرة السريرية.');
        }

        $assignments = StudentClinicalAssignment::where('student_id', $student->id)
            ->whereHas('distributionVersion', fn ($query) => $query
                ->where('status', 'published')->where('is_current', true))
            ->with([
                'distributionVersion.breaks',
                'courseScheduleRow',
                'rotationBlock.rotation.course',
                'rotationBlock.rotation.academicYear',
                'rotationBlock.rotation.clinicalPeriod',
                'studentSubgroup.group',
                'trainingSite',
                'department',
                'supervisor.availabilities.trainingSite',
                'supervisor.user.userProfile',
                'supervisor.user.clinicalSupervisorProfile',
            ])
            ->get()
            ->sortBy([
                fn ($left, $right) => strcmp(
                    (string) $left->rotationBlock?->rotation?->start_date,
                    (string) $right->rotationBlock?->rotation?->start_date
                ),
                fn ($left, $right) => ($left->rotationBlock?->from_week ?? 0) <=> ($right->rotationBlock?->from_week ?? 0),
            ])->values();

        $firstAssignment = $assignments->first();
        $membership = StudentGroupAssignment::current()
            ->where('student_id', $student->id)
            ->when($firstAssignment?->student_subgroup_id, fn ($query, $subgroupId) => $query->where('student_subgroup_id', $subgroupId))
            ->with(['group', 'subgroup'])
            ->latest('id')
            ->first();
        $subgroup = $firstAssignment?->studentSubgroup ?? $membership?->subgroup;
        $group = $subgroup?->group ?? $membership?->group;

        $members = collect();
        if ($subgroup) {
            $members = StudentGroupAssignment::current()
                ->where('student_subgroup_id', $subgroup->id)
                ->with('student:id,full_name_ar,full_name_en,photo_url')
                ->get()
                ->pluck('student')
                ->filter();

            if ($members->isEmpty()) {
                $memberIds = StudentClinicalAssignment::where('student_subgroup_id', $subgroup->id)
                    ->whereHas('distributionVersion', fn ($query) => $query
                        ->where('status', 'published')->where('is_current', true))
                    ->distinct()->pluck('student_id');
                $members = Student::whereIn('id', $memberIds)->get(['id', 'full_name_ar', 'full_name_en', 'photo_url']);
            }
        }

        $schedule = $assignments->map(function (StudentClinicalAssignment $assignment): array {
            $item = ClinicalScheduleItemDTO::fromAssignment($assignment, $this->dateCalculator);
            $course = $assignment->rotationBlock?->rotation?->course;
            $assignmentSubgroup = $assignment->studentSubgroup;
            $assignmentGroup = $assignmentSubgroup?->group;

            return [
                'item_type' => 'clinical',
                'activity' => null,
                'group' => $assignmentGroup ? ['name' => $assignmentGroup->name] : null,
                'subgroup' => $assignmentSubgroup ? ['name' => $assignmentSubgroup->name] : null,
                'course' => $course ? [
                    'code' => $course->code,
                    'name_ar' => $course->name_ar,
                    'name_en' => $course->name_en,
                ] : [
                    'code' => $item['rotation']['code'] ?? null,
                    'name_ar' => $item['rotation']['name'] ?? null,
                    'name_en' => $item['rotation']['name'] ?? null,
                ],
                'academic_year' => $assignment->rotationBlock?->rotation?->academicYear?->code,
                'clinical_period' => $assignment->rotationBlock?->rotation?->clinicalPeriod ? [
                    'id' => $assignment->rotationBlock->rotation->clinicalPeriod->id,
                    'code' => $assignment->rotationBlock->rotation->clinicalPeriod->code,
                    'name_ar' => $assignment->rotationBlock->rotation->clinicalPeriod->name_ar,
                    'name_en' => $assignment->rotationBlock->rotation->clinicalPeriod->name_en,
                    'sequence' => $assignment->rotationBlock->rotation->clinicalPeriod->sequence,
                ] : null,
                'block' => $item['block'],
                'training_site' => $item['training_site'],
                'department' => $item['department'],
                'supervisor' => $item['supervisor'] ? [
                    'full_name_ar' => $item['supervisor']['full_name_ar'],
                    'full_name_en' => $item['supervisor']['full_name_en'],
                    'name' => $item['supervisor']['name'],
                    'avatar_url' => $item['supervisor']['avatar_url'] ?? null,
                    'work_schedule' => $item['supervisor']['work_schedule'] ?? [],
                    'work_locations' => $item['supervisor']['work_locations'] ?? [],
                ] : null,
            ];
        });

        $periodGroups = $assignments
            ->filter(fn (StudentClinicalAssignment $assignment) =>
                $assignment->rotationBlock?->rotation?->clinical_period_id
                && $assignment->studentSubgroup?->group)
            ->groupBy(fn (StudentClinicalAssignment $assignment) =>
                (int) $assignment->rotationBlock->rotation->clinical_period_id)
            ->map(function ($periodAssignments, int $periodId) use ($student) {
                /** @var StudentClinicalAssignment $first */
                $first = $periodAssignments->first();
                $periodSubgroup = $first->studentSubgroup;
                $periodGroup = $periodSubgroup?->group;
                if (! $periodSubgroup || ! $periodGroup) return null;

                $memberIds = app(ClinicalPeriodGroupMembershipService::class)
                    ->membershipsForRotation($first->rotationBlock->rotation, [$periodSubgroup->id])
                    ->pluck('student_id');
                $periodMembers = Student::query()
                    ->whereIn('id', $memberIds)
                    ->get(['id', 'full_name_ar', 'full_name_en', 'photo_url'])
                    ->sortBy('full_name_ar')
                    ->values();

                return [
                    'clinical_period_id' => $periodId,
                    'group' => ['name' => $periodGroup->name],
                    'subgroup' => ['name' => $periodSubgroup->name],
                    'members' => $periodMembers->map(fn (Student $member) => [
                        'name' => $member->full_name_ar,
                        'name_en' => $member->full_name_en,
                        'photo_url' => $member->photo_url,
                        'is_current_student' => $member->id === $student->id,
                    ])->values(),
                ];
            })->filter()->values();

        if ($group) {
            $activities = CourseScheduleBlockActivity::query()
                ->where('activity_type', '!=', 'clinical')
                ->whereHas('distributionVersion', fn ($query) => $query
                    ->where('status', 'published')->where('is_current', true))
                ->whereHas('distributionVersion.rotation', fn ($query) => $query
                    ->where('academic_year_id', $group->academic_year_id)
                    ->where('academic_level', $student->academic_level))
                ->with(['distributionVersion.breaks', 'distributionVersion.rotation.course', 'distributionVersion.rotation.academicYear', 'distributionVersion.rotation.clinicalPeriod', 'rotationBlock'])
                ->get()
                ->filter(fn (CourseScheduleBlockActivity $activity) => $activity->activity_scope === 'all'
                    || in_array($group->name, $activity->main_group_codes ?? [], true))
                ->map(function (CourseScheduleBlockActivity $activity): array {
                    $block = $activity->rotationBlock;
                    $rotation = $activity->distributionVersion?->rotation;
                    $breaks = $activity->distributionVersion?->breaks ?? [];
                    $course = $rotation?->course;
                    $startDate = $rotation?->start_date && $block
                        ? $this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, $block->from_week, $breaks)
                        : null;
                    $endDate = $rotation?->start_date && $block
                        ? $this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, $block->to_week, $breaks)
                        : null;

                    return [
                        'item_type' => 'activity',
                        'activity' => [
                            'type' => $activity->activity_type,
                            'label' => $activity->activity_label,
                        ],
                        'group' => null,
                        'subgroup' => null,
                        'course' => $course ? [
                            'code' => $course->code,
                            'name_ar' => $course->name_ar,
                            'name_en' => $course->name_en,
                        ] : null,
                        'academic_year' => $rotation?->academicYear?->code,
                        'clinical_period' => $rotation?->clinicalPeriod ? [
                            'id' => $rotation->clinicalPeriod->id,
                            'code' => $rotation->clinicalPeriod->code,
                            'name_ar' => $rotation->clinicalPeriod->name_ar,
                            'name_en' => $rotation->clinicalPeriod->name_en,
                            'sequence' => $rotation->clinicalPeriod->sequence,
                        ] : null,
                        'block' => $block ? [
                            'block_code' => $block->block_code,
                            'from_week' => $block->from_week,
                            'to_week' => $block->to_week,
                            'start_date' => $startDate,
                            'end_date' => $endDate,
                        ] : null,
                        'training_site' => null,
                        'department' => null,
                        'supervisor' => null,
                    ];
                });

            $schedule = $schedule->concat($activities)->sortBy([
                fn ($left, $right) => strcmp((string) ($left['block']['start_date'] ?? ''), (string) ($right['block']['start_date'] ?? '')),
                fn ($left, $right) => ($left['block']['from_week'] ?? 0) <=> ($right['block']['from_week'] ?? 0),
            ])->values();
        }

        AuditLog::create([
            'action' => 'student_schedule.viewed',
            'entity_type' => 'student_schedule',
            'entity_id' => $student->id,
            'student_id' => $student->id,
            'changes' => ['assignment_count' => $schedule->count()],
        ]);

        return ApiResponse::success([
            'student' => [
                'name' => $student->full_name_ar,
                'name_en' => $student->full_name_en,
                'university_number' => $student->university_number,
                'academic_level' => $student->academic_level,
                'photo_url' => $student->photo_url,
            ],
            'group' => $group ? ['name' => $group->name] : null,
            'subgroup' => $subgroup ? ['name' => $subgroup->name] : null,
            'members' => $members->sortBy('full_name_ar')->values()->map(fn ($member) => [
                'name' => $member->full_name_ar,
                'name_en' => $member->full_name_en,
                'photo_url' => $member->photo_url,
                'is_current_student' => $member->id === $student->id,
            ]),
            'period_groups' => $periodGroups,
            'schedule' => $schedule,
        ]);
    }

    public function remember(Request $request): JsonResponse
    {
        $this->ensurePortalEnabled();
        abort_unless(config('group_registration.otp_enabled'), 403);
        $data = $request->validate(['access_token' => ['required', 'string', 'size:80']]);
        $challenge = StudentScheduleOtpChallenge::with('student')
            ->where('access_token_hash', hash('sha256', $data['access_token']))
            ->whereNotNull('verified_at')
            ->where('access_expires_at', '>', now())
            ->first();
        abort_unless($challenge?->student?->academic_registration_status === 'registered', 401);

        $plainToken = Str::random(80);
        StudentScheduleTrustedDevice::create([
            'student_id' => $challenge->student_id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addDays(self::TRUSTED_DAYS),
        ]);

        return ApiResponse::success(['expires_in_days' => self::TRUSTED_DAYS])
            ->cookie(cookie(self::TRUSTED_COOKIE, $plainToken, self::TRUSTED_DAYS * 24 * 60, '/', null, app()->isProduction() || $request->isSecure(), true, false, 'Lax'));
    }

    public function forget(Request $request): JsonResponse
    {
        $this->trustedDevice($request)?->update(['revoked_at' => now()]);

        return ApiResponse::success(null, 'تم إلغاء حفظ الدخول على هذا المتصفح.')
            ->cookie(cookie(self::TRUSTED_COOKIE, '', -1, '/', null, app()->isProduction() || $request->isSecure(), true, false, 'Lax'));
    }

    private function trustedDevice(Request $request): ?StudentScheduleTrustedDevice
    {
        $token = $request->cookie(self::TRUSTED_COOKIE);
        if (!is_string($token) || strlen($token) !== 80) {
            return null;
        }

        return StudentScheduleTrustedDevice::with('student')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    private function ensurePortalEnabled(): void
    {
        if (!StudentSchedulePortalSetting::current()->is_enabled) {
            abort(403, 'بوابة جدول الطالب متوقفة حالياً من إدارة الدائرة السريرية. يرجى المحاولة لاحقاً.');
        }
    }
}
