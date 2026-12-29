<?php

namespace Tests\Feature\Phase5C;

use App\Models\AuditLog;
use App\Models\AttendanceRecord;
use App\Models\ClinicalSession;
use App\Models\ClinicalAssessment;
use App\Models\Department;
use App\Models\Course;
use App\Models\GradeEntry;
use App\Models\ClinicalAssessmentTemplate;
use App\Models\DistributionVersion;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\RotationBlock;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentCourseEnrollment;
use App\Models\StudentGroup;
use App\Models\StudentSubgroup;
use App\Models\SupervisorAvailability;
use App\Models\TrainingSite;
use App\Models\User;
use App\Services\ClinicalAttendance\QrAttendanceService;
use App\Services\ClinicalAssessmentContinuity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Phase5CTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $unauthorized;
    private Rotation $rotation;
    private Course $course;
    private RotationBlock $block1;
    private Department $department1;
    private TrainingSite $site1;
    private Person $supervisor1;
    private Person $supervisor2;
    private Student $student1;
    private Student $student2;
    private StudentSubgroup $subgroup;
    private DistributionVersion $publishedVersion;
    private StudentClinicalAssignment $assignment1;
    private StudentClinicalAssignment $assignment2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            \Database\Seeders\PermissionSeeder::class,
            \Database\Seeders\RoleSeeder::class,
            \Database\Seeders\RolePermissionSeeder::class,
        ]);

        $adminRole = Role::create([
            'code'     => 'TEST_ADMIN_5C',
            'name_key' => 'admin',
            'name_ar'  => 'Admin',
            'name_en'  => 'Admin',
        ]);
        $adminRole->permissions()->attach(Permission::whereIn('code', [
            'distribution.view',
            'distribution.create',
            'distribution.update',
            'distribution.approve',
            'distribution.publish',
            'distribution.override',
        ])->pluck('id'), ['scope_type' => 'global']);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach($adminRole);

        $this->unauthorized = User::factory()->create();

        $this->department1 = Department::factory()->create([
            'name_en' => 'Surgery',
            'name_ar' => 'الجراحة',
        ]);

        $this->course = Course::factory()->create();

        $this->rotation = Rotation::factory()->create([
            'course_id'      => $this->course->id,
            'name'           => 'Surgery Rotation',
            'start_date'     => '2026-09-01',
            'end_date'       => '2026-10-30',
            'duration_weeks' => 8,
        ]);

        $this->block1 = RotationBlock::factory()->create([
            'rotation_id'   => $this->rotation->id,
            'block_code'    => 'SURG_1',
            'from_week'     => 1,
            'to_week'       => 4,
            'department_id' => $this->department1->id,
        ]);

        $group = StudentGroup::factory()->create([
            'academic_year_id' => $this->rotation->academic_year_id,
            'academic_level'   => $this->rotation->academic_level,
        ]);
        $this->subgroup = StudentSubgroup::factory()->create([
            'student_group_id' => $group->id,
            'is_active'        => true,
        ]);

        $this->student1 = Student::factory()->create([
            'full_name_ar'      => 'أحمد علي',
            'full_name_en'      => 'Ahmad Ali',
            'university_number' => '20260001',
            'academic_year_id'  => $this->rotation->academic_year_id,
            'registration_status' => 'active',
        ]);

        $this->student2 = Student::factory()->create([
            'full_name_ar'      => 'بلال زيد',
            'full_name_en'      => 'Bilal Zaid',
            'university_number' => '20260002',
            'academic_year_id'  => $this->rotation->academic_year_id,
            'registration_status' => 'active',
        ]);

        $this->site1 = TrainingSite::factory()->create([
            'name_en' => 'Al-Ahli Hospital',
            'name_ar' => 'مستشفى الأهلي',
        ]);

        $this->supervisor1 = Person::factory()->create([
            'full_name_ar'   => 'د. عمر كحلوت',
            'full_name_en'   => 'Dr. Omar Kahlout',
            'department_id'  => $this->department1->id,
            'primary_site_id' => $this->site1->id,
            'is_active'      => true,
            'max_students'   => 10,
        ]);

        $this->supervisor2 = Person::factory()->create([
            'full_name_ar'   => 'د. سامي حسن',
            'full_name_en'   => 'Dr. Sami Hassan',
            'department_id'  => $this->department1->id,
            'primary_site_id' => $this->site1->id,
            'is_active'      => true,
            'max_students'   => 1,
        ]);

        SupervisorAvailability::create([
            'person_id' => $this->supervisor1->id,
            'training_site_id' => $this->site1->id,
            'department_id' => $this->department1->id,
            'day' => 'thursday',
            'available_from' => '2026-09-01',
            'available_until' => '2026-10-30',
            'status' => 'work',
        ]);

        $this->publishedVersion = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'status'      => 'published',
            'is_current'  => true,
        ]);

        $this->assignment1 = StudentClinicalAssignment::create([
            'distribution_version_id' => $this->publishedVersion->id,
            'student_id'              => $this->student1->id,
            'student_subgroup_id'     => $this->subgroup->id,
            'rotation_block_id'       => $this->block1->id,
            'training_site_id'        => $this->site1->id,
            'department_id'           => $this->department1->id,
            'supervisor_id'           => $this->supervisor1->id,
        ]);

        $this->assignment2 = StudentClinicalAssignment::create([
            'distribution_version_id' => $this->publishedVersion->id,
            'student_id'              => $this->student2->id,
            'student_subgroup_id'     => $this->subgroup->id,
            'rotation_block_id'       => $this->block1->id,
            'training_site_id'        => $this->site1->id,
            'department_id'           => $this->department1->id,
            'supervisor_id'           => null,
        ]);
    }

    // =========================================================================
    // 1. RBAC & Security
    // =========================================================================

    public function test_attendance_review_group_returns_all_weeks_and_distinguishes_pending_from_absent(): void
    {
        $this->admin->roles()->first()->permissions()->attach(
            Permission::where('code', 'attendance.review')->value('id'), ['scope_type' => 'global']
        );
        $session = ClinicalSession::create([
            'rotation_block_id' => $this->block1->id,
            'training_site_id' => $this->site1->id,
            'session_date' => '2026-09-03',
            'title' => 'Clinical training',
        ]);
        AttendanceRecord::create([
            'clinical_session_id' => $session->id,
            'student_id' => $this->student1->id,
            'status' => 'absent',
            'excuse_note' => 'Medical report pending',
            'recorded_by_user_id' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->getJson('/api/v1/attendance-records/review-group?student_group_id='.$this->subgroup->student_group_id)
            ->assertOk()
            ->assertJsonPath('data.subgroups.0.id', $this->subgroup->id)
            ->assertJsonPath('data.subgroups.0.rotations.0.weeks.0.number', 1)
            ->assertJsonPath('data.subgroups.0.rotations.0.weeks.3.number', 4)
            ->assertJsonPath('data.subgroups.0.rotations.0.weeks.0.students.0.days.0.status', 'absent')
            ->assertJsonPath('data.subgroups.0.rotations.0.weeks.0.students.0.days.0.note', 'Medical report pending')
            ->assertJsonPath('data.subgroups.0.rotations.0.weeks.1.students.0.days.0.status', null)
            ->assertJsonPath('data.subgroups.0.rotations.0.weeks.0.students.1.schedule_issue', 'supervisor_missing');

        $this->actingAs($this->unauthorized)->getJson('/api/v1/attendance-records/review-group?student_group_id='.$this->subgroup->student_group_id)
            ->assertForbidden();
    }

    public function test_unauthenticated_user_cannot_reassign_supervisor(): void
    {
        $this->putJson(
            route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
            ['supervisor_id' => $this->supervisor2->id]
        )->assertStatus(401);
    }

    public function test_unauthorized_user_cannot_reassign_supervisor(): void
    {
        $this->actingAs($this->unauthorized)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
                ['supervisor_id' => $this->supervisor2->id]
            )->assertStatus(403);
    }

    // =========================================================================
    // 2. Supervisor Reassignment — Happy Path
    // =========================================================================

    public function test_authorized_user_can_reassign_supervisor(): void
    {
        $response = $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
                ['supervisor_id' => $this->supervisor2->id]
            );

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.supervisor_id', $this->supervisor2->id);

        $this->assertDatabaseHas('student_clinical_assignments', [
            'id'            => $this->assignment1->id,
            'supervisor_id' => $this->supervisor2->id,
        ]);
    }

    public function test_scored_published_assignment_cannot_be_reassigned_silently(): void
    {
        $mark = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1, 'assessment_kind' => 'weekly',
            'score' => 8, 'max_score' => 10, 'status' => 'submitted',
        ]);

        $this->actingAs($this->admin)->putJson(
            route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
            ['supervisor_id' => $this->supervisor2->id],
        )->assertUnprocessable()->assertJsonValidationErrors('supervisor_id');
        $this->assertSame($this->supervisor1->id, $this->assignment1->fresh()->supervisor_id);
        $this->assertSame($this->assignment1->id, $mark->fresh()->student_clinical_assignment_id);
    }

    public function test_mini_osce_alone_prevents_silent_supervisor_reassignment(): void
    {
        DB::table('clinical_mini_osce_scores')->insert([
            'student_id' => $this->student1->id,
            'rotation_block_id' => $this->block1->id,
            'distribution_version_id' => $this->publishedVersion->id,
            'entered_by_person_id' => $this->supervisor1->id,
            'score' => 4, 'max_score' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->admin)->putJson(
            route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
            ['supervisor_id' => $this->supervisor2->id],
        )->assertUnprocessable()->assertJsonValidationErrors('supervisor_id');
        $this->assertSame($this->supervisor1->id, $this->assignment1->fresh()->supervisor_id);
    }

    public function test_supervisor_reassignment_generates_audit_log(): void
    {
        $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
                ['supervisor_id' => $this->supervisor2->id]
            )->assertStatus(200);

        $log = AuditLog::where('action', 'supervisor.reassigned')
            ->where('entity_id', $this->assignment1->id)
            ->first();

        $this->assertNotNull($log);
        $this->assertEquals($this->admin->id, $log->user_id);
        $this->assertEquals($this->supervisor1->id, $log->changes['old_supervisor_id']);
        $this->assertEquals($this->supervisor2->id, $log->changes['new_supervisor_id']);
    }

    public function test_authorized_user_can_unassign_supervisor_with_null(): void
    {
        $response = $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
                ['supervisor_id' => null]
            );

        $response->assertStatus(200);
        $response->assertJsonPath('data.supervisor_id', null);

        $this->assertDatabaseHas('student_clinical_assignments', [
            'id'            => $this->assignment1->id,
            'supervisor_id' => null,
        ]);
    }

    // =========================================================================
    // 3. Supervisor Reassignment — Validation Guards
    // =========================================================================

    public function test_inactive_supervisor_cannot_be_assigned(): void
    {
        $inactiveSupervisor = Person::factory()->create([
            'is_active'      => false,
            'department_id'  => $this->department1->id,
            'primary_site_id' => $this->site1->id,
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
                ['supervisor_id' => $inactiveSupervisor->id]
            );

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
        $this->assertArrayHasKey('supervisor_id', $response->json('errors'));
    }

    public function test_non_existent_supervisor_id_rejected(): void
    {
        $response = $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
                ['supervisor_id' => 99999]
            );

        $response->assertStatus(422);
        $this->assertArrayHasKey('supervisor_id', $response->json('errors'));
    }

    public function test_reassignment_on_unpublished_version_is_rejected(): void
    {
        $draftVersion = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'status'      => 'manual',
            'is_current'  => false,
        ]);

        $draftAssignment = StudentClinicalAssignment::create([
            'distribution_version_id' => $draftVersion->id,
            'student_id'              => $this->student1->id,
            'rotation_block_id'       => $this->block1->id,
            'training_site_id'        => $this->site1->id,
            'department_id'           => $this->department1->id,
            'supervisor_id'           => null,
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $draftAssignment->id),
                ['supervisor_id' => $this->supervisor1->id]
            );

        $response->assertStatus(422);
        $this->assertArrayHasKey('version', $response->json('errors'));
    }

    public function test_supervisor_workload_warning_is_returned_when_capacity_is_exceeded(): void
    {
        // supervisor2 has max_students = 1. Assign them to assignment2 first.
        $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment2->id),
                ['supervisor_id' => $this->supervisor2->id]
            )->assertStatus(200);

        // Now assign supervisor2 to assignment1 as well — should succeed with warning
        $response = $this->actingAs($this->admin)
            ->putJson(
                route('api.v1.operational.assignments.supervisor.reassign', $this->assignment1->id),
                ['supervisor_id' => $this->supervisor2->id]
            );

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $this->assertArrayHasKey('warning', $response->json());
    }

    // =========================================================================
    // 4. Supervisor Portal View — my-supervisor-assignments
    // =========================================================================

    public function test_supervisor_portal_returns_empty_when_no_person_record(): void
    {
        $response = $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-assignments'));

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        // Admin user has no linked Person record
        $response->assertJsonPath('meta.is_supervisor', false);
        $response->assertJsonPath('meta.total', 0);
    }

    public function test_supervisor_portal_returns_assignments_for_linked_person(): void
    {
        // Link supervisor1 Person to admin user
        $this->supervisor1->update(['user_id' => $this->admin->id]);

        $response = $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-assignments'));

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('meta.is_supervisor', true);
        $response->assertJsonPath('meta.person_id', $this->supervisor1->id);
        $response->assertJsonCount(1, 'data'); // Only assignment1 has supervisor1
    }

    // =========================================================================
    // 5. Admin Supervisor Assignments View
    // =========================================================================

    public function test_admin_can_view_any_supervisors_assignments(): void
    {
        $response = $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.supervisors.assignments', $this->supervisor1->id));

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('meta.person_id', $this->supervisor1->id);
        $response->assertJsonCount(1, 'data');
    }

    public function test_unauthorized_user_cannot_view_supervisor_assignments(): void
    {
        $this->actingAs($this->unauthorized)
            ->getJson(route('api.v1.operational.supervisors.assignments', $this->supervisor1->id))
            ->assertStatus(403);
    }

    public function test_multi_role_department_leader_can_open_personal_workspace_only_when_supervisor_role_is_assigned(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);

        $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertStatus(403);

        $this->admin->roles()->attach(Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail());

        $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()
            ->assertJsonPath('data.supervisor.person_id', $this->supervisor1->id)
            ->assertJsonCount(1, 'data.assignments');
    }

    public function test_supervisor_sessions_stay_hidden_until_work_places_and_days_are_configured(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->supervisor1->availabilities()->delete();
        $this->admin->roles()->attach(Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail());

        $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()
            ->assertJsonCount(1, 'data.assignments')
            ->assertJsonCount(0, 'data.assignments.0.scheduled_dates')
            ->assertJsonPath('data.schedule_configured', false);
    }

    public function test_supervisor_workspace_includes_every_work_site_even_without_a_group_at_the_second_site(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->admin->roles()->attach(Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail());
        $secondSite = TrainingSite::factory()->create(['name_ar' => 'مركز تدريب ثانٍ']);
        SupervisorAvailability::create([
            'person_id' => $this->supervisor1->id,
            'training_site_id' => $secondSite->id,
            'day' => 'monday',
            'available_from' => '2026-09-01',
            'available_until' => '2026-09-28',
            'status' => 'work',
        ]);

        $response = $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()
            ->assertJsonCount(2, 'data.work_schedules')
            ->assertJsonCount(1, 'data.assignments');

        $sites = collect($response->json('data.work_schedules'))->pluck('training_site_id')->all();
        $this->assertEqualsCanonicalizing([$this->site1->id, $secondSite->id], $sites);
        $this->assertContains('2026-09-03', $response->json('data.assignments.0.scheduled_dates'));
        $this->assertNotContains('2026-09-07', $response->json('data.assignments.0.scheduled_dates'));
    }

    public function test_supervisor_workspace_does_not_require_administrative_distribution_access(): void
    {
        $supervisorUser = User::factory()->create();
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorUser->roles()->attach($supervisorRole);
        $this->supervisor1->update(['user_id' => $supervisorUser->id]);

        $this->assertTrue($supervisorRole->permissions()->where('code', 'supervisor.workspace.view')->exists());
        $this->assertFalse($supervisorRole->permissions()->where('code', 'distribution.view')->exists());

        $this->actingAs($supervisorUser)
            ->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()
            ->assertJsonPath('data.supervisor.person_id', $this->supervisor1->id)
            ->assertJsonPath('data.assignments.0.session_start_date', '2026-09-01')
            ->assertJsonPath('data.assignments.0.session_end_date', '2026-09-28')
            ->assertJsonCount(1, 'data.assignments');
    }

    public function test_supervisor_can_enter_clinical_assessment_directly_out_of_course_limit(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::where('code', 'assessment.create')->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $this->course->assessmentComponents()->where('code', 'clinical')->update(['weight' => 15, 'max_score' => 15, 'entry_max_score' => 15]);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();
        $payload = [
            'assignment_id' => $this->assignment1->id,
            'student_id' => $this->student1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'score' => 12.5,
        ];

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), $payload)
            ->assertOk()->assertJsonPath('data.max_score', '15.00');
        $this->assertDatabaseHas('clinical_assessments', ['student_id' => $this->student1->id, 'score' => 12.5, 'max_score' => 15]);
        $payload['score'] = 15.25;
        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('score');

        // A returned assessment keeps its original /10 scale even after the course switches to /15.
        \App\Models\ClinicalAssessment::query()->where('student_id', $this->student1->id)
            ->update(['status' => 'returned', 'score' => 9, 'max_score' => 10]);
        $payload['score'] = 9.5;
        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), $payload)
            ->assertOk()->assertJsonPath('data.max_score', '10.00');
    }

    public function test_published_distribution_revision_requires_a_new_current_assessment_without_counting_the_old_one(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['assessment.create', 'assessment.review', 'supervisor.workspace.view', 'grades.view'])
                ->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();
        $payload = [
            'assignment_id' => $this->assignment1->id,
            'student_id' => $this->student1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'score' => 9,
        ];
        $assessmentId = $this->actingAs($this->admin)
            ->postJson(route('api.v1.operational.my-supervisor-assessments'), $payload)
            ->assertOk()->json('data.id');

        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $newAssignment = $this->assignment1->replicate();
        $newAssignment->distribution_version_id = $revision->id;
        $newAssignment->save();

        $this->actingAs($this->admin)->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonCount(0, 'data.assessments');
        $this->actingAs($this->admin)
            ->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->subgroup->id)
            ->assertOk()->assertJsonCount(0, 'data.rotations.0.weeks.0.students.0.assessments')
            ->assertJsonPath('data.rotations.0.weeks.0.ready_count', 0);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonMissingPath("data.{$this->student1->id}");

        $payload['assignment_id'] = $newAssignment->id;
        $currentId = $this->actingAs($this->admin)
            ->postJson(route('api.v1.operational.my-supervisor-assessments'), $payload)
            ->assertOk()->json('data.id');
        $this->actingAs($this->admin)
            ->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
                'assignment_id' => $newAssignment->id,
                'evaluation_week' => 1,
                'template_id' => $template->id,
                'assessments' => [['student_id' => $this->student1->id, 'score' => 9]],
            ])->assertUnprocessable()->assertJsonValidationErrors('assessments');
        $this->assertDatabaseCount('clinical_assessments', 2);
        $this->assertDatabaseHas('clinical_assessments', ['id' => $assessmentId, 'student_clinical_assignment_id' => $this->assignment1->id]);
        $this->actingAs($this->admin)->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonCount(1, 'data.assessments')->assertJsonPath('data.assessments.0.id', $currentId);
        $this->actingAs($this->admin)->getJson('/api/v1/clinical-assessments')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $currentId);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->subgroup->id)
            ->assertOk()->assertJsonCount(1, 'data.rotations.0.weeks.0.students.0.assessments')
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.id', $currentId);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonPath("data.{$this->student1->id}.clinical_score", 18)
            ->assertJsonPath("data.{$this->student1->id}.assessments_count", 1);
    }

    public function test_distribution_revision_shows_only_new_marks_from_each_current_supervisor(): void
    {
        $secondUser = User::factory()->create();
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->supervisor2->update(['user_id' => $secondUser->id]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor2->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['assessment.create', 'supervisor.workspace.view'])
                ->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $secondUser->roles()->attach($supervisorRole);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();

        $firstMark = $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id,
            'evaluation_week' => 1, 'template_id' => $template->id, 'score' => 8,
        ])->assertOk()->json('data.id');
        $secondMark = $this->actingAs($secondUser)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $this->assignment2->id, 'student_id' => $this->student2->id,
            'evaluation_week' => 1, 'template_id' => $template->id, 'score' => 9,
        ])->assertOk()->json('data.id');

        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $currentAssignments = [];
        foreach ([$this->assignment1, $this->assignment2] as $assignment) {
            $replacement = $assignment->replicate();
            $replacement->distribution_version_id = $revision->id;
            $replacement->save();
            $currentAssignments[$assignment->student_id] = $replacement;
        }

        $this->actingAs($this->admin)->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonCount(0, 'data.assessments');
        $this->actingAs($secondUser)->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonCount(0, 'data.assessments');
        $currentFirst = $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $currentAssignments[$this->student1->id]->id, 'student_id' => $this->student1->id,
            'evaluation_week' => 1, 'template_id' => $template->id, 'score' => 7,
        ])->assertOk()->json('data.id');
        $currentSecond = $this->actingAs($secondUser)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $currentAssignments[$this->student2->id]->id, 'student_id' => $this->student2->id,
            'evaluation_week' => 1, 'template_id' => $template->id, 'score' => 6,
        ])->assertOk()->json('data.id');
        $this->actingAs($this->admin)->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonCount(1, 'data.assessments')->assertJsonPath('data.assessments.0.id', $currentFirst);
        $this->actingAs($secondUser)->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonCount(1, 'data.assessments')->assertJsonPath('data.assessments.0.id', $currentSecond);
        $this->assertDatabaseHas('clinical_assessments', ['id' => $firstMark]);
        $this->assertDatabaseHas('clinical_assessments', ['id' => $secondMark]);
        $this->assertDatabaseCount('clinical_assessments', 4);
    }

    public function test_reassigned_student_uses_only_the_new_supervisors_mark_and_stays_blank_until_entered(): void
    {
        $newSupervisorUser = User::factory()->create();
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->supervisor2->update(['user_id' => $newSupervisorUser->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['assessment.create', 'assessment.review', 'supervisor.workspace.view', 'grades.view'])
                ->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $newSupervisorUser->roles()->attach($supervisorRole);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();

        $oldId = $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id,
            'evaluation_week' => 1, 'template_id' => $template->id, 'score' => 8,
        ])->assertOk()->json('data.id');

        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id, 'source_version_id' => $this->publishedVersion->id,
            'status' => 'published', 'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $currentAssignment = $this->assignment1->replicate();
        $currentAssignment->distribution_version_id = $revision->id;
        $currentAssignment->supervisor_id = $this->supervisor2->id;
        $currentAssignment->save();

        $this->actingAs($newSupervisorUser)->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->subgroup->id)
            ->assertOk()->assertJsonCount(0, 'data.rotations.0.weeks.0.students.0.assessments');
        $this->actingAs($newSupervisorUser)->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonMissingPath("data.{$this->student1->id}");

        $newId = $this->actingAs($newSupervisorUser)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $currentAssignment->id, 'student_id' => $this->student1->id,
            'evaluation_week' => 1, 'template_id' => $template->id, 'score' => 6,
        ])->assertOk()->json('data.id');
        $this->actingAs($newSupervisorUser)->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->subgroup->id)
            ->assertOk()->assertJsonCount(1, 'data.rotations.0.weeks.0.students.0.assessments')
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.id', $newId);
        $this->actingAs($newSupervisorUser)->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonPath("data.{$this->student1->id}.clinical_score", 12)
            ->assertJsonPath("data.{$this->student1->id}.assessments_count", 1);
        $this->assertDatabaseHas('clinical_assessments', ['id' => $oldId, 'student_clinical_assignment_id' => $this->assignment1->id]);
    }

    public function test_explicit_recovery_relinks_unchanged_assessment_with_audit_and_keeps_its_original_id(): void
    {
        $this->supervisor1->update(['email' => 'khalilz@hebron.edu']);
        $assessment = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => 2,
            'assessment_kind' => 'weekly',
            'week_start' => '2026-09-08',
            'week_end' => '2026-09-14',
            'score' => 8,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => '2026-09-14 12:00:00',
        ]);
        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $current = $this->assignment1->replicate();
        $current->distribution_version_id = $revision->id;
        $current->save();
        $arguments = [
            'email' => 'khalilz@hebron.edu',
            'from-version' => $this->publishedVersion->id,
            'to-version' => $revision->id,
        ];

        $this->artisan('clinical:restore-assessments', $arguments)->assertExitCode(0);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $assessment->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
        ]);
        $this->artisan('clinical:restore-assessments', $arguments + [
            '--apply' => true,
            '--expect' => 1,
            '--actor-email' => $this->admin->email,
        ])->assertExitCode(0);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $assessment->id,
            'student_clinical_assignment_id' => $current->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'score' => 8,
            'status' => 'submitted',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'assessment.assignment_relinked',
            'entity_id' => $assessment->id,
            'user_id' => $this->admin->id,
        ]);
        $this->assertDatabaseCount('clinical_assessments', 1);
        $this->assertSame([$assessment->id], app(ClinicalAssessmentContinuity::class)
            ->forAssignments(collect([$current]))->pluck('id')->all());
        $this->artisan('clinical:restore-assessments', $arguments)->assertExitCode(0);
    }

    public function test_recovery_refuses_changed_supervisor_and_never_partially_applies(): void
    {
        $this->supervisor1->update(['email' => 'khalilz@hebron.edu']);
        $assessment = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => 2,
            'assessment_kind' => 'weekly',
            'score' => 8,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $current = $this->assignment1->replicate();
        $current->distribution_version_id = $revision->id;
        $current->supervisor_id = $this->supervisor2->id;
        $current->save();

        $this->artisan('clinical:restore-assessments', [
            'email' => 'khalilz@hebron.edu',
            'from-version' => $this->publishedVersion->id,
            'to-version' => $revision->id,
            '--apply' => true,
            '--expect' => 1,
            '--actor-email' => $this->admin->email,
        ])->assertExitCode(1);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $assessment->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'assessment.assignment_relinked',
            'entity_id' => $assessment->id,
        ]);
    }

    public function test_recovery_can_select_exact_unchanged_marks_without_moving_changed_assignments(): void
    {
        $this->supervisor1->update(['email' => 'qaysar@hebron.edu']);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id]);
        $unchanged = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => 2,
            'assessment_kind' => 'weekly',
            'score' => 8,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $changed = ClinicalAssessment::create([
            'student_id' => $this->student2->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment2->id,
            'evaluation_week' => 2,
            'assessment_kind' => 'weekly',
            'score' => 7,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $sameTarget = $this->assignment1->replicate();
        $sameTarget->distribution_version_id = $revision->id;
        $sameTarget->save();
        $changedTarget = $this->assignment2->replicate();
        $changedTarget->distribution_version_id = $revision->id;
        $changedTarget->supervisor_id = $this->supervisor2->id;
        $changedTarget->save();

        $arguments = [
            'email' => 'qaysar@hebron.edu',
            'from-version' => $this->publishedVersion->id,
            'to-version' => $revision->id,
            '--only-ids' => (string) $unchanged->id,
        ];
        $this->artisan('clinical:restore-assessments', $arguments)->assertExitCode(0);
        $this->artisan('clinical:restore-assessments', $arguments + [
            '--apply' => true,
            '--expect' => 1,
            '--actor-email' => $this->admin->email,
        ])->assertExitCode(0);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $unchanged->id, 'student_clinical_assignment_id' => $sameTarget->id,
        ]);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $changed->id, 'student_clinical_assignment_id' => $this->assignment2->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'assessment.assignment_relinked', 'entity_id' => $unchanged->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'assessment.assignment_relinked', 'entity_id' => $changed->id,
        ]);
    }

    public function test_recovery_selection_rejects_unknown_or_repeated_ids_without_writes(): void
    {
        $this->supervisor1->update(['email' => 'qaysar@hebron.edu']);
        $assessment = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => 2,
            'assessment_kind' => 'weekly',
            'score' => 8,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $current = $this->assignment1->replicate();
        $current->distribution_version_id = $revision->id;
        $current->save();

        $arguments = [
            'email' => 'qaysar@hebron.edu',
            'from-version' => $this->publishedVersion->id,
            'to-version' => $revision->id,
            '--apply' => true,
            '--expect' => 2,
            '--actor-email' => $this->admin->email,
        ];
        $this->artisan('clinical:restore-assessments', $arguments + [
            '--only-ids' => $assessment->id.','.($assessment->id + 999),
        ])->assertExitCode(1);
        $this->artisan('clinical:restore-assessments', $arguments + [
            '--only-ids' => $assessment->id.','.$assessment->id,
        ])->assertExitCode(1);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $assessment->id, 'student_clinical_assignment_id' => $this->assignment1->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'assessment.assignment_relinked', 'entity_id' => $assessment->id,
        ]);
    }

    public function test_recovery_selection_cannot_hide_another_old_mark_for_the_same_slot(): void
    {
        $this->supervisor1->update(['email' => 'qaysar@hebron.edu']);
        $first = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => null,
            'assessment_kind' => 'period',
            'week_start' => '2026-09-01',
            'week_end' => '2026-09-28',
            'score' => 8,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => null,
            'assessment_kind' => 'period',
            'week_start' => '2026-09-01',
            'week_end' => '2026-09-28',
            'score' => 6,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $current = $this->assignment1->replicate();
        $current->distribution_version_id = $revision->id;
        $current->save();

        $this->artisan('clinical:restore-assessments', [
            'email' => 'qaysar@hebron.edu',
            'from-version' => $this->publishedVersion->id,
            'to-version' => $revision->id,
            '--only-ids' => (string) $first->id,
            '--apply' => true,
            '--expect' => 1,
            '--actor-email' => $this->admin->email,
        ])->assertExitCode(1);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $first->id, 'student_clinical_assignment_id' => $this->assignment1->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'assessment.assignment_relinked', 'entity_id' => $first->id,
        ]);
    }

    public function test_recovery_never_overwrites_a_current_assessment(): void
    {
        $this->supervisor1->update(['email' => 'khalilz@hebron.edu']);
        $old = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $this->assignment1->id,
            'evaluation_week' => 2,
            'assessment_kind' => 'weekly',
            'score' => 8,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $currentAssignment = $this->assignment1->replicate();
        $currentAssignment->distribution_version_id = $revision->id;
        $currentAssignment->save();
        $current = ClinicalAssessment::create([
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'student_clinical_assignment_id' => $currentAssignment->id,
            'evaluation_week' => 2,
            'assessment_kind' => 'weekly',
            'score' => 6,
            'max_score' => 10,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $this->artisan('clinical:restore-assessments', [
            'email' => 'khalilz@hebron.edu',
            'from-version' => $this->publishedVersion->id,
            'to-version' => $revision->id,
            '--apply' => true,
            '--expect' => 1,
            '--actor-email' => $this->admin->email,
        ])->assertExitCode(1);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $old->id, 'student_clinical_assignment_id' => $this->assignment1->id, 'score' => 8,
        ]);
        $this->assertDatabaseHas('clinical_assessments', [
            'id' => $current->id, 'student_clinical_assignment_id' => $currentAssignment->id, 'score' => 6,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'assessment.assignment_relinked', 'entity_id' => $old->id,
        ]);
    }

    public function test_grade_approval_rejects_a_submitted_score_from_an_outdated_distribution(): void
    {
        // The roster intentionally filters by level; align randomized factories
        // so this test exercises stale-grade detection rather than an empty roster.
        $this->course->update(['academic_level' => $this->rotation->academic_level]);
        $this->student1->update(['academic_level' => $this->rotation->academic_level]);
        $enrollment = StudentCourseEnrollment::create([
            'student_id' => $this->student1->id, 'course_id' => $this->course->id,
            'academic_year_id' => $this->rotation->academic_year_id,
            'semester' => 'FIRST', 'status' => 'enrolled',
        ]);
        $preparer = User::factory()->create();
        GradeEntry::create([
            'student_course_enrollment_id' => $enrollment->id,
            'clinical_score' => 16, 'osce_score' => 35, 'written_score' => 40,
            'score' => 91, 'max_score' => 100, 'status' => 'submitted',
            'prepared_by_user_id' => $preparer->id, 'submitted_at' => now(),
        ]);
        $reviewer = User::factory()->create();
        $directorRole = Role::where('code', 'CLINICAL_DIRECTOR')->firstOrFail();
        $directorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['grades.view', 'grades.approve', 'approvals.decide'])
                ->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $reviewer->roles()->attach($directorRole);

        $this->actingAs($reviewer)->getJson('/api/v1/grade-entries/roster?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonPath('data.0.clinical_score_outdated', true);
        $this->actingAs($reviewer)->postJson('/api/v1/grade-entries/batch-approve', [
            'course_code' => $this->course->code, 'academic_year_id' => $this->rotation->academic_year_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('grades');
        $this->assertDatabaseHas('grade_entries', ['student_course_enrollment_id' => $enrollment->id, 'status' => 'submitted']);
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_period_assessment_and_mini_osce_require_current_version_entries(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['assessment.create', 'assessment.review', 'supervisor.workspace.view', 'grades.view'])
                ->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $this->course->assessmentComponents()->where('code', 'clinical')->update([
            'assessment_frequency' => 'period', 'mini_osce_max_score' => 5,
        ]);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();
        $assessmentId = $this->actingAs($this->admin)
            ->postJson(route('api.v1.operational.my-supervisor-assessments'), [
                'assignment_id' => $this->assignment1->id,
                'student_id' => $this->student1->id,
                'template_id' => $template->id,
                'score' => 8,
            ])->assertOk()->json('data.id');
        $this->actingAs($this->admin)->postJson('/api/v1/operational/my-supervisor-mini-osce', [
            'assignment_id' => $this->assignment1->id,
            'student_id' => $this->student1->id,
            'score' => 4,
        ])->assertOk();

        $revision = DistributionVersion::create([
            'rotation_id' => $this->rotation->id,
            'source_version_id' => $this->publishedVersion->id,
            'status' => 'published',
            'is_current' => true,
        ]);
        $this->publishedVersion->update(['is_current' => false]);
        $newAssignment = $this->assignment1->replicate();
        $newAssignment->distribution_version_id = $revision->id;
        $newAssignment->save();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->subgroup->id)
            ->assertOk()->assertJsonCount(0, 'data.rotations.0.weeks.0.students.0.assessments')
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.mini_osce', null);
        $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonCount(0, 'data.assessments')
            ->assertJsonCount(0, 'data.mini_osce_scores');
        $this->actingAs($this->admin)
            ->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonMissingPath("data.{$this->student1->id}");
        $currentAssessmentId = $this->actingAs($this->admin)
            ->postJson(route('api.v1.operational.my-supervisor-assessments'), [
                'assignment_id' => $newAssignment->id,
                'student_id' => $this->student1->id,
                'template_id' => $template->id,
                'score' => 8,
            ])->assertOk()->json('data.id');
        $this->assertDatabaseCount('clinical_assessments', 2);
        $this->actingAs($this->admin)->postJson('/api/v1/operational/my-supervisor-mini-osce', [
            'assignment_id' => $newAssignment->id,
            'student_id' => $this->student1->id,
            'score' => 3,
        ])->assertOk();
        $this->assertDatabaseCount('clinical_mini_osce_scores', 2);
        $this->assertDatabaseHas('clinical_assessments', ['id' => $assessmentId, 'student_clinical_assignment_id' => $this->assignment1->id]);
        $this->assertDatabaseHas('clinical_mini_osce_scores', ['student_id' => $this->student1->id, 'distribution_version_id' => $this->publishedVersion->id, 'score' => 4]);
        $this->assertDatabaseHas('clinical_mini_osce_scores', ['student_id' => $this->student1->id, 'distribution_version_id' => $revision->id, 'score' => 3]);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->subgroup->id)
            ->assertOk()->assertJsonCount(1, 'data.rotations.0.weeks.0.students.0.assessments')
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.id', $currentAssessmentId)
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.mini_osce.score', 3);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonPath("data.{$this->student1->id}.clinical_score", 15);
    }

    public function test_supervisor_qr_attendance_and_assessment_are_saved_in_official_tables(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['attendance.record', 'assessment.create', 'grades.view'])->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();

        $this->actingAs($this->admin)->postJson('/api/v1/operational/clinical-qr-attendance/sessions', [
            'assignment_id' => $this->assignment1->id,
            'session_date' => '2026-09-10',
        ])->assertCreated()->assertJsonCount(1, 'data.roster');

        $sessionId = \App\Models\ClinicalQrAttendanceSession::query()->value('id');
        $checkInToken = $this->actingAs($this->admin)->getJson('/api/v1/operational/clinical-qr-attendance/sessions/'.$sessionId.'/qr')
            ->assertOk()->json('data.token');
        try {
            app(QrAttendanceService::class)->scan(Request::create('/clinical-attendance', 'POST'), $this->student2, $checkInToken);
            $this->fail('A student outside the QR roster was accepted.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertStringContainsString('غير موجود في كشف المجموعة', $exception->errors()['qr_token'][0]);
        }
        app(QrAttendanceService::class)->scan(Request::create('/clinical-attendance', 'POST'), $this->student1, $checkInToken);
        $this->actingAs($this->admin)->postJson('/api/v1/operational/clinical-qr-attendance/sessions/'.$sessionId.'/transition', ['action' => 'close_check_in'])->assertOk();
        $this->actingAs($this->admin)->postJson('/api/v1/operational/clinical-qr-attendance/sessions/'.$sessionId.'/transition', ['action' => 'open_check_out'])->assertOk();
        $checkOutToken = $this->actingAs($this->admin)->getJson('/api/v1/operational/clinical-qr-attendance/sessions/'.$sessionId.'/qr')
            ->assertOk()->json('data.token');
        app(QrAttendanceService::class)->scan(Request::create('/clinical-attendance', 'POST'), $this->student1, $checkOutToken);
        $this->actingAs($this->admin)->postJson('/api/v1/operational/clinical-qr-attendance/sessions/'.$sessionId.'/transition', ['action' => 'finalize'])->assertOk();

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $this->assignment1->id,
            'student_id' => $this->student2->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'score' => 9,
        ])->assertForbidden();

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assignment_id' => $this->assignment1->id,
            'student_id' => $this->student1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'score' => 9.25,
            'notes' => 'Good clinical progress.',
        ])->assertOk();

        $this->assertDatabaseHas('attendance_records', ['student_id' => $this->student1->id, 'status' => 'present']);
        $this->assertDatabaseHas('attendance_records', ['student_id' => $this->student1->id, 'recorded_by_user_id' => $this->admin->id, 'recording_source' => 'qr']);
        $this->assertDatabaseHas('clinical_assessments', [
            'student_id' => $this->student1->id,
            'evaluator_person_id' => $this->supervisor1->id,
            'score' => 9.25,
            'max_score' => 10,
            'notes' => 'Good clinical progress.',
            'status' => 'submitted',
        ]);

        $assessmentId = \App\Models\ClinicalAssessment::where('student_id', $this->student1->id)->value('id');
        $this->actingAs($this->admin)
            ->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()
            ->assertJsonPath("data.{$this->student1->id}.clinical_score", 18.5);

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessments'), [
            'assessment_id' => $assessmentId,
            'assignment_id' => $this->assignment1->id,
            'student_id' => $this->student1->id,
            'session_date' => '2026-09-10',
            'score' => 20,
        ])->assertUnprocessable();
    }

    public function test_manual_supervisor_attendance_saves_the_whole_group_and_shares_official_notes_with_reviewers(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->student1->update(['batch_year' => 2023]);
        $this->student2->update(['batch_year' => 2024]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['attendance.record', 'attendance.review'])->pluck('id')
                ->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $payload = [
            'assignment_id' => $this->assignment1->id,
            'session_date' => '2026-09-10',
            'records' => [
                ['student_id' => $this->student1->id, 'status' => 'present'],
                ['student_id' => $this->student2->id, 'status' => 'excused', 'excuse_note' => 'عذر طبي راجعه مساعد التدريس.'],
            ],
        ];

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-attendance'), [
            ...$payload, 'records' => [$payload['records'][0]],
        ])->assertUnprocessable()->assertJsonValidationErrors('records');
        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-attendance'), [
            ...$payload, 'records' => [$payload['records'][0], ['student_id' => $this->student2->id, 'status' => 'excused']],
        ])->assertUnprocessable()->assertJsonValidationErrors('records.1.excuse_note');

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-attendance'), $payload)
            ->assertOk();
        $this->assertDatabaseHas('attendance_records', [
            'student_id' => $this->student2->id,
            'status' => 'excused',
            'excuse_note' => 'عذر طبي راجعه مساعد التدريس.',
            'recording_source' => 'manual',
            'recorded_by_user_id' => $this->admin->id,
        ]);
        $this->actingAs($this->admin)->getJson(route('api.v1.operational.my-supervisor-attendance.show', [
            'assignment_id' => $this->assignment1->id, 'session_date' => '2026-09-10',
        ]))->assertOk()->assertJsonCount(2, 'data.records')->assertJsonPath('data.qr_session', null);

        $this->actingAs($this->admin)->getJson('/api/v1/attendance-records/groups')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student_count', 2)
            ->assertJsonPath('data.0.batch_year', null)
            ->assertJsonPath('data.0.student_group_id', $this->subgroup->student_group_id)
            ->assertJsonPath('data.0.student_subgroup_id', $this->subgroup->id)
            ->assertJsonPath('data.0.rotation_id', $this->rotation->id);
        $review = $this->actingAs($this->admin)->getJson('/api/v1/attendance-records/group-summary?assignment_id='.$this->assignment1->id.'&week=2')->assertOk();
        $student = collect($review->json('data.students'))->firstWhere('student.id', $this->student2->id);
        $this->assertSame('عذر طبي راجعه مساعد التدريس.', $student['attendance_notes'][0]['note']);
        $this->assertSame('عذر طبي راجعه مساعد التدريس.', collect($review->json('data.daily'))->flatMap(fn ($day) => $day['students'])->firstWhere('student.id', $this->student2->id)['note']);

        $this->actingAs($this->admin)->postJson('/api/v1/operational/clinical-qr-attendance/sessions', [
            'assignment_id' => $this->assignment1->id, 'session_date' => '2026-09-10',
        ])->assertStatus(409);
    }

    public function test_manual_attendance_cannot_replace_an_open_qr_session(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::where('code', 'attendance.record')->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);

        $this->actingAs($this->admin)->postJson('/api/v1/operational/clinical-qr-attendance/sessions', [
            'assignment_id' => $this->assignment1->id, 'session_date' => '2026-09-10',
        ])->assertCreated();
        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-attendance'), [
            'assignment_id' => $this->assignment1->id,
            'session_date' => '2026-09-10',
            'records' => [['student_id' => $this->student1->id, 'status' => 'present']],
        ])->assertStatus(409);
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_supervisor_private_student_notes_are_saved_and_hidden_from_other_supervisors(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::where('code', 'supervisor.workspace.view')->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);

        $response = $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-student-notes.store'), [
            'assignment_id' => $this->assignment1->id,
            'student_id' => $this->student1->id,
            'note_date' => '2026-09-10',
            'note' => 'يحتاج إلى تحسين أخذ التاريخ المرضي.',
        ])->assertCreated()->assertJsonPath('data.student_id', $this->student1->id);

        $noteId = $response->json('data.id');
        $this->assertDatabaseHas('supervisor_student_notes', [
            'id' => $noteId,
            'supervisor_person_id' => $this->supervisor1->id,
            'student_id' => $this->student1->id,
            'note' => 'يحتاج إلى تحسين أخذ التاريخ المرضي.',
        ]);
        $this->actingAs($this->admin)->getJson(route('api.v1.operational.my-supervisor-workspace'))
            ->assertOk()->assertJsonPath('data.student_notes.0.id', $noteId);

        $otherUser = User::factory()->create();
        $otherUser->roles()->attach($supervisorRole);
        $this->supervisor2->update(['user_id' => $otherUser->id]);
        $this->actingAs($otherUser)->putJson(route('api.v1.operational.my-supervisor-student-notes.update', $noteId), [
            'note_date' => '2026-09-11',
            'note' => 'محاولة تعديل غير مصرح بها.',
        ])->assertNotFound();
        $this->actingAs($otherUser)->deleteJson(route('api.v1.operational.my-supervisor-student-notes.destroy', $noteId))
            ->assertNotFound();
    }

    public function test_supervisor_cannot_record_outside_the_assigned_rotation_block(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['attendance.record'])->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);

        $this->actingAs($this->admin)->postJson('/api/v1/operational/clinical-qr-attendance/sessions', [
            'assignment_id' => $this->assignment1->id,
            'session_date' => '2026-11-15',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('clinical_sessions', 0);
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_supervisor_can_submit_one_group_with_different_cohorts_and_their_own_templates(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id]);
        $this->student1->update(['batch_year' => 2023]);
        $this->student2->update(['batch_year' => 2024]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::where('code', 'assessment.create')->pluck('id')
                ->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);

        $firstTemplate = ClinicalAssessmentTemplate::create([
            'name_ar' => 'دفعة 2023', 'course_id' => $this->course->id,
            'batch_year' => 2023, 'version' => 1, 'total_score' => 10, 'is_active' => true,
        ]);
        $secondTemplate = ClinicalAssessmentTemplate::create([
            'name_ar' => 'دفعة 2024', 'course_id' => $this->course->id,
            'batch_year' => 2024, 'version' => 1, 'total_score' => 10, 'is_active' => true,
        ]);

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $firstTemplate->id,
            'assessments' => [
                ['student_id' => $this->student1->id, 'template_id' => $firstTemplate->id, 'score' => 8],
                ['student_id' => $this->student2->id, 'template_id' => $secondTemplate->id, 'score' => 9],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.assessments');

        $this->assertDatabaseHas('clinical_assessments', [
            'student_id' => $this->student1->id, 'assessment_template_id' => $firstTemplate->id,
        ]);
        $this->assertDatabaseHas('clinical_assessments', [
            'student_id' => $this->student2->id, 'assessment_template_id' => $secondTemplate->id,
        ]);
    }

    public function test_supervisor_batch_is_immediately_available_without_separate_approval(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['assessment.create', 'grades.view'])->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'assessments' => [
                ['student_id' => $this->student1->id, 'score' => 11],
                ['student_id' => $this->student2->id, 'score' => 9],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('score');

        $response = $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'assessments' => [
                ['student_id' => $this->student1->id, 'score' => 8.5, 'notes' => 'Good'],
                ['student_id' => $this->student2->id, 'score' => 9, 'notes' => 'Very good'],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.assessments');

        $batchUuid = $response->json('data.batch_uuid');
        $this->assertDatabaseCount('clinical_assessments', 2);
        $this->assertSame(2, \App\Models\ClinicalAssessment::where('assessment_batch_uuid', $batchUuid)->where('status', 'submitted')->count());
        $this->actingAs($this->admin)
            ->getJson('/api/v1/operational/my-supervisor-assessment-batches/'.$batchUuid)
            ->assertOk()->assertJsonCount(2, 'data.assessments')
            ->assertJsonPath('data.assessments.0.score', '8.50');

        $this->assertDatabaseCount('approval_requests', 0);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()
            ->assertJsonPath("data.{$this->student1->id}.clinical_score", 17)
            ->assertJsonPath("data.{$this->student2->id}.clinical_score", 18);

        $newStudent = Student::factory()->create([
            'academic_year_id' => $this->rotation->academic_year_id,
            'batch_year' => $this->student1->batch_year,
            'registration_status' => 'active',
        ]);
        $newAssignment = StudentClinicalAssignment::create([
            'distribution_version_id' => $this->publishedVersion->id,
            'student_id' => $newStudent->id,
            'student_subgroup_id' => $this->subgroup->id,
            'rotation_block_id' => $this->block1->id,
            'training_site_id' => $this->site1->id,
            'department_id' => $this->department1->id,
            'supervisor_id' => $this->supervisor1->id,
        ]);

        $newBatch = $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'assessments' => [['student_id' => $newStudent->id, 'score' => 8, 'notes' => 'Joined later']],
        ])->assertOk()->assertJsonCount(1, 'data.assessments');

        $this->assertNotSame($batchUuid, $newBatch->json('data.batch_uuid'));
        $this->assertDatabaseHas('clinical_assessments', [
            'student_clinical_assignment_id' => $newAssignment->id,
            'status' => 'submitted',
            'score' => 8,
        ]);
        $this->assertSame(2, \App\Models\ClinicalAssessment::where('assessment_batch_uuid', $batchUuid)->where('status', 'submitted')->count());
    }

    public function test_supervisor_can_submit_part_of_a_group_and_send_remaining_students_later(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::where('code', 'assessment.create')->pluck('id')
                ->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();
        $endpoint = route('api.v1.operational.my-supervisor-assessment-batches');

        $first = $this->actingAs($this->admin)->postJson($endpoint, [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'assessments' => [['student_id' => $this->student1->id, 'score' => 8.5]],
        ])->assertOk()->assertJsonCount(1, 'data.assessments');

        $this->assertDatabaseHas('clinical_assessments', [
            'student_id' => $this->student1->id, 'status' => 'submitted', 'score' => 8.5,
        ]);
        $this->assertDatabaseMissing('clinical_assessments', [
            'student_id' => $this->student2->id, 'evaluation_week' => 1,
        ]);

        $this->actingAs($this->admin)->postJson($endpoint, [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'assessments' => [['student_id' => $this->student1->id, 'score' => 7]],
        ])->assertUnprocessable()->assertJsonValidationErrors('assessments');

        $second = $this->actingAs($this->admin)->postJson($endpoint, [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'assessments' => [['student_id' => $this->student2->id, 'score' => 9]],
        ])->assertOk()->assertJsonCount(1, 'data.assessments');

        $this->assertNotSame($first->json('data.batch_uuid'), $second->json('data.batch_uuid'));
        $this->assertDatabaseCount('clinical_assessments', 2);
        $this->assertDatabaseHas('clinical_assessments', [
            'student_id' => $this->student1->id, 'status' => 'submitted', 'score' => 8.5,
        ]);
        $this->assertDatabaseHas('clinical_assessments', [
            'student_id' => $this->student2->id, 'status' => 'submitted', 'score' => 9,
        ]);
    }

    public function test_supervisor_records_one_final_osce_mark_using_course_limit_without_touching_weekly_assessments(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->student1->update(['batch_year' => 2024]);
        $this->student2->update(['batch_year' => 2025]);
        $laterBlock = RotationBlock::factory()->create([
            'rotation_id' => $this->rotation->id, 'block_code' => 'SURG_2', 'from_week' => 5, 'to_week' => 8,
            'department_id' => $this->department1->id,
        ]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id, 'rotation_block_id' => $laterBlock->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::where('code', 'assessment.create')->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all(),
        );
        $this->admin->roles()->attach($supervisorRole);
        foreach (['clinical' => 15, 'osce' => 25, 'written' => 60] as $code => $score) {
            $this->course->assessmentComponents()->where('code', $code)->update(['weight' => $score, 'max_score' => $score]);
        }

        $path = '/api/v1/operational/my-supervisor-osce';
        $this->actingAs($this->admin)->getJson($path.'/groups')->assertOk()->assertJsonCount(2, 'data.assignments');
        $this->actingAs($this->admin)->getJson($path.'?assignment_id='.$this->assignment1->id)
            ->assertOk()->assertJsonPath('data.max_score', 25)->assertJsonCount(2, 'data.students');
        $this->actingAs($this->admin)->postJson($path, [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'osce_score' => 25.25,
        ])->assertUnprocessable()->assertJsonValidationErrors('osce_score');
        $this->actingAs($this->admin)->postJson($path, [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'osce_score' => 23.5,
        ])->assertOk()->assertJsonPath('data.osce_score', '23.50');

        $this->assertDatabaseCount('clinical_assessments', 0);
        $this->assertDatabaseCount('grade_entries', 1);
        $grade = GradeEntry::firstOrFail();
        $this->assertSame('23.50', $grade->osce_score);
        $this->assertNull($grade->clinical_score);
        $this->assertNull($grade->written_score);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => GradeEntry::class, 'entity_id' => $grade->id, 'action' => 'grade.osce.recorded']);

        $grade->update(['status' => 'submitted']);
        $this->actingAs($this->admin)->postJson($path, [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'osce_score' => 22,
        ])->assertUnprocessable()->assertJsonValidationErrors('osce_score');
        $this->assertSame('23.50', $grade->fresh()->osce_score);

        $this->actingAs($this->admin)->postJson($path, [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student2->id, 'osce_score' => 21,
        ])->assertOk();
        $this->assertDatabaseCount('grade_entries', 2);
    }

    public function test_final_osce_roster_is_limited_to_the_selected_assignments_clinical_period(): void
    {
        $this->supervisor1->update(['user_id'=>$this->admin->id]);
        $role = Role::where('code','CLINICAL_SUPERVISOR')->firstOrFail();
        $role->permissions()->syncWithoutDetaching(Permission::where('code','assessment.create')->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type'=>'global']])->all());
        $this->admin->roles()->attach($role);
        $this->course->assessmentComponents()->where('code','osce')->update(['max_score'=>25,'osce_entry_mode'=>'supervisor']);
        $periods=[];
        foreach ([1,2] as $number) $periods[] = \App\Models\ClinicalPeriod::create([
            'academic_year_id'=>$this->rotation->academic_year_id,'code'=>'P'.$number,'name_ar'=>'الفترة '.$number,'name_en'=>'Period '.$number,
            'sequence'=>$number,'start_date'=>'2026-09-01','end_date'=>'2026-11-30','weeks_count'=>12,'status'=>'active',
        ]);
        $this->rotation->update(['clinical_period_id'=>$periods[0]->id]);
        $rotation=Rotation::factory()->create(['course_id'=>$this->course->id,'academic_year_id'=>$this->rotation->academic_year_id,'clinical_period_id'=>$periods[1]->id]);
        $block=RotationBlock::factory()->create(['rotation_id'=>$rotation->id]);
        $version=DistributionVersion::create(['rotation_id'=>$rotation->id,'status'=>'published','is_current'=>true]);
        $this->assignment2->update(['supervisor_id'=>$this->supervisor1->id,'rotation_block_id'=>$block->id,'distribution_version_id'=>$version->id]);
        $path='/api/v1/operational/my-supervisor-osce';
        $catalog=$this->actingAs($this->admin)->getJson($path.'/groups')->assertOk()->assertJsonCount(2,'data.assignments');
        $this->assertNotNull($catalog->json('data.assignments.0.rotation_block.rotation.clinical_period.id'));
        $this->getJson($path.'?assignment_id='.$this->assignment1->id)->assertOk()->assertJsonCount(1,'data.students')->assertJsonPath('data.students.0.student.id',$this->student1->id);
        $this->getJson($path.'?assignment_id='.$this->assignment2->id)->assertOk()->assertJsonCount(1,'data.students')->assertJsonPath('data.students.0.student.id',$this->student2->id);
        $this->postJson($path,['assignment_id'=>$this->assignment1->id,'student_id'=>$this->student2->id,'osce_score'=>20])->assertForbidden();
        $this->assertDatabaseCount('grade_entries',0);
    }

    public function test_period_assessment_and_one_mini_osce_are_combined_inside_the_clinical_share(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::whereIn('code', ['assessment.create', 'grades.view'])->pluck('id')
                ->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $this->course->assessmentComponents()->where('code', 'clinical')->update([
            'assessment_frequency' => 'period', 'mini_osce_max_score' => 5,
        ]);
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();

        $this->actingAs($this->admin)->postJson('/api/v1/operational/my-supervisor-mini-osce', [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'score' => 4,
        ])->assertOk();
        $this->actingAs($this->admin)->postJson('/api/v1/operational/my-supervisor-mini-osce', [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'score' => 6,
        ])->assertUnprocessable()->assertJsonValidationErrors('score');

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id,
            'evaluation_week' => 1,
            'template_id' => $template->id,
            'assessments' => [['student_id' => $this->student1->id, 'score' => 8]],
        ])->assertUnprocessable()->assertJsonValidationErrors('evaluation_week');

        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id,
            'template_id' => $template->id,
            'assessments' => [
                ['student_id' => $this->student1->id, 'score' => 8],
                ['student_id' => $this->student2->id, 'score' => 9],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.assessments');

        $this->assertDatabaseHas('clinical_assessments', [
            'student_id' => $this->student1->id, 'assessment_kind' => 'period',
            'period_guard' => 1, 'evaluation_week' => null,
        ]);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()
            ->assertJsonPath("data.{$this->student1->id}.clinical_score", 16)
            ->assertJsonPath("data.{$this->student2->id}.clinical_score", null);
    }

    public function test_consecutive_weekly_blocks_need_only_one_period_assessment_and_mini_osce(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $this->assignment2->update(['supervisor_id' => $this->supervisor1->id]);
        $role = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('code', ['assessment.create', 'grades.view'])
            ->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all());
        $this->admin->roles()->attach($role);
        $this->course->assessmentComponents()->where('code', 'clinical')->update([
            'assessment_frequency' => 'period', 'mini_osce_max_score' => 5,
        ]);
        $this->block1->update(['from_week' => 1, 'to_week' => 1, 'block_code' => 'W1']);
        $secondBlock = RotationBlock::factory()->create([
            'rotation_id' => $this->rotation->id, 'from_week' => 2, 'to_week' => 2,
            'block_code' => 'W2', 'department_id' => $this->department1->id,
        ]);
        foreach ([$this->student1, $this->student2] as $student) {
            StudentClinicalAssignment::create([
                'distribution_version_id' => $this->publishedVersion->id,
                'student_id' => $student->id, 'student_subgroup_id' => $this->subgroup->id,
                'rotation_block_id' => $secondBlock->id, 'training_site_id' => $this->site1->id,
                'department_id' => $this->department1->id, 'supervisor_id' => $this->supervisor1->id,
            ]);
        }

        $workspace = $this->actingAs($this->admin)->getJson('/api/v1/operational/my-supervisor-workspace')->assertOk();
        $this->assertEqualsCanonicalizing([$this->block1->id], array_unique(array_column(
            $workspace->json('data.assignments'), 'assessment_period_block_id')));
        $template = ClinicalAssessmentTemplate::where('is_active', true)->firstOrFail();
        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id, 'template_id' => $template->id,
            'assessments' => [
                ['student_id' => $this->student1->id, 'score' => 8],
                ['student_id' => $this->student2->id, 'score' => 9],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.assessments');
        $this->actingAs($this->admin)->postJson(route('api.v1.operational.my-supervisor-assessment-batches'), [
            'assignment_id' => $this->assignment1->id, 'template_id' => $template->id,
            'assessments' => [['student_id' => $this->student1->id, 'score' => 8]],
        ])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/api/v1/operational/my-supervisor-mini-osce', [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'score' => 4,
        ])->assertOk();
        $this->assertDatabaseCount('clinical_mini_osce_scores', 1);
        $this->actingAs($this->admin)->getJson('/api/v1/grade-entries/clinical-assessment-summary?course_id='.$this->course->id.'&academic_year_id='.$this->rotation->academic_year_id)
            ->assertOk()->assertJsonPath("data.{$this->student1->id}.clinical_score", 16);
    }

    public function test_final_osce_respects_entry_owner_and_records_a_joint_supervisor_decision_once(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $supervisorRole->permissions()->syncWithoutDetaching(
            Permission::where('code', 'assessment.create')->pluck('id')
                ->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all()
        );
        $this->admin->roles()->attach($supervisorRole);
        $osce = $this->course->assessmentComponents()->where('code', 'osce')->firstOrFail();
        $path = '/api/v1/operational/my-supervisor-osce';

        $osce->update(['osce_entry_mode' => 'assistant']);
        $this->actingAs($this->admin)->getJson($path.'/groups')->assertOk()->assertJsonCount(0, 'data.assignments');
        $this->actingAs($this->admin)->postJson($path, [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'osce_score' => 30,
        ])->assertForbidden();

        $osce->update(['osce_entry_mode' => 'committee']);
        $this->actingAs($this->admin)->postJson($path, [
            'assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'osce_score' => 30,
        ])->assertOk();
        $grade = GradeEntry::firstOrFail();
        $this->assertSame($this->admin->id, $grade->osce_recorded_by_user_id);
        $this->assertSame($this->supervisor1->id, $grade->osce_committee_snapshot[0]['id']);
        $this->assertDatabaseCount('grade_entries', 1);
    }

    // =========================================================================
    // 6. Performance — No N+1 queries
    // =========================================================================

    public function test_supervisor_portal_does_not_exhibit_n_plus_one(): void
    {
        $this->supervisor1->update(['user_id' => $this->admin->id]);

        DB::enableQueryLog();

        $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-assignments'))
            ->assertStatus(200);

        $baseline = count(DB::getQueryLog());
        for ($index = 0; $index < 5; $index++) {
            $student = Student::factory()->create([
                'academic_year_id' => $this->rotation->academic_year_id,
                'academic_level' => $this->rotation->academic_level,
            ]);
            StudentClinicalAssignment::create([
                'distribution_version_id' => $this->publishedVersion->id,
                'student_id' => $student->id,
                'student_subgroup_id' => $this->subgroup->id,
                'rotation_block_id' => $this->block1->id,
                'training_site_id' => $this->site1->id,
                'department_id' => $this->department1->id,
                'supervisor_id' => $this->supervisor1->id,
            ]);
        }
        DB::flushQueryLog();
        $this->actingAs($this->admin)
            ->getJson(route('api.v1.operational.my-supervisor-assignments'))
            ->assertOk();
        // N+1 is growth with each student, not a fixed query count that varies
        // when authentication or scope checks are added independently.
        $this->assertLessThanOrEqual($baseline + 2, count(DB::getQueryLog()));
    }

    public function test_student_schedule_exposes_complete_nested_clinical_context(): void
    {
        $this->actingAs($this->admin)
            ->getJson("/api/v1/students/{$this->student1->id}/current-clinical-schedule")
            ->assertOk()
            ->assertJsonPath('data.0.training_site.id', $this->site1->id)
            ->assertJsonPath('data.0.supervisor.id', $this->supervisor1->id)
            ->assertJsonPath('data.0.course.id', $this->course->id)
            ->assertJsonPath('data.0.subgroup.id', $this->subgroup->id)
            ->assertJsonPath('data.0.distribution_version_id', $this->publishedVersion->id)
            ->assertJsonPath('data.0.academic_year.id', $this->rotation->academic_year_id);
    }

    public function test_new_mini_weekly_average_counts_one_normalized_assessment(): void
    {
        $this->actingAs($this->admin);
        $this->block1->update(['to_week' => 12]);
        $this->course->assessmentComponents()->where('code', 'clinical')->update(['mini_osce_mode' => 'weekly_average', 'mini_osce_max_score' => 5, 'max_score' => 20]);
        foreach ([[1, 8, 10], [2, 6, 10]] as [$week, $score, $max]) {
            ClinicalAssessment::create(['student_id' => $this->student1->id, 'student_clinical_assignment_id' => $this->assignment1->id,
                'evaluator_person_id' => $this->supervisor1->id, 'assessment_kind' => 'weekly', 'evaluation_week' => $week,
                'score' => $score, 'max_score' => $max, 'status' => 'submitted']);
        }
        $calculator = app(\App\Services\ClinicalGradeCalculator::class);
        $this->assertNull($calculator->scores([$this->student1->id], $this->course->id, $this->rotation->academic_year_id)->get($this->student1->id));
        $miniService = app(\App\Services\CourseMiniOsce::class);
        $checkpoint = $miniService->checkpointAssignments($miniService->assignments($this->course->id, $this->rotation->academic_year_id, [$this->student1->id]))->first();
        DB::table('clinical_mini_osce_scores')->insert(['student_id' => $this->student1->id, 'rotation_block_id' => $checkpoint->rotation_block_id,
            'distribution_version_id' => $checkpoint->distribution_version_id, 'entered_by_person_id' => $checkpoint->supervisor_id,
            'score' => 3, 'max_score' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertEquals(13.33, $calculator->scores([$this->student1->id], $this->course->id, $this->rotation->academic_year_id)->get($this->student1->id));
        $this->admin->roles()->first()->permissions()->syncWithoutDetaching([Permission::where('code', 'assessment.review')->value('id') => ['scope_type' => 'global']]);
        $this->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->subgroup->id)
            ->assertOk()->assertJsonPath('data.mini_osce.0.mode', 'weekly_average');
    }

    public function test_new_mini_direct_is_separate_and_included_in_saved_total(): void
    {
        $this->block1->update(['to_week' => 6]);
        $this->course->assessmentComponents()->where('code', 'clinical')->update(['mini_osce_mode' => 'direct', 'mini_osce_max_score' => 5, 'max_score' => 15, 'weight' => 15]);
        $block12 = RotationBlock::factory()->create(['rotation_id' => $this->rotation->id, 'from_week' => 7, 'to_week' => 12]);
        $assignment12 = $this->assignment1->replicate();
        $assignment12->rotation_block_id = $block12->id;
        $assignment12->save();
        DB::table('clinical_mini_osce_scores')->insert(['student_id' => $this->student1->id, 'rotation_block_id' => $this->block1->id,
            'distribution_version_id' => $this->publishedVersion->id, 'entered_by_person_id' => $this->supervisor1->id,
            'score' => 3, 'max_score' => 5, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('clinical_mini_osce_scores')->insert(['student_id' => $this->student1->id, 'rotation_block_id' => $block12->id,
            'distribution_version_id' => $this->publishedVersion->id, 'entered_by_person_id' => $this->supervisor1->id,
            'score' => 3, 'max_score' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $enrollment = StudentCourseEnrollment::create(['student_id' => $this->student1->id, 'course_id' => $this->course->id, 'academic_year_id' => $this->rotation->academic_year_id, 'semester' => 'FIRST', 'status' => 'enrolled']);
        $grade = GradeEntry::create(['student_course_enrollment_id' => $enrollment->id, 'clinical_score' => 12, 'osce_score' => 30, 'written_score' => 35, 'score' => 77, 'max_score' => 100, 'status' => 'draft']);
        $this->assertEquals(3, $grade->fresh()->mini_osce_score);
        $this->assertEquals(80, $grade->fresh()->score);
        DB::table('clinical_mini_osce_scores')->delete();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $grade->update(['status' => 'submitted']);
    }

    public function test_new_mini_only_last_week_supervisor_can_record(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-04'));
        $this->course->assessmentComponents()->where('code', 'clinical')->update(['mini_osce_mode' => 'direct', 'mini_osce_max_score' => 5]);
        $role = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $role->permissions()->syncWithoutDetaching([Permission::where('code', 'assessment.create')->value('id') => ['scope_type' => 'global']]);
        $this->admin->roles()->attach($role);
        $this->supervisor1->update(['user_id' => $this->admin->id]);
        $block = RotationBlock::factory()->create(['rotation_id' => $this->rotation->id, 'from_week' => 5, 'to_week' => 8]);
        $last = $this->assignment1->replicate();
        $last->rotation_block_id = $block->id;
        $last->supervisor_id = $this->supervisor2->id;
        $last->save();
        $this->actingAs($this->admin)->postJson('/api/v1/operational/my-supervisor-mini-osce', ['assignment_id' => $this->assignment1->id, 'student_id' => $this->student1->id, 'score' => 3])->assertForbidden();
        $lastUser = User::factory()->create();
        $lastUser->roles()->attach($role);
        $this->supervisor2->update(['user_id' => $lastUser->id]);
        $this->actingAs($lastUser)->postJson('/api/v1/operational/my-supervisor-mini-osce', ['assignment_id' => $last->id, 'student_id' => $this->student1->id, 'score' => 6])->assertUnprocessable();
        $this->actingAs($lastUser)->postJson('/api/v1/operational/my-supervisor-mini-osce', ['assignment_id' => $last->id, 'student_id' => $this->student1->id, 'score' => 3])->assertOk();
        $this->assertDatabaseHas('clinical_mini_osce_scores', ['student_id' => $this->student1->id, 'rotation_block_id' => $block->id, 'entered_by_person_id' => $this->supervisor2->id, 'score' => 3, 'max_score' => 5]);
        $this->travelBack();
    }

}
