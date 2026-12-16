<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $roleId = DB::table('roles')->where('code', 'RTA')->value('id');
        if (! $roleId) return;

        foreach (DB::table('permissions')->whereIn('code', ['reports.view', 'reports.export'])->pluck('id') as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'scope_type' => 'global',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Preserve any grants subsequently managed by the administrator.
    }
};
