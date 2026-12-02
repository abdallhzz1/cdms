<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\ClinicalFieldForm;
use App\Models\Course;
use App\Models\Department;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\Student;
use App\Models\StudentGroup;
use App\Models\StudentSubgroup;
use App\Models\TrainingSite;
use App\Models\User;
use App\Services\Distribution\ClinicalScheduleQueryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClinicalFieldMonitoringWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $assistant;

    private User $director;

    private User $dean;

    private Department $department;

    private TrainingSite $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->department = Department::factory()->create();
        $this->site = TrainingSite::factory()->create();
        $this->assistant = $this->userWithRole('RTA', $this->department->id);
        $this->director = $this->userWithRole('CLINICAL_DIRECTOR');
        $this->dean = $this->userWithRole('DEAN');
    }

    public function test_assistant_form_reaches_clinical_director_and_is_completed_with_audit_events(): void
    {
        $created = $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $this->assistantRequest())
            ->assertCreated()->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.department.id', $this->department->id)
            ->assertJsonPath('data.recipient.id', $this->director->id);

        $id = $created->json('data.id');
        $this->actingAs($this->assistant)->postJson("/api/v1/clinical-field-monitoring/forms/$id/submit")
            ->assertOk()->assertJsonPath('data.status', 'submitted');

        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->director->id]);
        $this->actingAs($this->director)->postJson("/api/v1/clinical-field-monitoring/forms/$id/review", [
            'action' => 'acknowledge',
        ])->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->actingAs($this->director)->postJson("/api/v1/clinical-field-monitoring/forms/$id/review", [
            'action' => 'complete', 'note' => 'Reviewed and closed.',
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseCount('clinical_field_form_events', 4);
        $this->assertNotNull(ClinicalFieldForm::findOrFail($id)->completed_at);
        $this->actingAs($this->assistant)->get("/api/v1/clinical-field-monitoring/forms/$id/pdf?locale=ar")
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_form_is_private_to_creator_recipient_and_authorized_manager(): void
    {
        $id = $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $this->assistantRequest())->json('data.id');
        $outsider = User::factory()->create();
        $outsider->roles()->attach(Role::where('code', 'RTA')->firstOrFail());

        $this->actingAs($outsider)->getJson("/api/v1/clinical-field-monitoring/forms/$id")->assertForbidden();
        $this->actingAs($this->director)->getJson("/api/v1/clinical-field-monitoring/forms/$id")->assertOk();
    }

    public function test_assistant_department_choices_and_submission_are_limited_to_assigned_scope(): void
    {
        $otherDepartment = Department::factory()->create();

        $this->actingAs($this->assistant)->getJson('/api/v1/clinical-field-monitoring/options')
            ->assertOk()->assertJsonCount(1, 'data.departments')
            ->assertJsonPath('data.departments.0.id', $this->department->id);

        $request = $this->assistantRequest();
        $request['department_id'] = $otherDepartment->id;
        $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $request)
            ->assertUnprocessable()->assertJsonValidationErrors(['department_id']);
    }

    public function test_schedule_backed_assistant_form_accepts_groups_across_clinical_departments(): void
    {
        $otherDepartment = Department::factory()->create();
        $course = Course::factory()->create();
        $this->mock(ClinicalScheduleQueryService::class, function ($mock) use ($course, $otherDepartment) {
            $mock->shouldReceive('getDailyGroups')->once()->andReturn([[
                'rotation_id' => 7,
                'course' => $course->only('id', 'code', 'name_ar', 'name_en'),
                'department' => $otherDepartment->only('id', 'name_ar', 'name_en'),
                'group' => ['id' => 12, 'name' => 'Q'],
                'subgroup' => ['id' => 21, 'name' => 'Q1'],
                'supervisors' => [['id' => 31, 'full_name_ar' => 'د. أحمد', 'full_name_en' => 'Dr Ahmad']],
                'students' => [['id' => 41], ['id' => 42]],
            ]]);
        });

        $request = $this->assistantRequest();
        $request['payload']['context']['schedule_group_keys'] = ['7:12:21'];

        $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $request)
            ->assertCreated()
            ->assertJsonPath('data.department.id', $otherDepartment->id)
            ->assertJsonPath('data.course.id', $course->id)
            ->assertJsonPath('data.payload.context.schedule_group_keys.0', '7:12:21')
            ->assertJsonPath('data.payload.context.scheduled_students', 2);
    }

    public function test_form_list_accepts_the_empty_filter_values_sent_by_older_frontends(): void
    {
        $this->actingAs($this->assistant)
            ->getJson('/api/v1/clinical-field-monitoring?mailbox=all&status=&type=&search=')
            ->assertOk()->assertJsonPath('data', []);
    }

    public function test_patient_safety_failure_requires_complete_urgent_documentation(): void
    {
        $request = $this->assistantRequest();
        $request['payload']['responses']['patient_safety'] = ['rating' => 'no', 'comment' => 'Immediate safety concern.'];
        $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $request)
            ->assertUnprocessable()->assertJsonValidationErrors(['payload.urgent.details']);

        $request['payload']['urgent'] = [
            'direct_risk' => false, 'details' => 'Safety concern documented.',
            'action_taken' => 'Director notified and training paused.', 'notified_at' => '2026-11-08T10:00',
        ];
        $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $request)
            ->assertCreated()->assertJsonPath('data.is_urgent', true);
    }

    public function test_director_visit_is_routed_to_dean(): void
    {
        $viceDean = $this->userWithRole('VICE_DEAN');
        $payload = [
            'context' => ['visit_type' => 'routine', 'representatives' => 'Hospital administration'],
            'specialties' => [['code' => 'internal', 'name' => 'Internal Medicine', 'rating' => 'not_assessed', 'basis' => '', 'notes' => '']],
            'overall' => collect(['clinical_supervision', 'learning_opportunities', 'hospital_cooperation', 'training_environment_safety'])
                ->mapWithKeys(fn (string $code) => [$code => ['rating' => 'good', 'comment' => '']])->all(),
            'actions' => [], 'summary' => '', 'required_actions' => '', 'dean_intervention' => '',
            'follow_up' => ['required' => false, 'date' => ''],
            'urgent' => ['direct_risk' => false, 'details' => '', 'action_taken' => '', 'notified_at' => ''],
        ];
        $created = $this->actingAs($this->director)->postJson('/api/v1/clinical-field-monitoring/forms', [
            'type' => 'director_supervisory_visit', 'locale' => 'en',
            'training_site_id' => $this->site->id, 'activity_date' => '2026-11-08', 'payload' => $payload,
        ])->assertCreated()->assertJsonPath('data.recipient.id', $this->dean->id);

        $id = $created->json('data.id');
        $this->actingAs($this->director)->postJson("/api/v1/clinical-field-monitoring/forms/$id/submit")->assertOk();
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $viceDean->id]);
        $this->actingAs($viceDean)->getJson('/api/v1/clinical-field-monitoring?mailbox=incoming')
            ->assertOk()->assertJsonPath('data.0.id', $id);
        $this->actingAs($viceDean)->getJson("/api/v1/clinical-field-monitoring/forms/$id")->assertOk();
        $this->actingAs($viceDean)->postJson("/api/v1/clinical-field-monitoring/forms/$id/review", [
            'action' => 'complete',
        ])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_department_head_periodic_report_is_routed_to_clinical_director(): void
    {
        $departmentHead = $this->userWithRole('DEPARTMENT_HEAD', $this->department->id);
        $items = [
            'supervisor_adequacy', 'attendance_coverage', 'plan_alignment', 'case_adequacy',
            'assessment_feedback', 'patient_safety', 'respectful_environment',
            'facilities_resources', 'hospital_coordination',
        ];

        $this->actingAs($departmentHead)->postJson('/api/v1/clinical-field-monitoring/forms', [
            'type' => 'department_periodic_report', 'locale' => 'ar',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30',
            'payload' => [
                'context' => ['department_head' => $departmentHead->name, 'training_sites' => 'مستشفى الخليل', 'courses_rotations' => 'باطني', 'student_count' => 40, 'supervisor_count' => 4],
                'responses' => collect($items)->mapWithKeys(fn (string $code) => [$code => ['rating' => 'yes', 'comment' => '']])->all(),
                'previous_period_status' => 'completed', 'strengths' => '', 'challenges' => '',
                'improvements' => [], 'support_requested' => '',
                'urgent' => ['direct_risk' => false, 'details' => '', 'action_taken' => '', 'notified_at' => ''],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.type', 'department_periodic_report')
            ->assertJsonPath('data.department.id', $this->department->id)
            ->assertJsonPath('data.recipient.id', $this->director->id);
    }

    public function test_department_report_context_is_derived_without_manual_department_or_counts(): void
    {
        $departmentHead = $this->userWithRole('DEPARTMENT_HEAD', $this->department->id);

        $this->actingAs($departmentHead)->getJson('/api/v1/clinical-field-monitoring/context?'.http_build_query([
            'type' => 'department_periodic_report',
            'period_from' => '2026-11-01',
            'period_to' => '2026-11-30',
        ]))->assertOk()
            ->assertJsonPath('data.department_id', $this->department->id)
            ->assertJsonPath('data.summary.student_count', 0)
            ->assertJsonPath('data.summary.supervisor_count', 0)
            ->assertJsonPath('data.summary.training_sites', [])
            ->assertJsonPath('data.summary.courses', []);
    }

    public function test_migration_recovers_an_existing_partial_install_and_adds_the_short_index(): void
    {
        Schema::table('clinical_field_form_events', function (Blueprint $table) {
            $table->dropIndex('cfm_events_form_created_idx');
        });

        $migration = require database_path('migrations/2026_11_08_100000_create_clinical_field_monitoring.php');
        $migration->up();

        $this->assertTrue(Schema::hasIndex('clinical_field_form_events', 'cfm_events_form_created_idx'));
        $this->assertDatabaseHas('permissions', ['code' => 'clinical_field_monitoring.view']);
    }

    public function test_visit_attendance_is_verified_then_published_atomically_without_changing_hospital_records(): void
    {
        $year = AcademicYear::factory()->create();
        $course = Course::factory()->create();
        $rotation = Rotation::factory()->create(['academic_year_id' => $year->id]);
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id]);
        $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id]);
        $students = Student::factory()->count(2)->create();
        $key = $rotation->id.':'.$group->id.':'.$subgroup->id;
        $this->mock(ClinicalScheduleQueryService::class, function ($mock) use ($course, $rotation, $group, $subgroup, $students) {
            $mock->shouldReceive('getDailyGroups')->andReturn([[
                'rotation_id' => $rotation->id, 'course' => $course->only('id', 'code', 'name_ar', 'name_en'),
                'department' => $this->department->only('id', 'name_ar', 'name_en'),
                'group' => ['id' => $group->id, 'name' => $group->name], 'subgroup' => ['id' => $subgroup->id, 'name' => $subgroup->name],
                'supervisors' => [['id' => 1, 'full_name_ar' => 'مشرف']], 'students' => $students->map(fn ($s) => $s->only('id', 'university_number', 'full_name_ar', 'full_name_en'))->all(),
            ]]);
        });
        $request = $this->assistantRequest();
        $request['payload']['context']['schedule_group_keys'] = [$key];
        $request['payload']['attendance_enabled'] = true;
        $request['payload']['attendance'] = [['group_key' => $key, 'student_id' => $students[0]->id, 'status' => 'present'], ['group_key' => $key, 'student_id' => $students[1]->id, 'status' => 'absent']];
        $draft = $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $request)->assertCreated()->assertJsonPath('data.payload.context.students_present', 1)->assertJsonPath('data.payload.context.students_absent', 1);
        $id = $draft->json('data.id');
        $this->assertDatabaseCount('clinical_field_attendance_observations', 0);
        $this->postJson("/api/v1/clinical-field-monitoring/forms/$id/submit")->assertOk();
        $this->assertDatabaseCount('clinical_field_attendance_observations', 2);
        $this->postJson("/api/v1/clinical-field-monitoring/forms/$id/submit")->assertConflict();
        $this->assertDatabaseCount('clinical_field_attendance_observations', 2);
        $this->actingAs($this->director)->postJson("/api/v1/clinical-field-monitoring/forms/$id/review", ['action' => 'return', 'note' => 'Please review attendance'])->assertOk();
        $request['payload']['attendance'][1]['status'] = 'present';
        $this->actingAs($this->assistant)->putJson("/api/v1/clinical-field-monitoring/forms/$id", $request)->assertOk();
        $this->assertDatabaseCount('clinical_field_attendance_observations', 2);
        $this->postJson("/api/v1/clinical-field-monitoring/forms/$id/submit")->assertOk()->assertJsonPath('data.revision', 2);
        $this->assertDatabaseCount('clinical_field_attendance_observations', 4);
        $this->assertDatabaseCount('attendance_records', 0);
        $request['payload']['attendance'][0]['student_id'] = 999999;
        $this->postJson('/api/v1/clinical-field-monitoring/forms', $request)->assertUnprocessable();
        $request['payload']['attendance'][0]['student_id'] = $students[0]->id;
        $request['payload']['attendance'][1]['status'] = null;
        $partial = $this->postJson('/api/v1/clinical-field-monitoring/forms', $request)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/clinical-field-monitoring/forms/$partial/submit")->assertUnprocessable();
        $this->assertDatabaseHas('clinical_field_forms', ['id' => $partial, 'status' => 'draft']);
        $this->assertDatabaseCount('clinical_field_attendance_observations', 4);
        $request['payload']['context']['schedule_group_keys'] = [];
        $this->postJson('/api/v1/clinical-field-monitoring/forms', $request)->assertUnprocessable();
    }

    public function test_revoking_form_creation_permission_prevents_editing_or_submitting_a_saved_draft(): void
    {
        $id = $this->actingAs($this->assistant)->postJson('/api/v1/clinical-field-monitoring/forms', $this->assistantRequest())->assertCreated()->json('data.id');
        Role::where('code', 'RTA')->firstOrFail()->permissions()->detach(\App\Models\Permission::where('code', 'clinical_field_monitoring.create_assistant')->value('id'));
        $this->actingAs($this->assistant->fresh())->putJson("/api/v1/clinical-field-monitoring/forms/$id", $this->assistantRequest())->assertForbidden();
        $this->postJson("/api/v1/clinical-field-monitoring/forms/$id/submit")->assertForbidden();
        $this->assertDatabaseHas('clinical_field_forms', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseCount('clinical_field_attendance_observations', 0);
    }

    private function assistantRequest(): array
    {
        $items = [
            'student_attendance', 'supervisor_attendance', 'active_participation', 'case_availability',
            'schedule_adherence', 'course_alignment', 'guidance_feedback', 'professional_conduct',
            'patient_safety', 'training_environment',
        ];

        return [
            'type' => 'assistant_follow_up', 'locale' => 'ar',
            'training_site_id' => $this->site->id,
            'activity_date' => '2026-11-08',
            'payload' => [
                'context' => ['clinical_specialty' => 'الباطني', 'rotation_name' => 'باطني 1', 'clinical_supervisor' => 'د. مشرف', 'student_group' => 'A1', 'students_present' => 8, 'students_absent' => 0],
                'responses' => collect($items)->mapWithKeys(fn (string $code) => [$code => ['rating' => 'yes', 'comment' => '']])->all(),
                'observations' => '', 'improvements' => '', 'proposed_action' => '',
                'follow_up' => ['required' => false, 'date' => ''],
                'urgent' => ['direct_risk' => false, 'details' => '', 'action_taken' => '', 'notified_at' => ''],
            ],
        ];
    }

    private function userWithRole(string $role, ?int $departmentId = null): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('code', $role)->firstOrFail(), $departmentId ? [
            'scope_type' => 'department', 'scope_id' => $departmentId,
        ] : []);

        return $user;
    }
}
