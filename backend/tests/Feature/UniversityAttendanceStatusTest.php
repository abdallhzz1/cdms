<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClinicalSession;
use App\Models\ClinicalUniversityAttendanceRecord;
use App\Models\ClinicalUniversityLecture;
use App\Models\ClinicalUniversitySession;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentGroup;
use App\Models\StudentGroupAssignment;
use App\Models\StudentSubgroup;
use App\Models\User;
use App\Services\ClinicalAttendance\QrAttendanceService;
use App\Services\ClinicalAttendance\UniversityQrAttendanceService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UniversityAttendanceStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Person $instructor;

    private ClinicalUniversityLecture $lecture;

    private array $students;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-26 08:00:00'));
        config()->set('clinical_attendance.enabled', true);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        $this->actor = User::factory()->create();
        $this->actor->roles()->attach(Role::where('code', 'ADMIN_ASSISTANT')->value('id'));
        $this->actor->directPermissions()->attach(Permission::where('code', 'university_lectures.attendance.manage')->value('id'));
        $this->instructor = Person::factory()->create();
        $year = AcademicYear::factory()->create();
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id]);
        $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id]);
        $this->students = [];
        foreach (range(1, 2) as $i) {
            $student = Student::factory()->create(['academic_year_id' => $year->id]);
            StudentGroupAssignment::factory()->create(['student_id' => $student->id, 'academic_year_id' => $year->id, 'student_group_id' => $group->id, 'student_subgroup_id' => $subgroup->id, 'valid_from' => today()->subDay(), 'valid_until' => null]);
            $this->students[] = $student;
        }
        $this->lecture = ClinicalUniversityLecture::create(['student_group_id' => $group->id, 'supervisor_person_id' => $this->instructor->id, 'title' => 'University lecture', 'weekday' => 'thursday', 'starts_at' => '08:00', 'ends_at' => '10:00', 'starts_on' => today(), 'ends_on' => today(), 'is_active' => true]);
    }

    private function payload(string $status): array
    {
        return ['session_date' => today()->toDateString(), 'records' => array_map(fn ($student) => ['student_id' => $student->id, 'status' => $status, 'excuse_note' => 'Optional retained note'], $this->students)];
    }

    public function test_manual_and_approved_correction_inputs_accept_only_present_and_absent(): void
    {
        $url = '/api/v1/operational/university-attendance/plans/'.$this->lecture->id.'/day';
        $this->actingAs($this->actor);
        foreach (['late', 'excused', 'unknown'] as $status) {
            $this->postJson($url, $this->payload($status))->assertUnprocessable()->assertJsonValidationErrors('records.0.status');
        }
        $this->assertDatabaseCount('clinical_university_sessions', 0);
        $payload = $this->payload('absent');
        $payload['records'][0]['status'] = 'present';
        $this->postJson($url, $payload)->assertOk();
        $session = $this->lecture->sessions()->firstOrFail();
        $this->assertNotNull($session->approved_at);
        $this->actor->directPermissions()->attach(Permission::where('code', 'university_lectures.attendance.correct_approved')->value('id'));
        $payload = $this->payload('late');
        $payload['correction_reason'] = 'Documented administrative correction';
        $this->actingAs($this->actor->fresh())->postJson($url, $payload)->assertUnprocessable();
        $this->assertSame(['present', 'absent'], $session->records()->orderBy('student_id')->pluck('status')->all());
    }

    public function test_scanning_after_the_former_lateness_limit_is_present_and_closing_marks_only_non_scanners_absent(): void
    {
        config()->set('clinical_attendance.late_after_minutes', 0);
        $service = app(UniversityQrAttendanceService::class);
        $session = $service->open($this->lecture, $this->instructor, $this->actor, today()->toDateString());
        $this->travel(35)->minutes();
        $token = $service->payload($session)['token'];
        $request = Request::create('/api/v1/public/clinical-attendance/scan', 'POST');
        $scan = app(QrAttendanceService::class)->scan($request, $this->students[0], $token);
        $this->assertFalse($scan['idempotent']);
        $this->assertSame('present', $session->records()->where('student_id', $this->students[0]->id)->value('status'));
        $this->assertTrue(app(QrAttendanceService::class)->scan($request, $this->students[0], $token)['idempotent']);
        $service->close($this->lecture, $this->instructor, $this->actor, today()->toDateString());
        $this->assertSame(['present', 'absent'], $session->records()->orderBy('student_id')->pluck('status')->all());
        $this->assertSame(1, AuditLog::where('action', 'clinical_university.qr_scanned')->count());
        $this->assertNotNull($session->fresh()->approved_at);
    }

    public function test_forward_conversion_is_audited_idempotent_and_preserves_original_metadata_and_hospital_statuses(): void
    {
        $session = ClinicalUniversitySession::create(['clinical_university_lecture_id' => $this->lecture->id, 'session_date' => today(), 'supervisor_person_id' => $this->instructor->id, 'qr_state' => 'closed', 'approved_at' => now(), 'approved_by_user_id' => $this->actor->id]);
        $records = [];
        foreach (['late', 'excused'] as $i => $status) {
            $records[] = ClinicalUniversityAttendanceRecord::create(['clinical_university_session_id' => $session->id, 'student_id' => $this->students[$i]->id, 'status' => $status, 'excuse_note' => 'Original note', 'recorded_by_user_id' => $this->actor->id]);
        }
        $before = array_map(fn ($record) => $record->fresh()->getRawOriginal(), $records);
        $sessionBefore = $session->fresh()->getRawOriginal();
        $hospitalSession = ClinicalSession::create(['session_date' => today(), 'title' => 'Site training']);
        $hospital = AttendanceRecord::create(['student_id' => $this->students[0]->id, 'clinical_session_id' => $hospitalSession->id, 'status' => 'late']);
        $migration = require database_path('migrations/2026_11_30_120000_simplify_university_attendance_statuses.php');
        $this->travel(1)->hours();
        $migration->up();
        $migration->up();
        foreach (['present', 'absent'] as $i => $status) {
            $expected = $before[$i];
            $expected['status'] = $status;
            $this->assertSame($expected, $records[$i]->fresh()->getRawOriginal());
            $audit = AuditLog::where('action', 'clinical_university.status_simplified')->where('entity_id', $records[$i]->id)->firstOrFail();
            $this->assertSame($before[$i]['status'], $audit->changes['previous_status']);
            $this->assertSame($status, $audit->changes['status']);
        }
        $this->assertSame(2, AuditLog::where('action', 'clinical_university.status_simplified')->count());
        $this->assertSame($sessionBefore, $session->fresh()->getRawOriginal());
        $this->assertSame('late', $hospital->fresh()->status);
        $this->assertSame(2, DB::table('clinical_university_attendance_records')->count());
    }
}
