<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\V1\StoreAcademicYearRequest;
use App\Http\Requests\V1\UpdateAcademicYearRequest;
use App\Http\Resources\V1\AcademicYearResource;
use App\Http\Responses\ApiResponse;
use App\Models\AcademicCalendarEvent;
use App\Models\AcademicYear;
use App\Models\ClinicalPeriod;
use App\Models\Rotation;
use App\Services\AcademicExamCalendar;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Academic Years — CRUD foundation.
 *
 * Business rule: only one academic year should have is_current = true.
 * When a new "current" year is set, the store/update methods clear the flag
 * on existing rows within a transaction.
 */
class AcademicYearController extends Controller
{
    /**
     * GET /api/v1/academic-years
     * Permission: academic_years.view
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $years = AcademicYear::query()
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('current'), fn ($q) => $q->where('is_current', true))
            ->orderByDesc('start_date')
            ->paginate($request->integer('per_page') ?: 20);

        return ApiResponse::success(
            AcademicYearResource::collection($years),
            null,
            [
                'current_page' => $years->currentPage(),
                'last_page' => $years->lastPage(),
                'total' => $years->total(),
                'per_page' => $years->perPage(),
            ]
        );
    }

    /**
     * POST /api/v1/academic-years
     * Permission: academic_years.manage
     */
    public function store(StoreAcademicYearRequest $request): JsonResponse
    {
        $data = $request->validated();

        $year = DB::transaction(function () use ($data) {
            AcademicYear::query()->orderBy('id')->lockForUpdate()->get();
            if (($data['is_current'] ?? false) && $data['status'] === 'closed') {
                throw ValidationException::withMessages(['status' => [__('academic_calendar.current_closed')]]);
            }
            if (! empty($data['is_current'])) {
                foreach (AcademicYear::where('is_current', true)->get() as $previous) {
                    app(AcademicExamCalendar::class)->audit('academic_year.current_changed', AcademicYear::class, $previous->id,
                        ['is_current' => true], ['is_current' => false], auth()->id());
                }
                AcademicYear::where('is_current', true)->update(['is_current' => false]);
            }

            $year = AcademicYear::create($data);
            $this->createDefaultClinicalPeriods($year);
            app(AcademicExamCalendar::class)->audit('academic_year.created', AcademicYear::class, $year->id, [], $year->fresh()->toArray(), auth()->id());

            return $year->fresh();
        });

        return ApiResponse::success(
            new AcademicYearResource($year),
            'Academic year created.',
            [],
            201
        );
    }

    /**
     * GET /api/v1/academic-years/{academic_year}
     * Permission: academic_years.view
     */
    public function show(AcademicYear $academic_year): JsonResponse
    {
        return ApiResponse::success(new AcademicYearResource($academic_year));
    }

    /**
     * PUT /api/v1/academic-years/{academic_year}
     * Permission: academic_years.manage
     */
    public function update(UpdateAcademicYearRequest $request, AcademicYear $academic_year): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($data, $academic_year) {
            AcademicYear::query()->orderBy('id')->lockForUpdate()->get();
            $academic_year->refresh();
            $calendar = app(AcademicExamCalendar::class);
            if (isset($data['version']) && ! hash_equals($calendar->recordVersion($academic_year), $data['version'])) {
                throw ValidationException::withMessages(['version' => [__('academic_calendar.changed')]]);
            }
            unset($data['version']);
            $current = $data['is_current'] ?? $academic_year->is_current;
            if ($current && ($data['status'] ?? $academic_year->status) === 'closed') {
                throw ValidationException::withMessages(['status' => [__('academic_calendar.current_closed')]]);
            }
            if ($academic_year->is_current && ! $current) {
                throw ValidationException::withMessages(['is_current' => [__('academic_calendar.unset_current')]]);
            }
            $start = $data['start_date'] ?? $academic_year->start_date->toDateString();
            $end = $data['end_date'] ?? $academic_year->end_date->toDateString();
            if ($start !== $academic_year->start_date->toDateString() || $end !== $academic_year->end_date->toDateString()) {
                $out = fn ($query) => $query->where('start_date', '<', $start)->orWhere('end_date', '>', $end);
                $periodsOutside = $academic_year->clinicalPeriods()->where($out)->exists();
                $rotationsOutside = Rotation::where('academic_year_id', $academic_year->id)->where($out)->exists();
                $rolloverEnd = Carbon::parse($end)->addYear()->toDateString();
                $eventsOutside = AcademicCalendarEvent::where('academic_year_id', $academic_year->id)->where(function ($query) use ($start, $end, $rolloverEnd) {
                    $query->where('start_date', '<', $start)
                        ->orWhere(fn ($ordinary) => $ordinary->where('is_rollover', false)->where('end_date', '>', $end))
                        ->orWhere(fn ($nextYear) => $nextYear->where('is_rollover', true)->where('end_date', '>', $rolloverEnd));
                })->exists();
                if ($periodsOutside || $rotationsOutside || $eventsOutside) {
                    throw ValidationException::withMessages(['start_date' => [__('academic_calendar.year_in_use')]]);
                }
            }
            $before = $academic_year->toArray();
            if (! empty($data['is_current'])) {
                foreach (AcademicYear::where('is_current', true)->whereKeyNot($academic_year->id)->get() as $previous) {
                    $calendar->audit('academic_year.current_changed', AcademicYear::class, $previous->id, ['is_current' => true], ['is_current' => false], auth()->id());
                }
                AcademicYear::where('is_current', true)
                    ->where('id', '!=', $academic_year->id)
                    ->update(['is_current' => false]);
            }

            $academic_year->update($data);
            $calendar->audit('academic_year.updated', AcademicYear::class, $academic_year->id, $before, $academic_year->fresh()->toArray(), auth()->id());
        });

        return ApiResponse::success(new AcademicYearResource($academic_year->fresh()));
    }

    private function createDefaultClinicalPeriods(AcademicYear $year): void
    {
        $yearStart = Carbon::parse($year->start_date);
        $yearEnd = Carbon::parse($year->end_date);

        foreach ([1, 2, 3] as $sequence) {
            $start = $yearStart->copy()->addWeeks(($sequence - 1) * 12);
            if ($start->gt($yearEnd)) {
                break;
            }
            $end = $start->copy()->addWeeks(12)->subDay();
            if ($end->gt($yearEnd)) {
                $end = $yearEnd->copy();
            }

            $period = ClinicalPeriod::create([
                'academic_year_id' => $year->id,
                'code' => 'P'.$sequence,
                'name_ar' => 'الفترة السريرية '.$sequence,
                'name_en' => 'Clinical Period '.$sequence,
                'sequence' => $sequence,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'weeks_count' => min(12, max(1, (int) ceil($start->diffInDays($end->copy()->addDay()) / 7))),
                'status' => $year->is_current ? 'active' : 'planned',
            ]);
            foreach (['fourth', 'fifth', 'sixth'] as $level) {
                $period->levelDates()->create(['academic_level' => $level, 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'weeks_count' => $period->weeks_count]);
            }
        }
    }
}
