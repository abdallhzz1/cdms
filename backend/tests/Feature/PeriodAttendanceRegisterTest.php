<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AttendanceRecord;
use App\Models\ClinicalFieldAttendanceObservation;
use App\Models\ClinicalFieldForm;
use App\Models\ClinicalPeriod;
use App\Models\ClinicalSession;
use App\Models\ClinicalUniversityAttendanceRecord;
use App\Models\ClinicalUniversityLecture;
use App\Models\ClinicalUniversitySession;
use App\Models\Course;
use App\Models\CourseScheduleRow;
use App\Models\DistributionVersion;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\RotationBlock;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroup;
use App\Models\StudentGroupAssignment;
use App\Models\StudentSubgroup;
use App\Models\TrainingSite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PeriodAttendanceRegisterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private AcademicYear $year;

    private StudentGroup $group;

    private StudentSubgroup $subgroup;

    private Student $student;

    private TrainingSite $site;

    private Person $supervisor;

    private ClinicalPeriod $first;

    private ClinicalPeriod $second;

    protected function setUp(): void
    {
        parent::setUp();
        $permission = Permission::firstOrCreate(['code' => 'attendance.review'], ['module' => 'Attendance', 'action' => 'VIEW', 'description_key' => 'attendance.review']);
        $role = Role::firstOrCreate(['code' => 'RTA'], ['name_key' => 'RTA']);
        $role->permissions()->attach($permission->id, ['scope_type' => 'global']);
        $this->user = User::factory()->create(['assigned_levels' => ['fourth']]);
        $this->user->roles()->attach($role, ['scope_type' => 'global']);
        $this->year = AcademicYear::factory()->create();
        $this->group = StudentGroup::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth']);
        $this->subgroup = StudentSubgroup::factory()->create(['student_group_id' => $this->group->id]);
        $this->student = Student::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth']);
        $this->site = TrainingSite::factory()->create();
        $this->supervisor = Person::factory()->create();
        $this->first = $this->period(1, '2026-09-06', '2026-11-28');
        $this->second = $this->period(2, '2026-11-29', '2027-02-20');
        StudentGroupAssignment::create(['academic_year_id' => $this->year->id, 'student_group_id' => $this->group->id, 'student_subgroup_id' => $this->subgroup->id, 'student_id' => $this->student->id, 'valid_from' => '2026-09-01']);
    }

    private function period(int $number, string $start, string $end): ClinicalPeriod
    {
        $p = ClinicalPeriod::create(['academic_year_id' => $this->year->id, 'code' => 'P'.$number, 'sequence' => $number, 'name_ar' => 'فترة '.$number, 'name_en' => 'Period '.$number, 'start_date' => $start, 'end_date' => $end, 'weeks_count' => 12, 'status' => 'active']);
        foreach (['fourth', 'fifth', 'sixth'] as $level) {
            $p->levelDates()->create(['academic_level' => $level, 'start_date' => $start, 'end_date' => $end, 'weeks_count' => 12]);
        }

        return $p;
    }

    private function assignment(ClinicalPeriod $period, int $from, int $to, string $course): StudentClinicalAssignment
    {
        $rotation = Rotation::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth', 'course_id' => Course::factory()->create(['name_en' => $course])->id, 'clinical_period_id' => $period->id, 'start_date' => $period->start_date, 'end_date' => $period->end_date, 'duration_weeks' => 12]);
        $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => $from, 'to_week' => $to]);
        $version = DistributionVersion::create(['rotation_id' => $rotation->id, 'status' => 'published', 'is_current' => true]);

        return StudentClinicalAssignment::create(['student_id' => $this->student->id, 'student_subgroup_id' => $this->subgroup->id, 'rotation_block_id' => $block->id, 'distribution_version_id' => $version->id, 'training_site_id' => $this->site->id, 'supervisor_id' => $this->supervisor->id]);
    }

    private function register(ClinicalPeriod $period)
    {
        return $this->actingAs($this->user)->getJson('/api/v1/attendance-records/period-register?student_group_id='.$this->group->id.'&period_key=period:'.$period->id);
    }

    public function test_annual_rotation_keeps_the_selected_periods_actual_records_after_range_filtering(): void
    {
        $assignment = $this->assignment($this->first, 1, 24, 'Annual medicine');
        $assignment->rotationBlock->rotation->update(['clinical_period_id' => null, 'duration_weeks' => 24, 'end_date' => '2027-02-20']);
        foreach (['2026-09-07' => 'absent', '2026-11-30' => 'present'] as $date => $status) {
            $session = ClinicalSession::create(['rotation_block_id' => $assignment->rotation_block_id, 'training_site_id' => $this->site->id, 'session_date' => $date, 'title' => 'Annual course']);
            AttendanceRecord::create(['clinical_session_id' => $session->id, 'student_id' => $this->student->id, 'status' => $status]);
        }
        $response = $this->register($this->second)->assertOk()->assertJsonCount(12, 'data.subgroups.0.weeks');
        $days = collect($response->json('data.subgroups.0.weeks'))->flatMap(fn ($week) => $week['students'])->flatMap(fn ($student) => $student['days']);
        $this->assertSame('present', $days->firstWhere('date', '2026-11-30')['status']);
        $this->assertFalse($days->contains('date', '2026-09-07'));
        $this->assertDatabaseCount('attendance_records', 2);
    }

    public function test_courses_share_twelve_week_columns_and_other_periods_do_not_leak(): void
    {
        $a = $this->assignment($this->first, 1, 6, 'Surgery');
        $b = $this->assignment($this->first, 7, 12, 'Medicine');
        $this->assignment($this->second, 1, 12, 'Pediatrics');
        $session = ClinicalSession::create(['rotation_block_id' => $a->rotation_block_id, 'training_site_id' => $this->site->id, 'session_date' => '2026-09-07', 'title' => 'Hospital']);
        AttendanceRecord::create(['clinical_session_id' => $session->id, 'student_id' => $this->student->id, 'status' => 'absent']);
        $this->actingAs($this->user)->getJson('/api/v1/attendance-records/periods?student_group_id='.$this->group->id)->assertOk()->assertJsonCount(2, 'data');
        $response = $this->register($this->first)->assertOk()->assertJsonCount(1, 'data.subgroups')->assertJsonCount(12, 'data.subgroups.0.weeks')
            ->assertJsonPath('data.subgroups.0.weeks.0.courses.0.name_en', 'Surgery')->assertJsonPath('data.subgroups.0.weeks.6.courses.0.name_en', 'Medicine');
        $this->assertStringNotContainsString('Pediatrics', $response->getContent());
        $this->assertSame(1, collect($response->json('data.subgroups.0.weeks'))->flatMap(fn ($w) => $w['students'])->flatMap(fn ($s) => $s['days'])->where('status', 'absent')->count());
        $this->register($this->second)->assertOk()->assertJsonPath('data.subgroups.0.weeks.0.courses.0.name_en', 'Pediatrics');
        $this->assertSame('absent', AttendanceRecord::first()->status);
    }

    public function test_approved_university_lectures_appear_once_even_with_overlapping_courses_and_pending_records_do_not_count(): void
    {
        $this->assignment($this->first, 1, 12, 'Surgery');
        $this->assignment($this->first, 1, 12, 'Medicine');
        $lecture = ClinicalUniversityLecture::create(['student_group_id' => $this->group->id, 'supervisor_person_id' => $this->supervisor->id, 'title' => 'Campus', 'weekday' => 'monday', 'starts_at' => '09:00', 'ends_at' => '10:00', 'starts_on' => '2026-09-07', 'ends_on' => '2026-09-07', 'is_active' => true]);
        $session = ClinicalUniversitySession::create(['clinical_university_lecture_id' => $lecture->id, 'session_date' => '2026-09-07', 'supervisor_person_id' => $this->supervisor->id, 'qr_state' => 'open']);
        ClinicalUniversityAttendanceRecord::create(['clinical_university_session_id' => $session->id, 'student_id' => $this->student->id, 'status' => 'absent']);
        $days = collect($this->register($this->first)->assertOk()->json('data.subgroups.0.weeks.0.students.0.days'))->where('record_type', 'university');
        $this->assertCount(1, $days);
        $this->assertNull($days->first()['status']);
        $this->assertFalse($days->first()['is_approved']);
        $this->assertTrue($days->first()['pending_approval']);
        $session->update(['approved_at' => now(), 'approved_by_user_id' => $this->user->id]);
        $days = collect($this->register($this->first)->assertOk()->json('data.subgroups.0.weeks.0.students.0.days'))->where('record_type', 'university');
        $this->assertCount(1, $days);
        $this->assertSame('absent', $days->first()['status']);
        $this->assertTrue($days->first()['is_approved']);
        $this->assertFalse($days->first()['pending_approval']);
        // Older manual registers have no approval metadata but are finalized in
        // the university screen. Keep their approved status in this projection.
        foreach (['closed', null] as $legacyQrState) {
            $session->update(['approved_at' => null, 'approved_by_user_id' => null, 'qr_state' => $legacyQrState]);
            $days = collect($this->register($this->first)->assertOk()->json('data.subgroups.0.weeks.0.students.0.days'))->where('record_type', 'university');
            $this->assertSame('absent', $days->first()['status']);
            $this->assertTrue($days->first()['is_approved']);
            $this->assertFalse($days->first()['pending_approval']);
        }
        $lecture->update(['is_active' => false]);
        $this->assertCount(1, collect($this->register($this->first)->assertOk()->json('data.subgroups.0.weeks.0.students.0.days'))->where('record_type', 'university'));
    }

    public function test_record_and_period_access_respect_cohort_and_permission(): void
    {
        $this->assignment($this->first, 1, 12, 'Surgery');
        $this->register($this->second)->assertUnprocessable();
        $this->user->update(['assigned_levels' => ['fifth']]);
        $this->register($this->first)->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/attendance-records/periods?student_group_id='.$this->group->id)->assertForbidden();
    }

    public function test_a_university_week_without_a_hospital_supervisor_uses_the_university_register(): void
    {
        $assignment = $this->assignment($this->first, 1, 12, 'Surgery');
        $row = CourseScheduleRow::create(['distribution_version_id' => $assignment->distribution_version_id, 'row_type' => 'vacancy', 'training_site_id' => $this->site->id, 'label' => 'Campus teaching', 'sort_order' => 0]);
        $assignment->update(['course_schedule_row_id' => $row->id, 'supervisor_id' => null]);
        $lecture = ClinicalUniversityLecture::create(['student_group_id' => $this->group->id, 'supervisor_person_id' => $this->supervisor->id, 'title' => 'Campus', 'weekday' => 'monday', 'starts_at' => '09:00', 'ends_at' => '10:00', 'starts_on' => '2026-09-07', 'ends_on' => '2026-09-07', 'is_active' => true]);
        $session = ClinicalUniversitySession::create(['clinical_university_lecture_id' => $lecture->id, 'session_date' => '2026-09-07', 'supervisor_person_id' => $this->supervisor->id, 'approved_at' => now()]);
        ClinicalUniversityAttendanceRecord::create(['clinical_university_session_id' => $session->id, 'student_id' => $this->student->id, 'student_subgroup_id' => $this->subgroup->id, 'status' => 'present']);
        $this->register($this->first)->assertOk()->assertJsonPath('data.subgroups.0.weeks.0.students.0.schedule_issue', null)
            ->assertJsonCount(1, 'data.subgroups.0.weeks.0.students.0.days')->assertJsonPath('data.subgroups.0.weeks.0.students.0.days.0.status', 'present');
    }

    public function test_second_course_with_local_week_one_is_placed_in_period_week_seven_by_actual_dates(): void
    {
        $this->assignment($this->first, 1, 6, 'Surgery');
        $second = $this->assignment($this->first, 1, 6, 'Medicine');
        $second->rotationBlock->rotation->update(['start_date' => '2026-10-18', 'duration_weeks' => 6]);
        $this->register($this->first)->assertOk()->assertJsonCount(12, 'data.subgroups.0.weeks')
            ->assertJsonPath('data.subgroups.0.weeks.0.courses.0.name_en', 'Surgery')
            ->assertJsonPath('data.subgroups.0.weeks.6.courses.0.name_en', 'Medicine');
    }

    public function test_field_observations_show_the_latest_submitted_revision_and_conflicts_without_changing_attendance(): void
    {
        $assignment = $this->assignment($this->first, 1, 12, 'Surgery');
        $session = ClinicalSession::create(['rotation_block_id' => $assignment->rotation_block_id, 'training_site_id' => $this->site->id, 'session_date' => '2026-09-07', 'title' => 'Hospital']);
        $record = AttendanceRecord::create(['clinical_session_id' => $session->id, 'student_id' => $this->student->id, 'status' => 'present']);
        $before = $record->fresh()->getRawOriginal();
        $form = ClinicalFieldForm::create(['public_id' => Str::uuid(), 'reference_number' => 'CFM-QA', 'type' => 'assistant_follow_up', 'status' => 'submitted', 'revision' => 2, 'locale' => 'en', 'creator_user_id' => $this->user->id, 'recipient_user_id' => $this->user->id, 'activity_date' => '2026-09-07', 'training_site_id' => $this->site->id, 'payload' => [], 'submitted_at' => now()]);
        foreach ([1, 2] as $revision) {
            ClinicalFieldAttendanceObservation::create(['clinical_field_form_id' => $form->id, 'source_reference' => $form->reference_number, 'revision' => $revision, 'schedule_group_key' => $assignment->rotationBlock->rotation_id.':'.$this->group->id.':'.$this->subgroup->id, 'student_id' => $this->student->id, 'student_subgroup_id' => $this->subgroup->id, 'rotation_id' => $assignment->rotationBlock->rotation_id, 'training_site_id' => $this->site->id, 'recorded_by_user_id' => $this->user->id, 'visit_date' => '2026-09-07', 'status' => 'absent', 'recorded_at' => now()]);
        }
        $days = collect($this->register($this->first)->assertOk()->json('data.subgroups.0.weeks.0.students.0.days'));
        $clinical = $days->firstWhere('record_id', $record->id);
        $this->assertSame('present', $clinical['status']);
        $this->assertTrue($clinical['field_conflict']);
        $this->assertCount(1, $clinical['field_observations']);
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $form->delete();
        $days = collect($this->register($this->first)->assertOk()->json('data.subgroups.0.weeks.0.students.0.days'));
        $this->assertCount(0, $days->firstWhere('record_id', $record->id)['field_observations']);
        $this->assertDatabaseCount('clinical_field_attendance_observations', 2);
    }

    public function test_university_history_follows_the_student_subgroup_on_each_lecture_date(): void
    {
        $old = $this->assignment($this->first, 1, 6, 'Surgery');
        $newSubgroup = StudentSubgroup::factory()->create(['student_group_id' => $this->group->id]);
        $new = $this->assignment($this->first, 7, 12, 'Medicine');
        $new->update(['student_subgroup_id' => $newSubgroup->id]);
        StudentGroupAssignment::where('student_id', $this->student->id)->update(['valid_until' => '2026-10-17']);
        StudentGroupAssignment::create(['academic_year_id' => $this->year->id, 'student_group_id' => $this->group->id, 'student_subgroup_id' => $newSubgroup->id, 'student_id' => $this->student->id, 'valid_from' => '2026-10-18']);
        $lecture = ClinicalUniversityLecture::create(['student_group_id' => $this->group->id, 'supervisor_person_id' => $this->supervisor->id, 'title' => 'Campus', 'weekday' => 'monday', 'starts_at' => '09:00', 'ends_at' => '10:00', 'starts_on' => '2026-09-07', 'ends_on' => '2026-10-19', 'is_active' => true]);
        foreach (['2026-09-07', '2026-10-19'] as $date) {
            $session = ClinicalUniversitySession::create(['clinical_university_lecture_id' => $lecture->id, 'session_date' => $date, 'supervisor_person_id' => $this->supervisor->id, 'approved_at' => now()]);
            ClinicalUniversityAttendanceRecord::create(['clinical_university_session_id' => $session->id, 'student_id' => $this->student->id, 'status' => 'absent']);
        }
        $groups = collect($this->register($this->first)->assertOk()->json('data.subgroups'));
        foreach ([[$this->subgroup->id, '2026-09-07'], [$newSubgroup->id, '2026-10-19']] as [$id,$date]) {
            $approvedDays = collect($groups->firstWhere('id', $id)['weeks'])->flatMap(fn ($w) => $w['students'])->flatMap(fn ($s) => $s['days'])->where('record_type','university')->where('status','absent');
            $this->assertCount(1,$approvedDays);
            $this->assertSame($date,$approvedDays->first()['date']);
        }
    }
}
