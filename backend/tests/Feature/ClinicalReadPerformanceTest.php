<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\ClinicalAssessmentTemplate;
use App\Models\ClinicalPeriod;
use App\Models\ClinicalSession;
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
use App\Models\StudentGroupAssignment;
use App\Models\StudentSubgroup;
use App\Models\TrainingSite;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicalReadPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_reads_do_not_repeat_template_queries_for_each_student_and_week(): void
    {
        $user = User::factory()->create(['assigned_levels' => ['fourth']]);
        $role = Role::firstOrCreate(['code' => 'RTA'], ['name_key' => 'RTA']);
        foreach (['assessment.review', 'attendance.review'] as $code) {
            $p = Permission::firstOrCreate(['code' => $code], ['module' => 'Clinical', 'action' => 'VIEW', 'description_key' => $code]);
            $role->permissions()->syncWithoutDetaching([$p->id => ['scope_type' => 'global']]);
        }
        $user->roles()->attach($role, ['scope_type' => 'global']);
        $year = AcademicYear::factory()->create();
        $course = Course::factory()->create(['academic_level' => 'fourth']);
        $course->assessmentComponents()->where('code', 'clinical')->update(['assessment_frequency' => 'weekly']);
        $template = ClinicalAssessmentTemplate::create(['course_id' => $course->id, 'batch_year' => 2023, 'name_ar' => 'نموذج', 'total_score' => 10, 'version' => 1, 'is_active' => true]);
        $period = ClinicalPeriod::create(['academic_year_id' => $year->id, 'code' => 'P1', 'sequence' => 1, 'name_ar' => 'فترة 1', 'name_en' => 'Period 1', 'start_date' => '2026-09-06', 'end_date' => '2026-11-28', 'weeks_count' => 12, 'status' => 'active']);
        $rotation = Rotation::factory()->create(['academic_year_id' => $year->id, 'course_id' => $course->id, 'academic_level' => 'fourth', 'clinical_period_id' => $period->id, 'start_date' => '2026-09-06', 'end_date' => '2026-11-28', 'duration_weeks' => 12]);
        $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 1, 'to_week' => 12]);
        $version = DistributionVersion::create(['rotation_id' => $rotation->id, 'status' => 'published', 'is_current' => true]);
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id, 'academic_level' => 'fourth']);
        $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id]);
        $site = TrainingSite::factory()->create();
        $supervisor = Person::factory()->create();
        foreach (['sunday', 'monday', 'tuesday', 'wednesday', 'thursday'] as $day) {
            $supervisor->availabilities()->create(['training_site_id' => $site->id, 'day' => $day, 'status' => 'work']);
        }
        $students = Student::factory()->count(40)->create(['academic_year_id' => $year->id, 'academic_level' => 'fourth', 'batch_year' => 2023]);
        foreach ($students as $student) {
            StudentClinicalAssignment::create(['student_id' => $student->id, 'student_subgroup_id' => $subgroup->id, 'distribution_version_id' => $version->id, 'rotation_block_id' => $block->id, 'training_site_id' => $site->id, 'supervisor_id' => $supervisor->id]);
            StudentGroupAssignment::create(['student_id' => $student->id, 'academic_year_id' => $year->id, 'student_group_id' => $group->id, 'student_subgroup_id' => $subgroup->id]);
        }
        for ($day = 0; $day < 84; $day++) {
            $date = Carbon::parse('2026-09-06')->addDays($day);
            if (in_array(strtolower($date->format('l')), ['friday', 'saturday'])) {
                continue;
            }
            $session = ClinicalSession::create(['rotation_block_id' => $block->id, 'training_site_id' => $site->id, 'session_date' => $date->toDateString(), 'title' => 'Synthetic hospital day']);
            DB::table('attendance_records')->insert($students->map(fn ($s) => ['student_id' => $s->id, 'clinical_session_id' => $session->id, 'status' => $day % 3 === 0 ? 'absent' : 'present', 'created_at' => now(), 'updated_at' => now()])->all());
        }
        $metrics = [];
        DB::enableQueryLog();
        $start = hrtime(true);
        $review = $this->actingAs($user)->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$subgroup->id)->assertOk();
        $queries = DB::getQueryLog();
        $templateQueries = collect($queries)->filter(fn ($q) => str_contains($q['query'], 'clinical_assessment_templates'))->count();
        $metrics['assessments'] = ['ms' => round((hrtime(true) - $start) / 1e6), 'queries' => count($queries), 'template_queries' => $templateQueries, 'bytes' => strlen($review->getContent())];
        DB::flushQueryLog();
        $start = hrtime(true);
        $attendance = $this->getJson('/api/v1/attendance-records/period-register?student_group_id='.$group->id.'&period_key=period:'.$period->id)->assertOk();
        $metrics['attendance'] = ['ms' => round((hrtime(true) - $start) / 1e6), 'queries' => count(DB::getQueryLog()), 'bytes' => strlen($attendance->getContent())];
        DB::disableQueryLog();
        if (getenv('PERF_REPORT')) {
            fwrite(STDERR, json_encode($metrics).PHP_EOL);
        }
        $this->assertCount(12, $review->json('data.rotations.0.weeks'));
        $this->assertSame($template->id, $review->json('data.rotations.0.weeks.0.students.0.assessment_assignments.0.template_id'));
        $this->assertCount(40, $attendance->json('data.subgroups.0.students'));
        $days = collect($attendance->json('data.subgroups.0.weeks'))->flatMap(fn ($w) => $w['students'])->flatMap(fn ($s) => $s['days']);
        $this->assertCount(2400, $days);
        $this->assertCount(800, $days->where('status', 'absent'));
        $this->assertCount(1600, $days->where('status', 'present'));
        $this->assertLessThanOrEqual(4, $templateQueries, 'Template lookup must be independent of the 480 student/week cells.');
        // Request-local reuse must never serve an old template on the next request.
        $replacement = ClinicalAssessmentTemplate::create(['course_id' => $course->id, 'batch_year' => 2023, 'name_ar' => 'نسخة جديدة', 'total_score' => 15, 'version' => 2, 'is_active' => true]);
        $this->getJson('/api/v1/clinical-assessments/review-subgroup?subgroup_id='.$subgroup->id)->assertOk()
            ->assertJsonPath('data.rotations.0.weeks.0.students.0.assessment_assignments.0.template_id', $replacement->id);
    }
}
