<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClinicalFieldAttendanceObservation extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['visit_date' => 'date', 'recorded_at' => 'datetime', 'revision' => 'integer'];

    public function form()
    {
        return $this->belongsTo(ClinicalFieldForm::class, 'clinical_field_form_id');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function trainingSite()
    {
        return $this->belongsTo(TrainingSite::class);
    }

    public function rotation()
    {
        return $this->belongsTo(Rotation::class);
    }
}
