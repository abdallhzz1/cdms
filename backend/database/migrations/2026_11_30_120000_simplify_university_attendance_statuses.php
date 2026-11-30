<?php

use App\Models\ClinicalUniversityAttendanceRecord;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('clinical_university_attendance_records')) {
            return;
        }
        // Keep the original recorder, notes and record/session timestamps.
        // Every historical status conversion gets a separate system audit.
        DB::table('clinical_university_attendance_records')->whereIn('status', ['late', 'excused'])
            ->orderBy('id')->chunkById(200, function ($records) {
                DB::transaction(function () use ($records) {
                    $locked = DB::table('clinical_university_attendance_records')->whereIn('id', $records->pluck('id'))
                        ->whereIn('status', ['late', 'excused'])->orderBy('id')->lockForUpdate()->get();
                    $audits = [];
                    foreach ($locked as $record) {
                        $status = $record->status === 'late' ? 'present' : 'absent';
                        DB::table('clinical_university_attendance_records')->where('id', $record->id)->update(['status' => $status]);
                        $audits[] = ['user_id' => null, 'student_id' => $record->student_id, 'entity_type' => ClinicalUniversityAttendanceRecord::class,
                            'entity_id' => $record->id, 'action' => 'clinical_university.status_simplified',
                            'changes' => json_encode(['previous_status' => $record->status, 'status' => $status,
                                'session_id' => $record->clinical_university_session_id, 'migration' => '2026_11_30_120000'], JSON_THROW_ON_ERROR),
                            'created_at' => now(), 'updated_at' => now()];
                    }
                    if ($audits) {
                        DB::table('audit_logs')->insert($audits);
                    }
                });
            });
    }

    public function down(): void
    {
        throw new RuntimeException('Use the audited status history and a forward migration for any policy reversal.');
    }
};
