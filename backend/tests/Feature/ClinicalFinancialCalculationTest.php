<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\ClinicalPeriod;
use App\Models\Course;
use App\Models\CourseScheduleCell;
use App\Models\CourseScheduleRow;
use App\Models\DistributionVersion;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\RotationBlock;
use App\Models\StudentGroup;
use App\Models\StudentSubgroup;
use App\Models\TrainingSite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicalFinancialCalculationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_authorized_users_see_deduplicated_published_duty_weeks_and_site_days(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $year = AcademicYear::factory()->create(['is_current' => true, 'start_date' => '2026-08-01', 'end_date' => '2027-07-31']);
        $period = ClinicalPeriod::create(['academic_year_id' => $year->id, 'code' => 'P1', 'name_ar' => 'الفترة الأولى', 'sequence' => 1, 'start_date' => '2026-09-05', 'end_date' => '2026-11-27']);
        $course = Course::factory()->create(['academic_level' => 'fourth']);
        $rotation = Rotation::factory()->create(['academic_year_id' => $year->id, 'clinical_period_id' => $period->id, 'course_id' => $course->id, 'schedule_scope' => 'period', 'academic_level' => 'fourth', 'start_date' => '2026-09-05', 'duration_weeks' => 12]);
        $version = DistributionVersion::create(['rotation_id' => $rotation->id, 'name' => 'Published', 'status' => 'published', 'is_current' => true]);
        $draft = DistributionVersion::create(['rotation_id' => $rotation->id, 'name' => 'Draft', 'status' => 'manual']);
        $siteA = TrainingSite::factory()->create(['name_ar' => 'مركز أ']);
        $siteB = TrainingSite::factory()->create(['name_ar' => 'مركز ب']);
        $person = Person::factory()->create(['full_name_ar' => 'د. سامر']);
        $schedule = ['site_ids' => [$siteA->id, $siteB->id], 'locations' => [
            ['training_site_id' => $siteA->id, 'valid_from' => '2026-09-05', 'valid_until' => '2026-09-11', 'days' => ['sunday', 'monday', 'tuesday']],
            ['training_site_id' => $siteB->id, 'valid_from' => '2026-09-05', 'valid_until' => '2026-09-11', 'days' => ['wednesday', 'thursday']],
        ]];
        $row = CourseScheduleRow::create(['distribution_version_id' => $version->id, 'row_type' => 'doctor', 'person_id' => $person->id, 'training_site_id' => $siteA->id, 'workplace_schedule' => $schedule]);
        $draftRow = CourseScheduleRow::create(['distribution_version_id' => $draft->id, 'row_type' => 'doctor', 'person_id' => $person->id, 'training_site_id' => $siteA->id]);
        $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 1, 'to_week' => 1]);
        $group = StudentGroup::factory()->create(['academic_year_id' => $year->id, 'academic_level' => 'fourth']);
        foreach (['A1', 'A2'] as $name) {
            $subgroup = StudentSubgroup::factory()->create(['student_group_id' => $group->id, 'name' => $name]);
            CourseScheduleCell::create(['distribution_version_id' => $version->id, 'course_schedule_row_id' => $row->id, 'rotation_block_id' => $block->id, 'student_subgroup_id' => $subgroup->id]);
            CourseScheduleCell::create(['distribution_version_id' => $draft->id, 'course_schedule_row_id' => $draftRow->id, 'rotation_block_id' => $block->id, 'student_subgroup_id' => $subgroup->id]);
        }

        $url = "/api/v1/finance/clinical-calculation?academic_year_id={$year->id}&clinical_period_id={$period->id}";
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $role = Role::create(['code' => 'FINANCE_VIEW_TEST', 'name_key' => 'finance', 'name_ar' => 'مالية', 'name_en' => 'Finance']);
        $role->permissions()->attach(Permission::where('code', 'finance.clinical_calculation.view')->firstOrFail()->id, ['scope_type' => 'global']);
        $viewer = User::factory()->create();
        $viewer->roles()->attach($role);
        $this->actingAs($viewer)->getJson('/api/v1/finance/clinical-calculation')->assertOk()
            ->assertJsonPath('data.selection.academic_year_id', $year->id)
            ->assertJsonPath('data.selection.clinical_period_id', $period->id);
        $this->actingAs($viewer)->getJson($url)->assertOk()
            ->assertJsonCount(1, 'data.supervisors')
            ->assertJsonPath('data.supervisors.0.weeks_count', 1)
            ->assertJsonPath('data.supervisors.0.days_count', 5)
            ->assertJsonPath('data.supervisors.0.weeks.0.days.0.date', '2026-09-06')
            ->assertJsonPath('data.supervisors.0.weeks.0.days.2.sites.0.id', $siteA->id)
            ->assertJsonPath('data.supervisors.0.weeks.0.days.3.sites.0.id', $siteB->id);

        $secondPeriod = ClinicalPeriod::create(['academic_year_id' => $year->id, 'code' => 'P2', 'name_ar' => 'الفترة الثانية', 'sequence' => 2, 'start_date' => '2026-12-05', 'end_date' => '2027-02-26']);
        $secondRotation = Rotation::factory()->create(['academic_year_id' => $year->id, 'clinical_period_id' => $secondPeriod->id, 'course_id' => $course->id, 'schedule_scope' => 'period', 'academic_level' => 'fourth', 'start_date' => '2026-12-05', 'duration_weeks' => 12]);
        $secondVersion = DistributionVersion::create(['rotation_id' => $secondRotation->id, 'name' => 'Published 2', 'status' => 'published', 'is_current' => true]);
        foreach (['sunday', 'monday', 'tuesday'] as $day) $person->availabilities()->create(['training_site_id' => $siteA->id, 'day' => $day, 'status' => 'work', 'available_from' => '2026-12-05', 'available_until' => '2026-12-11']);
        foreach (['wednesday', 'thursday'] as $day) $person->availabilities()->create(['training_site_id' => $siteB->id, 'day' => $day, 'status' => 'work', 'available_from' => '2026-12-05', 'available_until' => '2026-12-11']);
        $secondRow = CourseScheduleRow::create(['distribution_version_id' => $secondVersion->id, 'row_type' => 'doctor', 'person_id' => $person->id, 'training_site_id' => $siteA->id]);
        $secondRow->supervisorLinks()->create(['person_id' => $person->id, 'weekdays' => ['sunday', 'monday', 'tuesday']]);
        $secondBlock = RotationBlock::factory()->create(['rotation_id' => $secondRotation->id, 'from_week' => 1, 'to_week' => 1]);
        CourseScheduleCell::create(['distribution_version_id' => $secondVersion->id, 'course_schedule_row_id' => $secondRow->id, 'rotation_block_id' => $secondBlock->id, 'student_subgroup_id' => $subgroup->id]);

        $this->actingAs($viewer)->getJson("/api/v1/finance/clinical-calculation?academic_year_id={$year->id}&clinical_period_id=all")
            ->assertOk()->assertJsonCount(2, 'data.periods')->assertJsonCount(1, 'data.supervisors')
            ->assertJsonPath('data.selection.clinical_period_id', 'all')
            ->assertJsonPath('data.supervisors.0.weeks_count', 2)
            ->assertJsonPath('data.supervisors.0.days_count', 10)
            ->assertJsonPath('data.supervisors.0.weeks.0.periods.0.id', $period->id)
            ->assertJsonPath('data.supervisors.0.weeks.1.periods.0.id', $secondPeriod->id)
            ->assertJsonPath('data.supervisors.0.weeks.1.days.3.sites.0.id', $siteB->id);
        $this->actingAs($viewer)->getJson("/api/v1/finance/clinical-calculation?academic_year_id={$year->id}&clinical_period_id={$secondPeriod->id}")
            ->assertOk()->assertJsonPath('data.supervisors.0.weeks_count', 1)
            ->assertJsonPath('data.supervisors.0.days_count', 5)
            ->assertJsonPath('data.supervisors.0.weeks.0.sites.1.id', $siteB->id);

        $export = "/api/v1/finance/clinical-calculation/export?academic_year_id={$year->id}&clinical_period_id=all";
        $this->actingAs(User::factory()->create())->get($export.'&format=pdf')->assertForbidden();
        $pdf = $this->actingAs($viewer)->get($export.'&format=pdf&supervisor_id='.$person->id)->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $xlsx = $this->actingAs($viewer)->get($export.'&format=xlsx')->assertOk();
        $file = tmpfile();
        fwrite($file, $xlsx->streamedContent());
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load(stream_get_meta_data($file)['uri']);
        $this->assertCount(2, $book->getAllSheets());
        $summary = $book->getSheet(0);
        $this->assertEquals(2, $summary->getCell('B11')->getValue());
        $this->assertEquals(10, $summary->getCell('C11')->getValue());
        $this->assertStringContainsString('مركز أ', $summary->getCell('E11')->getValue());
        $this->assertStringContainsString('مركز ب', $summary->getCell('E11')->getValue());
        $this->assertSame(20, $book->getSheet(1)->getHighestRow());
        $book->disconnectWorksheets();
        fclose($file);
    }
}
