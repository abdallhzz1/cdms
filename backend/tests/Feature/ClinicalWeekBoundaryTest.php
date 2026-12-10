<?php

namespace Tests\Feature;

use App\Models\{AcademicYear, AttendanceRecord, ClinicalAssessment, ClinicalAssessmentTemplate, ClinicalSession, ClinicalUniversityLecture, Course, CourseAssessmentComponent, CourseScheduleRow, DistributionVersion, Permission, Person, Role, Rotation, RotationBlock, Student, StudentClinicalAssignment, StudentGroup, StudentSubgroup, SupervisorAvailability, TrainingSite, User};
use App\Services\ClinicalAttendance\QrAttendanceService;
use App\Services\ClinicalAttendance\UniversityLectureSchedule;
use App\Services\Distribution\ClinicalScheduleQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicalWeekBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;
    private Person $person;
    private TrainingSite $site;
    private DistributionVersion $version;
    private array $assignments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $role = Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail();
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('code', ['supervisor.workspace.view', 'attendance.record', 'attendance.review', 'assessment.create'])
            ->pluck('id')->mapWithKeys(fn ($id) => [$id => ['scope_type' => 'global']])->all());
        $this->supervisor = User::factory()->create();
        $this->supervisor->roles()->attach($role);
        $this->site = TrainingSite::factory()->create();
        $this->person = Person::factory()->create(['user_id' => $this->supervisor->id, 'primary_site_id' => $this->site->id]);
        $year = AcademicYear::factory()->create();
        $course = Course::factory()->create(['academic_level' => 'sixth']);
        // Sunday-based period: the Saturday 5 December must already belong to week 2.
        $rotation = Rotation::factory()->create(['academic_year_id' => $year->id, 'course_id' => $course->id, 'academic_level' => 'sixth',
            'start_date' => '2026-11-29', 'end_date' => '2026-12-12', 'duration_weeks' => 2]);
        $this->version = DistributionVersion::create(['rotation_id' => $rotation->id, 'status' => 'published', 'is_current' => true]);
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id, 'academic_level' => 'sixth', 'name' => 'S']);
        foreach ([1 => 'S4', 2 => 'S5'] as $week => $name) {
            $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => $week, 'to_week' => $week]);
            $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id, 'name' => $name]);
            $student = Student::factory()->create(['academic_year_id' => $year->id, 'academic_level' => 'sixth']);
            $this->assignments[$week] = StudentClinicalAssignment::create(['distribution_version_id' => $this->version->id,
                'student_id' => $student->id, 'student_subgroup_id' => $subgroup->id, 'rotation_block_id' => $block->id,
                'training_site_id' => $this->site->id, 'supervisor_id' => $this->person->id]);
        }
        $this->days(['saturday', 'sunday', 'monday', 'tuesday', 'wednesday']);
    }

    private function days(array $days): void
    {
        $this->person->availabilities()->delete();
        foreach ($days as $day) SupervisorAvailability::create(['person_id' => $this->person->id, 'training_site_id' => $this->site->id,
            'day' => $day, 'status' => 'work', 'available_from' => '2026-11-01', 'available_until' => '2026-12-31']);
        $this->person->unsetRelation('availabilities');
    }

    private function workspace(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->supervisor)->getJson('/api/v1/operational/my-supervisor-workspace')->assertOk();
    }

    public function test_saturday_changes_group_at_the_same_boundary_as_sunday_without_changing_assignments(): void
    {
        $before = StudentClinicalAssignment::orderBy('id')->get()->toArray();
        $rows = collect($this->workspace()->json('data.assignments'))->keyBy('id');
        $this->assertSame(['2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02'], $rows[$this->assignments[1]->id]['scheduled_dates']);
        $this->assertSame(['2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09'], $rows[$this->assignments[2]->id]['scheduled_dates']);
        $this->assertSame([['number' => 2, 'start_date' => '2026-12-05', 'end_date' => '2026-12-11']], $rows[$this->assignments[2]->id]['evaluation_weeks']);
        $this->actingAs($this->supervisor);
        $daily = app(ClinicalScheduleQueryService::class)->getDailyGroups('2026-12-05', $this->site->id);
        $this->assertSame(['S5'], array_column(array_column($daily, 'subgroup'), 'name'));
        $first = app(ClinicalScheduleQueryService::class)->getDailyGroups('2026-11-28', $this->site->id);
        $this->assertSame(['S4'], array_column(array_column($first, 'subgroup'), 'name'));
        $this->assertSame($before, StudentClinicalAssignment::orderBy('id')->get()->toArray());
    }

    public function test_sunday_thursday_and_nonconsecutive_days_still_follow_actual_work_days(): void
    {
        foreach ([['sunday', 'monday', 'tuesday', 'wednesday', 'thursday'], ['saturday', 'monday', 'thursday']] as $days) {
            $this->days($days);
            $rows = collect($this->workspace()->json('data.assignments'))->keyBy('id');
            $expected = $days[0] === 'sunday'
                ? ['2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10']
                : ['2026-12-05', '2026-12-07', '2026-12-10'];
            $this->assertSame($expected, $rows[$this->assignments[2]->id]['scheduled_dates']);
            $this->assertNotContains('2026-12-05', $rows[$this->assignments[1]->id]['scheduled_dates']);
        }
    }

    public function test_main_group_university_lecture_removes_clinical_duty_for_every_subgroup_and_blocks_manual_and_qr_saves(): void
    {
        $otherSupervisor = User::factory()->create();
        $otherSupervisor->roles()->attach(Role::where('code', 'CLINICAL_SUPERVISOR')->firstOrFail());
        $otherPerson = Person::factory()->create(['user_id' => $otherSupervisor->id, 'primary_site_id' => $this->site->id]);
        $this->assignments[2]->update(['supervisor_id' => $otherPerson->id]);
        foreach (['saturday', 'sunday'] as $day) {
            SupervisorAvailability::create(['person_id' => $otherPerson->id, 'training_site_id' => $this->site->id,
                'day' => $day, 'status' => 'work', 'available_from' => '2026-11-01', 'available_until' => '2026-12-31']);
        }
        ClinicalUniversityLecture::create(['student_group_id' => $this->assignments[2]->studentSubgroup->student_group_id,
            'supervisor_person_id' => $this->person->id, 'title' => 'Main group lecture', 'weekday' => 'saturday',
            'starts_at' => '09:00', 'ends_at' => '10:00', 'starts_on' => '2026-12-05', 'ends_on' => '2026-12-05', 'is_active' => true]);
        $groupId = (int) $this->assignments[2]->studentSubgroup->student_group_id;
        $this->assertSame(['2026-12-05'], app(UniversityLectureSchedule::class)
            ->datesByGroup([$groupId], '2026-12-05', '2026-12-11')->get($groupId)->all());

        $rows = collect($this->actingAs($otherSupervisor)->getJson('/api/v1/operational/my-supervisor-workspace')
            ->assertOk()->json('data.assignments'))->keyBy('id');
        $this->assertNotContains('2026-12-05', $rows[$this->assignments[2]->id]['scheduled_dates']);
        $this->assertContains('2026-12-06', $rows[$this->assignments[2]->id]['scheduled_dates']);

        $this->postJson('/api/v1/operational/my-supervisor-attendance', [
            'assignment_id' => $this->assignments[2]->id, 'session_date' => '2026-12-05',
            'records' => [['student_id' => $this->assignments[2]->student_id, 'status' => 'present']],
        ])->assertUnprocessable()->assertJsonValidationErrors('session_date');
        $this->postJson('/api/v1/operational/clinical-qr-attendance/sessions', [
            'assignment_id' => $this->assignments[2]->id, 'session_date' => '2026-12-05',
        ])->assertUnprocessable();

        $daily = app(ClinicalScheduleQueryService::class)->getDailyGroups('2026-12-05', $this->site->id);
        $this->assertFalse(collect($daily)->contains(fn (array $group) => $group['subgroup']['id'] === $this->assignments[2]->student_subgroup_id));
    }

    public function test_manual_and_qr_attendance_validate_the_correct_group_on_saturday(): void
    {
        $this->actingAs($this->supervisor);
        $payload = fn ($week) => ['assignment_id' => $this->assignments[$week]->id, 'session_date' => '2026-12-05',
            'records' => [['student_id' => $this->assignments[$week]->student_id, 'status' => 'present']]];
        $this->postJson('/api/v1/operational/my-supervisor-attendance', $payload(1))->assertUnprocessable();
        $this->postJson('/api/v1/operational/my-supervisor-attendance', $payload(2))->assertOk();
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertSame($this->assignments[2]->student_id, AttendanceRecord::firstOrFail()->student_id);
        // Opening a previously recorded manual register is intentionally rejected, so remove only the test record.
        AttendanceRecord::query()->delete();
        $session = app(QrAttendanceService::class)->open($this->supervisor, $this->assignments[2]->id, '2026-12-05');
        $this->assertSame([$this->assignments[2]->student_id], $session->roster->pluck('student_id')->all());
        $this->assertSame($this->assignments[2]->rotation_block_id, $session->rotation_block_id);
    }

    public function test_frozen_multi_hospital_placements_use_the_same_week_and_keep_each_sites_days(): void
    {
        $second = TrainingSite::factory()->create();
        $row = CourseScheduleRow::create(['distribution_version_id' => $this->version->id, 'row_type' => 'doctor', 'person_id' => $this->person->id,
            'training_site_id' => $this->site->id, 'sort_order' => 0, 'workplace_schedule' => ['site_ids' => [$this->site->id, $second->id], 'locations' => [
                ['training_site_id' => $this->site->id, 'training_site' => $this->site->only('id', 'name_ar', 'name_en'), 'valid_from' => '2026-11-01', 'valid_until' => '2026-12-31', 'days' => ['saturday', 'sunday', 'monday']],
                ['training_site_id' => $second->id, 'training_site' => $second->only('id', 'name_ar', 'name_en'), 'valid_from' => '2026-11-01', 'valid_until' => '2026-12-31', 'days' => ['tuesday', 'wednesday']],
            ]]]);
        foreach ($this->assignments as $assignment) $assignment->update(['course_schedule_row_id' => $row->id]);
        $rows = collect($this->workspace()->json('data.assignments'))->keyBy('id');
        $locations = collect($rows[$this->assignments[2]->id]['training_sites'])->keyBy('training_site_id');
        $this->assertSame(['2026-12-05', '2026-12-06', '2026-12-07'], $locations[$this->site->id]['scheduled_dates']);
        $this->assertSame(['2026-12-08', '2026-12-09'], $locations[$second->id]['scheduled_dates']);
        $this->assertNotContains('2026-12-05', $rows[$this->assignments[1]->id]['scheduled_dates']);
    }

    public function test_first_saturday_attendance_is_retained_in_the_period_register(): void
    {
        $assignment = $this->assignments[1];
        $this->actingAs($this->supervisor)->postJson('/api/v1/operational/my-supervisor-attendance', [
            'assignment_id' => $assignment->id, 'session_date' => '2026-11-28',
            'records' => [['student_id' => $assignment->student_id, 'status' => 'present']],
        ])->assertOk();
        $rotation = $assignment->rotationBlock->rotation;
        $key = 'legacy:'.$rotation->academic_year_id.':2026-11-29:2';
        $register = $this->getJson('/api/v1/attendance-records/period-register?student_group_id='.$assignment->studentSubgroup->student_group_id.'&period_key='.$key)->assertOk();
        $subgroup = collect($register->json('data.subgroups'))->firstWhere('id', $assignment->student_subgroup_id);
        $days = collect($subgroup['weeks'][0]['students'])->firstWhere('student_id', $assignment->student_id)['days'];
        $this->assertSame('2026-11-28', $subgroup['weeks'][0]['start_date']);
        $this->assertSame('present', collect($days)->firstWhere('date', '2026-11-28')['status']);
    }

    public function test_saturday_assessment_uses_the_same_week_number_and_persisted_academic_identity(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 5)->setTime(10, 0));
        $assignment = $this->assignments[2];
        $courseId = $assignment->rotationBlock->rotation->course_id;
        CourseAssessmentComponent::updateOrCreate(['course_id' => $courseId, 'code' => 'clinical'], [
            'name' => 'Clinical', 'weight' => 20, 'max_score' => 20, 'entry_max_score' => 10, 'assessment_frequency' => 'weekly',
        ]);
        $template = ClinicalAssessmentTemplate::create(['course_id' => $courseId, 'name_ar' => 'تقييم', 'total_score' => 10, 'version' => 1, 'is_active' => true]);
        $this->actingAs($this->supervisor)->postJson('/api/v1/operational/my-supervisor-assessments', [
            'assignment_id' => $assignment->id, 'student_id' => $assignment->student_id,
            'evaluation_week' => 2, 'template_id' => $template->id, 'score' => 8,
        ])->assertOk();
        $mark = ClinicalAssessment::firstOrFail();
        $this->assertSame(2, $mark->evaluation_week);
        $this->assertSame('2026-12-06', $mark->week_start->toDateString());
        $this->assertSame('2026-12-12', $mark->week_end->toDateString());
        $this->assertSame($assignment->id, $mark->student_clinical_assignment_id);
    }

    public function test_previously_recorded_saturdays_remain_visible_as_history_without_becoming_planned_duty(): void
    {
        foreach ([1 => '2026-12-05', 2 => '2026-12-12'] as $week => $date) {
            $assignment = $this->assignments[$week];
            $session = ClinicalSession::create(['rotation_block_id' => $assignment->rotation_block_id, 'training_site_id' => $this->site->id, 'session_date' => $date, 'title' => 'Previously recorded training']);
            $record = AttendanceRecord::create(['clinical_session_id' => $session->id, 'student_id' => $assignment->student_id, 'status' => 'absent', 'recorded_by_user_id' => $this->supervisor->id]);
            $before = $record->fresh()->toArray();
            $rotation = $assignment->rotationBlock->rotation;
            $key = 'legacy:'.$rotation->academic_year_id.':2026-11-29:2';
            $register = $this->actingAs($this->supervisor)->getJson('/api/v1/attendance-records/period-register?student_group_id='.$assignment->studentSubgroup->student_group_id.'&period_key='.$key)->assertOk();
            $subgroup = collect($register->json('data.subgroups'))->firstWhere('id', $assignment->student_subgroup_id);
            $rows = collect($subgroup['weeks'][$week - 1]['students'])->firstWhere('student_id', $assignment->student_id)['days'];
            $day = collect($rows)->firstWhere('record_id', $record->id);
            $this->assertNotNull($day, 'Week '.$week.': '.json_encode(collect($rows)->map(fn ($d) => [$d['date'], $d['record_id'], $d['status']])->all()));
            $this->assertSame('absent', $day['status']);
            $this->assertFalse($day['scheduled']);
            $this->assertTrue($day['outside_current_schedule']);
            $this->assertSame($before, $record->fresh()->toArray());
        }
    }
}
