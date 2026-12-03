<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['clinical_assessments', 'clinical_mini_osce_scores'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('recording_source', 16)->nullable();
            });
        }

        // Recover earlier review entries only from their actual submission audit.
        // Marks without reliable actor evidence remain protected.
        DB::table('clinical_assessments')->orderBy('id')->chunkById(200, function ($records) {
            $logs = DB::table('workflow_transition_logs')->where('entity_type', App\Models\ClinicalAssessment::class)
                ->whereIn('entity_id', $records->pluck('id'))->where('to_state', 'submitted')
                ->orderByDesc('id')->get()->unique('entity_id')->keyBy('entity_id');
            $people = DB::table('people')->whereIn('id', $records->pluck('evaluator_person_id')->filter())->pluck('user_id', 'id');
            foreach ($records as $record) {
                $log = $logs->get($record->id);
                $actor = $log?->user_id;
                if (! $actor) continue;
                $supervisorEntry = (int) $people->get($record->evaluator_person_id) === (int) $actor;
                // Old generic draft/return submissions do not prove who entered
                // the score. Only the direct-create submission proves review entry.
                if (! $supervisorEntry && $log->from_state !== null) continue;
                DB::table('clinical_assessments')->where('id', $record->id)->update([
                    'recorded_by_user_id' => $actor,
                    'recording_source' => $supervisorEntry ? 'supervisor' : 'review',
                ]);
            }
        });
    }

    public function down(): void
    {
        foreach (['clinical_assessments', 'clinical_mini_osce_scores'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('recorded_by_user_id');
                $table->dropColumn('recording_source');
            });
        }
    }
};
