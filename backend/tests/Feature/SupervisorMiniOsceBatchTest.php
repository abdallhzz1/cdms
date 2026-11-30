<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseAssessmentComponent;
use App\Models\DistributionVersion;
use App\Models\GradeEntry;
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
use App\Models\TrainingSite;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupervisorMiniOsceBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private array $assignments;

    private CourseAssessmentComponent $component;

    private const URL = '/api/v1/operational/my-supervisor-mini-osce-batches';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 30));
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        $role = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $role->permissions()->attach(Permission::where('code', 'assessment.create')->value('id'), ['scope_type' => 'global']);
        $this->supervisor = User::factory()->create();
        $this->supervisor->roles()->attach($role);
        $person = Person::factory()->create(['user_id' => $this->supervisor->id]);
        $year = AcademicYear::factory()->create();
        $course = Course::factory()->create();
        $this->component = CourseAssessmentComponent::updateOrCreate(['course_id' => $course->id, 'code' => 'clinical'], ['name' => 'Clinical', 'weight' => 20, 'max_score' => 20, 'entry_max_score' => 10, 'assessment_frequency' => 'weekly', 'mini_osce_mode' => 'weekly_average', 'mini_osce_max_score' => 5]);
        $rotation = Rotation::factory()->create(['course_id' => $course->id, 'academic_year_id' => $year->id, 'start_date' => '2026-08-30', 'end_date' => '2026-11-21']);
        $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 12, 'to_week' => 12]);
        $version = DistributionVersion::create(['rotation_id' => $rotation->id, 'status' => 'published', 'is_current' => true]);
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id]);
        $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id]);
        $site = TrainingSite::factory()->create();
        $this->assignments = [];
        foreach ([2022, 2023] as $batch) {
            $student = Student::factory()->create(['academic_year_id' => $year->id, 'batch_year' => $batch]);
            $this->assignments[] = StudentClinicalAssignment::create(['student_id' => $student->id, 'distribution_version_id' => $version->id, 'rotation_block_id' => $block->id, 'student_subgroup_id' => $subgroup->id, 'training_site_id' => $site->id, 'supervisor_id' => $person->id]);
        }
    }

    private function payload(): array
    {
        return ['assignment_id' => $this->assignments[0]->id, 'scores' => array_map(fn ($assignment) => ['assignment_id' => $assignment->id, 'student_id' => $assignment->student_id, 'score' => 0], $this->assignments)];
    }

    public function test_week_twelve_group_including_mixed_cohorts_saves_zero_scores_and_audits_atomically_without_weekly_changes(): void
    {
        $this->actingAs($this->supervisor)->postJson(self::URL, $this->payload())->assertOk()->assertJsonCount(2, 'data.scores')->assertJsonPath('data.scores.0.score', 0)->assertJsonPath('data.scores.0.max_score', 5);
        $this->assertDatabaseCount('clinical_mini_osce_scores', 2);
        $this->assertSame(2, AuditLog::where('action', 'grade.mini_osce.recorded')->count());
        $this->assertDatabaseCount('clinical_assessments', 0);
    }

    public function test_invalid_later_score_rolls_back_every_mark_and_audit_and_keeps_preexisting_values(): void
    {
        $this->actingAs($this->supervisor)->postJson(self::URL, $this->payload())->assertOk();
        $before = DB::table('clinical_mini_osce_scores')->orderBy('id')->get()->toJson();
        $payload = $this->payload();
        $payload['scores'][0]['score'] = 4;
        $payload['scores'][1]['score'] = 6;
        $this->postJson(self::URL, $payload)->assertUnprocessable();
        $this->assertSame($before, DB::table('clinical_mini_osce_scores')->orderBy('id')->get()->toJson());
        $this->assertSame(2, AuditLog::where('action', 'grade.mini_osce.recorded')->count());
    }

    public function test_missing_duplicate_foreign_student_mapping_and_non_checkpoint_groups_are_rejected(): void
    {
        $this->actingAs($this->supervisor);
        $payload = $this->payload();
        array_pop($payload['scores']);
        $this->postJson(self::URL, $payload)->assertUnprocessable();
        $payload = $this->payload();
        $payload['scores'][1]['score'] = 4.555;
        $this->postJson(self::URL, $payload)->assertUnprocessable();
        $payload = $this->payload();
        $payload['scores'][1] = $payload['scores'][0];
        $this->postJson(self::URL, $payload)->assertUnprocessable();
        $payload = $this->payload();
        $payload['scores'][1]['assignment_id'] = $payload['scores'][0]['assignment_id'];
        $this->postJson(self::URL, $payload)->assertForbidden();
        $this->assignments[0]->rotationBlock->update(['from_week' => 11, 'to_week' => 11]);
        $this->postJson(self::URL, $this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('clinical_mini_osce_scores', 0);
        $this->assertSame(0, AuditLog::where('action', 'grade.mini_osce.recorded')->count());
    }

    public function test_grade_lock_and_foreign_supervisor_and_changed_distribution_cannot_partially_save(): void
    {
        $this->actingAs($this->supervisor);
        $rotation = $this->assignments[0]->rotationBlock->rotation;
        $enrollment = StudentCourseEnrollment::create(['student_id' => $this->assignments[1]->student_id, 'course_id' => $rotation->course_id, 'academic_year_id' => $rotation->academic_year_id, 'semester' => '1', 'status' => 'enrolled']);
        GradeEntry::create(['student_course_enrollment_id' => $enrollment->id, 'status' => 'submitted']);
        $this->postJson(self::URL, $this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('clinical_mini_osce_scores', 0);
        $stranger = User::factory()->create();
        $stranger->roles()->attach(Role::where('code', 'CLINICAL_SUPERVISOR')->value('id'));
        Person::factory()->create(['user_id' => $stranger->id]);
        $this->actingAs($stranger)->postJson(self::URL, $this->payload())->assertNotFound();
        $this->assignments[0]->distributionVersion->update(['is_current' => false]);
        $this->actingAs($this->supervisor)->postJson(self::URL, $this->payload())->assertNotFound();
        $this->assertDatabaseCount('clinical_mini_osce_scores', 0);
    }

    public function test_direct_checkpoint_at_six_and_legacy_period_mode_keep_their_existing_scales(): void
    {
        $this->component->update(['mini_osce_mode' => 'direct']);
        $this->assignments[0]->rotationBlock->update(['from_week' => 6, 'to_week' => 6]);
        $this->actingAs($this->supervisor)->postJson(self::URL, $this->payload())->assertOk()->assertJsonCount(2, 'data.scores');
        DB::table('clinical_mini_osce_scores')->delete();
        $this->component->update(['mini_osce_mode' => 'legacy', 'assessment_frequency' => 'period']);
        $this->postJson(self::URL, $this->payload())->assertOk()->assertJsonPath('data.scores.1.max_score', 5);
        $this->assertDatabaseCount('clinical_mini_osce_scores', 2);
    }
}
