<?php

namespace App\Services;

use App\Models\AcademicCalendarEvent;
use App\Models\AcademicYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ApprovedExamCalendarImporter
{
    /** Import once; later runs preserve edits and deleted entries. */
    public function import(): int
    {
        $source = json_decode(file_get_contents(database_path('data/exam_schedule_2026_2027.json')), true, flags: JSON_THROW_ON_ERROR);

        return DB::transaction(function () use ($source) {
            $year = AcademicYear::where('code', $source['academic_year'])->lockForUpdate()->firstOrFail();
            $calendar = app(AcademicExamCalendar::class);
            $created = 0;
            foreach ($source['entries'] as $item) {
                if (AcademicCalendarEvent::withTrashed()->where('academic_year_id', $year->id)->where('source_key', $item['source_key'])->exists()) {
                    continue;
                }
                $levels = implode(',', $item['affected_levels']) ?: null;
                // Adopt an exact manually entered equivalent instead of duplicating it.
                $event = AcademicCalendarEvent::withTrashed()->where('academic_year_id', $year->id)->whereNull('source_key')
                    ->where('name', $item['name'])->whereDate('start_date', $item['start_date'])->whereDate('end_date', $item['end_date'])
                    ->where('affected_levels', $levels)->first();
                if ($event) {
                    $before = $calendar->payload($event);
                    $event->update(['source_key' => $item['source_key'], 'source_original' => $item['source_original']]);
                    $calendar->audit('calendar_event.source_linked', AcademicCalendarEvent::class, $event->id, $before, $calendar->payload($event->fresh()));

                    continue;
                }
                $data = [
                    'academic_year_id' => $year->id, 'name' => $item['name'], 'event_type' => $item['event_type'],
                    'start_date' => $item['start_date'], 'end_date' => $item['end_date'], 'affected_levels' => $item['affected_levels'],
                    'show_day' => $item['show_day'], 'is_rollover' => $item['end_date'] > $year->end_date->toDateString(),
                    'suspends_clinical_training' => false,
                ];
                // Use the same date/range checks as manual calendar entry.
                $validated = $calendar->validate(new Request($data));
                $event = AcademicCalendarEvent::create($validated + ['source_key' => $item['source_key'], 'source_original' => $item['source_original']])->fresh();
                $calendar->audit('calendar_event.imported', AcademicCalendarEvent::class, $event->id, [], $calendar->payload($event));
                $created++;
            }

            return $created;
        });
    }
}
