<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ClinicalReviewEntry
{
    public function mayCorrectSupervisor(User $user): bool
    {
        return Gate::forUser($user)->allows('permission', ['assessment.correct_supervisor']);
    }

    public function canEdit(object $record, ?int $userId, bool $correctSupervisor = false): bool
    {
        $own = $userId && ($record->recording_source ?? null) === 'review'
            && (int) ($record->recorded_by_user_id ?? 0) === $userId
            && in_array($record->status ?? 'submitted', ['draft', 'returned', 'submitted'], true);
        // Legacy marks without recorder evidence may be corrected, never claimed as one's own entry.
        $supervisor = $userId && $correctSupervisor && in_array($record->recording_source ?? null, [null, 'supervisor'], true)
            && in_array($record->status ?? 'submitted', ['submitted', 'approved'], true);
        return ($own || $supervisor) && ! ($record->superseded_at ?? null);
    }

    public function revision(object $record): string
    {
        return hash('sha256', json_encode([
            (int) $record->id, $record->score === null ? null : (float) $record->score, (float) $record->max_score,
            $record->status ?? null, (string) $record->updated_at,
            (int) ($record->recorded_by_user_id ?? 0), $record->recording_source ?? null,
            (string) ($record->superseded_at ?? ''),
        ]));
    }

    public function assertEditable(object $record, ?int $userId, ?string $revision, bool $correctSupervisor = false): void
    {
        abort_unless($this->canEdit($record, $userId, $correctSupervisor), 403, app()->getLocale() === 'ar'
            ? 'يمكنك تعديل التقييمات التي أدخلتها أنت فقط، ولا يمكنك تعديل تقييم المشرف أو مستخدم آخر.'
            : 'You may only edit assessments you entered yourself, not a supervisor or another user’s assessment.');
        abort_unless($revision && hash_equals($this->revision($record), $revision), 409, app()->getLocale() === 'ar'
            ? 'تغيرت العلامة منذ فتحها. حدّث الصفحة ثم حاول مجدداً.'
            : 'The score changed since you opened it. Reload before trying again.');
    }

    public function assertCorrectionReason(object $record, ?int $userId, ?string $reason): void
    {
        if (! $this->canEdit($record, $userId) && mb_strlen(trim($reason ?? '')) < 10) {
            throw ValidationException::withMessages(['correction_reason' => [app()->getLocale() === 'ar'
                ? 'أدخل سبب تصحيح تقييم المشرف، 10 أحرف على الأقل.' : 'Enter a reason for correcting the supervisor assessment, at least 10 characters.']]);
        }
    }
}
