<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AcademicCalendarEvent extends Model
{
    use SoftDeletes;

    protected $fillable = ['academic_year_id', 'name', 'event_type', 'start_date', 'end_date', 'affected_levels', 'suspends_clinical_training', 'notes', 'show_day', 'is_rollover', 'source_key', 'source_original'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'suspends_clinical_training' => 'boolean', 'show_day' => 'boolean', 'is_rollover' => 'boolean', 'source_original' => 'array'];

    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }
}
