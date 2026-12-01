<?php

namespace Tests\Feature;

use App\Models\AcademicCalendarEvent;
use App\Models\AcademicYear;
use App\Models\ClinicalPeriod;
use App\Models\ClinicalPeriodLevelDate;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Rotation;
use App\Models\User;
use App\Services\AcademicExamCalendar;
use App\Services\ApprovedExamCalendarImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicCalendarWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $permissions = collect(['academic_years.view', 'academic_years.manage'])->map(fn (string $code) => Permission::firstOrCreate(['code' => $code], ['module' => 'Academic Years', 'action' => 'MANAGE', 'description_key' => $code])
        );
        $role = Role::create(['code' => 'CALENDAR_MANAGER', 'name_key' => 'calendar.manager']);
        foreach ($permissions as $permission) {
            $role->permissions()->attach($permission->id, ['scope_type' => 'global']);
        }
        $this->user = User::factory()->create();
        $this->user->roles()->attach($role);
        $this->year = AcademicYear::factory()->create([
            'code' => '2026/2027',
            'start_date' => '2026-08-01',
            'end_date' => '2027-07-31',
            'semester1_start' => '2026-09-01', 'semester1_end' => '2027-01-15',
            'semester2_start' => '2027-02-01', 'semester2_end' => '2027-06-15',
        ]);
    }

    public function test_manager_can_create_update_and_delete_a_calendar_event(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/v1/academic-calendar-events', [
            'academic_year_id' => $this->year->id,
            'name' => 'امتحان الجراحة',
            'event_type' => 'exam',
            'start_date' => '2027-05-01',
            'end_date' => '2027-05-01',
            'affected_levels' => ['sixth'],
            'suspends_clinical_training' => true,
        ])->assertCreated()->assertJsonPath('data.affected_levels.0', 'sixth');

        $eventId = $response->json('data.id');
        $updated = $this->actingAs($this->user)->putJson("/api/v1/academic-calendar-events/{$eventId}", [
            'version' => $response->json('data.version'),
            'academic_year_id' => $this->year->id,
            'name' => 'امتحان الجراحة النهائي',
            'event_type' => 'exam',
            'start_date' => '2027-05-02',
            'end_date' => '2027-05-02',
            'affected_levels' => ['sixth'],
            'suspends_clinical_training' => true,
        ])->assertOk()->assertJsonPath('data.name', 'امتحان الجراحة النهائي');

        $this->actingAs($this->user)->deleteJson("/api/v1/academic-calendar-events/{$eventId}", ['version' => $updated->json('data.version')])->assertOk();
        $this->assertSoftDeleted('academic_calendar_events', ['id' => $eventId]);
    }

    public function test_overview_keeps_period_management_without_loading_distribution_rotations(): void
    {
        Rotation::create([
            'academic_year_id' => $this->year->id,
            'code' => 'Y6-R1',
            'name' => 'الدورة الأولى',
            'academic_level' => 'sixth',
            'duration_weeks' => 12,
            'start_date' => '2026-08-02',
            'end_date' => '2026-10-24',
            'status' => 'active',
        ]);

        $this->actingAs($this->user)->getJson("/api/v1/academic-calendar-overview/{$this->year->id}")
            ->assertOk()
            ->assertJsonPath('data.academic_year.code', '2026/2027')
            ->assertJsonMissingPath('data.rotations');
        $this->assertDatabaseHas('rotations', ['code' => 'Y6-R1']);
    }

    public function test_event_dates_must_stay_inside_the_selected_academic_year(): void
    {
        $this->actingAs($this->user)->postJson('/api/v1/academic-calendar-events', [
            'academic_year_id' => $this->year->id,
            'name' => 'حدث خارج العام',
            'event_type' => 'other',
            'start_date' => '2027-08-01',
            'end_date' => '2027-08-01',
        ])->assertStatus(422);
    }

    public function test_period_dates_are_independent_per_clinical_year_without_rewriting_existing_rotations(): void
    {
        $created = $this->actingAs($this->user)->postJson('/api/v1/clinical-periods', [
            'academic_year_id' => $this->year->id,
            'code' => 'P1',
            'name_ar' => 'الفترة السريرية الأولى',
            'name_en' => 'Clinical Period 1',
            'sequence' => 1,
            'status' => 'active',
            'level_dates' => [
                ['academic_level' => 'fourth', 'start_date' => '2026-09-01', 'end_date' => '2026-11-23', 'weeks_count' => 12],
                ['academic_level' => 'fifth', 'start_date' => '2026-09-01', 'end_date' => '2026-11-23', 'weeks_count' => 12],
                ['academic_level' => 'sixth', 'start_date' => '2026-08-01', 'end_date' => '2026-10-23', 'weeks_count' => 12],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.level_dates.0.academic_level', 'fourth')
            ->assertJsonPath('data.level_dates.2.start_date', '2026-08-01');

        $period = ClinicalPeriod::findOrFail($created->json('data.id'));
        $rotation = Rotation::create([
            'academic_year_id' => $this->year->id,
            'course_id' => null,
            'clinical_period_id' => $period->id,
            'schedule_scope' => 'period',
            'code' => 'Y6-P1',
            'name' => 'سادسة - الفترة الأولى',
            'academic_level' => 'sixth',
            'duration_weeks' => 12,
            'start_date' => '2026-08-01',
            'end_date' => '2026-10-23',
            'status' => 'active',
        ]);

        $this->actingAs($this->user)->putJson("/api/v1/clinical-periods/{$period->id}", [
            'academic_year_id' => $this->year->id,
            'code' => 'P1',
            'name_ar' => 'الفترة السريرية الأولى',
            'name_en' => 'Clinical Period 1',
            'sequence' => 1,
            'status' => 'active',
            'level_dates' => [
                ['academic_level' => 'fourth', 'start_date' => '2026-09-01', 'end_date' => '2026-11-23', 'weeks_count' => 12],
                ['academic_level' => 'fifth', 'start_date' => '2026-09-01', 'end_date' => '2026-11-23', 'weeks_count' => 12],
                ['academic_level' => 'sixth', 'start_date' => '2026-08-08', 'end_date' => '2026-10-30', 'weeks_count' => 12],
            ],
        ])->assertOk()->assertJsonPath('data.level_dates.2.start_date', '2026-08-08');

        $rotation->refresh();
        $this->assertSame('2026-08-01', $rotation->start_date->toDateString());
        $this->assertSame('2026-10-23', $rotation->end_date->toDateString());
        $period->refresh()->load('levelDates');
        $this->assertSame('2026-08-08', $period->datesForLevel('sixth')?->start_date->toDateString());
    }

    public function test_period_envelopes_may_overlap_when_each_academic_level_remains_sequential(): void
    {
        $base = [
            'academic_year_id' => $this->year->id,
            'name_en' => null,
            'status' => 'active',
        ];
        $this->actingAs($this->user)->postJson('/api/v1/clinical-periods', $base + [
            'code' => 'P1',
            'name_ar' => 'الفترة الأولى',
            'sequence' => 1,
            'level_dates' => [
                ['academic_level' => 'fourth', 'start_date' => '2026-09-01', 'end_date' => '2026-11-23', 'weeks_count' => 12],
                ['academic_level' => 'fifth', 'start_date' => '2026-09-01', 'end_date' => '2026-11-23', 'weeks_count' => 12],
                ['academic_level' => 'sixth', 'start_date' => '2026-08-01', 'end_date' => '2026-10-23', 'weeks_count' => 12],
            ],
        ])->assertCreated();

        $this->actingAs($this->user)->postJson('/api/v1/clinical-periods', $base + [
            'code' => 'P2',
            'name_ar' => 'الفترة الثانية',
            'sequence' => 2,
            'level_dates' => [
                ['academic_level' => 'fourth', 'start_date' => '2026-11-24', 'end_date' => '2027-02-15', 'weeks_count' => 12],
                ['academic_level' => 'fifth', 'start_date' => '2026-11-24', 'end_date' => '2027-02-15', 'weeks_count' => 12],
                ['academic_level' => 'sixth', 'start_date' => '2026-10-24', 'end_date' => '2027-01-15', 'weeks_count' => 12],
            ],
        ])->assertCreated();

        $this->assertDatabaseCount('clinical_periods', 2);
        $this->assertDatabaseCount('clinical_period_level_dates', 6);
    }

    public function test_approved_source_is_imported_once_with_confirmed_corrections_and_editable_entries(): void
    {
        $importer = app(ApprovedExamCalendarImporter::class);
        $this->assertSame(44, $importer->import());
        $calendar = app(AcademicExamCalendar::class);
        $this->assertCount(42, $calendar->rows($this->year, 'all', 'ar'));
        $events = AcademicCalendarEvent::all();
        $this->assertSame('2027-05-14', $events->firstWhere('name', 'OSCE Surgery 6th')->start_date->toDateString());
        $this->assertSame('2027-07-31', $events->firstWhere('name', 'Radiology + Forensics')->end_date->toDateString());
        $this->assertSame('sixth', $events->firstWhere('name', 'مناقشة مشاريع التخرج')->affected_levels);
        $this->assertSame('fifth', $events->firstWhere('name', 'Family Medicine 5th')->affected_levels);
        $this->assertSame('2027-08-21', $events->firstWhere('name', 'Itroductory (for 3rd year)')->end_date->toDateString());
        $this->assertSame('الخميس', $calendar->rows($this->year, 'fourth', 'ar')->first(fn ($r) => $r['date_label'] === '08/07/2027')['day_label']);
        $this->assertSame(0, $events->where('suspends_clinical_training', true)->count());
        $this->assertCount(0, $calendar->events($this->year, 'fourth')->filter(fn ($e) => str_contains($e->name, '6th')));
        $event = $events->first();
        $this->actingAs($this->user)->putJson('/api/v1/academic-calendar-events/'.$event->id, ['name' => 'موعد معدل', 'version' => $calendar->version($event)])->assertOk();
        $this->assertSame(0, $importer->import());
        $this->assertSame('موعد معدل', $event->fresh()->name);
        $event->delete();
        $this->assertSame(0, $importer->import());
        $this->assertSoftDeleted($event);
        $this->assertDatabaseHas('audit_logs', ['action' => 'calendar_event.imported']);
    }

    public function test_calendar_rejects_stale_updates_and_protects_permissions_and_source_metadata(): void
    {
        app(ApprovedExamCalendarImporter::class)->import();
        $event = AcademicCalendarEvent::first();
        $version = app(AcademicExamCalendar::class)->version($event);
        $this->actingAs($this->user)->putJson('/api/v1/academic-calendar-events/'.$event->id, ['name' => 'Changed', 'version' => $version])->assertOk();
        $this->putJson('/api/v1/academic-calendar-events/'.$event->id, ['name' => 'Overwrite', 'version' => $version])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->deleteJson('/api/v1/academic-calendar-events/'.$event->id, ['version' => $version])->assertUnprocessable();
        $reader = User::factory()->create();
        $role = Role::create(['code' => 'CALENDAR_READER', 'name_key' => 'calendar.reader']);
        $role->permissions()->attach(Permission::where('code', 'academic_years.view')->first(), ['scope_type' => 'global']);
        $reader->roles()->attach($role);
        $this->actingAs($reader)->getJson('/api/v1/academic-calendar/'.$this->year->id.'/table?academic_level=fourth&locale=en')->assertOk()->assertJsonMissingPath('data.0.events.0.source_original');
        $this->postJson('/api/v1/academic-calendar-events', [])->assertForbidden();
        $this->deleteJson('/api/v1/academic-calendar-events/'.$event->id, ['version' => $version])->assertForbidden();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/academic-calendar/'.$this->year->id.'/pdf')->assertForbidden();
    }

    public function test_table_groups_multiple_exams_and_pdf_exports_all_pages_in_both_languages(): void
    {
        app(ApprovedExamCalendarImporter::class)->import();
        $this->actingAs($this->user)->getJson('/api/v1/academic-calendar/'.$this->year->id.'/table?per_page=24&locale=en')->assertOk()->assertJsonCount(24, 'data')->assertJsonPath('meta.total', 42)->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/academic-calendar/'.$this->year->id.'/table?academic_level=&locale=&page=&per_page=')->assertOk()->assertJsonPath('meta.total', 42);
        $this->getJson('/api/v1/academic-calendar/'.$this->year->id.'/table?academic_level=invalid')->assertUnprocessable();
        $rows = app(AcademicExamCalendar::class)->rows($this->year, 'all', 'en');
        $this->assertCount(2, $rows->first(fn ($r) => $r['date_label'] === '21/06/2027')['events']);
        $this->assertSame('07-10/06/2027', $rows->first(fn ($r) => $r['events'][0]['name'] === 'مناقشة مشاريع التخرج')['date_label']);
        foreach (['ar', 'en'] as $locale) {
            $response = $this->get('/api/v1/academic-calendar/'.$this->year->id.'/pdf?locale='.$locale)->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            if (getenv('CALENDAR_PDF_QA')) {
                file_put_contents(base_path('../.cache/calendar/calendar-'.$locale.'.pdf'), $response->getContent());
            }
        }
    }

    public function test_year_edit_preserves_semesters_and_prevents_excluding_linked_records(): void
    {
        $this->year->update(['semester1_start' => '2026-09-01', 'semester1_end' => '2027-01-01']);
        $this->actingAs($this->user)->putJson('/api/v1/academic-years/'.$this->year->id, ['notes' => 'Updated'])->assertOk()->assertJsonPath('data.semester1_start', '2026-09-01');
        app(ApprovedExamCalendarImporter::class)->import();
        $this->putJson('/api/v1/academic-years/'.$this->year->id, ['end_date' => '2027-06-01'])->assertUnprocessable();
        $version = app(AcademicExamCalendar::class)->recordVersion($this->year->fresh());
        $this->putJson('/api/v1/academic-years/'.$this->year->id, ['version' => $version, 'notes' => 'Newer'])->assertOk();
        $this->putJson('/api/v1/academic-years/'.$this->year->id, ['version' => $version, 'notes' => 'Stale'])->assertUnprocessable();
    }

    public function test_new_year_has_three_complete_periods_and_duplicates_or_year_moves_are_rejected(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/v1/academic-years', ['code' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-08-31', 'status' => 'planned'])->assertCreated();
        $yearId = $response->json('data.id');
        $periods = ClinicalPeriod::where('academic_year_id', $yearId)->get();
        $this->assertCount(3, $periods);
        $this->assertSame(9, ClinicalPeriodLevelDate::whereIn('clinical_period_id', $periods->pluck('id'))->count());
        $period = $periods->first();
        $this->putJson('/api/v1/clinical-periods/'.$period->id, ['academic_year_id' => $this->year->id])->assertUnprocessable();
        $this->putJson('/api/v1/clinical-periods/'.$period->id, ['code' => 'P2'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->putJson('/api/v1/clinical-periods/'.$period->id, ['sequence' => 2])->assertUnprocessable()->assertJsonValidationErrors('sequence');
        $before = $this->getJson('/api/v1/academic-calendar-overview/'.$yearId)->json('data.periods.0');
        $this->putJson('/api/v1/clinical-periods/'.$period->id, ['version' => $before['version'], 'name_ar' => 'New name'])->assertOk();
        $this->putJson('/api/v1/clinical-periods/'.$period->id, ['version' => $before['version'], 'name_ar' => 'Stale'])->assertUnprocessable();
    }
}
