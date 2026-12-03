<?php

namespace Tests\Feature;

use App\Models\{AuditLog, ClinicalSupervisorProfile, Department, Permission, Person, Role, TrainingSite, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class UserAccountExportTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $role = Role::create(['code'=>'EXPORT_MANAGER', 'name_key'=>'export.manager']);
        $role->permissions()->attach(Permission::where('code','users.manage')->firstOrFail(), ['scope_type'=>'global']);
        $this->manager = User::factory()->create();
        $this->manager->roles()->attach($role);
    }

    private function export(string $query = '')
    {
        $response = $this->actingAs($this->manager)->withHeader('Accept-Language','en')->get('/api/v1/users/export'.$query)->assertOk();
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        return IOFactory::load($response->baseResponse->getFile()->getPathname());
    }

    public function test_export_requires_account_management_permission(): void
    {
        $this->getJson('/api/v1/users/export')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/users/export')->assertForbidden();
        $this->assertSame(0, AuditLog::where('action','user.accounts_exported')->count());
    }

    public function test_role_export_includes_suspended_and_multi_role_accounts_once_with_all_linked_sites(): void
    {
        $supervisorRole = Role::where('code','CLINICAL_SUPERVISOR')->firstOrFail();
        $head = Role::where('code','DEPARTMENT_HEAD')->firstOrFail();
        $medicine = Department::factory()->create(['name_ar'=>'الباطني','name_en'=>'Medicine']);
        $surgery = Department::factory()->create(['name_ar'=>'الجراحة','name_en'=>'Surgery']);
        $siteOne = TrainingSite::factory()->create(['name_ar'=>'مستشفى أول','name_en'=>'Hospital One']);
        $siteTwo = TrainingSite::factory()->create(['name_ar'=>'مستشفى ثان','name_en'=>'Hospital Two']);
        $user = User::factory()->create(['name'=>'Account name','is_active'=>true]);
        $user->roles()->attach($supervisorRole, ['scope_type'=>'global']);
        $user->roles()->attach($head, ['scope_type'=>'department','scope_id'=>$surgery->id]);
        $person = Person::factory()->create(['user_id'=>$user->id,'full_name_ar'=>'اسم المشرف العربي','full_name_en'=>'Supervisor English Name','department_id'=>$medicine->id,'primary_site_id'=>$siteOne->id,'specialty'=>'Internal Medicine']);
        $person->trainingSites()->attach([$siteOne->id,$siteTwo->id]);
        ClinicalSupervisorProfile::create(['user_id'=>$user->id,'department_id'=>$medicine->id]);
        $suspended = User::factory()->create(['name'=>'Suspended supervisor','is_active'=>false]);
        $suspended->roles()->attach($supervisorRole);
        $before = User::pluck('updated_at','id')->map(fn ($date)=>(string)$date)->all();
        $book = $this->export('?role=CLINICAL_SUPERVISOR');
        $sheet = $book->getActiveSheet();
        $rows = collect($sheet->rangeToArray('A12:K13'))->keyBy(fn ($row)=>(int)$row[0]);
        $this->assertCount(2,$rows);
        $this->assertEquals([(string)$user->id,'Account name','اسم المشرف العربي','Supervisor English Name',$user->email,'Clinical Supervisor | Department Head','Active','Medicine | Surgery','Internal Medicine','Hospital One | Hospital Two',(string)$person->id],$rows->get($user->id));
        $this->assertEquals('Suspended',$rows->get($suspended->id)[6]);
        $this->assertEmpty($rows->get($suspended->id)[2]);
        $this->assertCount(1,$sheet->getDrawingCollection());
        $this->assertFalse($sheet->getRightToLeft());
        $this->assertSame('C12',$sheet->getFreezePane());
        $this->assertSame('A11:K13',$sheet->getAutoFilter()->getRange());
        $this->assertSame('Account ID',$sheet->getCell('A11')->getValue());
        $this->assertStringNotContainsString($user->password,json_encode($sheet->toArray()));
        $this->assertSame($before,User::pluck('updated_at','id')->map(fn ($date)=>(string)$date)->all());
        $this->assertSame(1,Person::whereIn('user_id',[$user->id,$suspended->id])->count());
        $this->assertDatabaseHas('audit_logs',['user_id'=>$this->manager->id,'action'=>'user.accounts_exported']);
        $book->disconnectWorksheets();
    }

    public function test_export_reads_every_matching_account_beyond_the_ui_page_limit_and_applies_search(): void
    {
        $role = Role::where('code','CLINICAL_SUPERVISOR')->firstOrFail();
        $users = User::factory()->count(505)->create(['name'=>'Export batch supervisor']);
        $role->users()->attach($users->pluck('id'));
        $extra = User::factory()->create(['name'=>'Unmatched supervisor']);$extra->roles()->attach($role);
        $book = $this->export('?role=CLINICAL_SUPERVISOR&search=Export%20batch&per_page=1');
        $sheet = $book->getActiveSheet();
        $this->assertSame(516,$sheet->getHighestRow());
        $ids = collect($sheet->rangeToArray('A12:A516'))->flatten()->map(fn ($id)=>(int)$id)->sort()->values()->all();
        $this->assertSame($users->pluck('id')->sort()->values()->all(),$ids);
        $this->assertStringContainsString('505',$sheet->getCell('A9')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_text_is_not_interpreted_as_a_formula_and_arabic_layout_is_preserved(): void
    {
        $user = User::factory()->create(['name'=>'=1+2']);
        $user->roles()->attach(Role::where('code','CLINICAL_SUPERVISOR')->firstOrFail());
        $response = $this->actingAs($this->manager)->withHeader('Accept-Language','ar')->get('/api/v1/users/export?role=CLINICAL_SUPERVISOR')->assertOk();
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());$sheet=$book->getActiveSheet();
        $this->assertTrue($sheet->getRightToLeft());
        $this->assertSame('رقم الحساب',$sheet->getCell('A11')->getValue());
        $this->assertSame('=1+2',$sheet->getCell('B12')->getValue());
        $this->assertSame('s',$sheet->getCell('B12')->getDataType());
        $this->assertSame('s',$sheet->getCell('A12')->getDataType());
        $book->disconnectWorksheets();
    }

    public function test_all_roles_custom_roles_empty_results_and_invalid_filters_are_supported(): void
    {
        $book = $this->export();
        $this->assertSame('EXPORT_MANAGER',$book->getActiveSheet()->getCell('F12')->getValue());
        $book->disconnectWorksheets();
        $book = $this->export('?role=EXPORT_MANAGER');
        $this->assertEquals((string)$this->manager->id,$book->getActiveSheet()->getCell('A12')->getValue());
        $book->disconnectWorksheets();
        $book = $this->export('?role=CLINICAL_SUPERVISOR');
        $this->assertSame('A11:K11',$book->getActiveSheet()->getAutoFilter()->getRange());
        $this->assertStringContainsString('0',$book->getActiveSheet()->getCell('A9')->getValue());
        $book->disconnectWorksheets();
        $this->getJson('/api/v1/users/export?role=DOES_NOT_EXIST')->assertUnprocessable();
        $this->getJson('/api/v1/users/export?search[]=invalid')->assertUnprocessable();
    }
}
