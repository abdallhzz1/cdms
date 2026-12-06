<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $legacyId = DB::table('permissions')->where('code', 'clinical_feedback.moderate')->value('id');
            if (! $legacyId) return;
            $readId = DB::table('permissions')->where('code', 'clinical_feedback.comments')->value('id');
            if (! $readId) {
                $readId = DB::table('permissions')->insertGetId(['code' => 'clinical_feedback.comments', 'module' => 'Clinical Student Feedback',
                    'action' => 'COMMENTS', 'description_key' => 'permissions.clinical_feedback_comments.description', 'created_at' => now(), 'updated_at' => now()]);
            }
            // Preserve existing readers and scopes; retiring editing must not grant new audiences access.
            foreach (DB::table('role_permissions')->where('permission_id', $legacyId)->get() as $grant) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $grant->role_id, 'permission_id' => $readId,
                    'scope_type' => $grant->scope_type, 'created_at' => $grant->created_at, 'updated_at' => $grant->updated_at]);
            }
            foreach (DB::table('user_permission_grants')->where('permission_id', $legacyId)->get() as $grant) {
                DB::table('user_permission_grants')->insertOrIgnore(['user_id' => $grant->user_id, 'permission_id' => $readId,
                    'granted_by' => $grant->granted_by, 'created_at' => $grant->created_at, 'updated_at' => $grant->updated_at]);
            }
            DB::table('permissions')->where('id', $legacyId)->delete();
            // Keep original encrypted notes and historical redacted copies unchanged.
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Retired note editing must be restored only through an explicit forward change.');
    }
};
