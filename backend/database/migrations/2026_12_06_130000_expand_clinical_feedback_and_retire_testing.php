<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Old genuine answers remain unanswered for the new questions, never zero-rated.
        foreach (['attendance', 'respect'] as $column) {
            if (! Schema::hasColumn('clinical_feedback_answers', $column)) {
                Schema::table('clinical_feedback_answers', fn (Blueprint $table) => $table->unsignedTinyInteger($column)->nullable());
            }
        }
        // Only disposable staff simulations are retired. Real feedback and publications stay intact.
        Schema::dropIfExists('clinical_feedback_test_answers');
        Schema::dropIfExists('clinical_feedback_test_runs');
        DB::table('permissions')->whereIn('code', ['clinical_feedback.test', 'clinical_feedback.delete_test'])->delete();
    }

    public function down(): void
    {
        throw new RuntimeException('Feedback history is retained; use a forward migration for subsequent changes.');
    }
};
