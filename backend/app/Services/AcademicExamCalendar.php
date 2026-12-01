<?php

namespace App\Services;

use App\Models\AcademicCalendarEvent;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcademicExamCalendar
{
    public const LEVELS = ['third', 'fourth', 'fifth', 'sixth'];

    public function recordVersion(Model $model): string
    {
        $values = $model->getRawOriginal();
        ksort($values);

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public function version(AcademicCalendarEvent $event): string
    {
        return hash('sha256', json_encode([$event->id, $event->only($event->getFillable()), $event->updated_at?->toISOString()], JSON_THROW_ON_ERROR));
    }

    public function payload(AcademicCalendarEvent $event): array
    {
        return [
            'id' => $event->id, 'academic_year_id' => $event->academic_year_id,
            'name' => $event->name, 'event_type' => $event->event_type,
            'start_date' => $event->start_date?->toDateString(), 'end_date' => $event->end_date?->toDateString(),
            'affected_levels' => $event->affected_levels ? explode(',', $event->affected_levels) : [],
            'suspends_clinical_training' => $event->suspends_clinical_training,
            'show_day' => $event->show_day, 'is_rollover' => $event->is_rollover,
            'notes' => $event->notes, 'imported' => $event->source_key !== null,
            'version' => $this->version($event),
        ];
    }

    public function validate(Request $request, ?AcademicCalendarEvent $event = null): array
    {
        $required = $event ? 'sometimes' : 'required';
        $data = $request->validate([
            'academic_year_id' => [$required, 'integer', 'exists:academic_years,id'],
            'name' => [$required, 'string', 'max:255'],
            'event_type' => [$required, Rule::in(['rotation', 'exam', 'holiday', 'break', 'registration', 'graduation', 'other'])],
            'start_date' => [$required, 'date_format:Y-m-d'], 'end_date' => [$required, 'date_format:Y-m-d'],
            'affected_levels' => ['nullable', 'array', 'max:4'], 'affected_levels.*' => ['distinct', Rule::in(self::LEVELS)],
            'show_day' => ['sometimes', 'boolean'], 'is_rollover' => ['sometimes', 'boolean'],
            'suspends_clinical_training' => ['sometimes', 'boolean'], 'notes' => ['nullable', 'string', 'max:3000'],
            'version' => [$event ? 'required' : 'sometimes', 'string', 'size:64'],
        ]);
        if ($event && (! hash_equals($this->version($event), $data['version']))) {
            throw ValidationException::withMessages(['version' => [__('academic_calendar.changed')]]);
        }
        unset($data['version']);
        $yearId = (int) ($data['academic_year_id'] ?? $event?->academic_year_id);
        if ($event && $yearId !== (int) $event->academic_year_id) {
            throw ValidationException::withMessages(['academic_year_id' => [__('academic_calendar.move_event')]]);
        }
        $year = AcademicYear::whereKey($yearId)->lockForUpdate()->firstOrFail();
        $start = $data['start_date'] ?? $event?->start_date->toDateString();
        $end = $data['end_date'] ?? $event?->end_date->toDateString();
        if ($end < $start) {
            throw ValidationException::withMessages(['end_date' => [__('academic_calendar.date_order')]]);
        }
        $rollover = $data['is_rollover'] ?? $event?->is_rollover ?? false;
        $suspends = $data['suspends_clinical_training'] ?? $event?->suspends_clinical_training ?? false;
        if ($start < $year->start_date->toDateString() || ($end > $year->end_date->toDateString() && (! $rollover || $suspends))
            || ($rollover && $end > $year->end_date->copy()->addYear()->toDateString())) {
            throw ValidationException::withMessages(['start_date' => [__('academic_calendar.year_bounds')]]);
        }
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
            if ($data['name'] === '') {
                throw ValidationException::withMessages(['name' => [__('academic_calendar.name_required')]]);
            }
        }
        if (array_key_exists('affected_levels', $data)) {
            $data['affected_levels'] = empty($data['affected_levels']) ? null : implode(',', array_filter(self::LEVELS, fn ($level) => in_array($level, $data['affected_levels'], true)));
        }

        return $data;
    }

    public function events(AcademicYear $year, string $level = 'all'): Collection
    {
        return AcademicCalendarEvent::where('academic_year_id', $year->id)->orderBy('start_date')->orderBy('id')->get()
            ->filter(fn ($event) => $level === 'all' || ! $event->affected_levels || in_array($level, explode(',', $event->affected_levels), true))->values();
    }

    public function rows(AcademicYear $year, string $level, string $locale): Collection
    {
        return $this->events($year, $level)->groupBy(fn ($event) => $event->start_date->toDateString().'|'.$event->end_date->toDateString().'|'.(int) $event->show_day)
            ->flatMap(function ($events) use ($locale) {
                return $events->chunk(6)->map(function ($items) use ($locale) {
                    $first = $items->first();
                    $start = $first->start_date->copy()->locale($locale);
                    $end = $first->end_date->copy()->locale($locale);

                    return [
                        'key' => implode('-', $items->pluck('id')->all()),
                        'date_label' => $this->dateRange($start, $end),
                        'day_label' => $start->translatedFormat('l').($start->eq($end) ? '' : ' - '.$end->translatedFormat('l')),
                        'show_day' => $first->show_day,
                        'events' => $items->map(fn ($event) => $this->payload($event))->values(),
                    ];
                });
            })->values();
    }

    public function dateRange(Carbon $start, Carbon $end): string
    {
        if ($start->eq($end)) {
            return $start->format('d/m/Y');
        }
        if ($start->format('Y-m') === $end->format('Y-m')) {
            return $start->format('d').'-'.$end->format('d/m/Y');
        }
        if ($start->year === $end->year) {
            return $start->format('d/m').'-'.$end->format('d/m/Y');
        }

        return $start->format('d/m/Y').' - '.$end->format('d/m/Y');
    }

    public function audit(string $action, string $type, int $id, array $before, array $after, ?int $actor = null): void
    {
        AuditLog::create(['user_id' => $actor, 'entity_type' => $type, 'entity_id' => $id, 'action' => $action,
            'changes' => ['before' => $before, 'after' => $after]]);
    }
}
