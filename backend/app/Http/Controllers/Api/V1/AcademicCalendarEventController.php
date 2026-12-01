<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\AcademicYearResource;
use App\Http\Responses\ApiResponse;
use App\Models\AcademicCalendarEvent;
use App\Models\AcademicYear;
use App\Models\ClinicalPeriod;
use App\Models\ClinicalPeriodLevelDate;
use App\Services\AcademicExamCalendar;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcademicCalendarEventController extends Controller
{
    public function __construct(private AcademicExamCalendar $calendar) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $events = AcademicCalendarEvent::query()->when($request->integer('academic_year_id'), fn ($q, $id) => $q->where('academic_year_id', $id))
            ->orderBy('start_date')->orderBy('id')->paginate($request->integer('per_page') ?: 25);

        return ApiResponse::success($events->getCollection()->map(fn ($event) => $this->calendar->payload($event)), null,
            ['current_page' => $events->currentPage(), 'last_page' => $events->lastPage(), 'total' => $events->total()]);
    }

    public function overview(AcademicYear $academicYear): JsonResponse
    {
        return ApiResponse::success([
            'academic_year' => (new AcademicYearResource($academicYear))->resolve(),
            'periods' => $academicYear->clinicalPeriods()->with('levelDates')->orderBy('sequence')->get()
                ->map(fn (ClinicalPeriod $period) => $this->periodPayload($period)),
        ]);
    }

    public function table(Request $request, AcademicYear $academicYear): JsonResponse
    {
        $request->validate(['academic_level' => ['nullable', Rule::in(['all', ...AcademicExamCalendar::LEVELS])], 'locale' => ['nullable', Rule::in(['ar', 'en'])],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:50']]);
        $rows = $this->calendar->rows($academicYear, $request->query('academic_level') ?: 'all', $request->query('locale') ?: app()->getLocale());
        $page = $request->integer('page') ?: 1;
        $size = $request->integer('per_page') ?: 24;

        return ApiResponse::success($rows->slice(($page - 1) * $size, $size)->values(), null,
            ['current_page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / $size)), 'total' => $rows->count(), 'per_page' => $size]);
    }

    public function pdf(Request $request, AcademicYear $academicYear)
    {
        $data = $request->validate(['academic_level' => ['nullable', Rule::in(['all', ...AcademicExamCalendar::LEVELS])], 'locale' => ['nullable', Rule::in(['ar', 'en'])]]);
        $locale = $data['locale'] ?? app()->getLocale();
        $level = $data['academic_level'] ?? 'all';

        return Pdf::loadView('reports.academic_exam_calendar', ['year' => $academicYear, 'locale' => $locale, 'level' => $level,
            'rows' => $this->calendar->rows($academicYear, $level, $locale)])
            ->setPaper('a4', 'portrait')->setOptions(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'fontHeightRatio' => 0.75])
            ->download('exam-calendar-'.str_replace('/', '-', $academicYear->code).'-'.$level.'-'.$locale.'.pdf');
    }

    public function store(Request $request): JsonResponse
    {
        $event = DB::transaction(function () use ($request) {
            $data = $this->calendar->validate($request);
            AcademicYear::whereKey($data['academic_year_id'])->lockForUpdate()->firstOrFail();
            $event = AcademicCalendarEvent::create($data)->fresh();
            $this->calendar->audit('calendar_event.created', AcademicCalendarEvent::class, $event->id, [], $this->calendar->payload($event), $request->user()->id);

            return $event;
        });

        return ApiResponse::success($this->calendar->payload($event), null, [], 201);
    }

    public function update(Request $request, AcademicCalendarEvent $event): JsonResponse
    {
        $saved = DB::transaction(function () use ($request, $event) {
            AcademicYear::whereKey($event->academic_year_id)->lockForUpdate()->firstOrFail();
            $saved = AcademicCalendarEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $data = $this->calendar->validate($request, $saved);
            $before = $this->calendar->payload($saved);
            $saved->update($data);
            $saved->refresh();
            $this->calendar->audit('calendar_event.updated', AcademicCalendarEvent::class, $saved->id, $before, $this->calendar->payload($saved), $request->user()->id);

            return $saved;
        });

        return ApiResponse::success($this->calendar->payload($saved));
    }

    public function destroy(Request $request, AcademicCalendarEvent $event): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'string', 'size:64']]);
        DB::transaction(function () use ($request, $event, $data) {
            AcademicYear::whereKey($event->academic_year_id)->lockForUpdate()->firstOrFail();
            $saved = AcademicCalendarEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->calendar->version($saved), $data['version'])) {
                throw ValidationException::withMessages(['version' => [__('academic_calendar.changed')]]);
            }
            $before = $this->calendar->payload($saved);
            $saved->delete();
            $this->calendar->audit('calendar_event.deleted', AcademicCalendarEvent::class, $saved->id, $before, [], $request->user()->id);
        });

        return ApiResponse::success(null);
    }

    public function storePeriod(Request $request): JsonResponse
    {
        $period = DB::transaction(function () use ($request) {
            [$data, $levelDates] = $this->validatedPeriodData($request);
            $period = ClinicalPeriod::create($data);
            $this->syncLevelDates($period, $levelDates);
            $this->calendar->audit('clinical_period.created', ClinicalPeriod::class, $period->id, [], $this->periodPayload($period), $request->user()->id);

            return $period;
        });

        return ApiResponse::success($this->periodPayload($period), null, [], 201);
    }

    public function updatePeriod(Request $request, ClinicalPeriod $period): JsonResponse
    {
        DB::transaction(function () use ($period, $request) {
            AcademicYear::whereKey($period->academic_year_id)->lockForUpdate()->firstOrFail();
            $period->refresh();
            [$data, $levelDates] = $this->validatedPeriodData($request, $period);
            $before = $this->periodPayload($period);
            $period->update($data);
            $this->syncLevelDates($period, $levelDates);
            $this->calendar->audit('clinical_period.updated', ClinicalPeriod::class, $period->id, $before, $this->periodPayload($period->fresh()), $request->user()->id);
        });

        return ApiResponse::success($this->periodPayload($period->fresh()));
    }

    public function destroyPeriod(Request $request, ClinicalPeriod $period): JsonResponse
    {
        $data = $request->validate(['version' => ['nullable', 'string', 'size:64']]);
        DB::transaction(function () use ($request, $period, $data) {
            AcademicYear::whereKey($period->academic_year_id)->lockForUpdate()->firstOrFail();
            $period->refresh();
            if (isset($data['version']) && ! hash_equals($this->periodPayload($period)['version'], $data['version'])) {
                throw ValidationException::withMessages(['version' => [__('academic_calendar.changed')]]);
            }
            if ($period->rotations()->exists()) {
                throw ValidationException::withMessages(['period' => [__('academic_calendar.period_used')]]);
            }
            $before = $this->periodPayload($period);
            $period->delete();
            $this->calendar->audit('clinical_period.deleted', ClinicalPeriod::class, $period->id, $before, [], $request->user()->id);
        });

        return ApiResponse::success(null);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}
     */
    private function validatedPeriodData(Request $request, ?ClinicalPeriod $period = null): array
    {
        $required = $period ? 'sometimes' : 'required';
        $data = $request->validate([
            'version' => ['nullable', 'string', 'size:64'],
            'academic_year_id' => [$required, 'integer', 'exists:academic_years,id'],
            'code' => [$required, 'string', 'max:20'],
            'name_ar' => [$required, 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'sequence' => [$required, 'integer', 'min:1', 'max:10'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'weeks_count' => ['nullable', 'integer', 'min:1', 'max:52'],
            'status' => [$required, Rule::in(['planned', 'active', 'closed'])],
            'notes' => ['nullable', 'string', 'max:3000'],
            'level_dates' => ['nullable', 'array', 'size:3'],
            'level_dates.*.academic_level' => ['required_with:level_dates', 'string', 'distinct', Rule::in(['fourth', 'fifth', 'sixth'])],
            'level_dates.*.start_date' => ['required_with:level_dates', 'date'],
            'level_dates.*.end_date' => ['required_with:level_dates', 'date'],
            'level_dates.*.weeks_count' => ['required_with:level_dates', 'integer', 'min:1', 'max:52'],
        ]);
        $yearId = (int) ($data['academic_year_id'] ?? $period?->academic_year_id);
        if ($period && (int) $period->academic_year_id !== $yearId) {
            throw ValidationException::withMessages(['academic_year_id' => [__('academic_calendar.period_move')]]);
        }
        $year = AcademicYear::whereKey($yearId)->lockForUpdate()->firstOrFail();
        if ($period && isset($data['version']) && ! hash_equals($this->periodPayload($period)['version'], $data['version'])) {
            throw ValidationException::withMessages(['version' => [__('academic_calendar.changed')]]);
        }
        foreach (['code', 'sequence'] as $field) {
            $value = $data[$field] ?? $period?->$field;
            if (ClinicalPeriod::where('academic_year_id', $yearId)->where($field, $value)->when($period, fn ($q) => $q->whereKeyNot($period->id))->exists()) {
                throw ValidationException::withMessages([$field => [__('academic_calendar.period_duplicate')]]);
            }
        }

        $levelDates = collect($data['level_dates'] ?? []);
        if ($levelDates->isEmpty() && $period) {
            $period->loadMissing('levelDates');
            $levelDates = $period->levelDates->map(fn ($item) => [
                'academic_level' => $item->academic_level,
                'start_date' => $item->start_date->toDateString(),
                'end_date' => $item->end_date->toDateString(),
                'weeks_count' => $item->weeks_count,
            ]);
        }
        if ($levelDates->isEmpty() && ! empty($data['start_date']) && ! empty($data['end_date']) && ! empty($data['weeks_count'])) {
            $levelDates = collect(['fourth', 'fifth', 'sixth'])->map(fn ($level) => [
                'academic_level' => $level,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'weeks_count' => $data['weeks_count'],
            ]);
        }
        if ($levelDates->count() !== 3 || $levelDates->pluck('academic_level')->sort()->values()->all() !== ['fifth', 'fourth', 'sixth']) {
            throw ValidationException::withMessages(['level_dates' => [__('academic_calendar.period_dates_required')]]);
        }

        $normalized = [];
        foreach ($levelDates as $index => $item) {
            $start = Carbon::parse($item['start_date'])->startOfDay();
            $end = Carbon::parse($item['end_date'])->startOfDay();
            $weeks = (int) $item['weeks_count'];
            $key = "level_dates.{$index}.start_date";
            if ($end->lt($start)) {
                throw ValidationException::withMessages([$key => [__('academic_calendar.date_order')]]);
            }
            if ($start->lt($year->start_date) || $end->gt($year->end_date)) {
                throw ValidationException::withMessages([$key => [__('academic_calendar.period_bounds')]]);
            }
            if ($start->copy()->addWeeks($weeks)->subDay()->gt($end)) {
                throw ValidationException::withMessages(["level_dates.{$index}.weeks_count" => [__('academic_calendar.period_weeks')]]);
            }

            $overlap = ClinicalPeriodLevelDate::query()
                ->where('academic_level', $item['academic_level'])
                ->whereHas('clinicalPeriod', fn ($query) => $query->where('academic_year_id', $yearId)
                    ->when($period, fn ($periodQuery) => $periodQuery->whereKeyNot($period->id)))
                ->whereDate('start_date', '<=', $end->toDateString())
                ->whereDate('end_date', '>=', $start->toDateString())
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages([$key => [__('academic_calendar.period_overlap')]]);
            }
            $normalized[] = [
                'academic_level' => $item['academic_level'],
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'weeks_count' => $weeks,
            ];
        }

        $starts = collect($normalized)->pluck('start_date');
        $ends = collect($normalized)->pluck('end_date');
        $data['start_date'] = $starts->min();
        $data['end_date'] = $ends->max();
        $data['weeks_count'] = collect($normalized)->max('weeks_count');
        unset($data['level_dates'], $data['version']);

        return [$data, $normalized];
    }

    private function syncLevelDates(ClinicalPeriod $period, array $levelDates): void
    {
        foreach ($levelDates as $item) {
            $period->levelDates()->updateOrCreate(
                ['academic_level' => $item['academic_level']],
                $item,
            );
        }
        $period->unsetRelation('levelDates');
    }

    private function periodPayload(ClinicalPeriod $period): array
    {
        $period->loadMissing('levelDates');
        $levelDates = $period->levelDates->map(fn ($item) => [
            'academic_level' => $item->academic_level,
            'start_date' => $item->start_date?->toDateString(),
            'end_date' => $item->end_date?->toDateString(),
            'weeks_count' => $item->weeks_count,
        ])->sortBy(fn ($item) => array_search($item['academic_level'], ['fourth', 'fifth', 'sixth'], true))->values();

        $payload = [
            'id' => $period->id,
            'academic_year_id' => $period->academic_year_id,
            'code' => $period->code,
            'name_ar' => $period->name_ar,
            'name_en' => $period->name_en,
            'sequence' => $period->sequence,
            'start_date' => $period->start_date?->toDateString(),
            'end_date' => $period->end_date?->toDateString(),
            'weeks_count' => $period->weeks_count,
            'status' => $period->status,
            'notes' => $period->notes,
            'level_dates' => $levelDates,
        ];
        $payload['version'] = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
        $payload['rotations_count'] = $period->rotations_count ?? $period->rotations()->count();

        return $payload;
    }
}
