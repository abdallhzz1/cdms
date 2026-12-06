<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simple_event_device_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_event_id')->constrained('student_events')->cascadeOnDelete();
            $table->foreignId('attendance_id')->constrained('student_event_attendances')->cascadeOnDelete();
            $table->char('device_hash', 64);
            $table->timestamps();
            $table->unique(['student_event_id', 'device_hash'], 'simple_event_device_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simple_event_device_claims');
    }
};
