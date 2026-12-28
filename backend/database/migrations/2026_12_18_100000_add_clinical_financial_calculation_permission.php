<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('permissions')->updateOrInsert(
            ['code' => 'finance.clinical_calculation.view'],
            ['module' => 'Clinical Finance', 'action' => 'VIEW',
                'description_key' => 'permissions.finance_clinical_calculation_view.description',
                'created_at' => $now, 'updated_at' => $now]
        );
        $permissionId = DB::table('permissions')->where('code', 'finance.clinical_calculation.view')->value('id');
        foreach (['CLINICAL_DIRECTOR', 'ADMIN_ASSISTANT'] as $code) {
            $roleId = DB::table('roles')->where('code', $code)->value('id');
            if ($roleId) DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $roleId, 'permission_id' => $permissionId,
                'scope_type' => 'global', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Keep grants that may have been changed later in the permission matrix.
    }
};
