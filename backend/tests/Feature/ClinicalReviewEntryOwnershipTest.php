<?php

namespace Tests\Feature;

use App\Models\{AcademicYear, AuditLog, ClinicalAssessment, ClinicalAssessmentTemplate, Course, CourseAssessmentComponent, DistributionVersion, GradeEntry, Permission, Person, Role, Rotation, RotationBlock, Student, StudentClinicalAssignment, StudentCourseEnrollment, StudentGroup, StudentSubgroup, TrainingSite, User, WorkflowTransitionLog};
use App\Services\ClinicalReviewEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicalReviewEntryOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $reviewer;
    private User $other;
    private User $supervisor;
    private StudentClinicalAssignment $assignment;
    private CourseAssessmentComponent $component;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 3));
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $rta = Role::where('code', 'RTA')->firstOrFail();
        $rta->permissions()->syncWithoutDetaching([Permission::where('code', 'assessment.review')->value('id') => ['scope_type' => 'global']]);
        foreach (['reviewer', 'other'] as $field) {
            $this->$field = User::factory()->create(['assigned_levels' => ['fourth']]);
            $this->$field->roles()->attach($rta, ['scope_type' => 'global']);
        }
        $this->supervisor = User::factory()->create();
        $role = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $role->permissions()->attach(Permission::where('code', 'assessment.create')->value('id'), ['scope_type' => 'global']);
        $this->supervisor->roles()->attach($role);
        $person = Person::factory()->create(['user_id' => $this->supervisor->id]);
        $year = AcademicYear::factory()->create();
        $course = Course::factory()->create(['academic_level' => 'fourth']);
        $this->component = CourseAssessmentComponent::updateOrCreate(['course_id' => $course->id, 'code' => 'clinical'], [
            'name' => 'Clinical', 'weight' => 20, 'max_score' => 20, 'entry_max_score' => 10,
            'assessment_frequency' => 'weekly', 'mini_osce_mode' => 'weekly_average', 'mini_osce_max_score' => 5,
        ]);
        ClinicalAssessmentTemplate::create(['course_id' => $course->id, 'batch_year' => 2023, 'name_ar' => 'نموذج', 'total_score' => 10, 'version' => 1, 'is_active' => true]);
        $rotation = Rotation::factory()->create(['course_id' => $course->id, 'academic_year_id' => $year->id, 'academic_level' => 'fourth', 'start_date' => '2026-08-30', 'end_date' => '2026-11-21']);
        $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 1, 'to_week' => 12]);
        $version = DistributionVersion::create(['rotation_id' => $rotation->id, 'status' => 'published', 'is_current' => true]);
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id, 'academic_level' => 'fourth']);
        $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id]);
        $student = Student::factory()->create(['academic_year_id' => $year->id, 'academic_level' => 'fourth', 'batch_year' => 2023]);
        $this->assignment = StudentClinicalAssignment::create(['student_id' => $student->id, 'distribution_version_id' => $version->id,
            'rotation_block_id' => $block->id, 'student_subgroup_id' => $subgroup->id, 'training_site_id' => TrainingSite::factory()->create()->id, 'supervisor_id' => $person->id]);
    }

    private function payload(): array
    {
        return ['assignment_id' => $this->assignment->id, 'student_id' => $this->assignment->student_id, 'evaluation_week' => 1, 'score' => 7];
    }

    private function miniPayload(): array
    {
        return ['assignment_id' => $this->assignment->id, 'student_id' => $this->assignment->student_id, 'score' => 4];
    }

    private function administrativeAssistant(): User
    {
        $migration = require database_path('migrations/2026_12_06_190000_grant_admin_assistant_supervisor_score_correction.php');
        $migration->up();
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('code', 'ADMIN_ASSISTANT')->firstOrFail());
        return $user;
    }

    public function test_only_the_admin_assistant_gets_the_new_default_permission_and_can_correct_with_a_reason(): void
    {
        $this->component->update(['mini_osce_mode' => 'direct']);
        $admin = $this->administrativeAssistant();
        $permission = Permission::where('code', 'assessment.correct_supervisor')->firstOrFail();
        $this->assertSame(['ADMIN_ASSISTANT'], $permission->roles()->pluck('code')->all());
        $url = '/api/v1/clinical-assessments/review-entry';
        $this->actingAs($this->reviewer)->postJson($url, $this->payload())->assertOk();
        $mark = ClinicalAssessment::firstOrFail();
        $mark->update(['recording_source' => 'supervisor', 'recorded_by_user_id' => $this->supervisor->id]);
        $edit = [...$this->payload(), 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh()), 'score' => 0];
        $this->postJson($url, [...$edit, 'correction_reason' => 'Correct supervisor entry mistake'])->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->assignment->student_subgroup_id)->assertOk()
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.can_edit', true)
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.can_clear', false)
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.requires_correction_reason', true);
        $this->postJson($url, $edit)->assertUnprocessable()->assertJsonValidationErrors('correction_reason');
        $this->postJson($url, [...$edit, 'score' => 11, 'correction_reason' => 'Correct supervisor entry mistake'])->assertUnprocessable();
        $clear = $edit; unset($clear['score']);
        $this->postJson($url, [...$clear, 'clear' => true])->assertForbidden();
        $this->postJson($url, [...$edit, 'correction_reason' => 'Correct supervisor entry mistake'])->assertOk()->assertJsonPath('data.score', '0.00');
        $rotation = $this->assignment->rotationBlock->rotation;
        $this->assertEquals(0, app(\App\Services\ClinicalGradeCalculator::class)->scores([$this->assignment->student_id], $rotation->course_id, $rotation->academic_year_id)->get($this->assignment->student_id));
        $this->postJson($url, [...$edit, 'correction_reason' => 'Another stale correction attempt'])->assertConflict();
        $this->assertSame('supervisor', $mark->fresh()->recording_source);
        $this->assertEquals($this->supervisor->id, $mark->fresh()->recorded_by_user_id);
        $this->assertEquals($this->assignment->supervisor_id, $mark->fresh()->evaluator_person_id);
        $audit = AuditLog::where('action', 'assessment.review.corrected')->firstOrFail();
        $this->assertEquals($admin->id, $audit->user_id);
        $this->assertEquals(7, $audit->changes['before']['score']);
        $this->assertEquals(0, $audit->changes['after']['score']);
        $this->assertSame('Correct supervisor entry mistake', $audit->changes['correction_reason']);
        $admin->roles()->first()->permissions()->detach($permission->id);
        $this->postJson($url, [...$edit, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh()), 'correction_reason' => 'Revoked permission attempt'])->assertForbidden();
    }

    public function test_supervisor_correction_cannot_bypass_grade_closure_or_claim_another_reviewers_entry(): void
    {
        $admin = $this->administrativeAssistant();
        $url = '/api/v1/clinical-assessments/review-entry';
        $this->actingAs($this->reviewer)->postJson($url, $this->payload())->assertOk();
        $mark = ClinicalAssessment::firstOrFail();
        $edit = [...$this->payload(), 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark), 'score' => 2, 'correction_reason' => 'Correct supervisor entry mistake'];
        $this->actingAs($admin)->postJson($url, $edit)->assertForbidden();
        $mark->update(['recording_source' => 'supervisor', 'recorded_by_user_id' => $this->supervisor->id, 'status' => 'approved']);
        $edit['revision'] = app(ClinicalReviewEntry::class)->revision($mark->fresh());
        $rotation = $this->assignment->rotationBlock->rotation;
        $enrollment = StudentCourseEnrollment::create(['student_id' => $this->assignment->student_id, 'course_id' => $rotation->course_id, 'academic_year_id' => $rotation->academic_year_id, 'semester' => 'FIRST', 'status' => 'enrolled']);
        $grade = GradeEntry::create(['student_course_enrollment_id' => $enrollment->id, 'status' => 'submitted', 'max_score' => 100]);
        foreach (['submitted', 'approved', 'published', 'locked'] as $status) {
            $grade->update(['status' => $status]);
            $this->postJson($url, $edit)->assertUnprocessable();
        }
        $this->assertEquals(7, $mark->fresh()->score);
        $grade->update(['status' => 'draft']);
        $this->postJson($url, [...$edit, 'student_id' => Student::factory()->create()->id])->assertNotFound();
        $this->postJson($url, $edit)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertEquals(2, $mark->fresh()->score);
    }

    public function test_admin_mini_osce_correction_preserves_the_supervisors_identity_in_both_modes(): void
    {
        $admin = $this->administrativeAssistant();
        foreach (['weekly_average', 'direct'] as $mode) {
            $this->component->update(['mini_osce_mode' => $mode]);
            $this->assignment->rotationBlock->update(['to_week' => $mode === 'direct' ? 6 : 12]);
            $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-entry', $this->payload())->assertOk();
            $url = '/api/v1/clinical-assessments/review-mini-osce';
            $this->actingAs($this->reviewer)->postJson($url, $this->miniPayload())->assertOk();
            $old = DB::table('clinical_mini_osce_scores')->first();
            DB::table('clinical_mini_osce_scores')->where('id', $old->id)->update(['recording_source' => 'supervisor', 'recorded_by_user_id' => $this->supervisor->id]);
            $old = DB::table('clinical_mini_osce_scores')->first();
            $edit = [...$this->miniPayload(), 'mini_score_id' => $old->id, 'revision' => app(ClinicalReviewEntry::class)->revision($old), 'score' => 0];
            $this->actingAs($admin)->postJson($url, $edit)->assertUnprocessable()->assertJsonValidationErrors('correction_reason');
            $this->postJson($url, [...$edit, 'correction_reason' => 'Correct Mini OSCE entry mistake'])->assertOk()->assertJsonPath('data.score', 0);
            $updated = DB::table('clinical_mini_osce_scores')->first();
            $this->assertSame('supervisor', $updated->recording_source);
            $this->assertEquals($this->supervisor->id, $updated->recorded_by_user_id);
            $this->assertEquals($this->assignment->supervisor_id, $updated->entered_by_person_id);
            $rotation = $this->assignment->rotationBlock->rotation;
            if ($mode === 'weekly_average') {
                $this->assertEquals(7, app(\App\Services\ClinicalGradeCalculator::class)->scores([$this->assignment->student_id], $rotation->course_id, $rotation->academic_year_id)->get($this->assignment->student_id));
            } else {
                $this->assertEquals(0, app(\App\Services\CourseMiniOsce::class)->directScore($this->assignment->student_id, $rotation->course_id, $rotation->academic_year_id));
            }
            $this->actingAs($this->reviewer)->postJson($url, [...$edit, 'revision' => app(ClinicalReviewEntry::class)->revision($updated)])->assertForbidden();
            $clear = $edit; unset($clear['score']);
            $this->actingAs($admin)->postJson($url, [...$clear, 'revision' => app(ClinicalReviewEntry::class)->revision($updated), 'clear' => true])->assertForbidden();
            $audit = AuditLog::where('action', 'grade.mini_osce.recorded')->where('user_id', $admin->id)->latest('id')->firstOrFail();
            $this->assertEquals(4, $audit->changes['previous']);
            $this->assertEquals(0, $audit->changes['current']);
            $this->assertSame('Correct Mini OSCE entry mistake', $audit->changes['correction_reason']);
            DB::table('clinical_mini_osce_scores')->delete();
            ClinicalAssessment::query()->delete();
        }
    }

    public function test_legacy_supervisor_marks_require_the_new_permission_and_retain_unknown_provenance(): void
    {
        $admin = $this->administrativeAssistant();
        $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-entry', $this->payload())->assertOk();
        $mark = ClinicalAssessment::firstOrFail(); $mark->update(['recording_source' => null, 'recorded_by_user_id' => null]);
        $edit = [...$this->payload(), 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh()), 'score' => 9, 'correction_reason' => 'Verified old paper assessment score'];
        $this->postJson('/api/v1/clinical-assessments/review-entry', $edit)->assertForbidden();
        $this->actingAs($admin)->postJson('/api/v1/clinical-assessments/review-entry', $edit)->assertOk();
        $this->assertNull($mark->fresh()->recording_source); $this->assertNull($mark->fresh()->recorded_by_user_id);
    }

    public function test_reviewer_can_correct_only_their_own_weekly_entry_with_audit_and_stale_request_protection(): void
    {
        $saved = $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-entry', $this->payload())->assertOk()->json('data');
        $mark = ClinicalAssessment::findOrFail($saved['id']);
        $this->assertSame('review', $mark->recording_source);
        $this->assertEquals($this->reviewer->id, $mark->recorded_by_user_id);
        $revision = app(ClinicalReviewEntry::class)->revision($mark);
        $edit = [...$this->payload(), 'assessment_id' => $mark->id, 'revision' => $revision, 'score' => 0];
        $this->actingAs($this->other)->postJson('/api/v1/clinical-assessments/review-entry', $edit)->assertForbidden();
        $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-entry', $edit)->assertOk()->assertJsonPath('data.score', '0.00');
        $this->postJson('/api/v1/clinical-assessments/review-entry', [...$edit, 'score' => 6])->assertConflict();
        $this->assertDatabaseCount('clinical_assessments', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'assessment.review.corrected', 'entity_id' => $mark->id, 'user_id' => $this->reviewer->id]);
        $this->assertEquals($this->assignment->supervisor_id, $mark->fresh()->evaluator_person_id);
        $this->assertSame('submitted', $mark->fresh()->status);
        $view = $this->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->assignment->student_subgroup_id)->assertOk();
        $view->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.can_edit', true);
    }

    public function test_supervisor_mark_and_unknown_legacy_mark_cannot_be_claimed_or_overwritten(): void
    {
        $mark = ClinicalAssessment::create(['student_id' => $this->assignment->student_id, 'student_clinical_assignment_id' => $this->assignment->id,
            'evaluator_person_id' => $this->assignment->supervisor_id, 'evaluation_week' => 1, 'score' => 9, 'max_score' => 10, 'status' => 'submitted',
            'recorded_by_user_id' => $this->supervisor->id, 'recording_source' => 'supervisor']);
        $edit = [...$this->payload(), 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark)];
        $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-entry', $edit)->assertForbidden();
        $this->postJson('/api/v1/clinical-assessments/review-entry', $this->payload())->assertUnprocessable();
        $mark->update(['recorded_by_user_id' => null, 'recording_source' => null]);
        $this->postJson('/api/v1/clinical-assessments/review-entry', [...$edit, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh())])->assertForbidden();
        $this->assertEquals(9, $mark->fresh()->score);
    }

    public function test_mini_osce_entry_and_corrections_follow_the_same_ownership_and_supervisor_protection(): void
    {
        $url = '/api/v1/clinical-assessments/review-mini-osce';
        $this->actingAs($this->reviewer)->postJson($url, $this->miniPayload())->assertOk();
        $old = DB::table('clinical_mini_osce_scores')->first();
        $edit = [...$this->miniPayload(), 'mini_score_id' => $old->id, 'revision' => app(ClinicalReviewEntry::class)->revision($old), 'score' => 0];
        $this->actingAs($this->other)->postJson($url, $edit)->assertForbidden();
        $this->actingAs($this->reviewer)->postJson($url, $edit)->assertOk()->assertJsonPath('data.score', 0);
        $this->postJson($url, [...$edit, 'score' => 3])->assertConflict();
        $this->actingAs($this->supervisor)->postJson('/api/v1/operational/my-supervisor-mini-osce', [...$this->miniPayload(), 'score' => 5])->assertOk();
        $old = DB::table('clinical_mini_osce_scores')->first();
        $this->assertSame('supervisor', $old->recording_source);
        $this->actingAs($this->reviewer)->postJson($url, [...$edit, 'revision' => app(ClinicalReviewEntry::class)->revision($old)])->assertForbidden();
        $this->postJson($url, $this->miniPayload())->assertConflict();
        $this->assertDatabaseCount('clinical_mini_osce_scores', 1);
        $this->assertEquals(5, DB::table('clinical_mini_osce_scores')->value('score'));
    }

    public function test_closed_grade_sheet_wrong_scope_and_wrong_checkpoint_block_review_writes(): void
    {
        $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-entry', $this->payload())->assertOk();
        $mark = ClinicalAssessment::firstOrFail();
        $rotation = $this->assignment->rotationBlock->rotation;
        $enrollment = StudentCourseEnrollment::create(['student_id' => $this->assignment->student_id, 'course_id' => $rotation->course_id, 'academic_year_id' => $rotation->academic_year_id, 'semester' => 'FIRST', 'status' => 'enrolled']);
        GradeEntry::create(['student_course_enrollment_id' => $enrollment->id, 'status' => 'submitted', 'max_score' => 100]);
        $this->postJson('/api/v1/clinical-assessments/review-entry', [...$this->payload(), 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark), 'score' => 2])->assertUnprocessable();
        $this->postJson('/api/v1/clinical-assessments/review-mini-osce', $this->miniPayload())->assertUnprocessable();
        $this->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->assignment->student_subgroup_id)->assertOk()
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.can_enter', false)
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.can_edit', false)
            ->assertJsonPath('data.mini_osce.0.students.0.can_enter', false);
        GradeEntry::query()->delete();
        $this->assignment->rotationBlock->update(['to_week' => 5]);
        $this->postJson('/api/v1/clinical-assessments/review-mini-osce', $this->miniPayload())->assertForbidden();
        $this->reviewer->update(['assigned_levels' => ['fifth']]);
        $this->postJson('/api/v1/clinical-assessments/review-entry', $this->payload())->assertNotFound();
        $this->postJson('/api/v1/clinical-assessments/review-mini-osce', $this->miniPayload())->assertNotFound();
    }

    public function test_direct_mini_checkpoints_remain_separate_and_require_review_permission(): void
    {
        $this->component->update(['mini_osce_mode' => 'direct']);
        $this->assignment->rotationBlock->update(['to_week' => 6]);
        $this->actingAs(User::factory()->create())->postJson('/api/v1/clinical-assessments/review-mini-osce', $this->miniPayload())->assertForbidden();
        $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-mini-osce', $this->miniPayload())->assertOk();
        $view = $this->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->assignment->student_subgroup_id)->assertOk();
        $view->assertJsonPath('data.mini_osce.0.students.0.checkpoint_week', 6)->assertJsonPath('data.mini_osce.0.students.0.can_edit', true);
        $this->postJson('/api/v1/clinical-assessments/review-mini-osce', [...$this->miniPayload(), 'score' => 6])->assertUnprocessable();
        $block = RotationBlock::factory()->create(['rotation_id' => $this->assignment->rotationBlock->rotation_id, 'from_week' => 7, 'to_week' => 12]);
        $second = $this->assignment->replicate();
        $second->rotation_block_id = $block->id;
        $second->save();
        $this->postJson('/api/v1/clinical-assessments/review-mini-osce', [...$this->miniPayload(), 'assignment_id' => $second->id, 'score' => 2])->assertOk();
        $rotation = $this->assignment->rotationBlock->rotation;
        $this->assertEquals(3, app(\App\Services\CourseMiniOsce::class)->directScore($this->assignment->student_id, $rotation->course_id, $rotation->academic_year_id));
    }

    public function test_existing_review_entries_are_recovered_from_submission_audits_without_claiming_unknown_marks(): void
    {
        $records = collect([1, 2, 3, 4])->map(fn ($week) => ClinicalAssessment::create([
            'student_id' => $this->assignment->student_id, 'student_clinical_assignment_id' => $this->assignment->id,
            'evaluator_person_id' => $this->assignment->supervisor_id, 'evaluation_week' => $week, 'score' => 8, 'max_score' => 10, 'status' => 'submitted',
        ]));
        foreach ([$this->reviewer, $this->supervisor] as $index => $actor) {
            WorkflowTransitionLog::create(['entity_type' => ClinicalAssessment::class, 'entity_id' => $records[$index]->id,
                'from_state' => null, 'to_state' => 'submitted', 'user_id' => $actor->id]);
        }
        WorkflowTransitionLog::create(['entity_type' => ClinicalAssessment::class, 'entity_id' => $records[3]->id,
            'from_state' => 'draft', 'to_state' => 'submitted', 'user_id' => $this->reviewer->id]);
        $migration = require database_path('migrations/2026_12_03_100000_track_clinical_assessment_recorders.php');
        $migration->down();
        $migration->up();
        $policy = app(ClinicalReviewEntry::class);
        $this->assertTrue($policy->canEdit($records[0]->fresh(), $this->reviewer->id));
        $this->assertFalse($policy->canEdit($records[1]->fresh(), $this->reviewer->id));
        $this->assertFalse($policy->canEdit($records[2]->fresh(), $this->reviewer->id));
        $this->assertFalse($policy->canEdit($records[3]->fresh(), $this->reviewer->id));
        $this->assertEquals(8, $records[0]->fresh()->score);
    }

    public function test_period_corrections_preserve_the_slot_and_flow_into_clinical_grade_calculation(): void
    {
        $this->component->update(['assessment_frequency' => 'period', 'mini_osce_mode' => 'direct']);
        $payload = $this->payload();unset($payload['evaluation_week']);
        $saved = $this->actingAs($this->reviewer)->postJson('/api/v1/clinical-assessments/review-entry', $payload)->assertOk()->json('data');
        $mark = ClinicalAssessment::findOrFail($saved['id']);
        $rotation = $this->assignment->rotationBlock->rotation;
        $calculator = app(\App\Services\ClinicalGradeCalculator::class);
        $this->assertEquals(14, $calculator->scores([$this->assignment->student_id], $rotation->course_id, $rotation->academic_year_id)->get($this->assignment->student_id));
        $this->postJson('/api/v1/clinical-assessments/review-entry', [...$payload, 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark), 'score' => 9])->assertOk();
        $this->assertEquals(18, $calculator->scores([$this->assignment->student_id], $rotation->course_id, $rotation->academic_year_id)->get($this->assignment->student_id));
        $this->assertDatabaseCount('clinical_assessments', 1);
        $this->assertSame('period', $mark->fresh()->assessment_kind);
        $clear = $payload; unset($clear['score']);
        $this->postJson('/api/v1/clinical-assessments/review-entry', [...$clear, 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh()), 'clear' => true])->assertOk()->assertJsonPath('data.score', null);
        $this->assertNull($calculator->scores([$this->assignment->student_id], $rotation->course_id, $rotation->academic_year_id)->get($this->assignment->student_id));
        $this->postJson('/api/v1/clinical-assessments/review-entry', [...$payload, 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh()), 'score' => 0])->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->assertEquals(0, $calculator->scores([$this->assignment->student_id], $rotation->course_id, $rotation->academic_year_id)->get($this->assignment->student_id));
        $this->assertDatabaseCount('clinical_assessments', 1);
    }

    public function test_clearing_an_owned_weekly_zero_is_not_a_zero_grade_and_can_be_reentered_with_an_audit(): void
    {
        $this->component->update(['mini_osce_mode' => 'direct']);
        $url = '/api/v1/clinical-assessments/review-entry';
        $this->actingAs($this->reviewer)->postJson($url, [...$this->payload(), 'score' => 0])->assertOk();
        $mark = ClinicalAssessment::firstOrFail();
        $clear = $this->payload(); unset($clear['score']);
        $clear = [...$clear, 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark), 'clear' => true];
        $this->postJson($url, $clear)->assertOk()->assertJsonPath('data.score', null)->assertJsonPath('data.status', 'returned');
        $this->assertNull($mark->fresh()->submitted_at);
        $this->postJson($url, $clear)->assertConflict();
        $audit = AuditLog::where('action', 'assessment.review.cleared')->firstOrFail();
        $this->assertEquals(0, $audit->changes['before']['score']);
        $this->assertNull($audit->changes['after']['score']);
        $this->assertSame($this->reviewer->id, $audit->user_id);
        $this->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->assignment->student_subgroup_id)->assertOk()
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessments.0.score', null)
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.ready', false);
        $this->postJson($url, [...$this->payload(), 'score' => 8, 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh())])->assertOk()->assertJsonPath('data.status', 'submitted');
        $rotation = $this->assignment->rotationBlock->rotation;
        $this->assertEquals(16, app(\App\Services\ClinicalGradeCalculator::class)->scores([$this->assignment->student_id], $rotation->course_id, $rotation->academic_year_id)->get($this->assignment->student_id));
        $this->assertDatabaseCount('clinical_assessments', 1);
    }

    public function test_clear_requests_cannot_bypass_ownership_revision_grade_lock_scope_or_validation(): void
    {
        $url = '/api/v1/clinical-assessments/review-entry';
        $this->actingAs($this->reviewer)->postJson($url, $this->payload())->assertOk();
        $mark = ClinicalAssessment::firstOrFail();
        $clear = $this->payload(); unset($clear['score']);
        $clear = [...$clear, 'assessment_id' => $mark->id, 'revision' => app(ClinicalReviewEntry::class)->revision($mark), 'clear' => true];
        $this->actingAs($this->other)->postJson($url, $clear)->assertForbidden();
        $this->actingAs($this->reviewer)->postJson($url, [...$clear, 'revision' => str_repeat('0', 64)])->assertConflict();
        $this->postJson($url, [...$clear, 'score' => 1])->assertUnprocessable();
        $this->postJson($url, [...$clear, 'assessment_id' => null])->assertUnprocessable();
        $this->postJson($url, [...$this->payload(), 'score' => null])->assertUnprocessable();
        $this->reviewer->update(['assigned_levels' => ['fifth']]);
        $this->postJson($url, $clear)->assertNotFound();
        $this->reviewer->update(['assigned_levels' => ['fourth']]);
        $rotation = $this->assignment->rotationBlock->rotation;
        $enrollment = StudentCourseEnrollment::create(['student_id' => $this->assignment->student_id, 'course_id' => $rotation->course_id, 'academic_year_id' => $rotation->academic_year_id, 'semester' => 'FIRST', 'status' => 'enrolled']);
        $grade = GradeEntry::create(['student_course_enrollment_id' => $enrollment->id, 'status' => 'approved', 'max_score' => 100]);
        $this->postJson($url, $clear)->assertUnprocessable();
        $grade->delete();
        $mark->update(['recording_source' => 'supervisor', 'recorded_by_user_id' => $this->supervisor->id]);
        $this->postJson($url, [...$clear, 'revision' => app(ClinicalReviewEntry::class)->revision($mark->fresh())])->assertForbidden();
        $this->assertEquals(7, $mark->fresh()->score);
        $this->assertSame(0, AuditLog::where('action', 'assessment.review.cleared')->count());
    }

    public function test_both_mini_osce_modes_clear_only_the_owned_checkpoint_and_allow_fresh_entry(): void
    {
        foreach (['weekly_average', 'direct'] as $mode) {
            $this->component->update(['mini_osce_mode' => $mode]);
            $this->assignment->rotationBlock->update(['to_week' => $mode === 'direct' ? 6 : 12]);
            $url = '/api/v1/clinical-assessments/review-mini-osce';
            $this->actingAs($this->reviewer)->postJson($url, $this->miniPayload())->assertOk();
            $old = DB::table('clinical_mini_osce_scores')->first();
            $second = null;
            $rotation = $this->assignment->rotationBlock->rotation;
            if ($mode === 'direct') {
                $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 7, 'to_week' => 12]);
                $second = $this->assignment->replicate(); $second->rotation_block_id = $block->id; $second->save();
                $this->postJson($url, [...$this->miniPayload(), 'assignment_id' => $second->id, 'score' => 2])->assertOk();
                $this->assertEquals(3, app(\App\Services\CourseMiniOsce::class)->directScore($this->assignment->student_id, $rotation->course_id, $rotation->academic_year_id));
            }
            $clear = $this->miniPayload(); unset($clear['score']);
            $clear = [...$clear, 'mini_score_id' => $old->id, 'revision' => app(ClinicalReviewEntry::class)->revision($old), 'clear' => true];
            $this->actingAs($this->other)->postJson($url, $clear)->assertForbidden();
            $this->actingAs($this->reviewer)->postJson($url, [...$clear, 'revision' => str_repeat('0', 64)])->assertConflict();
            $this->postJson($url, [...$clear, 'mini_score_id' => null])->assertUnprocessable();
            $enrollment = StudentCourseEnrollment::create(['student_id' => $this->assignment->student_id, 'course_id' => $rotation->course_id, 'academic_year_id' => $rotation->academic_year_id, 'semester' => 'FIRST', 'status' => 'enrolled']);
            $grade = GradeEntry::create(['student_course_enrollment_id' => $enrollment->id, 'status' => 'locked', 'max_score' => 100]);
            $this->postJson($url, $clear)->assertUnprocessable(); $grade->delete(); $enrollment->delete();
            $this->postJson($url, $clear)->assertOk()->assertJsonPath('data.score', null);
            $this->postJson($url, $clear)->assertConflict();
            $this->assertDatabaseCount('clinical_mini_osce_scores', $second ? 1 : 0);
            if ($second) {
                $this->assertDatabaseHas('clinical_mini_osce_scores', ['rotation_block_id' => $second->rotation_block_id, 'score' => 2]);
                $this->assertNull(app(\App\Services\CourseMiniOsce::class)->directScore($this->assignment->student_id, $rotation->course_id, $rotation->academic_year_id));
            }
            $audit = AuditLog::where('action', 'grade.mini_osce.review.cleared')->latest('id')->firstOrFail();
            $this->assertEquals(4, $audit->changes['before']['score']);
            $this->assertEquals($old->id, $audit->changes['before']['id']);
            $this->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$this->assignment->student_subgroup_id)->assertOk()->assertJsonPath('data.mini_osce.0.students.0.score', null);
            $this->postJson($url, [...$this->miniPayload(), 'score' => 0])->assertOk()->assertJsonPath('data.score', 0);
            $replacement = DB::table('clinical_mini_osce_scores')->where('rotation_block_id', $this->assignment->rotation_block_id)->first();
            $this->assertNotEquals($old->id, $replacement->id);
            DB::table('clinical_mini_osce_scores')->where('id', $replacement->id)->update(['recording_source' => 'supervisor', 'recorded_by_user_id' => $this->supervisor->id]);
            $replacement = DB::table('clinical_mini_osce_scores')->where('id', $replacement->id)->first();
            $this->postJson($url, [...$clear, 'mini_score_id' => $replacement->id, 'revision' => app(ClinicalReviewEntry::class)->revision($replacement)])->assertForbidden();
            DB::table('clinical_mini_osce_scores')->delete();
        }
    }
}
