<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(['code' => 'assessment.correct_supervisor'], [
            'module' => 'Assessment', 'action' => 'CORRECT_SUPERVISOR',
            'description_key' => 'permissions.assessment_correct_supervisor.description', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $roleId = DB::table('roles')->where('code', 'ADMIN_ASSISTANT')->value('id');
        if (! $roleId) return;
        foreach (DB::table('permissions')->whereIn('code', ['assessment.review', 'assessment.correct_supervisor'])->pluck('id') as $permissionId) {
            DB::table('role_permissions')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId],
                ['scope_type' => 'global', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('code', 'assessment.correct_supervisor')->value('id');
        if ($id) {
            DB::table('role_permissions')->where('permission_id', $id)->delete();
            DB::table('user_permission_grants')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
