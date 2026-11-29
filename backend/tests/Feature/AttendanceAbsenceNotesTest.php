<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AttendanceAbsenceNote;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClinicalQrAttendanceRoster;
use App\Models\ClinicalQrAttendanceSession;
use App\Models\ClinicalSession;
use App\Models\ClinicalUniversityAttendanceRecord;
use App\Models\ClinicalUniversityLecture;
use App\Models\ClinicalUniversitySession;
use App\Models\Course;
use App\Models\DistributionVersion;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\RotationBlock;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroup;
use App\Models\StudentSubgroup;
use App\Models\TrainingSite;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceAbsenceNotesTest extends TestCase
{
    use RefreshDatabase;

    private User $rta;

    private StudentClinicalAssignment $assignment;

    private AttendanceRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->rta = $this->actor(['attendance.review', 'attendance.note']);
        $year = AcademicYear::factory()->create();
        $student = Student::factory()->create(['academic_level' => 'fourth', 'academic_year_id' => $year->id]);
        $course = Course::factory()->create(['academic_level' => 'fourth']);
        $rotation = Rotation::factory()->create(['academic_year_id' => $year->id, 'course_id' => $course->id, 'academic_level' => 'fourth', 'start_date' => '2026-11-01', 'end_date' => '2027-01-23']);
        $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 1, 'to_week' => 12]);
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id]);
        $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id]);
        $version = DistributionVersion::create(['rotation_id' => $rotation->id, 'status' => 'published', 'is_current' => true]);
        $this->assignment = StudentClinicalAssignment::create(['student_id' => $student->id, 'distribution_version_id' => $version->id, 'rotation_block_id' => $block->id, 'student_subgroup_id' => $subgroup->id, 'training_site_id' => TrainingSite::factory()->create()->id, 'supervisor_id' => Person::factory()->create()->id]);
        $session = ClinicalSession::create(['rotation_block_id' => $block->id, 'training_site_id' => $this->assignment->training_site_id, 'session_date' => '2026-11-03', 'title' => 'Clinical session']);
        $this->record = AttendanceRecord::create(['student_id' => $student->id, 'clinical_session_id' => $session->id, 'status' => 'absent', 'excuse_note' => 'Existing supervisor note', 'recorded_by_user_id' => User::factory()->create()->id, 'recording_source' => 'manual']);
    }

    private function actor(array $permissions): User
    {
        $user = User::factory()->create(['assigned_levels' => ['fourth']]);
        $user->roles()->attach(Role::where('code', 'RTA')->firstOrFail(), ['scope_type' => 'global']);
        $user->directPermissions()->attach(Permission::whereIn('code', $permissions)->pluck('id'));

        return $user;
    }

    private function url(string $kind = 'clinical', ?int $id = null): string
    {
        return '/api/v1/attendance-records/'.$kind.'/'.($id ?? $this->record->id).'/absence-notes';
    }

    public function test_note_only_permission_adds_to_a_finalized_qr_absence_without_touching_the_record_roster_or_session(): void
    {
        $qr = ClinicalQrAttendanceSession::create(['public_id' => Str::uuid(), 'assignment_key' => 'test', 'student_clinical_assignment_id' => $this->assignment->id, 'rotation_block_id' => $this->assignment->rotation_block_id, 'training_site_id' => $this->assignment->training_site_id, 'supervisor_id' => $this->assignment->supervisor_id, 'clinical_session_id' => $this->record->clinical_session_id, 'session_date' => '2026-11-03', 'state' => 'finalized', 'version' => 1, 'finalized_at' => now()]);
        $roster = ClinicalQrAttendanceRoster::create(['clinical_qr_attendance_session_id' => $qr->id, 'student_id' => $this->record->student_id, 'outcome' => 'absent', 'recording_source' => 'qr']);
        $this->record->update(['clinical_qr_attendance_roster_id' => $roster->id]);
        $before = $this->record->fresh()->getRawOriginal();
        $qrBefore = $qr->fresh()->getRawOriginal();
        $rosterBefore = $roster->fresh()->getRawOriginal();
        $created = $this->actingAs($this->rta)->postJson($this->url(), ['body' => '  Called the student  '])->assertCreated()->assertJsonPath('data.body', 'Called the student')->assertJsonPath('data.author', $this->rta->name);
        $this->assertStringContainsString('no-store', $created->headers->get('Cache-Control'));
        $this->getJson($this->url())->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame($before, $this->record->fresh()->getRawOriginal());
        $this->assertSame($qrBefore, $qr->fresh()->getRawOriginal());
        $this->assertSame($rosterBefore, $roster->fresh()->getRawOriginal());
        $this->postJson('/api/v1/attendance-records', ['clinical_session_id' => $this->record->clinical_session_id, 'student_id' => $this->record->student_id, 'status' => 'present'])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'attendance_absence_note', 'entity_id' => $created->json('data.id'), 'user_id' => $this->rta->id, 'student_id' => $this->record->student_id]);
        $this->assertStringNotContainsString('Called', json_encode(AuditLog::where('entity_type', 'attendance_absence_note')->first()->changes));
        $review = $this->getJson('/api/v1/attendance-records/review-group?student_group_id='.$this->assignment->studentSubgroup->student_group_id)->assertOk()->json('data.subgroups.0.rotations.0.weeks');
        $day = collect($review)->flatMap(fn ($week) => $week['students'])->flatMap(fn ($student) => $student['days'])->firstWhere('record_id', $this->record->id);
        $this->assertSame('clinical', $day['record_type']);
        $this->assertSame(1, $day['absence_notes_count']);
    }

    public function test_notes_reject_present_unrecorded_and_changed_records_and_any_attendance_payload(): void
    {
        $this->actingAs($this->rta);
        foreach (['present', 'late', 'excused'] as $status) {
            $this->record->update(['status' => $status]);
            $this->postJson($this->url(), ['body' => 'Not allowed'])->assertUnprocessable();
        }
        $this->record->update(['status' => 'absent']);
        foreach ([['body' => ''], ['body' => '   '], ['body' => str_repeat('x', 2001)], ['body' => 'Injection', 'status' => 'present'], ['body' => 'Injection', 'created_by' => 999]] as $payload) {
            $this->postJson($this->url(), $payload)->assertUnprocessable();
        }
        $this->postJson($this->url('clinical', 999999), ['body' => 'Missing record'])->assertNotFound();
        $this->assertDatabaseCount('attendance_absence_notes', 0);
        $this->assertSame('absent', $this->record->fresh()->status);
    }

    public function test_permissions_revocation_cohort_and_assignment_scope_are_enforced_for_reads_and_writes(): void
    {
        $noteOnly = $this->actor(['attendance.note']);
        $this->actingAs($noteOnly)->getJson($this->url())->assertForbidden();
        $this->postJson($this->url(), ['body' => 'No review access'])->assertForbidden();
        $reader = $this->actor(['attendance.review']);
        $this->actingAs($reader)->getJson($this->url())->assertOk();
        $this->postJson($this->url(), ['body' => 'No permission'])->assertForbidden();
        $this->actingAs($this->rta)->postJson($this->url(), ['body' => 'Allowed'])->assertCreated();
        $this->rta->directPermissions()->detach(Permission::where('code', 'attendance.note')->value('id'));
        $this->actingAs($this->rta->fresh())->postJson($this->url(), ['body' => 'Revoked'])->assertForbidden();
        $this->rta->directPermissions()->attach(Permission::where('code', 'attendance.note')->value('id'));
        $this->rta->update(['assigned_levels' => ['fifth']]);
        $this->actingAs($this->rta->fresh())->getJson($this->url())->assertForbidden();
        $this->postJson($this->url(), ['body' => 'Other cohort'])->assertForbidden();
        $this->rta->update(['assigned_levels' => ['fourth']]);
        $this->assignment->distributionVersion->update(['is_current' => false]);
        $this->actingAs($this->rta->fresh())->postJson($this->url(), ['body' => 'Outdated assignment'])->assertForbidden();
        $this->assertDatabaseCount('attendance_absence_notes', 1);
    }

    public function test_approved_university_absences_have_independent_paginated_notes_without_changing_approval(): void
    {
        $lecture = ClinicalUniversityLecture::create(['student_group_id' => $this->assignment->studentSubgroup->student_group_id, 'supervisor_person_id' => $this->assignment->supervisor_id, 'title' => 'Lecture', 'weekday' => 'tuesday', 'starts_at' => '09:00', 'ends_at' => '10:00', 'starts_on' => '2026-11-03', 'ends_on' => '2026-11-03', 'is_active' => true]);
        $session = ClinicalUniversitySession::create(['clinical_university_lecture_id' => $lecture->id, 'session_date' => '2026-11-03', 'supervisor_person_id' => $this->assignment->supervisor_id, 'qr_state' => 'closed', 'approved_at' => now(), 'approved_by_user_id' => $this->rta->id]);
        $record = ClinicalUniversityAttendanceRecord::create(['clinical_university_session_id' => $session->id, 'student_id' => $this->record->student_id, 'status' => 'absent', 'excuse_note' => 'Original lecture note']);
        $before = $record->fresh()->getRawOriginal();
        $sessionBefore = $session->fresh()->getRawOriginal();
        $url = $this->url('university', $record->id);
        $this->actingAs($this->rta)->postJson($url, ['body' => 'Lecture follow-up'])->assertCreated();
        foreach (range(1, 10) as $i) {
            AttendanceAbsenceNote::create(['university_record_id' => $record->id, 'created_by' => $this->rta->id, 'body' => 'Note '.$i]);
        }
        $this->getJson($url)->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('meta.total', 11)->assertJsonPath('meta.last_page', 2);
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(1, 'data');
        $weeks = $this->getJson('/api/v1/attendance-records/review-group?student_group_id='.$lecture->student_group_id)->assertOk()->json('data.subgroups.0.rotations.0.weeks');
        $day = collect($weeks)->flatMap(fn ($week) => $week['students'])->flatMap(fn ($student) => $student['days'])->first(fn ($day) => ($day['record_type'] ?? null) === 'university' && $day['record_id'] === $record->id);
        $this->assertSame(11, $day['absence_notes_count']);
        $this->getJson($this->url())->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->assertSame($sessionBefore, $session->fresh()->getRawOriginal());
        $record->update(['status' => 'present']);
        $this->postJson($url, ['body' => 'Now present'])->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 11);
    }

    public function test_migration_and_seeders_grant_the_configurable_permission_without_attendance_edit_access(): void
    {
        $migration = require database_path('migrations/2026_11_29_160000_add_attendance_absence_notes.php');
        $migration->up();
        $migration->up();
        $this->seed(RolePermissionSeeder::class);
        foreach (['RTA', 'ADMIN_ASSISTANT'] as $code) {
            $this->assertSame(1, Role::where('code', $code)->first()->permissions()->where('code', 'attendance.note')->count());
        }
        $this->assertFalse(Role::where('code', 'RTA')->first()->permissions()->where('code', 'attendance.record')->exists());
    }
}
