<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentRegistrationStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://localhost');
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function actor(array $permissions = ['students.view', 'students.update'], string $role = 'ADMIN_ASSISTANT'): User
    {
        $user = User::factory()->create(['assigned_levels' => ['sixth']]);
        $user->roles()->attach(Role::where('code', $role)->firstOrFail());
        $user->directPermissions()->attach(Permission::whereIn('code', $permissions)->pluck('id'));

        return $user;
    }

    private function preview(string $level = 'sixth', string $status = 'registered'): string
    {
        return $this->getJson('/api/v1/students/registration-status/preview?academic_level='.$level.'&status='.$status)->assertOk()->json('data.version');
    }

    public function test_whole_cohort_is_updated_atomically_with_individual_history_and_no_other_data_changes(): void
    {
        $actor = $this->actor();
        $students = Student::factory()->count(65)->create(['academic_level' => 'sixth', 'academic_registration_status' => 'unregistered', 'registration_status' => 'active', 'gender' => 'female', 'gpa' => 87.5, 'notes' => 'Preserve this note']);
        $registered = Student::factory()->create(['academic_level' => 'sixth', 'academic_registration_status' => 'registered']);
        $other = Student::factory()->create(['academic_level' => 'fifth', 'academic_registration_status' => 'unregistered']);
        $before = $students->first()->fresh()->getAttributes();
        $this->actingAs($actor)->getJson('/api/v1/students/registration-status/preview?academic_level=sixth&status=registered&search=no-match&page=99&gender=male')
            ->assertOk()->assertJsonPath('data.total_count', 66)->assertJsonPath('data.registered_count', 1)->assertJsonPath('data.unregistered_count', 65)->assertJsonPath('data.change_count', 65);
        $token = $this->preview();
        $response = $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'registered', 'version' => $token])->assertOk()->assertJsonPath('data.updated_count', 65);
        $this->assertSame(66, Student::where('academic_level', 'sixth')->where('academic_registration_status', 'registered')->count());
        $this->assertSame('unregistered', $other->fresh()->academic_registration_status);
        $after = $students->first()->fresh()->getAttributes();
        unset($before['academic_registration_status'],$before['updated_at'],$after['academic_registration_status'],$after['updated_at']);
        $this->assertSame($before, $after);
        $audits = AuditLog::where('action', 'student.academic_registration.changed')->get();
        $this->assertCount(65, $audits);
        $this->assertFalse($audits->contains('student_id', $registered->id));
        $this->assertSame($actor->id, $audits->first()->user_id);
        $this->assertSame('unregistered', $audits->first()->changes['old']['academic_registration_status']);
        $this->assertSame('registered', $audits->first()->changes['new']['academic_registration_status']);
        $this->assertSame($response->json('data.operation_id'), $audits->first()->changes['operation_id']);
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'registered', 'version' => $token])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(65, AuditLog::where('action', 'student.academic_registration.changed')->count());
        $fresh = $this->preview();
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'registered', 'version' => $fresh])->assertOk()->assertJsonPath('data.updated_count', 0);
    }

    public function test_preview_is_bound_to_user_cohort_and_status_and_detects_changed_membership(): void
    {
        $student = Student::factory()->create(['academic_level' => 'sixth', 'academic_registration_status' => 'unregistered']);
        $this->actingAs($this->actor());
        $token = $this->preview();
        $student->update(['academic_level' => 'fifth']);
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'registered', 'version' => $token])->assertUnprocessable();
        $student->update(['academic_level' => 'sixth']);
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'unregistered', 'version' => $token])->assertUnprocessable();
        $this->actingAs($this->actor())->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'registered', 'version' => $token])->assertUnprocessable();
        $this->assertSame('unregistered', $student->fresh()->academic_registration_status);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_view_permission_is_insufficient_and_cohort_scope_cannot_be_bypassed(): void
    {
        $student = Student::factory()->create(['academic_level' => 'sixth', 'academic_registration_status' => 'unregistered']);
        $other = Student::factory()->create(['academic_level' => 'fourth', 'academic_registration_status' => 'unregistered']);
        $this->actingAs($this->actor(['students.view']))->getJson('/api/v1/students/registration-status/preview?academic_level=sixth&status=registered')->assertForbidden();
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'registered', 'version' => str_repeat('a', 64)])->assertForbidden();
        $this->actingAs($this->actor(['students.view', 'students.update'], 'RTA'));
        $outside = $this->getJson('/api/v1/students/registration-status/preview?academic_level=fourth&status=registered')->assertOk()->assertJsonPath('data.total_count', 0)->json('data.version');
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'fourth', 'status' => 'registered', 'version' => $outside])->assertOk()->assertJsonPath('data.updated_count', 0);
        $token = $this->preview();
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'registered', 'version' => $token])->assertOk()->assertJsonPath('data.updated_count', 1);
        $this->assertSame('unregistered', $other->fresh()->academic_registration_status);
        $this->assertSame('registered', $student->fresh()->academic_registration_status);
    }

    public function test_invalid_scope_and_missing_preview_are_rejected_and_reverse_change_is_supported(): void
    {
        $this->actingAs($this->actor());
        $this->getJson('/api/v1/students/registration-status/preview?academic_level=all&status=registered')->assertUnprocessable();
        $this->getJson('/api/v1/students/registration-status/preview?academic_level=sixth&status=active')->assertUnprocessable();
        $student = Student::factory()->create(['academic_level' => 'sixth', 'academic_registration_status' => 'registered']);
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'unregistered'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $token = $this->preview('sixth', 'unregistered');
        $this->putJson('/api/v1/students/registration-status', ['academic_level' => 'sixth', 'status' => 'unregistered', 'version' => $token])->assertOk()->assertJsonPath('data.updated_count',1);
        $this->assertSame('unregistered',$student->fresh()->academic_registration_status);
    }
}
