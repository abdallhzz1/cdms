<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_events', fn (Blueprint $table) => $table->string('attendance_mode', 16)->default('verified'));
        Schema::table('student_event_attendances', function (Blueprint $table) {
            $table->string('attendee_type', 16)->default('student');
            $table->string('attendee_name', 150)->nullable();
            $table->string('phone', 24)->nullable();
            $table->string('workplace')->nullable();
            $table->unique(['student_event_id', 'phone'], 'event_guest_phone_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Event attendance history must be retained through a forward migration.');
    }
};
