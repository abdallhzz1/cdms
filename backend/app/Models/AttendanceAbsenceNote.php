<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceAbsenceNote extends Model
{
    protected $fillable = ['attendance_record_id', 'university_record_id', 'created_by', 'body'];

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
