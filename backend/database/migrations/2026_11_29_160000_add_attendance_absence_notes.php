<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendance_absence_notes')) {
            Schema::create('attendance_absence_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('attendance_record_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('university_record_id')->nullable()->constrained('clinical_university_attendance_records')->cascadeOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('body');
                $table->timestamps();
            });
        }
        DB::table('permissions')->updateOrInsert(['code' => 'attendance.note'], [
            'module' => 'Attendance', 'action' => 'NOTE', 'description_key' => 'permissions.attendance_note.description',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $permissionId = DB::table('permissions')->where('code', 'attendance.note')->value('id');
        foreach (DB::table('roles')->whereIn('code', ['RTA', 'ADMIN_ASSISTANT'])->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'scope_type' => 'global', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Absence follow-up history must be retained. Use a forward migration for any retention change.');
    }
};
