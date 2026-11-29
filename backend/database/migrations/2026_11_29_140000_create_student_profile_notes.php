<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_profile_notes')) {
            Schema::create('student_profile_notes', function (Blueprint $t) {
                $t->id();
                $t->foreignId('student_id')->constrained()->cascadeOnDelete();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $t->text('body');
                $t->timestamps();
                $t->softDeletes();
                $t->index(['student_id', 'created_at'], 'student_profile_notes_date_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Student profile note history requires an explicit retention decision.');
    }
};
