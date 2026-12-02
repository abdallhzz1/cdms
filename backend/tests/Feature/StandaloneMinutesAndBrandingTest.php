<?php

namespace Tests\Feature;

use App\Exports\GenericArrayExport;
use App\Models\ClinicalFieldForm;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TrainingSite;
use App\Models\User;
use App\Support\ReportBranding;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class StandaloneMinutesAndBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_standalone_minutes_are_saved_without_scheduling_and_exported_in_both_languages(): void
    {
        $this->withHeader('Origin', 'http://localhost');
        $permission = Permission::firstOrCreate(['code' => 'meetings.manage'], ['module' => 'Meetings', 'action' => 'MANAGE', 'description_key' => 'meetings.manage']);
        $role = Role::factory()->create();
        $role->permissions()->attach($permission, ['scope_type' => 'global']);
        $user = User::factory()->create();
        $user->roles()->attach($role);
        $created = $this->actingAs($user)->postJson('/api/v1/meetings/minutes', [
            'meeting_type' => 'محضر جلسة خارجية', 'meeting_date' => '2026-11-20',
            'discussion_summary' => "مراجعة خطة التدريب السريري\nMixed Arabic and English M1460", 'status' => 'approved',
        ])->assertCreated()->assertJsonPath('data.is_standalone', true)->assertJsonPath('data.status', 'held');
        $id = $created->json('data.id');
        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'meeting.minutes.recorded', 'entity_id' => $id]);
        $this->putJson('/api/v1/meetings/'.$id, ['status' => 'scheduled', 'location' => 'Test location'])->assertOk()->assertJsonPath('data.status', 'held');
        $this->postJson('/api/v1/meetings/'.$id.'/status', ['status' => 'scheduled'])->assertUnprocessable();
        foreach (['ar', 'en'] as $locale) {
            $response = $this->get('/api/v1/meetings/'.$id.'/export?locale='.$locale)->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
            $this->assertGreaterThan(10000, strlen($response->getContent()));
            if (getenv('REPORT_QA_DIR')) {
                file_put_contents(getenv('REPORT_QA_DIR').'/minutes-'.$locale.'.pdf', $response->getContent());
            }
        }
        $this->actingAs(User::factory()->create())->postJson('/api/v1/meetings/minutes', ['meeting_type' => 'Unauthorized'])->assertForbidden();
        $this->get('/api/v1/meetings/'.$id.'/export')->assertForbidden();
    }

    public function test_letterhead_is_added_once_and_preserves_spreadsheet_values_and_print_settings(): void
    {
        $bytes = Excel::raw(new GenericArrayExport([['001234', 'طالبة اختبار', 9.5]], ['ID', 'Name', 'Mark']), \Maatwebsite\Excel\Excel::XLSX);
        $temp = tmpfile();
        fwrite($temp, $bytes);
        $book = IOFactory::load(stream_get_meta_data($temp)['uri']);
        $sheet = $book->getActiveSheet();
        $this->assertSame('ID', $sheet->getCell('A7')->getValue());
        $this->assertSame('001234', $sheet->getCell('A8')->getValue());
        $this->assertSame('طالبة اختبار', $sheet->getCell('B8')->getValue());
        $this->assertEquals(9.5, $sheet->getCell('C8')->getValue());
        $this->assertCount(1, $sheet->getDrawingCollection());
        $this->assertSame('Clinical department letterhead', $sheet->getDrawingCollection()[0]->getName());
        $this->assertSame('000000', $sheet->getStyle('A7')->getFont()->getColor()->getRGB());
        $this->assertSame([1, 7], $sheet->getPageSetup()->getRowsToRepeatAtTop());
        if (getenv('REPORT_QA_DIR')) {
            file_put_contents(getenv('REPORT_QA_DIR').'/report.xlsx', $bytes);
        }
        $book->disconnectWorksheets();
        fclose($temp);
    }

    public function test_csv_header_uses_the_supplied_identity_and_keeps_the_data_header_separate(): void
    {
        $stream = fopen('php://temp', 'w+');
        ReportBranding::csvHeader($stream);
        fputcsv($stream, ['Student number', 'Name']);
        rewind($stream);
        $this->assertSame(['جامعة الخليل', 'كلية الطب البشري', 'الدائرة الطبية السريرية'], fgetcsv($stream));
        $this->assertSame(['Hebron University', 'College of Medicine', 'Clinical Science Department'], fgetcsv($stream));
        fgetcsv($stream);
        $this->assertSame(['Student number', 'Name'], fgetcsv($stream));
        fclose($stream);
    }

    public function test_field_forms_and_long_reports_render_with_one_shared_repeating_letterhead(): void
    {
        foreach (['ar', 'en'] as $locale) {
            foreach (['assistant_follow_up', 'department_periodic_report', 'director_supervisory_visit'] as $type) {
                $form = new ClinicalFieldForm(['type' => $type, 'reference_number' => 'CFM-TEST', 'status' => 'submitted', 'activity_date' => '2026-12-02', 'payload' => [
                    'context' => ['rotation_name' => 'M1460 — الطب الباطني', 'clinical_supervisor' => 'د. مشرف تجريبي', 'student_group' => 'Q1', 'schedule_groups' => [['subgroup' => 'Q1', 'course' => 'الطب الباطني', 'supervisors' => ['د. مشرف تجريبي'], 'student_count' => 6]]],
                    'responses' => ['student_attendance' => ['rating' => 'partial', 'comment' => 'ملاحظة باللغة العربية داخل نموذج English']],
                ]]);
                $form->setRelation('creator', new User(['name' => 'مساعد تجريبي']))->setRelation('recipient', new User(['name' => 'مدير تجريبي']))
                    ->setRelation('trainingSite', new TrainingSite(['name_ar' => 'مركز تدريبي تجريبي', 'name_en' => 'Test training center']))->setRelation('department', null);
                $html = view('reports.clinical_field_form', compact('form', 'locale'))->render();
                $this->assertSame(1, substr_count($html, 'class="cdms-letterhead"'));
                $bytes = Pdf::loadHTML($html)->setPaper('a4')->output();
                $this->assertStringStartsWith('%PDF', $bytes);
                if (getenv('REPORT_QA_DIR')) {
                    file_put_contents(getenv('REPORT_QA_DIR').'/'.$type.'-'.$locale.'.pdf', $bytes);
                }
            }
        }
        $rows = array_fill(0, 90, ['00123', 'طالبة تجريبية', 'M1460', '9.50']);
        $html = view('reports.branded_report', ['title' => 'تقرير تجريبي متعدد الصفحات', 'filterLabel' => 'الفترة السريرية الثانية', 'columns' => ['الرقم الجامعي', 'اسم الطالب', 'المساق', 'العلامة'], 'rows' => $rows])->render();
        $bytes = Pdf::loadHTML($html)->setPaper('a4')->output();
        $this->assertStringStartsWith('%PDF',$bytes);
        if (getenv('REPORT_QA_DIR')) {
            file_put_contents(getenv('REPORT_QA_DIR').'/long-report.pdf',$bytes);
        }
    }
}
