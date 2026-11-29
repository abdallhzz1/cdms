<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClinicalSession;
use App\Models\Course;
use App\Models\GradeEntry;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RotationBlock;
use App\Models\Student;
use App\Models\StudentCourseEnrollment;
use App\Models\StudentGroup;
use App\Models\StudentGroupAssignment;
use App\Models\StudentProfileNote;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentProfileNotesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 29)->startOfDay());
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    private function actor(array $permissions, string $role = 'ADMIN_ASSISTANT'): User
    {
        $user = User::factory()->create(['is_active' => true, 'assigned_levels' => ['fourth']]);
        $user->roles()->attach(Role::where('code', $role)->firstOrFail(), ['scope_type' => 'global']);
        $user->directPermissions()->attach(Permission::whereIn('code', $permissions)->pluck('id'));

        return $user;
    }

    public function test_notes_have_server_authorship_versions_and_audited_soft_deletion_without_overwriting_profile_data(): void
    {
        $actor = $this->actor(['students.view', 'students.update']);
        $student = Student::factory()->create(['notes' => 'Legacy administrative note', 'documents' => [['id' => 'existing-file', 'title' => 'Existing file']]]);
        $url = '/api/v1/students/'.$student->id.'/notes';
        $created = $this->actingAs($actor)->postJson($url, ['body' => '  Visit follow-up  ', 'created_by' => 999])->assertCreated()->assertJsonPath('data.author', $actor->name)->assertJsonPath('data.body', 'Visit follow-up');
        $id = $created->json('data.id');
        $version = $created->json('data.version');
        $this->assertStringContainsString('no-store', $created->headers->get('Cache-Control'));
        $read = $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.version', $version);
        $createdAt = $read->json('data.0.created_at');
        $updated = $this->putJson($url.'/'.$id, ['body' => 'Edited follow-up', 'version' => $version])->assertOk()->assertJsonPath('data.editor', $actor->name)->assertJsonPath('data.created_at', $createdAt);
        $this->putJson($url.'/'.$id, ['body' => 'Stale overwrite', 'version' => $version])->assertUnprocessable();
        $this->deleteJson($url.'/'.$id, ['version' => $version])->assertUnprocessable();
        $this->deleteJson($url.'/'.$id, ['version' => $updated->json('data.version')])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSoftDeleted('student_profile_notes', ['id' => $id]);
        $this->assertSame('Legacy administrative note', $student->fresh()->notes);
        $this->assertSame('existing-file', $student->fresh()->documents[0]['id']);
        $audits = AuditLog::where('entity_type', 'student_profile_note')->get();
        $this->assertCount(3, $audits);
        $this->assertStringNotContainsString('follow-up', json_encode($audits->pluck('changes')));
    }

    public function test_notes_follow_student_permissions_scope_and_cannot_be_changed_through_another_student_url(): void
    {
        $student = Student::factory()->create(['academic_level' => 'fourth']);
        $other = Student::factory()->create(['academic_level' => 'fifth']);
        $admin = $this->actor(['students.view', 'students.update']);
        $created = $this->actingAs($admin)->postJson('/api/v1/students/'.$other->id.'/notes', ['body' => 'Private fifth-year note'])->assertCreated()->json('data');
        $url = '/api/v1/students/'.$student->id.'/notes/'.$created['id'];
        $this->putJson($url, ['body' => 'Wrong student', 'version' => $created['version']])->assertNotFound();
        $reader = $this->actor(['students.view']);
        $this->actingAs($reader)->getJson('/api/v1/students/'.$other->id.'/notes')->assertOk();
        $this->postJson('/api/v1/students/'.$other->id.'/notes', ['body' => 'Unauthorized'])->assertForbidden();
        $this->deleteJson('/api/v1/students/'.$other->id.'/notes/'.$created['id'], ['version' => $created['version']])->assertForbidden();
        $rta = $this->actor(['students.view', 'students.update'], 'RTA');
        $this->actingAs($rta)->getJson('/api/v1/students/'.$other->id.'/notes')->assertForbidden();
        $this->postJson('/api/v1/students/'.$other->id.'/notes', ['body' => 'Outside cohort'])->assertForbidden();
        $this->putJson('/api/v1/students/'.$other->id.'/notes/'.$created['id'], ['body' => 'Outside cohort', 'version' => $created['version']])->assertForbidden();
        $this->assertDatabaseHas('student_profile_notes', ['id' => $created['id'], 'body' => 'Private fifth-year note']);
    }

    public function test_notes_are_paginated_and_empty_or_oversized_text_is_rejected(): void
    {
        $student = Student::factory()->create();
        $actor = $this->actor(['students.view', 'students.update']);
        foreach (range(1, 12) as $i) {
            StudentProfileNote::create(['student_id' => $student->id, 'created_by' => $actor->id, 'body' => 'Note '.$i]);
        }
        $url = '/api/v1/students/'.$student->id.'/notes';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('meta.total', 12)->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.body', 'Note 12');
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson($url, ['body' => '   '])->assertUnprocessable();
        $this->postJson($url, ['body' => str_repeat('x', 5001)])->assertUnprocessable();
    }

    public function test_profile_group_uses_the_students_year_and_active_dates_including_finite_end_dates(): void
    {
        $actor = $this->actor(['students.view']);
        $year = AcademicYear::factory()->create(['is_current' => true]);
        $oldYear = AcademicYear::factory()->create(['is_current' => false]);
        $student = Student::factory()->create(['academic_year_id' => $year->id, 'academic_level' => 'fourth']);
        $old = StudentGroup::factory()->create(['name' => 'OLD']);
        $current = StudentGroup::factory()->create(['name' => 'N']);
        $future = StudentGroup::factory()->create(['name' => 'FUTURE']);
        StudentGroupAssignment::factory()->create(['student_id' => $student->id, 'academic_year_id' => $oldYear->id, 'student_group_id' => $old->id]);
        StudentGroupAssignment::factory()->create(['student_id' => $student->id, 'academic_year_id' => $year->id, 'student_group_id' => $current->id, 'valid_from' => today()->subDays(10), 'valid_until' => today()->addDays(10)]);
        StudentGroupAssignment::factory()->create(['student_id' => $student->id, 'academic_year_id' => $year->id, 'student_group_id' => $future->id, 'valid_from' => today()->addDays(1)]);
        $this->actingAs($actor)->getJson('/api/v1/students/'.$student->id)->assertOk()->assertJsonPath('data.current_group_name', 'N');
    }

    public function test_profile_sources_return_recorded_grades_and_complete_attendance_totals_across_pages(): void
    {
        $actor = $this->actor(['students.view', 'attendance.review']);
        $student = Student::factory()->create();
        $other = Student::factory()->create();
        $year = AcademicYear::factory()->create();
        $course = Course::factory()->create();
        foreach (range(1, 21) as $i) {
            $enrollment = StudentCourseEnrollment::create(['student_id' => $student->id, 'course_id' => $course->id, 'academic_year_id' => $year->id, 'semester' => 'term-'.$i, 'status' => 'enrolled']);
        }
        GradeEntry::create(['student_course_enrollment_id' => $enrollment->id, 'score' => 0, 'max_score' => 100, 'status' => 'draft']);
        StudentCourseEnrollment::create(['student_id' => $other->id, 'course_id' => $course->id, 'academic_year_id' => $year->id, 'semester' => 'term-1', 'status' => 'enrolled']);
        $url = '/api/v1/student-course-enrollments?student_id='.$student->id.'&include_grades=1&per_page=20';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 21)
            ->assertJsonPath('data.0.academic_year.code', $year->code)->assertJsonPath('data.0.grade_entry.score', '0.00')->assertJsonPath('data.0.grade_entry.status', 'draft');
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'data');

        $block = RotationBlock::factory()->create();
        foreach (range(1, 26) as $i) {
            $session = ClinicalSession::create(['rotation_block_id' => $block->id, 'session_date' => today()->subDays($i), 'title' => 'Session '.$i]);
            AttendanceRecord::create(['student_id' => $student->id, 'clinical_session_id' => $session->id, 'status' => $i <= 20 ? 'present' : 'absent']);
        }
        AttendanceRecord::create(['student_id' => $other->id, 'clinical_session_id' => $session->id, 'status' => 'absent']);
        $url = '/api/v1/attendance-records?student_id='.$student->id.'&page_payload=1&per_page=20';
        $this->getJson($url)->assertOk()->assertJsonCount(20, 'data.items')->assertJsonPath('data.pagination.total', 26)->assertJsonPath('data.summary.present', 20)->assertJsonPath('data.summary.absent', 6);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(6, 'data.items')->assertJsonPath('data.summary.present', 20)->assertJsonPath('data.summary.absent', 6);
    }
}
