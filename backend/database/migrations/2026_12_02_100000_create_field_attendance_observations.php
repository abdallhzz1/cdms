<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical_field_attendance_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinical_field_form_id')->nullable()->constrained('clinical_field_forms', indexName: 'cfa_form_fk')->nullOnDelete();
            $table->string('source_reference', 80);
            $table->unsignedInteger('revision');
            $table->string('schedule_group_key', 100);
            $table->foreignId('student_id')->nullable()->constrained('students', indexName: 'cfa_student_fk')->nullOnDelete();
            $table->foreignId('student_subgroup_id')->nullable()->constrained('student_subgroups', indexName: 'cfa_subgroup_fk')->nullOnDelete();
            $table->foreignId('rotation_id')->nullable()->constrained('rotations', indexName: 'cfa_rotation_fk')->nullOnDelete();
            $table->foreignId('training_site_id')->nullable()->constrained('training_sites', indexName: 'cfa_site_fk')->nullOnDelete();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users', indexName: 'cfa_recorder_fk')->nullOnDelete();
            $table->date('visit_date');
            $table->string('status', 10);
            $table->timestamp('recorded_at');
            $table->unique(['clinical_field_form_id', 'revision', 'schedule_group_key', 'student_id'], 'field_attendance_source_unique');
            $table->index(['student_subgroup_id', 'visit_date'], 'field_attendance_subgroup_date');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Field attendance history must be preserved through a forward migration.');
    }
};
