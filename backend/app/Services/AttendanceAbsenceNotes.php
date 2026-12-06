<?php

namespace App\Services;

use App\Models\AttendanceAbsenceNote;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClinicalUniversityAttendanceRecord;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\User;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use App\Services\Distribution\ClinicalWorkplaceSchedule;
use App\Traits\ScopesByDepartmentAndLevel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceAbsenceNotes
{
    use ScopesByDepartmentAndLevel;

    public function record(string $kind, int $id, bool $lock = false): AttendanceRecord|ClinicalUniversityAttendanceRecord
    {
        $query = $kind === 'clinical' ? AttendanceRecord::query() : ClinicalUniversityAttendanceRecord::query();
        $record = $query->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        $this->authorizeStudentAccess(Student::findOrFail($record->student_id));
        $assignments = app(DepartmentHeadCourseScope::class)->assignments(StudentClinicalAssignment::query())
            ->where('student_id', $record->student_id)
            ->whereHas('distributionVersion', fn ($q) => $q->where('status', 'published')->where('is_current', true));
        $departmentId = $this->getClinicalOperationsDepartmentId();
        if ($departmentId) {
            $assignments->where('department_id', $departmentId);
        }
        if ($kind === 'clinical') {
            $session = $record->session;
            abort_unless($session, 403);
            $assignments->where('rotation_block_id', $session->rotation_block_id);
            if ($session->training_site_id) {
                app(ClinicalWorkplaceSchedule::class)->atSite($assignments, $session->training_site_id);
            }
            abort_unless($assignments->exists(), 403);
        } else {
            $session = $record->session;
            $lecture = $session?->lecture;
            abort_unless($lecture, 403);
            $assignments->whereHas('studentSubgroup', fn ($q) => $q->where('student_group_id', $lecture->student_group_id));
            $calculator = app(ClinicalScheduleDateCalculator::class);
            $allowed = $assignments->with('rotationBlock.rotation', 'distributionVersion.breaks')->get()->contains(function ($assignment) use ($session, $calculator) {
                $block = $assignment->rotationBlock;
                $start = $block?->rotation?->start_date;
                if (! $start || ! $block->from_week || ! $block->to_week) {
                    return false;
                }
                $breaks = $assignment->distributionVersion?->breaks ?? [];
                $date = $session->session_date->toDateString();

                return $date >= $calculator->calculateClinicalBlockStartDate($start, (int) $block->from_week, $breaks)
                    && $date <= $calculator->calculateClinicalBlockEndDate($start, (int) $block->to_week, $breaks);
            });
            abort_unless($allowed, 403);
        }

        return $record;
    }

    public function field(string $kind): string
    {
        return $kind === 'clinical' ? 'attendance_record_id' : 'university_record_id';
    }

    public function add(string $kind, int $id, string $body, User $actor): AttendanceAbsenceNote
    {
        return DB::transaction(function () use ($kind, $id, $body, $actor) {
            $record = $this->record($kind, $id, lock: true);
            if ($record->status !== 'absent') {
                throw ValidationException::withMessages(['body' => [__('attendance_notes.absent_only')]]);
            }
            $note = AttendanceAbsenceNote::create([$this->field($kind) => $id, 'body' => trim($body), 'created_by' => $actor->id]);
            AuditLog::create(['user_id' => $actor->id, 'student_id' => $record->student_id, 'entity_type' => 'attendance_absence_note', 'entity_id' => $note->id,
                'action' => 'attendance_absence_note.created', 'changes' => ['record_type' => $kind, 'record_id' => $id]]);

            return $note->refresh();
        });
    }

    public function output(AttendanceAbsenceNote $note): array
    {
        $note->loadMissing('author:id,name');

        return ['id' => $note->id, 'body' => $note->body, 'author' => $note->author?->name, 'created_at' => $note->created_at?->toISOString()];
    }
}
