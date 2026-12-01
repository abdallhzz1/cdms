<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_calendar_events', function (Blueprint $table) {
            $table->boolean('show_day')->default(true);
            $table->boolean('is_rollover')->default(false);
            $table->string('source_key', 120)->nullable();
            $table->json('source_original')->nullable();
            $table->softDeletes();
            $table->unique(['academic_year_id', 'source_key'], 'calendar_source_key_unique');
            $table->index(['academic_year_id', 'start_date'], 'calendar_year_date_idx');
        });
        // Newly created years formerly had period envelopes without the three
        // level-date rows. Backfill only missing equivalents, never overrides.
        DB::table('clinical_periods')->orderBy('id')->chunkById(100, function ($periods) {
            foreach ($periods as $period) {
                if (! $period->start_date || ! $period->end_date || ! $period->weeks_count) {
                    continue;
                }
                foreach (['fourth', 'fifth', 'sixth'] as $level) {
                    DB::table('clinical_period_level_dates')->insertOrIgnore([
                        'clinical_period_id' => $period->id, 'academic_level' => $level,
                        'start_date' => $period->start_date, 'end_date' => $period->end_date,
                        'weeks_count' => $period->weeks_count, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar source and deletion history must be retained; use a forward migration.');
    }
};
