<?php

namespace Tests\Feature;

use App\Models\{Permission, Role, User};
use App\Services\{AuthorizationService, BasicAttendanceService};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\{DB, Mail};
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class BasicLectureAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $lecturer;
    private User $other;
    private User $manager;
    private int $section;
    private int $otherSection;
    private array $students;
    private string $otp = '';
    private string $recipient = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->travelTo(Carbon::parse('2026-09-29 09:00:00'));
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class, \Database\Seeders\BasicAttendancePermissionSeeder::class]);
        $this->lecturer = $this->user('BASIC_LECTURER');
        $this->other = $this->user('BASIC_LECTURER');
        $this->manager = $this->user('BASIC_ATTENDANCE_ADMIN');
        $course = DB::table('basic_courses')->insertGetId(['code' => 'BASIC101', 'name' => 'مساق تجريبي', 'academic_level' => 'first', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$this->lecturer, $this->other] as $index => $user) {
            $id = DB::table('basic_sections')->insertGetId(['course_id' => $course, 'number' => (string) ($index + 1), 'academic_year' => '2026/2027', 'semester' => 'first', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('basic_section_lecturers')->insert(['section_id' => $id, 'user_id' => $user->id]);
            if ($index === 0) $this->section = $id; else $this->otherSection = $id;
        }
        $this->students = [];
        for ($n = 1; $n <= 3; $n++) {
            $id = DB::table('basic_students')->insertGetId(['university_number' => '260000'.$n, 'name' => 'طالب اختبار '.$n, 'email' => 'basic'.$n.'@example.edu', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('basic_enrollments')->insert(['section_id' => $this->section, 'student_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            $this->students[] = $id;
        }
    }

    private function user(string $role): User
    {
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach(Role::where('code', $role)->firstOrFail(), ['scope_type' => 'global']);
        return $u;
    }

    private function start(string $mode = 'double'): int
    {
        return $this->actingAs($this->lecturer)->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/sessions', ['title' => 'محاضرة اختبار', 'mode' => $mode, 'window_minutes' => 5, 'late_after_minutes' => 2])->assertCreated()->json('data.id');
    }

    private function token(int $id): string
    {
        return app(BasicAttendanceService::class)->token(DB::table('basic_lecture_sessions')->find($id));
    }

    private function transition(int $id, string $action): void
    {
        $this->actingAs($this->lecturer)->postJson('/api/v1/basic-attendance/sessions/'.$id.'/transition', compact('action'))->assertOk();
    }

    private function device(int $student): string
    {
        $token = str_repeat((string) $student, 80);
        $token = substr($token, 0, 80);
        DB::table('basic_trusted_devices')->insert(['student_id' => $student, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()]);
        return $token;
    }

    private function scan(string $device, string $qr)
    {
        return $this->withUnencryptedCookie(BasicAttendanceService::COOKIE, $device)->postJson('/api/v1/public/basic-attendance/scan', compact('qr'));
    }

    private function mail(): void
    {
        Mail::shouldReceive('raw')->andReturnUsing(function ($body, $configure) {
            preg_match('/[0-9]{6}/', $body, $matches); $this->otp = $matches[0];
            $email = new Email; $configure(new Message($email));
            $this->recipient = $email->getTo()[0]->getAddress();
        });
    }

    public function test_roles_have_no_clinical_grants_and_existing_grants_are_not_reset(): void
    {
        foreach ([$this->lecturer, $this->manager] as $u) {
            foreach (['students.view', 'grades.view', 'attendance.record', 'distribution.view', 'supervisor.workspace.view', 'users.manage'] as $p) $this->assertFalse(app(AuthorizationService::class)->can($u, $p));
            foreach (['students', 'operational/clinical-schedule', 'operational/my-supervisor-workspace', 'users'] as $route) $this->actingAs($u)->getJson('/api/v1/'.$route)->assertForbidden();
        }
        $this->actingAs($this->lecturer)->getJson('/api/v1/basic-attendance/options')->assertForbidden();
        $this->actingAs($this->manager)->getJson('/api/v1/basic-attendance/options')->assertOk();
        $before = DB::table('role_permissions')->count();
        $this->seed(\Database\Seeders\BasicAttendancePermissionSeeder::class);
        $this->assertSame($before, DB::table('role_permissions')->count());
        $admin = $this->user('SYS_ADMIN');
        $this->assertTrue(app(AuthorizationService::class)->can($admin, 'basic_attendance.manage'));
    }

    public function test_scope_is_checked_on_every_read_and_write(): void
    {
        $id = $this->start();
        $this->actingAs($this->other)->getJson('/api/v1/basic-attendance/sections')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->otherSection);
        foreach (['roster', 'sessions', 'report', 'export'] as $route) $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/'.$route)->assertNotFound();
        foreach (['', '/qr', '/audit'] as $route) $this->getJson('/api/v1/basic-attendance/sessions/'.$id.$route)->assertNotFound();
        $this->postJson('/api/v1/basic-attendance/sessions/'.$id.'/transition', ['action' => 'close'])->assertNotFound();
        $this->putJson('/api/v1/basic-attendance/sessions/'.$id.'/records/'.$this->students[0], ['status' => 'present', 'is_late' => false, 'reason' => 'سبب اختبار'])->assertNotFound();
        $this->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/sessions', ['title' => 'اختبار', 'mode' => 'single', 'window_minutes' => 5, 'late_after_minutes' => 2])->assertNotFound();
        $this->actingAs($this->manager)->getJson('/api/v1/basic-attendance/sessions/'.$id)->assertOk();
    }

    public function test_roster_snapshot_duplicate_active_guard_import_and_withdrawal(): void
    {
        $id = $this->start();
        $this->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/sessions', ['title' => 'نسخة', 'mode' => 'single', 'window_minutes' => 5, 'late_after_minutes' => 2])->assertUnprocessable();
        $row = ['university_number' => '2600004', 'name' => 'طالب جديد', 'email' => 'new@example.edu'];
        $this->actingAs($this->manager)->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster', ['rows' => [$row]])
            ->assertOk()->assertJsonPath('data.added_to_open_lecture', 1);
        $this->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster', ['rows' => [$row, $row]])->assertUnprocessable();
        $this->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster', ['rows' => [array_replace($row, ['university_number' => '2600005', 'email' => 'basic1@example.edu'])]])->assertUnprocessable();
        $this->deleteJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster/'.$this->students[0], [
            'confirm' => '2600001', 'reason' => 'إزالة الطالب من كشف هذه الشعبة',
        ])->assertUnprocessable();
        $this->assertSame(4, DB::table('basic_lecture_records')->where('session_id', $id)->count());
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => DB::table('basic_students')->where('university_number', '2600004')->value('id'), 'status' => 'pending']);
        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('attendance_records', 0);
        $this->transition($id, 'finalize');
        $this->actingAs($this->manager);
        $this->deleteJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster/'.$this->students[0], [
            'confirm' => '2600001', 'reason' => 'إزالة الطالب من كشف هذه الشعبة',
        ])->assertOk();
        $this->assertSame(3, DB::table('basic_lecture_records')->where('session_id', $this->start())->count());
    }

    public function test_manual_student_addition_updates_open_lecture_without_changing_saved_rosters(): void
    {
        $session = $this->start();
        $url = '/api/v1/basic-attendance/sections/'.$this->section.'/roster/student';
        $row = ['university_number' => '2600004', 'name' => 'طالب يدوي', 'email' => 'manual@example.edu'];

        $this->actingAs($this->lecturer)->postJson($url, $row)->assertForbidden();
        $this->actingAs($this->manager)->postJson($url, $row)->assertCreated()
            ->assertJsonPath('data.existing_student', false)->assertJsonPath('data.added_to_open_lecture', true);
        $this->assertDatabaseHas('basic_students', $row);
        $studentId = DB::table('basic_students')->where('university_number', $row['university_number'])->value('id');
        $this->assertDatabaseHas('basic_enrollments', ['section_id' => $this->section, 'student_id' => $studentId, 'is_active' => true]);
        $this->assertSame(4, DB::table('basic_lecture_records')->where('session_id', $session)->count());
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $session, 'student_id' => $studentId, 'status' => 'pending']);
        $this->scan($this->device($studentId), $this->token($session))->assertOk();
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $session, 'student_id' => $studentId, 'source' => 'qr']);

        $this->postJson($url, $row)->assertUnprocessable();
        $this->postJson($url, array_replace($row, ['university_number' => '2600005']))->assertUnprocessable();
        $this->postJson($url, array_replace($row, ['email' => 'different@example.edu']))->assertUnprocessable();

        $otherUrl = '/api/v1/basic-attendance/sections/'.$this->otherSection.'/roster/student';
        $this->postJson($otherUrl, ['university_number' => '2600001', 'name' => 'اسم مختلف', 'email' => 'basic1@example.edu'])
            ->assertCreated()->assertJsonPath('data.existing_student', true)
            ->assertJsonPath('data.added_to_open_lecture', false);
        $this->postJson($otherUrl, ['university_number' => '2600002'])
            ->assertCreated()->assertJsonPath('data.existing_student', true);
        $this->assertDatabaseHas('basic_students', ['university_number' => '2600001', 'name' => 'طالب اختبار 1', 'email' => 'basic1@example.edu']);
        $this->assertDatabaseHas('basic_enrollments', ['section_id' => $this->otherSection, 'student_id' => $this->students[0], 'is_active' => true]);
        $this->assertDatabaseHas('basic_enrollments', ['section_id' => $this->otherSection, 'student_id' => $this->students[1], 'is_active' => true]);
    }

    public function test_double_check_late_duplicate_and_final_states(): void
    {
        $id = $this->start(); $service = app(BasicAttendanceService::class);
        $a = $this->device($this->students[0]); $b = $this->device($this->students[1]);
        $this->scan($a, $this->token($id))->assertOk()->assertJsonPath('data.already_recorded', false);
        $this->scan($a, $this->token($id))->assertOk()->assertJsonPath('data.already_recorded', true);
        $this->travel(3)->minutes();
        $this->scan($b, $this->token($id))->assertOk();
        $old = $this->token($id); $this->transition($id, 'close');
        $this->scan($a, $old)->assertUnprocessable();
        $this->transition($id, 'open_exit');
        $this->scan($this->device($this->students[2]), $this->token($id))->assertUnprocessable();
        $this->scan($a, $this->token($id))->assertOk()->assertJsonPath('data.phase', 'check_out');
        $this->scan($a, $this->token($id))->assertOk()->assertJsonPath('data.already_recorded', true);
        $this->transition($id, 'finalize');
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'status' => 'present', 'is_late' => false]);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[1], 'status' => 'incomplete', 'is_late' => false]);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[2], 'status' => 'absent']);
        $this->scan($a, $old)->assertUnprocessable();
        $this->assertFalse($service->accepting(DB::table('basic_lecture_sessions')->find($id)));
    }

    public function test_auto_finalization_only_affects_new_due_lectures_and_preserves_manual_corrections(): void
    {
        config()->set('basic_attendance.auto_finalize_hours', 12);
        $id = $this->start('single');
        $deadline = DB::table('basic_lecture_sessions')->where('id', $id)->value('auto_finalize_at');
        $this->assertSame('2026-09-29 21:00:00', $deadline);
        $token = $this->token($id);
        $device = $this->device($this->students[0]);
        $this->scan($device, $token)->assertOk();
        $this->actingAs($this->lecturer)->putJson('/api/v1/basic-attendance/sessions/'.$id.'/records/'.$this->students[1], [
            'status' => 'excused', 'is_late' => false, 'reason' => 'عذر طبي موثق',
        ])->assertOk();

        $this->travel(11)->hours();
        $this->assertSame(0, app(BasicAttendanceService::class)->finalizeExpired());
        $this->assertDatabaseHas('basic_lecture_sessions', ['id' => $id, 'state' => 'check_in']);
        $this->travel(2)->hours();
        $this->artisan('basic-attendance:finalize-expired')->assertExitCode(0);
        $this->assertDatabaseHas('basic_lecture_sessions', ['id' => $id, 'state' => 'finalized', 'active_guard' => null]);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'status' => 'present']);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[1], 'status' => 'excused', 'source' => 'manual']);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[2], 'status' => 'absent']);
        $this->assertDatabaseHas('basic_attendance_audits', ['session_id' => $id, 'event' => 'session.auto_finalized']);
        $this->assertSame(0, app(BasicAttendanceService::class)->finalizeExpired());
        $this->scan($device, $token)->assertUnprocessable();
    }

    public function test_manual_presence_updates_live_and_final_counts_without_fabricating_a_scan_time(): void
    {
        $id = $this->start('single');
        $this->actingAs($this->lecturer)->putJson('/api/v1/basic-attendance/sessions/'.$id.'/records/'.$this->students[0], [
            'status' => 'present', 'is_late' => true, 'reason' => 'حضر الطالب وتم التصحيح يدويًا',
        ])->assertOk();
        $this->getJson('/api/v1/basic-attendance/sessions/'.$id)->assertOk()
            ->assertJsonPath('data.counts.check_in', 1)->assertJsonPath('data.counts.pending', 2)
            ->assertJsonPath('data.counts.late', 1);
        $this->assertNull(DB::table('basic_lecture_records')->where('session_id', $id)
            ->where('student_id', $this->students[0])->value('check_in_at'));
        $this->transition($id, 'finalize');
        $this->getJson('/api/v1/basic-attendance/sessions/'.$id)->assertOk()
            ->assertJsonPath('data.counts.present', 1)->assertJsonPath('data.counts.absent', 2)
            ->assertJsonPath('data.counts.late', 1);
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/summary')
            ->assertOk()->assertJsonPath('data.students.0.present', 1);
        $this->putJson('/api/v1/basic-attendance/sessions/'.$id.'/records/'.$this->students[0], [
            'status' => 'absent', 'is_late' => true, 'reason' => 'تصحيح غير صالح',
        ])->assertUnprocessable()->assertJsonValidationErrors('is_late');
    }

    public function test_auto_finalization_does_not_penalize_a_second_check_that_was_never_opened(): void
    {
        $id = $this->start('double');
        $this->scan($this->device($this->students[0]), $this->token($id))->assertOk();
        $this->travel(13)->hours();
        $this->assertSame(1, app(BasicAttendanceService::class)->finalizeExpired());
        $this->assertDatabaseHas('basic_lecture_records', [
            'session_id' => $id, 'student_id' => $this->students[0], 'status' => 'present',
        ]);
        $this->assertDatabaseHas('basic_lecture_records', [
            'session_id' => $id, 'student_id' => $this->students[1], 'status' => 'absent',
        ]);
    }

    public function test_auto_finalization_waits_for_a_real_pending_email_verification(): void
    {
        $this->mail();
        $id = $this->start('single');
        $this->travel(11)->hours();
        $this->travel(59)->minutes();
        DB::table('basic_lecture_sessions')->where('id', $id)->update(['phase_expires_at' => now()->addMinutes(5)]);
        $ticket = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $this->token($id)])
            ->assertOk()->json('data.scan_ticket');
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)
            ->postJson('/api/v1/public/basic-attendance/request-otp', [
                'university_number' => '2600001', 'scan_ticket' => $ticket,
            ])->assertOk();

        $this->travel(2)->minutes();
        $this->assertSame(0, app(BasicAttendanceService::class)->finalizeExpired());
        $this->assertDatabaseHas('basic_lecture_sessions', ['id' => $id, 'state' => 'check_in']);
        $this->travel(6)->minutes();
        $this->assertSame(1, app(BasicAttendanceService::class)->finalizeExpired());
        $this->assertDatabaseHas('basic_lecture_sessions', ['id' => $id, 'state' => 'finalized']);
    }

    public function test_lateness_policy_removes_old_qr_flags_but_preserves_manual_decisions_and_saved_marks(): void
    {
        $id = $this->start('single');
        DB::table('basic_lecture_records')->where('session_id', $id)->where('student_id', $this->students[0])
            ->update(['status' => 'present', 'check_in_at' => now(), 'is_late' => true]);
        DB::table('basic_lecture_records')->where('session_id', $id)->where('student_id', $this->students[1])
            ->update(['status' => 'present', 'source' => 'manual', 'is_late' => true, 'reason' => 'قرار المحاضر']);
        (require database_path('migrations/2026_10_14_130000_auto_finalize_basic_lectures_and_clear_qr_lateness.php'))->up();
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'status' => 'present', 'is_late' => false]);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[1], 'status' => 'present', 'is_late' => true]);
        $this->assertDatabaseHas('basic_attendance_audits', ['event' => 'policy.qr_lateness_cleared']);
    }

    public function test_expired_tampered_cross_phase_and_outsider_scans_are_rejected(): void
    {
        $id = $this->start(); $a = $this->device($this->students[0]); $qr = $this->token($id);
        $this->scan($a, $qr.'bad')->assertUnprocessable();
        $this->travel(36)->seconds(); $this->scan($a, $qr)->assertUnprocessable();
        $this->transition($id, 'close'); $this->transition($id, 'reopen_entry');
        $this->scan($a, $qr)->assertUnprocessable();
        $outsider = DB::table('basic_students')->insertGetId(['university_number' => '2600099', 'name' => 'خارج الشعبة', 'email' => 'outside@example.edu']);
        $this->scan($this->device($outsider), $this->token($id))->assertUnprocessable();
        $this->travel(6)->minutes(); $this->scan($a, $this->token($id))->assertUnprocessable();
        $this->assertDatabaseMissing('basic_lecture_records', ['session_id' => $id, 'source' => 'manual']);
    }

    public function test_manual_correction_requires_reason_preserves_scans_and_is_audited(): void
    {
        $id = $this->start('single'); $a = $this->device($this->students[0]);
        $this->scan($a, $this->token($id))->assertOk();
        $time = DB::table('basic_lecture_records')->where('student_id', $this->students[0])->value('check_in_at');
        $url = '/api/v1/basic-attendance/sessions/'.$id.'/records/'.$this->students[0];
        $this->actingAs($this->lecturer)->putJson($url, ['status' => 'excused', 'is_late' => false, 'reason' => ''])->assertUnprocessable();
        $this->putJson($url, ['status' => 'excused', 'is_late' => false, 'reason' => 'مشكلة تقنية موثقة'])->assertOk();
        $this->scan($a, $this->token($id))->assertUnprocessable();
        $this->transition($id, 'finalize');
        $this->assertDatabaseHas('basic_lecture_records', ['student_id' => $this->students[0], 'source' => 'manual', 'status' => 'excused', 'check_in_at' => $time]);
        $this->assertDatabaseHas('basic_attendance_audits', ['session_id' => $id, 'user_id' => $this->lecturer->id, 'event' => 'record.corrected']);
    }

    public function test_fresh_scan_preparation_otp_delay_and_saved_device(): void
    {
        $this->mail(); $id = $this->start('single');
        $scanTime = now()->toDateTimeString();
        $ticket = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $this->token($id)])->assertOk()->json('data.scan_ticket');
        $this->travel(30)->seconds();
        $challenge = $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '٢٦٠٠٠٠١', 'scan_ticket' => $ticket])->assertOk()->json('data.challenge_token');
        $this->assertSame('basic1@example.edu', $this->recipient);
        $this->transition($id, 'close');
        $this->actingAs($this->lecturer)->postJson('/api/v1/basic-attendance/sessions/'.$id.'/transition', ['action' => 'finalize'])->assertUnprocessable();
        $this->travel(30)->seconds();
        $response = $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $challenge, 'otp' => $this->otp, 'remember' => true])->assertOk()->assertJsonPath('data.attendance.phase', 'check_in')->assertJsonPath('data.attendance_error', null)->assertJsonPath('data.remembered_days', 30);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'check_in_at' => $scanTime]);
        $this->transition($id, 'finalize');
        $cookie = $response->getCookie(BasicAttendanceService::COOKIE, false);
        $this->assertTrue($cookie->isHttpOnly()); $this->assertSame('/', $cookie->getPath()); $this->assertSame('lax', $cookie->getSameSite());
        $this->assertEqualsWithDelta(now()->addMinutes(30 * 24 * 60)->timestamp, $cookie->getExpiresTime(), 3);
        $this->withUnencryptedCookie(BasicAttendanceService::COOKIE, $cookie->getValue())->getJson('/api/v1/public/basic-attendance/identity')->assertJsonPath('data.student.university_number', '2600001');
        $this->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $challenge, 'otp' => $this->otp, 'remember' => true])->assertUnprocessable();
        $this->postJson('/api/v1/public/basic-attendance/forget')->assertOk();
        $this->getJson('/api/v1/public/basic-attendance/identity')->assertJsonPath('data.student', null);
    }

    public function test_closed_phase_during_otp_preserves_the_original_scan_time(): void
    {
        $this->mail(); $id = $this->start();
        $scanTime = now()->toDateTimeString();
        $request = $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'qr' => $this->token($id)])->assertOk();
        $challenge = $request->json('data.challenge_token');
        $claim = $request->getCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, false)->getValue();
        $this->transition($id, 'close'); $this->transition($id, 'reopen_entry');
        $r = $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $claim)->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $challenge, 'otp' => $this->otp, 'remember' => false])->assertOk()->assertJsonPath('data.attendance.phase', 'check_in')->assertJsonPath('data.student.university_number', '2600001');
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'check_in_at' => $scanTime]);
        $cookie = $r->getCookie(BasicAttendanceService::COOKIE, false);
        $this->assertEqualsWithDelta(now()->addMinutes(120)->timestamp, $cookie->getExpiresTime(), 3);
        $this->scan($cookie->getValue(), $this->token($id))->assertOk()->assertJsonPath('data.already_recorded', true);
    }

    public function test_unknown_number_wrong_otp_attempts_and_mail_failure(): void
    {
        $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '99999999'])->assertUnprocessable();
        $this->mail();
        $c = $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001'])->assertOk()->json('data.challenge_token');
        for ($i = 0; $i < 5; $i++) $this->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $c, 'otp' => '000000', 'remember' => false])->assertUnprocessable();
        $this->assertDatabaseHas('basic_otp_challenges', ['token_hash' => hash('sha256', $c), 'attempts' => 5]);
        $this->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $c, 'otp' => $this->otp, 'remember' => false])->assertUnprocessable();
        $this->assertDatabaseCount('basic_trusted_devices', 0);
    }

    public function test_mail_failure_leaves_no_usable_challenge_or_device(): void
    {
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('mock transport failure'));
        $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001'])->assertUnprocessable();
        $this->assertDatabaseCount('basic_otp_challenges', 0);
        $this->assertDatabaseCount('basic_trusted_devices', 0);
    }

    public function test_basic_account_creation_does_not_provision_a_clinical_identity(): void
    {
        $admin = $this->user('SYS_ADMIN');
        $admin->directPermissions()->attach(Permission::where('code', 'users.manage')->firstOrFail());
        $this->actingAs($admin)->postJson('/api/v1/users', ['name' => 'Basic Lecturer Test', 'email' => 'lecturer@example.edu', 'password' => 'Strong!Password123', 'roles' => ['BASIC_LECTURER'], 'is_active' => true])->assertOk();
        $user = User::where('email', 'lecturer@example.edu')->firstOrFail();
        $this->assertSame(['BASIC_LECTURER'], $user->roles()->pluck('code')->all());
        $this->assertDatabaseMissing('clinical_supervisor_profiles', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('people', ['user_id' => $user->id]);
        $clinical = $this->user('CLINICAL_SUPERVISOR');
        $data = ['course_id' => DB::table('basic_courses')->value('id'), 'number' => '3', 'academic_year' => '2026/2027', 'semester' => 'first', 'lecturer_ids' => [$clinical->id]];
        $this->actingAs($this->manager)->postJson('/api/v1/basic-attendance/sections', $data)->assertUnprocessable();
        $data['lecturer_ids'] = [$user->id];
        $this->postJson('/api/v1/basic-attendance/sections', $data)->assertOk();
        $this->postJson('/api/v1/basic-attendance/sections', $data)->assertUnprocessable();
        $this->actingAs($user)->getJson('/api/v1/basic-attendance/sections')->assertJsonCount(1, 'data');
    }

    public function test_email_changes_revoke_devices_and_outstanding_challenges(): void
    {
        $this->mail(); $a = $this->device($this->students[0]);
        $c = $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001'])->assertOk()->json('data.challenge_token');
        $this->actingAs($this->manager)->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster', ['rows' => [['university_number' => '2600001', 'name' => 'طالب اختبار', 'email' => 'changed@example.edu']]])->assertOk();
        $this->withUnencryptedCookie(BasicAttendanceService::COOKIE, $a)->getJson('/api/v1/public/basic-attendance/identity')->assertJsonPath('data.student', null);
        $this->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $c, 'otp' => $this->otp, 'remember' => false])->assertUnprocessable();
    }

    public function test_pending_tickets_expire_and_section_history_cannot_be_rewritten(): void
    {
        $id = $this->start();
        $ticket = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $this->token($id)])->assertOk()->json('data.scan_ticket');
        $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'scan_ticket' => $ticket.'bad'])->assertUnprocessable();
        $this->travel(11)->minutes();
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'scan_ticket' => $ticket])->assertUnprocessable();
        $s = DB::table('basic_sections')->find($this->section);
        $this->actingAs($this->manager)->putJson('/api/v1/basic-attendance/sections/'.$s->id, ['course_id' => $s->course_id, 'number' => 'changed', 'academic_year' => $s->academic_year, 'semester' => $s->semester, 'lecturer_ids' => [$this->lecturer->id]])->assertUnprocessable();
    }

    public function test_unverified_claim_never_counts_and_expires_without_blocking_finalization(): void
    {
        $this->mail(); $id = $this->start('single');
        $ticket = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $this->token($id)])->assertOk()->json('data.scan_ticket');
        $challenge = $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'scan_ticket' => $ticket])->assertOk()->json('data.challenge_token');
        $this->transition($id, 'close');
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, str_repeat('x', 64))->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $challenge, 'otp' => $this->otp, 'remember' => false])->assertUnprocessable();
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'check_in_at' => null]);
        $this->actingAs($this->lecturer)->getJson('/api/v1/basic-attendance/sessions/'.$id)->assertJsonPath('data.pending_scans', 1);
        $this->travel(6)->minutes();
        $this->actingAs($this->lecturer)->getJson('/api/v1/basic-attendance/sessions/'.$id)->assertJsonPath('data.pending_scans', 0);
        $this->transition($id, 'finalize');
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'status' => 'absent']);
    }

    public function test_anonymous_and_out_of_section_scans_cannot_block_finalization(): void
    {
        $id = $this->start('single');
        $ticket = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $this->token($id)])->assertOk()->json('data.scan_ticket');
        $outsider = DB::table('basic_students')->insertGetId(['university_number' => '2699999', 'name' => 'طالب خارج الشعبة', 'email' => 'outsider@example.edu', 'created_at' => now(), 'updated_at' => now()]);
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)
            ->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2699999', 'scan_ticket' => $ticket])->assertUnprocessable();
        $this->assertDatabaseHas('basic_scan_claims', ['session_id' => $id, 'student_id' => null, 'consumed_at' => null]);
        $this->assertDatabaseMissing('basic_otp_challenges', ['student_id' => $outsider]);
        $this->transition($id, 'close');
        $this->actingAs($this->lecturer)->getJson('/api/v1/basic-attendance/sessions/'.$id)->assertJsonPath('data.pending_scans', 0);
        $this->transition($id, 'finalize');
        $this->assertDatabaseHas('basic_lecture_sessions', ['id' => $id, 'state' => 'finalized']);
    }

    public function test_lecturer_can_explicitly_finalize_with_a_real_pending_student(): void
    {
        $this->mail(); $id = $this->start('single');
        $ticket = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $this->token($id)])->assertOk()->json('data.scan_ticket');
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)
            ->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'scan_ticket' => $ticket])->assertOk();
        $this->transition($id, 'close');
        $this->actingAs($this->lecturer)->getJson('/api/v1/basic-attendance/sessions/'.$id)
            ->assertJsonPath('data.pending_scans', 1)
            ->assertJsonPath('data.pending_students.0.university_number', '2600001');
        $this->postJson('/api/v1/basic-attendance/sessions/'.$id.'/transition', ['action' => 'finalize'])->assertUnprocessable();
        $this->postJson('/api/v1/basic-attendance/sessions/'.$id.'/transition', ['action' => 'finalize', 'override_pending' => true, 'expected_pending_count' => 0])->assertUnprocessable();
        $this->postJson('/api/v1/basic-attendance/sessions/'.$id.'/transition', ['action' => 'finalize', 'override_pending' => true, 'expected_pending_count' => 1])
            ->assertOk()->assertJsonPath('data.pending_scans', 0);
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'status' => 'absent']);
        $this->assertDatabaseMissing('basic_scan_claims', ['session_id' => $id, 'consumed_at' => null]);
        $audit = DB::table('basic_attendance_audits')->where('session_id', $id)->where('event', 'session.finalize')->first();
        $this->assertSame(1, json_decode($audit->details, true)['pending_students']);
        $this->assertTrue(json_decode($audit->details, true)['override_pending']);
    }

    public function test_a_scan_claim_cannot_be_reused_for_another_student_or_browser(): void
    {
        $this->mail(); $id = $this->start('single');
        $ticket = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $this->token($id)])->assertOk()->json('data.scan_ticket');
        $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'scan_ticket' => $ticket])->assertUnprocessable();
        $challenge = $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'scan_ticket' => $ticket])->assertOk()->json('data.challenge_token');
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600002', 'scan_ticket' => $ticket])->assertUnprocessable();
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, 'another-browser')->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $challenge, 'otp' => $this->otp, 'remember' => false])->assertUnprocessable();
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0], 'check_in_at' => null]);
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $ticket)->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $challenge, 'otp' => $this->otp, 'remember' => false])->assertOk()->assertJsonPath('data.attendance.phase', 'check_in');
    }

    public function test_reopening_the_same_qr_in_the_same_browser_reuses_the_pending_scan(): void
    {
        $id = $this->start('single');
        $qr = $this->token($id);
        $first = $this->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $qr])->assertOk()->json('data.scan_ticket');
        $second = $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $first)->postJson('/api/v1/public/basic-attendance/prepare', ['qr' => $qr])->assertOk()->json('data.scan_ticket');
        $this->assertSame($first, $second);
        $this->assertDatabaseCount('basic_scan_claims', 1);
    }

    public function test_double_check_can_open_exit_while_a_valid_check_in_is_waiting_for_email(): void
    {
        $this->mail(); $id = $this->start('double');
        $request = $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'qr' => $this->token($id)])->assertOk();
        $claim = $request->getCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, false)->getValue();
        $this->transition($id, 'close');
        $this->transition($id, 'open_exit');
        $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $claim)->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $request->json('data.challenge_token'), 'otp' => $this->otp, 'remember' => false])->assertOk();
        $record = DB::table('basic_lecture_records')->where('session_id', $id)->where('student_id', $this->students[0])->first();
        $this->assertNotNull($record->check_in_at);
        $this->assertNull($record->check_out_at);
    }

    public function test_same_origin_encrypted_cookie_round_trip_registers_the_second_check(): void
    {
        $this->mail(); $id = $this->start();
        $this->withHeader('Origin', 'http://localhost');
        $request = $this->postJson('/api/v1/public/basic-attendance/request-otp', ['university_number' => '2600001', 'qr' => $this->token($id)])->assertOk();
        $c = $request->json('data.challenge_token');
        $claim = $request->getCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, false)->getValue();
        $r = $this->withUnencryptedCookie(BasicAttendanceService::SCAN_CLAIM_COOKIE, $claim)->postJson('/api/v1/public/basic-attendance/verify-otp', ['challenge_token' => $c, 'otp' => $this->otp, 'remember' => true])->assertOk();
        $cookie = $r->getCookie(BasicAttendanceService::COOKIE, false);
        $this->assertGreaterThan(80, strlen($cookie->getValue()));
        $this->withUnencryptedCookie(BasicAttendanceService::COOKIE, $cookie->getValue())->getJson('/api/v1/public/basic-attendance/identity')->assertJsonPath('data.student.university_number', '2600001');
        $this->transition($id, 'close'); $this->transition($id, 'open_exit');
        $this->postJson('/api/v1/public/basic-attendance/scan', ['qr' => $this->token($id)])->assertOk()->assertJsonPath('data.phase', 'check_out');
    }

    public function test_anonymous_students_sharing_campus_ip_are_not_one_device(): void
    {
        for ($i = 0; $i < 40; $i++) $this->getJson('/api/v1/public/basic-attendance/identity')->assertOk();
        $a = $this->device($this->students[0]);
        for ($i = 0; $i < 30; $i++) $this->withUnencryptedCookie(BasicAttendanceService::COOKIE, $a)->getJson('/api/v1/public/basic-attendance/identity')->assertOk();
        $this->getJson('/api/v1/public/basic-attendance/identity')->assertStatus(429);
    }

    public function test_report_pagination_export_and_large_section_snapshot(): void
    {
        $rows = [];
        for ($n = 100; $n < 450; $n++) $rows[] = ['university_number' => '2600'.$n, 'name' => 'Student '.$n, 'email' => 'bulk'.$n.'@example.edu'];
        $this->actingAs($this->manager)->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster', compact('rows'))->assertOk();
        $id = $this->start('single');
        $this->assertSame(353, DB::table('basic_lecture_records')->where('session_id', $id)->count());
        $this->transition($id, 'finalize');
        for ($i = 0; $i < 7; $i++) $this->transition($this->start('single'), 'finalize');
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/report')->assertJsonCount(7, 'data.sessions')->assertJsonPath('data.pagination.total', 8);
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/report?offset=7')->assertJsonCount(1, 'data.sessions');
        $download = $this->get('/api/v1/basic-attendance/sections/'.$this->section.'/export?detail=1')->assertOk();
        $this->assertStringContainsString('.xlsx', $download->headers->get('Content-Disposition'));
        $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $sheet = $book->getActiveSheet();
        $this->assertCount(1, $sheet->getDrawingCollection());
        $this->assertSame(__('basic_attendance.report_title'), $sheet->getCell('A7')->getValue());
        $this->assertSame(__('basic_attendance.message15'), $sheet->getCell('A13')->getValue());
        $this->assertSame('طالب اختبار 1', $sheet->getCell('B14')->getValue());
        $this->assertSame('2600001', $sheet->getCell('A14')->getValue());
        $this->assertSame('Student 100', $sheet->getCell('B38')->getValue());
        $this->assertSame('2600100', $sheet->getCell('A38')->getValue());
        $this->assertSame(13 + 353 * 8, $sheet->getHighestRow());
        $this->assertSame('s', $sheet->getCell('A14')->getDataType());
        $this->assertSame(__('basic_attendance.status_absent'), $sheet->getCell('F14')->getValue());
        $this->assertSame('C14', $sheet->getFreezePane());
        $this->assertIsNumeric($sheet->getCell('D14')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_semester_summary_includes_finalized_lectures_from_different_months(): void
    {
        $path = '/api/v1/basic-attendance/sections/'.$this->section;
        $student = $this->students[0];
        $warning = $path.'/students/'.$student.'/absence-warning';
        $session = $this->start('single');
        DB::table('basic_lecture_sessions')->where('id', $session)->update(['opened_at' => '2026-09-03 09:00:00']);
        $this->transition($session, 'finalize');
        $this->actingAs($this->lecturer)->postJson($warning, ['threshold' => 2])->assertUnprocessable();
        $this->postJson($warning, ['threshold' => 4])->assertUnprocessable();

        $session = $this->start('single');
        DB::table('basic_lecture_sessions')->where('id', $session)->update(['opened_at' => '2027-01-15 09:00:00']);
        $this->transition($session, 'finalize');
        $summary = $this->getJson($path.'/summary')->assertOk();
        $this->assertSame(2, $summary->json('data.finalized_sessions'));
        $this->assertSame(2, $summary->json('data.students.0.total_absent'));
        $sent = [];
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function ($body) use (&$sent) { $sent[] = $body; });
        $this->actingAs($this->other)->postJson($warning, ['threshold' => 2])->assertNotFound();
        $this->actingAs($this->lecturer)->postJson($warning, ['threshold' => 2])->assertOk();
        $this->postJson($warning, ['threshold' => 2])->assertUnprocessable();
        $this->assertDatabaseHas('basic_absence_notifications', ['section_id' => $this->section, 'student_id' => $student, 'threshold' => 2, 'absence_count' => 2]);

        $session = $this->start('single');
        $this->transition($session, 'finalize');
        $this->actingAs($this->manager)->postJson($warning, ['threshold' => 3])->assertOk();
        $this->assertCount(2, $sent);
        $this->assertNotSame($sent[0], $sent[1]);
        $this->assertNotEmpty($sent[0]);
        $this->assertNotEmpty($sent[1]);
        $this->getJson($path.'/summary')->assertJsonPath('data.students.0.total_absent', 3)->assertJsonPath('data.students.0.notifications.3', now()->toDateTimeString());

        $download = $this->get($path.'/export')->assertOk();
        $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $sheet = $book->getActiveSheet();
        $this->assertCount(1, $sheet->getDrawingCollection());
        $this->assertSame(__('basic_attendance.report_semester_title'), $sheet->getCell('A7')->getValue());
        $this->assertSame('2600001', $sheet->getCell('A14')->getValue());
        $this->assertSame('s', $sheet->getCell('A14')->getDataType());
        $this->assertSame(3, $sheet->getCell('F14')->getValue());
        $this->assertSame('C14', $sheet->getFreezePane());
        $book->disconnectWorksheets();
    }

    public function test_three_absence_email_names_only_the_basic_sciences_director(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $session = $this->start('single');
            $this->transition($session, 'finalize');
        }

        $sent = [];
        Mail::shouldReceive('raw')->once()->andReturnUsing(function ($body, $configure) use (&$sent) {
            $email = new Email;
            $configure(new Message($email));
            $sent[] = $body.' '.$email->getSubject();
        });
        $this->actingAs($this->manager)->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/students/'.$this->students[0].'/absence-warning', [
            'threshold' => 3,
        ])->assertOk();

        $this->assertCount(1, $sent);
        $this->assertStringNotContainsString('مدرس المساق', $sent[0]);
        $this->assertStringNotContainsString('course lecturer', $sent[0]);
        $this->assertTrue(str_contains($sent[0], 'راشد مناصرة') || str_contains($sent[0], 'Rashed Manasra'));
        $this->assertStringNotContainsString('مدرس المساق', trans('basic_attendance.warning_subject_3', [], 'ar'));
        $this->assertStringNotContainsString('course lecturer', trans('basic_attendance.warning_subject_3', [], 'en'));
    }

    public function test_bulk_warnings_send_once_only_to_students_at_the_requested_tier(): void
    {
        $path = '/api/v1/basic-attendance/sections/'.$this->section;
        $bulk = $path.'/absence-warnings/bulk';
        for ($n = 0; $n < 2; $n++) {
            $session = $this->start('single');
            $this->transition($session, 'finalize');
        }
        Mail::shouldReceive('raw')->times(5);
        $this->actingAs($this->other)->postJson($bulk, ['threshold' => 2, 'student_ids' => $this->students])->assertNotFound();
        $this->actingAs($this->manager)->postJson($bulk, ['threshold' => 4, 'student_ids' => $this->students])->assertUnprocessable();
        $this->postJson($bulk, ['threshold' => 2, 'student_ids' => $this->students])
            ->assertOk()->assertJsonCount(3, 'data.sent');
        $this->postJson($bulk, ['threshold' => 2, 'student_ids' => $this->students])
            ->assertOk()->assertJsonCount(3, 'data.already_sent');

        DB::table('basic_students')->where('id', $this->students[2])->update(['email' => 'invalid-address']);
        $session = $this->start('single');
        $this->transition($session, 'finalize');
        $this->postJson($bulk, ['threshold' => 3, 'student_ids' => $this->students])
            ->assertOk()->assertJsonCount(2, 'data.sent')->assertJsonCount(1, 'data.missing_email');
        $this->assertDatabaseCount('basic_absence_notifications', 5);
        $this->postJson($bulk, ['threshold' => 2, 'student_ids' => $this->students])
            ->assertOk()->assertJsonCount(3, 'data.not_eligible');
    }

    public function test_previous_six_absence_notice_is_not_resent_as_a_three_absence_notice(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $session = $this->start('single');
            $this->transition($session, 'finalize');
        }
        DB::table('basic_absence_notifications')->insert([
            'section_id' => $this->section, 'student_id' => $this->students[0],
            'threshold' => 6, 'absence_count' => 6, 'sent_by' => $this->manager->id, 'sent_at' => now(),
        ]);
        $path = '/api/v1/basic-attendance/sections/'.$this->section;
        $this->actingAs($this->manager)->getJson($path.'/summary')
            ->assertJsonPath('data.students.0.notifications.3', now()->toDateTimeString());
        Mail::shouldReceive('raw')->never();
        $this->postJson($path.'/students/'.$this->students[0].'/absence-warning', ['threshold' => 3])->assertUnprocessable();
    }

    public function test_manager_semester_overview_groups_course_section_and_actual_lecturer(): void
    {
        $id = $this->start('single');
        $this->transition($id, 'finalize');
        $this->actingAs($this->lecturer)->getJson('/api/v1/basic-attendance/overview')->assertForbidden();
        $response = $this->actingAs($this->manager)->getJson('/api/v1/basic-attendance/overview')->assertOk();
        $rows = collect($response->json('data.sections'));
        $section = $rows->firstWhere('id', $this->section);
        $this->assertSame('BASIC101', $section['course_code']);
        $this->assertSame('1', $section['number']);
        $this->assertSame($this->lecturer->id, $section['lecturers'][0]['lecturer_id']);
        $this->assertSame(1, $section['lecturers'][0]['lectures']);
        $this->assertSame(3, $section['lecturers'][0]['absent']);
        $this->assertSame([], $rows->firstWhere('id', $this->otherSection)['lecturers']);
    }

    public function test_semester_reports_count_incomplete_as_present_and_exclude_legacy_excused_records(): void
    {
        $id = $this->start('double');
        $this->transition($id, 'close');
        $this->transition($id, 'open_exit');
        $this->transition($id, 'finalize');
        DB::table('basic_lecture_records')->where('session_id', $id)->where('student_id', $this->students[0])->update(['status' => 'incomplete']);
        DB::table('basic_lecture_records')->where('session_id', $id)->where('student_id', $this->students[1])->update(['status' => 'excused']);

        $overview = $this->actingAs($this->manager)->getJson('/api/v1/basic-attendance/overview')->assertOk();
        $lecturer = collect($overview->json('data.sections'))->firstWhere('id', $this->section)['lecturers'][0];
        $this->assertSame(1, $lecturer['present']);
        $this->assertSame(1, $lecturer['absent']);
        $this->assertArrayNotHasKey('excused', $lecturer);
        $this->assertArrayNotHasKey('late', $lecturer);

        $summary = $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/summary')->assertOk();
        $student = collect($summary->json('data.students'))->firstWhere('id', $this->students[0]);
        $this->assertSame(1, $student['present']);
        $this->assertSame(0, $student['absent']);
        $this->assertSame(1, $student['sessions']);
        $legacyExcused = collect($summary->json('data.students'))->firstWhere('id', $this->students[1]);
        $this->assertSame(0, $legacyExcused['sessions']);
        $this->assertArrayNotHasKey('excused', $legacyExcused);
        $this->assertArrayNotHasKey('late', $legacyExcused);
    }

    public function test_manager_must_choose_assigned_lecturer_when_section_has_multiple(): void
    {
        DB::table('basic_section_lecturers')->insert(['section_id' => $this->section, 'user_id' => $this->other->id]);
        $path = '/api/v1/basic-attendance/sections/'.$this->section.'/sessions';
        $body = ['title' => 'محاضرة اختبار', 'mode' => 'single', 'window_minutes' => 5, 'late_after_minutes' => 2];
        $this->actingAs($this->manager)->postJson($path, $body)->assertUnprocessable();
        $id = $this->postJson($path, $body + ['lecturer_id' => $this->other->id])->assertCreated()->json('data.id');
        $this->assertSame($this->other->id, (int) DB::table('basic_lecture_sessions')->where('id', $id)->value('lecturer_id'));
        $this->actingAs($this->lecturer)->postJson('/api/v1/basic-attendance/sessions/'.$id.'/transition', ['action' => 'finalize'])->assertOk();
        $rows = collect($this->actingAs($this->manager)->getJson('/api/v1/basic-attendance/overview')->assertOk()->json('data.sections'));
        $this->assertSame($this->other->id, $rows->firstWhere('id', $this->section)['lecturers'][0]['lecturer_id']);
    }

    public function test_only_basic_attendance_administrator_can_archive_records_with_confirmation(): void
    {
        $id = $this->start('single');
        $url = '/api/v1/basic-attendance/sessions/'.$id;
        $payload = ['confirm' => 'محاضرة اختبار', 'reason' => 'بيانات فحص تجريبي'];
        $this->actingAs($this->lecturer)->deleteJson($url, $payload)->assertForbidden();
        $this->actingAs($this->manager)->deleteJson($url, $payload)->assertUnprocessable();
        $this->transition($id, 'finalize');
        $this->actingAs($this->manager)->deleteJson($url, ['confirm' => 'خطأ', 'reason' => $payload['reason']])->assertUnprocessable();
        $this->deleteJson($url, $payload)->assertOk();
        $this->assertNotNull(DB::table('basic_lecture_sessions')->where('id', $id)->value('archived_at'));
        $this->assertDatabaseHas('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0]]);
        $this->assertDatabaseHas('basic_attendance_audits', ['session_id' => $id, 'event' => 'session.archived']);
        $this->getJson($url)->assertNotFound();
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/report')->assertJsonPath('data.pagination.total', 0);
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/summary')->assertJsonPath('data.finalized_sessions', 0);
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/summary')->assertJsonPath('data.students.0.total_absent', 0);
    }

    public function test_archiving_section_or_course_hides_descendants_without_erasing_student_history(): void
    {
        $id = $this->start('single');
        $this->transition($id, 'finalize');
        $this->actingAs($this->manager)->deleteJson('/api/v1/basic-attendance/sections/'.$this->section, ['confirm' => '1', 'reason' => 'بيانات فحص تجريبي'])->assertOk();
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster')->assertNotFound();
        $this->assertDatabaseMissing('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0]]);
        $this->assertDatabaseMissing('basic_sections', ['id' => $this->section]);
        $course = DB::table('basic_courses')->where('code', 'BASIC101')->value('id');
        $this->deleteJson('/api/v1/basic-attendance/courses/'.$course, ['confirm' => 'BASIC101', 'reason' => 'بيانات فحص تجريبي'])->assertOk();
        $this->assertDatabaseMissing('basic_courses', ['id' => $course]);
        $this->getJson('/api/v1/basic-attendance/options')->assertJsonMissing(['code' => 'BASIC101']);
    }

    public function test_explicit_permission_adds_one_enrolled_student_to_a_finalized_register(): void
    {
        $id = $this->start('single');
        $this->transition($id, 'finalize');
        $this->actingAs($this->manager)->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster/student', [
            'university_number' => '2600004', 'name' => 'طالبة جديدة', 'email' => 'new-final@example.edu',
        ])->assertCreated();
        $studentId = DB::table('basic_students')->where('university_number', '2600004')->value('id');
        $path = '/api/v1/basic-attendance/sessions/'.$id.'/students';
        $payload = ['student_id' => $studentId, 'status' => 'present', 'reason' => 'حضر الطالب ولم يكن مدرجًا عند اعتماد الكشف'];
        $this->postJson($path, $payload)->assertForbidden();
        $this->getJson('/api/v1/basic-attendance/sessions/'.$id)->assertJsonPath('data.roster_candidates', []);

        $systemAdmin = $this->user('SYS_ADMIN');
        $this->actingAs($systemAdmin)->getJson('/api/v1/basic-attendance/sessions/'.$id)
            ->assertOk()->assertJsonPath('data.roster_candidates.0.id', $studentId);
        $this->postJson($path, $payload)->assertOk()
            ->assertJsonPath('data.counts.present', 1)
            ->assertJsonPath('data.roster_candidates', []);
        $this->assertDatabaseHas('basic_lecture_records', [
            'session_id' => $id, 'student_id' => $studentId, 'status' => 'present', 'source' => 'manual', 'check_in_at' => null,
        ]);
        $this->assertDatabaseHas('basic_attendance_audits', ['session_id' => $id, 'event' => 'record.added_after_finalization']);
        $this->postJson($path, $payload)->assertUnprocessable()->assertJsonValidationErrors('student_id');
        $this->getJson('/api/v1/basic-attendance/sections/'.$this->section.'/summary')
            ->assertOk()->assertJsonPath('data.students.3.present', 1);
    }

    public function test_permanent_section_and_course_deletion_free_identifiers_and_remove_dependents(): void
    {
        $id = $this->start('single');
        $sectionPath = '/api/v1/basic-attendance/sections/'.$this->section;
        $reason = 'إزالة بيانات تجريبية وإتاحة الرقم من جديد';
        $this->actingAs($this->manager)->deleteJson($sectionPath, ['confirm' => '1', 'reason' => $reason])
            ->assertUnprocessable();
        $this->transition($id, 'finalize');
        DB::table('basic_sections')->where('id', $this->section)->update(['archived_at' => now()]);
        $claim = DB::table('basic_scan_claims')->insertGetId([
            'session_id' => $id, 'student_id' => $this->students[0],
            'token_hash' => hash('sha256', 'deletion-claim'), 'phase' => 'check_in', 'version' => 1,
            'scanned_at' => now(), 'expires_at' => now()->addMinutes(10),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('basic_otp_challenges')->insert([
            'student_id' => $this->students[0], 'scan_claim_id' => $claim, 'pending_session_id' => $id,
            'token_hash' => hash('sha256', 'deletion-otp'), 'otp_hash' => bcrypt('123456'),
            'attempts' => 0, 'expires_at' => now()->addMinutes(5),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->manager)->getJson('/api/v1/basic-attendance/archived')->assertOk()
            ->assertJsonPath('data.sections.0.id', $this->section);
        $this->deleteJson($sectionPath, ['confirm' => '1', 'reason' => $reason])->assertOk();
        $this->assertDatabaseMissing('basic_sections', ['id' => $this->section]);
        $this->assertDatabaseMissing('basic_lecture_sessions', ['id' => $id]);
        $this->assertDatabaseMissing('basic_lecture_records', ['session_id' => $id]);
        $this->assertDatabaseMissing('basic_scan_claims', ['id' => $claim]);
        $this->assertDatabaseMissing('basic_otp_challenges', ['scan_claim_id' => $claim]);
        $this->assertDatabaseMissing('basic_students', ['id' => $this->students[0]]);
        $this->assertDatabaseHas('basic_attendance_audits', ['event' => 'section.purged']);

        $courseId = DB::table('basic_courses')->where('code', 'BASIC101')->value('id');
        $this->deleteJson('/api/v1/basic-attendance/courses/'.$courseId, [
            'confirm' => 'BASIC101', 'reason' => $reason,
        ])->assertOk();
        $this->assertDatabaseMissing('basic_courses', ['id' => $courseId]);
        $this->postJson('/api/v1/basic-attendance/courses', [
            'code' => 'BASIC101', 'name' => 'مساق جديد', 'academic_level' => 'first',
        ])->assertCreated();
    }

    public function test_student_deletion_affects_one_section_only_and_frees_orphan_number(): void
    {
        $id = $this->start('single');
        $this->transition($id, 'finalize');
        $path = '/api/v1/basic-attendance/sections/'.$this->section.'/roster/'.$this->students[0];
        $payload = ['confirm' => '2600001', 'reason' => 'إزالة تسجيل الطالب وكشفه من هذه الشعبة'];
        $this->actingAs($this->manager)->deleteJson($path, ['confirm' => 'wrong', 'reason' => $payload['reason']])
            ->assertUnprocessable();
        $this->deleteJson($path, $payload)->assertOk();
        $this->assertDatabaseMissing('basic_students', ['id' => $this->students[0]]);
        $this->assertDatabaseMissing('basic_lecture_records', ['session_id' => $id, 'student_id' => $this->students[0]]);
        $this->postJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster/student', [
            'university_number' => '2600001', 'name' => 'طالب جديد', 'email' => 'reused@example.edu',
        ])->assertCreated();

        $otherStudent = $this->students[1];
        DB::table('basic_enrollments')->insert([
            'section_id' => $this->otherSection, 'student_id' => $otherStudent,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deleteJson('/api/v1/basic-attendance/sections/'.$this->section.'/roster/'.$otherStudent, [
            'confirm' => '2600002', 'reason' => $payload['reason'],
        ])->assertOk();
        $this->assertDatabaseHas('basic_students', ['id' => $otherStudent, 'university_number' => '2600002']);
        $this->assertDatabaseHas('basic_enrollments', ['section_id' => $this->otherSection, 'student_id' => $otherStudent]);
        $this->assertDatabaseMissing('basic_lecture_records', ['session_id' => $id, 'student_id' => $otherStudent]);
    }
}
