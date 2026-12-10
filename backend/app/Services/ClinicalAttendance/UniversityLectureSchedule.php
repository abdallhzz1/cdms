<?php

namespace App\Services\ClinicalAttendance;

use App\Models\ClinicalUniversityLecture;
use App\Models\ClinicalUniversitySession;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** Provides the group-wide dates that replace ordinary clinical duty with a university lecture. */
class UniversityLectureSchedule
{
    public function datesByGroup(iterable $groupIds, ?string $from = null, ?string $to = null): Collection
    {
        $ids = collect($groupIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $dates = $ids->mapWithKeys(fn (int $id) => [$id => collect()]);
        if ($ids->isEmpty()) {
            return $dates;
        }

        ClinicalUniversityLecture::query()
            ->whereIn('student_group_id', $ids)
            ->where('is_active', true)
            ->when($from, fn ($query) => $query->whereDate('ends_on', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('starts_on', '<=', $to))
            ->get(['id', 'student_group_id', 'weekday', 'starts_on', 'ends_on'])
            ->each(function (ClinicalUniversityLecture $lecture) use (&$dates, $from, $to): void {
                $scheduled = collect($lecture->scheduledDates())
                    ->filter(fn (string $date) => (! $from || $date >= $from) && (! $to || $date <= $to));
                $dates[$lecture->student_group_id] = $dates[$lecture->student_group_id]->concat($scheduled);
            });

        ClinicalUniversitySession::query()
            ->with('lecture:id,student_group_id')
            ->whereHas('lecture', fn ($query) => $query->whereIn('student_group_id', $ids))
            ->when($from, fn ($query) => $query->whereDate('session_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('session_date', '<=', $to))
            ->get(['id', 'clinical_university_lecture_id', 'session_date'])
            ->each(function (ClinicalUniversitySession $session) use (&$dates): void {
                $groupId = $session->lecture?->student_group_id;
                if ($groupId) {
                    $dates[$groupId] = $dates[$groupId]->push($session->session_date->toDateString());
                }
            });

        return $dates->map(fn (Collection $items) => $items->unique()->sort()->values());
    }

    public function hasUniversityLectureOrSession(int $groupId, string $date): bool
    {
        $weekday = strtolower(Carbon::parse($date)->format('l'));
        $planned = ClinicalUniversityLecture::query()
            ->where('student_group_id', $groupId)
            ->where('is_active', true)
            ->where('weekday', $weekday)
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->exists();

        return $planned || ClinicalUniversitySession::query()
            ->whereDate('session_date', $date)
            ->whereHas('lecture', fn ($query) => $query->where('student_group_id', $groupId))
            ->exists();
    }

    public function groupIdsWithUniversityLectureOn(string $date): Collection
    {
        $weekday = strtolower(Carbon::parse($date)->format('l'));
        $planned = ClinicalUniversityLecture::query()
            ->where('is_active', true)
            ->where('weekday', $weekday)
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->pluck('student_group_id');
        $recorded = ClinicalUniversitySession::query()
            ->with('lecture:id,student_group_id')
            ->whereDate('session_date', $date)
            ->get(['id', 'clinical_university_lecture_id'])
            ->pluck('lecture.student_group_id');

        return $planned->merge($recorded)->filter()->map(fn ($id) => (int) $id)->unique()->values();
    }
}
