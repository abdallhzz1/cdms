<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\DistributionVersion;
use App\Models\GroupRegistrationCycle;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\RotationBlock;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroup;
use App\Models\StudentGroupAssignment;
use App\Models\StudentGroupRoster;
use App\Models\StudentSubgroup;
use App\Models\TrainingSite;
use App\Models\User;
use App\Exports\ClinicalTrainingSitesExport;
use App\Services\Reports\ReportCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportCenterWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $reporter;
    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        $role = Role::create(['code' => 'REPORTER_TEST', 'name_key' => 'reporter', 'name_ar' => 'تقارير', 'name_en' => 'Reporter']);
        $permissionIds = Permission::whereIn('code', ['reports.view', 'reports.export'])->pluck('id');
        $role->permissions()->sync($permissionIds->mapWithKeys(fn (int $id) => [$id => ['scope_type' => 'global']])->all());
        $this->reporter = User::factory()->create();
        $this->reporter->roles()->attach($role);
        $this->year = AcademicYear::factory()->create(['is_current' => true]);

        Student::factory()->create([
            'university_number' => '22210466',
            'full_name_ar' => 'طالب تجريبي',
            'academic_year_id' => $this->year->id,
            'academic_level' => 'fourth',
            'academic_registration_status' => 'registered',
        ]);
    }

    public function test_report_center_exposes_metrics_catalog_and_preview(): void
    {
        $this->actingAs($this->reporter)->getJson("/api/v1/report-center/summary?academic_year_id={$this->year->id}&academic_level=fourth")
            ->assertOk()
            ->assertJsonPath('data.metrics.students', 1)
            ->assertJsonPath('data.metrics.academically_registered', 1)
            ->assertJsonFragment(['key' => 'data_gaps']);

        $this->actingAs($this->reporter)->getJson("/api/v1/report-center/student_directory/preview?academic_year_id={$this->year->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.rows.0.0', '22210466')
            ->assertJsonPath('data.rows.0.1', 'طالب تجريبي');
    }

    public function test_directory_and_roster_group_filters_match_current_membership(): void
    {
        $cycle = GroupRegistrationCycle::create([
            'academic_year_id' => $this->year->id,
            'academic_level' => 'fourth',
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'closed',
            'default_capacity' => 20,
            'main_group_codes' => ['A', 'B'],
        ]);
        $groupA = StudentGroup::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth', 'name' => 'A']);
        $groupB = StudentGroup::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth', 'name' => 'B']);
        $a1 = StudentSubgroup::factory()->create(['student_group_id' => $groupA->id, 'name' => 'A1']);
        $a2 = StudentSubgroup::factory()->create(['student_group_id' => $groupA->id, 'name' => 'A2']);
        $b1 = StudentSubgroup::factory()->create(['student_group_id' => $groupB->id, 'name' => 'B1']);
        $students = Student::query()->where('academic_year_id', $this->year->id)->get();
        $students->push(Student::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth']));
        $students->push(Student::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth']));
        foreach ([[$students[0], $groupA, $a1], [$students[1], $groupA, $a2], [$students[2], $groupB, $b1]] as [$student, $group, $subgroup]) {
            StudentGroupRoster::create(['group_registration_cycle_id' => $cycle->id, 'student_id' => $student->id, 'student_group_id' => $group->id]);
            StudentGroupAssignment::factory()->create(['student_id' => $student->id, 'academic_year_id' => $this->year->id, 'student_group_id' => $group->id, 'student_subgroup_id' => $subgroup->id, 'valid_until' => null]);
        }

        $summary = $this->actingAs($this->reporter)->getJson("/api/v1/report-center/summary?academic_year_id={$this->year->id}")->assertOk();
        $summary->assertJsonFragment(['id' => $a1->id, 'name' => 'A1']);
        $summary->assertJsonFragment(['id' => $groupA->id, 'name' => 'A']);

        $directory = $this->getJson("/api/v1/report-center/student_directory/preview?academic_year_id={$this->year->id}&student_group_id={$groupA->id}")->assertOk();
        $directory->assertJsonPath('data.total', 2);

        $roster = $this->getJson("/api/v1/report-center/group_rosters/preview?academic_year_id={$this->year->id}&student_group_id={$groupA->id}&student_subgroup_id={$a1->id}")->assertOk();
        $roster->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.rows.0.2', 'A')
            ->assertJsonPath('data.rows.0.3', 'A1')
            ->assertJsonPath('data.rows.0.4', $students[0]->university_number);
        $this->getJson("/api/v1/report-center/group_rosters/preview?academic_year_id={$this->year->id}&student_group_id={$groupA->id}&student_subgroup_id={$b1->id}")
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->get("/api/v1/report-center/group_rosters/export?format=xlsx&academic_year_id={$this->year->id}&student_group_id={$groupA->id}&student_subgroup_id={$a1->id}")
            ->assertOk();
    }

    public function test_report_center_exports_branded_excel_and_pdf(): void
    {
        $xlsx = $this->actingAs($this->reporter)->get("/api/v1/report-center/student_directory/export?format=xlsx&academic_year_id={$this->year->id}");
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $xlsx->headers->get('content-type'));
        $this->assertGreaterThan(5000, strlen($xlsx->streamedContent()));

        $pdf = $this->actingAs($this->reporter)->get("/api/v1/report-center/student_directory/export?format=pdf&academic_year_id={$this->year->id}");
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_every_report_can_be_previewed_safely(): void
    {
        $keys = [
            'student_directory', 'group_rosters', 'clinical_schedule', 'clinical_distribution_matrix', 'supervisors_hospitals',
            'clinical_training_sites_sep_nov_2026', 'grades', 'attendance', 'clinical_assessments',
            'course_reports', 'quality_plans', 'data_gaps',
        ];

        foreach ($keys as $key) {
            $this->actingAs($this->reporter)->getJson("/api/v1/report-center/{$key}/preview")
                ->assertOk()
                ->assertJsonStructure(['data' => ['columns', 'rows', 'total', 'definition']]);
        }
    }

    public function test_monthly_training_site_report_counts_each_student_once_per_site_and_month(): void
    {
        $siteA = TrainingSite::factory()->create(['name_ar' => 'مستشفى أ']);
        $siteB = TrainingSite::factory()->create(['name_ar' => 'مركز ب']);
        $students = Student::factory()->count(3)->create([
            'academic_year_id' => $this->year->id,
            'academic_level' => 'fourth',
        ]);
        $students[0]->update(['university_number' => '22990001', 'full_name_ar' => 'طالب التقرير']);
        $rotation = Rotation::factory()->create([
            'academic_year_id' => $this->year->id,
            'academic_level' => 'fourth',
            'start_date' => '2026-09-01',
            'end_date' => '2026-11-30',
            'duration_weeks' => 13,
            'status' => 'active',
        ]);
        $version = DistributionVersion::create([
            'rotation_id' => $rotation->id,
            'version_number' => 1,
            'status' => 'published',
            'is_current' => true,
        ]);
        $blocks = collect([
            RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 1, 'to_week' => 5]),
            RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 2, 'to_week' => 3]),
            RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 5, 'to_week' => 9]),
            RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'from_week' => 10, 'to_week' => 13]),
        ]);

        foreach ([[0, 0, $siteA], [0, 1, $siteA], [1, 2, $siteA], [2, 3, $siteB]] as [$studentIndex, $blockIndex, $site]) {
            StudentClinicalAssignment::create([
                'distribution_version_id' => $version->id,
                'student_id' => $students[$studentIndex]->id,
                'rotation_block_id' => $blocks[$blockIndex]->id,
                'training_site_id' => $site->id,
            ]);
        }

        foreach ([['fifth', '2026-09-01'], ['sixth', '2026-10-01']] as [$academicLevel, $startDate]) {
            $levelRotation = Rotation::factory()->create([
                'academic_year_id' => $this->year->id,
                'academic_level' => $academicLevel,
                'start_date' => $startDate,
                'end_date' => Carbon::parse($startDate)->addWeeks(4)->subDay()->toDateString(),
                'duration_weeks' => 4,
                'status' => 'active',
            ]);
            $levelVersion = DistributionVersion::create([
                'rotation_id' => $levelRotation->id,
                'version_number' => 1,
                'status' => 'published',
                'is_current' => true,
            ]);
            $levelBlock = RotationBlock::factory()->create(['rotation_id' => $levelRotation->id, 'from_week' => 1, 'to_week' => 4]);
            $levelStudent = Student::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => $academicLevel]);
            StudentClinicalAssignment::create([
                'distribution_version_id' => $levelVersion->id,
                'student_id' => $levelStudent->id,
                'rotation_block_id' => $levelBlock->id,
                'training_site_id' => $siteA->id,
            ]);
        }

        $response = $this->actingAs($this->reporter)
            ->getJson('/api/v1/report-center/clinical_training_sites_sep_nov_2026/preview');

        $response->assertOk()
            ->assertJsonPath('data.columns', [
                'اسم المستشفى أو المركز الصحي',
                'سبتمبر 2026 — الإجمالي', 'سبتمبر 2026 — رابعة', 'سبتمبر 2026 — خامسة', 'سبتمبر 2026 — سادسة',
                'أكتوبر 2026 — الإجمالي', 'أكتوبر 2026 — رابعة', 'أكتوبر 2026 — خامسة', 'أكتوبر 2026 — سادسة',
                'نوفمبر 2026 — الإجمالي', 'نوفمبر 2026 — رابعة', 'نوفمبر 2026 — خامسة', 'نوفمبر 2026 — سادسة',
                'إجمالي الأشهر',
            ]);

        $rows = collect($response->json('data.rows'))->keyBy(0);
        $this->assertSame(['مستشفى أ', 3, 2, 1, 0, 3, 2, 0, 1, 1, 1, 0, 0, 7], $rows->get('مستشفى أ'));
        $this->assertSame(['مركز ب', 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 0, 0, 1], $rows->get('مركز ب'));

        $detailed = app(ReportCenterService::class)->exportReport('clinical_training_sites_sep_nov_2026', []);
        $this->assertSame([
            'الشهر', 'المستشفى أو المركز الصحي', 'الرقم الجامعي', 'اسم الطالب', 'السنة السريرية',
            'العام الأكاديمي', 'الفترة السريرية', 'المساق', 'المجموعة الفرعية', 'بداية التدريب', 'نهاية التدريب',
        ], $detailed['columns']);
        $this->assertCount(8, $detailed['rows']);
        $this->assertCount(8, collect($detailed['rows'])->map(fn (array $row) => $row[0].'|'.$row[1].'|'.$row[2])->unique());
        $studentRows = collect($detailed['rows'])->where(2, '22990001')->values();
        $this->assertCount(2, $studentRows);
        $this->assertSame(['سبتمبر 2026', 'أكتوبر 2026'], $studentRows->pluck(0)->all());
        $this->assertTrue($studentRows->every(fn (array $row) => $row[1] === 'مستشفى أ' && $row[3] === 'طالب التقرير'));
        $sheets = (new ClinicalTrainingSitesExport($detailed['rows'], 'جميع البيانات'))->sheets();
        $this->assertCount(4, $sheets);
        $this->assertSame(['الشهر', 'المركز التدريبي', 'الإجمالي', 'السنة الرابعة', 'السنة الخامسة', 'السنة السادسة'], $sheets[0]->headings());
        $this->assertSame(['المركز التدريبي', 'الرقم الجامعي', 'اسم الطالب', 'السنة السريرية', 'المساق', 'المجموعة', 'فترة التدريب'], $sheets[1]->headings());

        $pdf = $this->actingAs($this->reporter)
            ->get('/api/v1/report-center/clinical_training_sites_sep_nov_2026/export?format=pdf');
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $export = $this->actingAs($this->reporter)
            ->get('/api/v1/report-center/clinical_training_sites_sep_nov_2026/export?format=xlsx');
        $export->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $export->headers->get('content-type'));

        $details = $this->actingAs($this->reporter)->getJson(
            "/api/v1/report-center/clinical-training-sites-2026/details?training_site_id={$siteA->id}&month=2026-09"
        );
        $details->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.site.name_ar', 'مستشفى أ')
            ->assertJsonCount(3, 'data.students');
        $this->assertCount(3, collect($details->json('data.students'))->pluck('student_id')->unique());

        $this->actingAs($this->reporter)->getJson(
            "/api/v1/report-center/clinical-training-sites-2026/details?training_site_id={$siteA->id}&month=2026-09&academic_level=fifth"
        )->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.academic_level', 'fifth')
            ->assertJsonPath('data.academic_level_label', 'السنة الخامسة');

        $this->actingAs($this->reporter)->getJson(
            "/api/v1/report-center/clinical-training-sites-2026/details?training_site_id={$siteB->id}&month=2026-10"
        )->assertOk()
            ->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.site.name_ar', 'مركز ب')
            ->assertJsonCount(0, 'data.students');

        $this->actingAs($this->reporter)
            ->getJson('/api/v1/report-center/clinical_training_sites_sep_nov_2026/preview?month_from=2026-11&month_to=2026-11')
            ->assertOk()
            ->assertJsonPath('data.columns', ['اسم المستشفى أو المركز الصحي', 'نوفمبر 2026 — الإجمالي', 'نوفمبر 2026 — رابعة', 'نوفمبر 2026 — خامسة', 'نوفمبر 2026 — سادسة', 'إجمالي الأشهر'])
            ->assertJsonPath('data.audit_columns', [
                ['month' => '2026-11', 'academic_level' => null],
                ['month' => '2026-11', 'academic_level' => 'fourth'],
                ['month' => '2026-11', 'academic_level' => 'fifth'],
                ['month' => '2026-11', 'academic_level' => 'sixth'],
            ]);
    }

    public function test_export_requires_export_permission(): void
    {
        $viewOnlyRole = Role::create(['code' => 'REPORT_VIEW_ONLY', 'name_key' => 'view', 'name_ar' => 'عرض', 'name_en' => 'View']);
        $permission = Permission::where('code', 'reports.view')->firstOrFail();
        $viewOnlyRole->permissions()->attach($permission->id, ['scope_type' => 'global']);
        $viewer = User::factory()->create();
        $viewer->roles()->attach($viewOnlyRole);

        $this->actingAs($viewer)->getJson('/api/v1/report-center/student_directory/preview')->assertOk();
        $this->actingAs($viewer)->get('/api/v1/report-center/student_directory/export?format=pdf')->assertForbidden();
    }

    public function test_distribution_matrix_matches_schedule_cells_and_exports_twelve_weeks(): void
    {
        $course = \App\Models\Course::factory()->create(['academic_level' => 'fourth']);
        $rotation = Rotation::factory()->create(['academic_year_id' => $this->year->id, 'course_id' => $course->id, 'academic_level' => 'fourth', 'start_date' => '2026-09-01', 'duration_weeks' => 12]);
        $published = DistributionVersion::create(['rotation_id' => $rotation->id, 'name' => 'Published', 'status' => 'published', 'is_current' => true]);
        $version = DistributionVersion::create(['rotation_id' => $rotation->id, 'name' => 'Working', 'status' => 'manual']);
        $site = TrainingSite::factory()->create(['name_ar' => 'المستشفى الأهلي', 'name_en' => 'Al-Ahli Hospital']);
        $person = \App\Models\Person::factory()->create(['full_name_ar' => 'د. أحمد محمد', 'full_name_en' => 'Dr Ahmad Mohammad']);
        $shared = \App\Models\Person::factory()->create(['full_name_ar' => 'د. سامر علي', 'full_name_en' => 'Dr Samer Ali']);
        $row = \App\Models\CourseScheduleRow::create(['distribution_version_id' => $version->id, 'row_type' => 'doctor', 'person_id' => $person->id, 'training_site_id' => $site->id]);
        $row->supervisorLinks()->create(['person_id' => $person->id, 'weekdays' => ['monday']]);
        $row->supervisorLinks()->create(['person_id' => $shared->id, 'weekdays' => ['tuesday']]);
        \App\Models\CourseScheduleRow::create(['distribution_version_id' => $version->id, 'row_type' => 'vacancy', 'label' => 'شاغر', 'training_site_id' => $site->id, 'sort_order' => 2]);
        $group = \App\Models\StudentGroup::factory()->create(['academic_year_id' => $this->year->id, 'academic_level' => 'fourth', 'name' => 'Q']);
        $subgroups = collect(['Q1', 'Q2'])->map(fn ($name) => \App\Models\StudentSubgroup::factory()->create(['student_group_id' => $group->id, 'name' => $name]));
        foreach (range(1, 12) as $week) {
            $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'block_code' => 'W'.$week, 'from_week' => $week, 'to_week' => $week]);
            foreach ($subgroups as $subgroup) \App\Models\CourseScheduleCell::create(['distribution_version_id' => $version->id, 'course_schedule_row_id' => $row->id, 'rotation_block_id' => $block->id, 'student_subgroup_id' => $subgroup->id]);
            if ($week === 3) \App\Models\CourseScheduleBlockActivity::create(['distribution_version_id' => $version->id, 'rotation_block_id' => $block->id, 'activity_type' => 'lectures', 'activity_label' => 'محاضرات', 'activity_scope' => 'all']);
        }
        $version->breaks()->create(['label' => 'إجازة', 'start_date' => '2026-09-08', 'end_date' => '2026-09-14']);
        $params = 'academic_year_id='.$this->year->id.'&course_id='.$course->id;
        $preview = $this->actingAs($this->reporter)->getJson('/api/v1/report-center/clinical_distribution_matrix/preview?'.$params)
            ->assertOk()->assertJsonCount(1, 'data.matrices')->assertJsonCount(12, 'data.matrices.0.weeks')->assertJsonCount(2, 'data.matrices.0.rows')
            ->assertJsonPath('data.matrices.0.version_id', $version->id)->assertJsonPath('data.matrices.0.rows.0.3', 'Q1 + Q2')
            ->assertJsonPath('data.matrices.0.rows.0.5', 'محاضرات')->assertJsonPath('data.matrices.0.weeks.1.start', '2026-09-15');
        $this->assertCount(15, $preview->json('data.matrices.0.rows.0'));
        $this->getJson('/api/v1/report-center/clinical_distribution_matrix/preview?'.$params.'&schedule_version=published')->assertOk()->assertJsonPath('data.matrices.0.version_id', $published->id);
        $this->getJson('/api/v1/report-center/clinical_distribution_matrix/preview?'.$params.'&search=nomatch')->assertOk()->assertJsonCount(0, 'data.matrices');
        $xlsx = $this->get('/api/v1/report-center/clinical_distribution_matrix/export?'.$params.'&format=xlsx')->assertOk();
        $temp = tmpfile(); fwrite($temp, $xlsx->streamedContent());
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load(stream_get_meta_data($temp)['uri']);
        $sheet = $book->getActiveSheet();
        $this->assertSame('Q1 + Q2', $sheet->getCell('D12')->getValue());
        $this->assertSame('Q1 + Q2', $sheet->getCell('O12')->getValue());
        $this->assertCount(1, $sheet->getDrawingCollection());
        $this->assertSame('O', $sheet->getHighestColumn());
        $this->assertSame(1, $sheet->getPageSetup()->getFitToWidth());
        $book->disconnectWorksheets(); fclose($temp);
        foreach (['ar', 'en'] as $locale) {
            $pdf = $this->withHeader('Accept-Language', $locale)->get('/api/v1/report-center/clinical_distribution_matrix/export?'.$params.'&format=pdf')->assertOk();
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }
        // Longer existing schedules must not lose weeks when split into 12-column tables.
        $rotation->update(['duration_weeks' => 13]);
        $block = RotationBlock::factory()->create(['rotation_id' => $rotation->id, 'block_code' => 'W13', 'from_week' => 13, 'to_week' => 13]);
        \App\Models\CourseScheduleCell::create(['distribution_version_id' => $version->id, 'course_schedule_row_id' => $row->id, 'rotation_block_id' => $block->id, 'student_subgroup_id' => $subgroups[0]->id]);
        $this->getJson('/api/v1/report-center/clinical_distribution_matrix/preview?'.$params)->assertOk()
            ->assertJsonCount(2, 'data.matrices')->assertJsonPath('data.matrices.1.weeks.0.number', 13)
            ->assertJsonPath('data.matrices.1.rows.0.3', 'Q1')->assertJsonPath('data.matrices.1.rows.0.4', '—');
    }
}
