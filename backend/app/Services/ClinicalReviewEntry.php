<?php

namespace App\Services;

class ClinicalReviewEntry
{
    public function canEdit(object $record, ?int $userId): bool
    {
        return $userId && ($record->recording_source ?? null) === 'review'
            && (int) ($record->recorded_by_user_id ?? 0) === $userId
            && in_array($record->status ?? 'submitted', ['draft', 'returned', 'submitted'], true)
            && ! ($record->superseded_at ?? null);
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

    public function assertEditable(object $record, ?int $userId, ?string $revision): void
    {
        abort_unless($this->canEdit($record, $userId), 403, app()->getLocale() === 'ar'
            ? 'يمكنك تعديل التقييمات التي أدخلتها أنت فقط، ولا يمكنك تعديل تقييم المشرف أو مستخدم آخر.'
            : 'You may only edit assessments you entered yourself, not a supervisor or another user’s assessment.');
        abort_unless($revision && hash_equals($this->revision($record), $revision), 409, app()->getLocale() === 'ar'
            ? 'تغيرت العلامة منذ فتحها. حدّث الصفحة ثم حاول مجدداً.'
            : 'The score changed since you opened it. Reload before trying again.');
    }
}
