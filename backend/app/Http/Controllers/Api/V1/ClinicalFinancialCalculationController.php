<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AcademicYear;
use App\Models\ClinicalPeriod;
use App\Models\CourseScheduleCell;
use App\Models\DistributionVersion;
use App\Models\TrainingSite;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Services\Distribution\ClinicalWorkplaceSchedule;
use App\Services\SupervisorWorkScheduleService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClinicalFinancialCalculationController extends Controller
{
    public function index(Request $request, ClinicalScheduleDateCalculator $dates, ClinicalWorkplaceSchedule $workplaces, SupervisorWorkScheduleService $workSchedules): JsonResponse
    {
        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'clinical_period_id' => ['nullable', 'string', 'regex:/^(all|[1-9][0-9]*)$/'],
        ]);

        // Both tables have a `status` column. Qualify joined filters to avoid
        // SQLSTATE[23000]/1052 when loading the year and period selectors.
        $published = DistributionVersion::query()
            ->where('distribution_versions.status', 'published')
            ->where('distribution_versions.is_current', true);
        $yearIds = (clone $published)->join('rotations', 'rotations.id', '=', 'distribution_versions.rotation_id')
            ->whereNotNull('rotations.clinical_period_id')->distinct()->pluck('rotations.academic_year_id');
        $years = AcademicYear::whereIn('id', $yearIds)->orderByDesc('start_date')->get(['id', 'code', 'is_current']);
        $yearId = (int) ($filters['academic_year_id'] ?? ($years->firstWhere('is_current', true)?->id ?? $years->first()?->id ?? 0));

        $periodIds = (clone $published)->join('rotations', 'rotations.id', '=', 'distribution_versions.rotation_id')
            ->where('rotations.academic_year_id', $yearId)->whereNotNull('rotations.clinical_period_id')
            ->distinct()->pluck('rotations.clinical_period_id');
        $periods = ClinicalPeriod::whereIn('id', $periodIds)->orderBy('sequence')->get(['id', 'name_ar', 'name_en', 'start_date', 'end_date', 'sequence']);
        $today = now()->toDateString();
        $currentPeriod = $periods->first(fn ($period) => $period->start_date?->toDateString() <= $today && $period->end_date?->toDateString() >= $today);
        $requestedPeriod = $filters['clinical_period_id'] ?? null;
        $periodId = $requestedPeriod === 'all' ? 'all' : (int) ($requestedPeriod ?? ($currentPeriod?->id ?? $periods->first()?->id ?? 0));
        if ($periodId !== 'all' && $periodId && ! $periods->contains('id', $periodId)) {
            $periodId = (int) ($periods->first()?->id ?? 0);
        }

        if (! $yearId || $periods->isEmpty()) {
            return ApiResponse::success(['years' => $years, 'periods' => $periods,
                'selection' => ['academic_year_id' => $yearId ?: null, 'clinical_period_id' => $periodId ?: null], 'supervisors' => []]);
        }

        $versions = (clone $published)->whereHas('rotation', fn ($query) => $query
            ->where('academic_year_id', $yearId)->whereNotNull('clinical_period_id')
            ->when($periodId !== 'all', fn ($rotation) => $rotation->where('clinical_period_id', $periodId)))
            ->with(['rotation.course:id,code,name_ar,name_en', 'rotation.clinicalPeriod:id,name_ar,name_en', 'breaks'])->get()->keyBy('id');
        $sites = TrainingSite::query()->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $cells = CourseScheduleCell::query()->whereIn('distribution_version_id', $versions->keys())
            ->whereHas('courseScheduleRow', fn ($query) => $query->where('row_type', 'doctor'))
            ->with(['courseScheduleRow.person:id,full_name_ar,full_name_en',
                'courseScheduleRow.person.availabilities:id,person_id',
                'courseScheduleRow.supervisorLinks.person:id,full_name_ar,full_name_en',
                'courseScheduleRow.supervisorLinks.person.availabilities:id,person_id',
                'rotationBlock:id,rotation_id,from_week,to_week'])
            ->get()->unique(fn ($cell) => implode(':', [$cell->distribution_version_id, $cell->course_schedule_row_id, $cell->rotation_block_id, $cell->training_site_id]));

        $results = [];
        $scheduleCache = [];
        foreach ($cells as $cell) {
            $version = $versions->get($cell->distribution_version_id);
            $row = $cell->courseScheduleRow;
            $block = $cell->rotationBlock;
            if (! $version?->rotation || ! $row || ! $block) continue;

            $supervisors = $row->supervisorLinks->isNotEmpty()
                ? $row->supervisorLinks->map(fn ($link) => ['person' => $link->person, 'weekdays' => $link->weekdays])
                : collect([['person' => $row->person, 'weekdays' => null]]);
            $siteIds = $row->workplace_schedule['site_ids'] ?? [(int) ($cell->training_site_id ?: $row->training_site_id)];

            foreach ($supervisors as $supervisor) {
                $person = $supervisor['person'];
                if (! $person) continue;
                $personId = (int) $person->id;
                $results[$personId] ??= ['id' => $personId, 'name_ar' => $person->full_name_ar,
                    'name_en' => $person->full_name_en, 'weeks' => []];

                foreach ($siteIds as $siteId) {
                    $siteId = (int) $siteId;
                    if (! $siteId) continue;
                    // Older rows can lack both weekday links and a recorded work schedule.
                    // Keep their assigned week visible without inventing seven payable days.
                    $hasKnownDays = (bool) ($row->workplace_schedule || $supervisor['weekdays'] || $person->availabilities->isNotEmpty());
                    if ($hasKnownDays && ! $row->workplace_schedule) {
                        $scheduleCache[$personId] ??= $workSchedules->schedules($person);
                    }
                    $scheduled = $hasKnownDays ? $workplaces->rowSiteDates($row, $person, $version, $block, $siteId, $supervisor['weekdays'], $scheduleCache[$personId] ?? null) : [];
                    foreach (range((int) $block->from_week, (int) $block->to_week) as $weekNumber) {
                        $start = $dates->calculateClinicalBlockStartDate($version->rotation->start_date, $weekNumber, $version->breaks);
                        $end = $dates->calculateClinicalBlockEndDate($version->rotation->start_date, $weekNumber, $version->breaks);
                        $weekKey = $start.'|'.$end;
                        $week = &$results[$personId]['weeks'][$weekKey];
                        $week ??= ['start_date' => $start, 'end_date' => $end, 'week_numbers' => [], 'days' => [], 'courses' => [], 'periods' => []];
                        $week['week_numbers'][$weekNumber] = $weekNumber;
                        $period = $version->rotation->clinicalPeriod;
                        if ($period) $week['periods'][$period->id] = $period->only('id', 'name_ar', 'name_en');
                        $course = $version->rotation->course;
                        if ($course) $week['courses'][$course->id] = $course->only('id', 'code', 'name_ar', 'name_en');
                        foreach ($scheduled as $date) {
                            if ($date < $start || $date > $end) continue;
                            if ($supervisor['weekdays'] && ! in_array(strtolower(Carbon::parse($date)->format('l')), $supervisor['weekdays'], true)) continue;
                            $week['days'][$date] ??= ['date' => $date, 'sites' => [], 'courses' => []];
                            $site = $sites->get($siteId);
                            if ($site) $week['days'][$date]['sites'][$siteId] = $site->only('id', 'name_ar', 'name_en');
                            if ($course) $week['days'][$date]['courses'][$course->id] = $course->only('id', 'code', 'name_ar', 'name_en');
                        }
                        unset($week);
                    }
                }
            }
        }

        $supervisors = collect($results)->map(function ($person) use ($today) {
            $weeks = collect($person['weeks'])->sortKeys()->map(function ($week) use ($today) {
                $week['days'] = collect($week['days'])->sortKeys()->map(function ($day) {
                    $day['sites'] = array_values($day['sites']);
                    $day['courses'] = array_values($day['courses']);
                    return $day;
                })->values()->all();
                $week['courses'] = array_values($week['courses']);
                $week['periods'] = array_values($week['periods']);
                ksort($week['week_numbers']);
                $week['week_numbers'] = array_values($week['week_numbers']);
                $week['days_count'] = count($week['days']);
                $week['state'] = $week['end_date'] < $today ? 'past' : ($week['start_date'] > $today ? 'upcoming' : 'current');
                return $week;
            })->values();
            $person['weeks'] = $weeks->all();
            $person['weeks_count'] = $weeks->count();
            $person['days_count'] = $weeks->sum('days_count');
            return $person;
        })->sortBy('name_ar')->values();

        return ApiResponse::success(['years' => $years, 'periods' => $periods,
            'selection' => ['academic_year_id' => $yearId, 'clinical_period_id' => $periodId],
            'supervisors' => $supervisors]);
    }
}
