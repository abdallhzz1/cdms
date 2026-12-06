<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Student, StudentEvent, StudentEventAttendance, Role, User};
use App\Services\StudentEventQrService;
use App\Services\SimpleEventDevice;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SimpleEventAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private StudentEvent $event;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class, \Database\Seeders\RolePermissionSeeder::class]);
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('code', 'SYS_ADMIN')->firstOrFail());
        $this->event = StudentEvent::create($this->payload() + ['public_id' => Str::uuid()->toString(), 'status' => 'published', 'check_in_enabled' => true]);
        $this->newDevice();
        $this->withHeaders(['Origin' => 'http://localhost', 'X-Requested-With' => 'XMLHttpRequest']);
    }

    private function payload(): array
    {
        return ['type' => 'lecture', 'title_ar' => 'لقاء مفتوح', 'title_en' => 'Open lecture', 'location_ar' => 'الكلية', 'location_en' => 'Faculty',
            'starts_at' => '2030-12-01 10:00:00', 'ends_at' => '2030-12-01 12:00:00', 'check_in_opens_at' => '2030-12-01 10:00:00', 'check_in_closes_at' => '2030-12-01 12:00:00',
            'attendance_mode' => 'simple', 'eligible_levels' => ['first', 'second', 'third', 'fourth', 'fifth', 'sixth']];
    }

    private function newDevice(): string
    {
        $cookie = Crypt::encryptString(Str::random(64));
        $this->withCredentials()->withUnencryptedCookie(SimpleEventDevice::COOKIE, $cookie);
        return $cookie;
    }

    private function path(): string { return '/api/v1/public/student-events/simple/'.$this->event->public_id; }
    private function student(): array { return ['attendee_type' => 'student', 'name' => 'اسم الطالب كما كتبه', 'university_number' => '٠٠٢٢١٠٠٠١', 'academic_level' => 'fourth']; }

    public function test_organizer_can_create_and_edit_a_simple_event_without_selecting_student_years(): void
    {
        $payload = $this->payload(); unset($payload['eligible_levels']);
        $id = $this->actingAs($this->admin)->postJson('/api/v1/student-events', $payload)->assertCreated()
            ->assertJsonPath('data.attendance_mode', 'simple')->assertJsonCount(6, 'data.eligible_levels')->json('data.id');
        $this->putJson('/api/v1/student-events/'.$id, [...$payload, 'title_en' => 'Edited open event'])
            ->assertOk()->assertJsonPath('data.title_en', 'Edited open event')->assertJsonPath('data.attendance_mode', 'simple');
    }

    public function test_student_self_registration_needs_no_login_otp_or_directory_lookup_and_retries_are_idempotent(): void
    {
        $directory = Student::factory()->create(['university_number' => '002210001', 'full_name_ar' => 'Private directory name']);
        $this->getJson($this->path())->assertOk()->assertJsonMissingPath('data.id')->assertJsonMissingPath('data.attendances');
        $this->postJson($this->path(), $this->student())->assertOk()->assertJsonPath('data.already_recorded', false);
        $row = StudentEventAttendance::firstOrFail(); $before = $row->toArray();
        $this->assertSame('002210001', $row->university_number);
        $this->assertSame('اسم الطالب كما كتبه', $row->attendee_name);
        $this->assertNull($row->student_id); $this->assertNull($row->basic_student_id);
        $retry = $this->postJson($this->path(), [...$this->student(), 'name' => 'Overwrite attempt'])->assertOk()->assertJsonPath('data.already_recorded', true);
        $this->assertStringNotContainsString($directory->full_name_ar, $retry->getContent());
        $this->assertSame($before, $row->fresh()->toArray());
        $this->assertDatabaseCount('student_event_attendances', 1);
        $this->assertSame(1, AuditLog::where('action', 'student_event.simple_check_in')->count());
        $this->assertDatabaseCount('student_schedule_otp_challenges', 0);
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('basic_lecture_records', 0);
    }

    public function test_guests_use_their_phone_and_optional_workplace_and_are_separate_from_students(): void
    {
        $this->postJson($this->path(), ['attendee_type' => 'guest', 'name' => 'ضيف خارجي', 'phone' => '٠٥٩٩ ١٢٣ ٤٥٦', 'workplace' => 'مستشفى خارجي'])->assertOk();
        $this->postJson($this->path(), ['attendee_type' => 'guest', 'name' => 'Other name', 'phone' => '00970-599-123456'])->assertOk()->assertJsonPath('data.already_recorded', true);
        $this->newDevice();
        $this->postJson($this->path(), ['attendee_type' => 'guest', 'name' => 'Another guest', 'phone' => '+442071234567'])->assertOk();
        $this->newDevice();
        $this->postJson($this->path(), ['attendee_type' => 'student', 'name' => 'Student with numeric phone-like ID', 'university_number' => '970599123456', 'academic_level' => 'sixth'])->assertOk();
        $this->assertDatabaseCount('student_event_attendances', 3);
        $this->assertDatabaseHas('student_event_attendances', ['attendee_name' => 'ضيف خارجي', 'phone' => '+970599123456', 'workplace' => 'مستشفى خارجي', 'university_number' => null]);
        $this->assertDatabaseHas('student_event_attendances', ['attendee_name' => 'Another guest', 'workplace' => null]);
        $this->actingAs($this->admin)->getJson('/api/v1/student-events/'.$this->event->id.'/attendance')->assertOk()->assertJsonCount(3, 'data.data');
    }

    public function test_invalid_cross_type_data_and_closed_or_non_simple_events_cannot_accept_entries(): void
    {
        foreach ([[], ['attendee_type' => []], ['attendee_type' => 'guest', 'name' => 'Guest'],
            ['attendee_type' => 'guest', 'name' => 'Guest', 'phone' => 'abc'],
            [...$this->student(), 'phone' => '0599123456'], [...$this->student(), 'name' => ' '],
            [...$this->student(), 'university_number' => 'bad'], ['attendee_type' => 'guest', 'name' => 'Guest', 'phone' => '0599123456', 'university_number' => '1234']] as $input) {
            $this->postJson($this->path(), $input)->assertUnprocessable();
        }
        $this->event->update(['check_in_enabled' => false]);
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.check_in_enabled', false);
        $this->postJson($this->path(), $this->student())->assertUnprocessable();
        foreach (['draft', 'archived'] as $status) {
            $this->event->update(['check_in_enabled' => true, 'status' => $status]);
            $this->postJson($this->path(), $this->student())->assertNotFound();
        }
        $this->event->update(['status' => 'published', 'attendance_mode' => 'verified']);
        $this->getJson($this->path())->assertNotFound(); $this->postJson($this->path(), $this->student())->assertNotFound();
        $this->assertDatabaseCount('student_event_attendances', 0);
    }

    public function test_university_staff_can_check_in_without_an_account_and_phone_retries_preserve_the_original_type(): void
    {
        $staff = ['attendee_type' => 'staff', 'name' => 'موظف الجامعة', 'phone' => '٠٥٦٩ ١٢٣ ٤٥٦', 'workplace' => 'كلية الطب'];
        $this->postJson($this->path(), $staff)->assertOk()->assertJsonPath('data.already_recorded', false);
        $row = StudentEventAttendance::firstOrFail();
        $this->assertSame('staff', $row->attendee_type);
        $this->assertSame('+970569123456', $row->phone);
        $this->assertSame('كلية الطب', $row->workplace);
        $this->assertNull($row->university_number); $this->assertNull($row->student_id);
        $this->postJson($this->path(), [...$staff, 'attendee_type' => 'guest', 'name' => 'Changed name', 'phone' => '+970569123456'])
            ->assertOk()->assertJsonPath('data.already_recorded', true);
        $this->assertSame($row->toArray(), $row->fresh()->toArray());
        $this->newDevice();
        $this->postJson($this->path(), ['attendee_type' => 'staff', 'name' => 'Another employee', 'phone' => '0599888777'])->assertOk();
        $this->assertDatabaseHas('student_event_attendances', ['attendee_type' => 'staff', 'attendee_name' => 'Another employee', 'workplace' => null]);
        $this->postJson($this->path(), ['attendee_type' => 'staff', 'name' => 'Missing phone'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson($this->path(), [...$staff, 'university_number' => '22000001'])->assertUnprocessable()->assertJsonValidationErrors('university_number');
        $this->assertDatabaseCount('student_event_attendances', 2);
        $this->actingAs($this->admin)->getJson('/api/v1/student-events/'.$this->event->id.'/attendance')->assertOk()
            ->assertJsonFragment(['attendee_type' => 'staff', 'attendee_name' => 'موظف الجامعة', 'phone' => '+970569123456', 'workplace' => 'كلية الطب']);
    }

    public function test_printable_url_is_stable_even_while_closed_and_verified_qr_cannot_be_used_for_simple_check_in(): void
    {
        $this->event->update(['check_in_enabled' => false]);
        $path = '/api/v1/student-events/'.$this->event->id.'/qr';
        $first = $this->actingAs($this->admin)->getJson($path)->assertOk()->json('data.check_in_url');
        $this->travel(2)->days();
        $this->getJson($path)->assertOk()->assertJsonPath('data.check_in_url', $first)->assertJsonPath('data.expires_at', null);
        $this->event->update(['check_in_enabled' => true]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.check_in_url', $first);
        $token = app(StudentEventQrService::class)->issue($this->event)['token'];
        $this->postJson('/api/v1/public/student-events/begin', ['qr_token' => $token])->assertUnprocessable();
    }

    public function test_same_origin_and_private_register_are_enforced_and_void_cannot_be_undone_by_public_registration(): void
    {
        $this->withHeader('Origin', 'https://outside.example')->postJson($this->path(), $this->student())->assertForbidden();
        $this->withHeader('Origin', 'http://localhost')->postJson($this->path(), $this->student())->assertOk();
        $row = StudentEventAttendance::firstOrFail();
        $this->actingAs($this->admin)->postJson('/api/v1/student-events/'.$this->event->id.'/attendance/'.$row->id.'/void', ['reason' => 'Invalid registration after organizer review'])->assertOk();
        $this->postJson($this->path(), $this->student())->assertUnprocessable();
        $this->assertNotNull($row->fresh()->voided_at);
        $this->putJson('/api/v1/student-events/'.$this->event->id, [...$this->payload(), 'attendance_mode' => 'verified'])->assertUnprocessable()->assertJsonValidationErrors('attendance_mode');
    }

    public function test_one_shared_hall_network_does_not_merge_different_attendees_into_a_small_rate_bucket(): void
    {
        for ($i = 0; $i < 80; $i++) {
            $this->newDevice();
            $this->postJson($this->path(), ['attendee_type' => 'student', 'name' => 'Student '.$i, 'university_number' => '2200'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'academic_level' => 'fourth'])->assertOk();
        }
        $this->assertDatabaseCount('student_event_attendances', 80);
        $this->assertDatabaseCount('simple_event_device_claims', 80);
    }

    public function test_one_browser_is_bound_to_one_person_across_types_but_can_attend_other_events(): void
    {
        $this->postJson($this->path(), $this->student())->assertOk();
        $this->assertDatabaseHas('student_event_attendances', ['academic_level' => 'fourth', 'university_number' => '002210001']);
        $response = $this->getJson($this->path())->assertOk()->assertJsonPath('data.device_status', 'registered');
        $response->assertJsonMissingPath('data.attendee_name')->assertJsonMissingPath('data.university_number');
        $this->postJson($this->path(), [...$this->student(), 'university_number' => '22330001'])->assertUnprocessable()->assertJsonValidationErrors('device');
        foreach (['staff', 'guest'] as $type) $this->postJson($this->path(), ['attendee_type' => $type, 'name' => 'Someone else', 'phone' => '0599111222'])->assertUnprocessable()->assertJsonValidationErrors('device');
        $this->assertDatabaseCount('student_event_attendances', 1);
        $this->assertDatabaseCount('simple_event_device_claims', 1);
        $this->event = StudentEvent::create($this->payload() + ['public_id' => Str::uuid()->toString(), 'status' => 'published', 'check_in_enabled' => true]);
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.device_status', 'available');
        $this->postJson($this->path(), $this->student())->assertOk()->assertJsonPath('data.already_recorded', false);
        $this->assertDatabaseCount('student_event_attendances', 2);
    }

    public function test_a_second_browser_confirming_an_existing_attendee_is_bound_without_changing_details(): void
    {
        $first = $this->newDevice();
        $this->postJson($this->path(), $this->student())->assertOk();
        $row = StudentEventAttendance::firstOrFail();
        $this->newDevice();
        $this->postJson($this->path(), [...$this->student(), 'academic_level' => 'sixth', 'name' => 'Another name'])->assertOk()->assertJsonPath('data.already_recorded', true);
        $this->assertSame($row->toArray(), $row->fresh()->toArray());
        $this->assertDatabaseCount('student_event_attendances', 1);
        $this->assertDatabaseCount('simple_event_device_claims', 2);
        $this->postJson($this->path(), [...$this->student(), 'university_number' => '22330002'])->assertUnprocessable()->assertJsonValidationErrors('device');
        $this->actingAs($this->admin)->postJson('/api/v1/student-events/'.$this->event->id.'/attendance/'.$row->id.'/void', ['reason' => 'An invalid test attendance entry'])->assertOk();
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.device_status', 'voided');
        $this->postJson($this->path(), [...$this->student(), 'university_number' => '22330002'])->assertUnprocessable();
        $this->withUnencryptedCookie(SimpleEventDevice::COOKIE, $first);
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.device_status', 'voided');
        $this->assertDatabaseCount('simple_event_device_claims', 2);
    }

    public function test_browser_cookie_is_required_http_only_and_not_exposed_in_the_public_response(): void
    {
        foreach (['', 'forged-token', Crypt::encryptString('wrong-length')] as $cookie) {
            $this->withUnencryptedCookie(SimpleEventDevice::COOKIE, $cookie);
            $this->postJson($this->path(), $this->student())->assertUnprocessable()->assertJsonValidationErrors('device');
        }
        $response = $this->getJson($this->path())->assertOk()->assertJsonPath('data.device_status', 'available');
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === SimpleEventDevice::COOKIE);
        $this->assertNotNull($cookie); $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite()); $this->assertSame('/', $cookie->getPath());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $secure = app(SimpleEventDevice::class)->cookie(\Illuminate\Http\Request::create('https://example.test'), Str::random(64));
        $this->assertTrue($secure->isSecure());
        $this->assertSame(64, strlen(Crypt::decryptString($cookie->getValue())));
        $this->assertStringNotContainsString($cookie->getValue(), $response->getContent());
        $this->withUnencryptedCookie(SimpleEventDevice::COOKIE, $cookie->getValue());
        $this->postJson($this->path(), $this->student())->assertOk();
        $this->assertDatabaseCount('student_event_attendances', 1);
    }

    public function test_year_is_required_only_for_students_and_device_hashes_are_never_added_to_the_roster(): void
    {
        $input = $this->student(); unset($input['academic_level']);
        $this->postJson($this->path(), $input)->assertUnprocessable()->assertJsonValidationErrors('academic_level');
        $this->postJson($this->path(), [...$input, 'academic_level' => 'seventh'])->assertUnprocessable();
        $this->postJson($this->path(), ['attendee_type' => 'guest', 'name' => 'Guest', 'phone' => '0599222333', 'academic_level' => 'first'])->assertUnprocessable();
        $this->postJson($this->path(), $this->student())->assertOk();
        $this->actingAs($this->admin)->getJson('/api/v1/student-events/'.$this->event->id.'/attendance')->assertOk()
            ->assertJsonPath('data.data.0.academic_level', 'fourth')->assertJsonMissingPath('data.data.0.device_hash');
        $this->assertNotEmpty(DB::table('simple_event_device_claims')->value('device_hash'));
    }

    public function test_authorized_event_deletion_cleans_up_its_browser_claims(): void
    {
        $this->postJson($this->path(), $this->student())->assertOk();
        $this->actingAs($this->admin)->deleteJson('/api/v1/student-events/'.$this->event->id,
            ['confirmation' => $this->event->title_ar, 'reason' => 'Remove this test event and its attendance'])->assertOk();
        $this->assertDatabaseCount('simple_event_device_claims', 0);
        $this->assertDatabaseCount('student_event_attendances', 0);
    }
}
