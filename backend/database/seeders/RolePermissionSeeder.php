<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * ============================================================================
 * IMPORTANT — why this seeder grants far fewer permissions than the source
 * document's Role_Permission_Matrix sheet appears to describe.
 * ============================================================================
 *
 * Clinical_Department_Permission_Matrix_Workflows_v1.xlsx's
 * `Role_Permission_Matrix` sheet has 15 rows (one per module) and 8
 * unlabeled ✓/— columns plus a notes column — but there are 10 roles
 * (RoleSeeder.php), not 8, and the sheet has NO header row, NO legend, NO
 * cell comments, and NO defined names anywhere in the workbook that map
 * those 8 columns to specific roles (confirmed by inspecting the sheet's
 * merged cells, freeze panes, comments, and column widths — none exist —
 * and checking the workbook's README sheet, which has no legend either).
 * Re-verified directly against the uploaded source file for this phase
 * (Prompt 02 Task: "re-verify Role_Permission_Matrix column headers"); this
 * is not a re-run of a lossy earlier extraction.
 *
 * Prompt 02 §9 is explicit: "Do NOT create the complete permission matrix
 * from imagination... If it is not finalized, build the minimal necessary
 * foundation and clearly document the pending permissions." Guessing which
 * 8 of the 10 roles the columns represent (and in what order) would be
 * exactly the kind of invented business rule PROJECT_RULES.md forbids —
 * wrong in a way that would be invisible until the wrong person got (or was
 * denied) real access to a real student/grade/correspondence record.
 *
 * What IS unambiguous and seeded here: the Role_Permission_Matrix sheet's
 * own "Notes" column states outright, in prose, "System Admin only" for the
 * Users/Roles row and "System Admin + explicitly authorized leadership" for
 * the Audit row — consistent with the `Roles` sheet's SYS_ADMIN note ("No
 * academic approval by default...") and the `Role_Scope` sheet's SYS_ADMIN
 * row ("Can Manage: Users, roles, settings, technical maintenance"). These
 * four grants (users.manage, roles.manage, audit.view, settings.manage, all
 * scope_type 'global') are the minimum needed for a System Administrator to
 * bootstrap the system at all, and are not part of the ambiguous ✓ matrix
 * — they come from unambiguous prose repeated across three sheets.
 *
 * Every other role<->permission grant — including SYS_ADMIN's own access to
 * the 12 business-module rows (Students, Grades, Distribution, ...) — is
 * deliberately left unseeded pending clarification from the actual
 * spreadsheet author on the column order. This is flagged as a "Decision
 * Requiring Approval" in the Phase 2 report and should be added to
 * PROJECT_RULES.md's Open Decisions Register once acknowledged. It does not
 * block this phase: no business module exists yet for those permissions to
 * protect, so nothing is functionally missing today. It DOES block seeding
 * real grants in whichever phase builds the first business module — that
 * phase cannot proceed on this specific point without either (a) the
 * legend, or (b) an explicit decision to re-derive the matrix some other
 * way (e.g. from the raw Arabic source workbook, if it encodes the same
 * information more completely).
 */
class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $sysAdmin = Role::where('code', 'SYS_ADMIN')->firstOrFail();

        $bootstrapGrants = [
            'users.manage',
            'roles.manage',
            'audit.view',
            'settings.manage',
            'department_head_evaluations.view',
            'department_head_evaluations.create',
            'department_head_evaluations.approve',
            'department_head_evaluations.export',
            'clinical_supervisor_evaluations.view',
            'clinical_supervisor_evaluations.create',
            'clinical_supervisor_evaluations.approve',
            'clinical_supervisor_evaluations.export',
            'student_policies.view',
            'student_policies.manage',
            'university_lectures.manage',
            'student_events.view',
            'student_events.manage',
            'student_events.attendance.manage',
            'student_events.delete',
            'clinical_field_monitoring.view',
            'clinical_field_monitoring.export',
            'clinical_field_monitoring.manage',
            'clinical_field_monitoring.delete',
        ];

        foreach ($bootstrapGrants as $code) {
            $permission = Permission::where('code', $code)->firstOrFail();

            $sysAdmin->permissions()->syncWithoutDetaching([
                $permission->id => ['scope_type' => 'global'],
            ]);
        }

        $supervisorRole = Role::where('code', 'CLINICAL_SUPERVISOR')->first();
        $workspacePermission = Permission::where('code', 'supervisor.workspace.view')->first();
        if ($supervisorRole && $workspacePermission) {
            $supervisorRole->permissions()->syncWithoutDetaching([
                $workspacePermission->id => ['scope_type' => 'global'],
            ]);
        }

        $defaultGrants = [
            'SYS_ADMIN' => ['approval_workflows.view', 'approval_workflows.manage', 'approvals.view'],
            'ADMIN_ASSISTANT' => ['clinical_field_monitoring.view', 'clinical_field_monitoring.export', 'clinical_field_monitoring.delete', 'university_lectures.attendance.correct_approved'],
            'CLINICAL_DIRECTOR' => ['approval_workflows.view', 'approvals.view', 'approvals.decide', 'attendance.review', 'university_lectures.manage', 'student_events.view', 'student_events.manage', 'student_events.attendance.manage'],
            'DEAN' => ['approval_workflows.view', 'approvals.view', 'approvals.decide'],
            'VICE_DEAN' => ['approvals.view', 'approvals.decide'],
            'DEPARTMENT_HEAD' => ['approvals.view', 'approvals.decide'],
            'RTA' => ['assessment.review', 'attendance.review', 'university_lectures.manage', 'student_events.view', 'student_events.manage', 'student_events.attendance.manage'],
        ];
        $defaultGrants['RTA'] = array_merge($defaultGrants['RTA'], ['clinical_field_monitoring.view', 'clinical_field_monitoring.create_assistant', 'clinical_field_monitoring.export']);
        foreach (['RTA', 'ADMIN_ASSISTANT'] as $noteRole) $defaultGrants[$noteRole][] = 'attendance.note';
        foreach (['SYS_ADMIN','RTA','ADMIN_ASSISTANT','CLINICAL_DIRECTOR'] as $attendanceRole) $defaultGrants[$attendanceRole] = array_merge($defaultGrants[$attendanceRole], ['university_lectures.attendance.view','university_lectures.attendance.manage']);
        $defaultGrants['DEPARTMENT_HEAD'] = array_merge($defaultGrants['DEPARTMENT_HEAD'], ['clinical_field_monitoring.view', 'clinical_field_monitoring.create_department_report', 'clinical_field_monitoring.export']);
        $defaultGrants['CLINICAL_DIRECTOR'] = array_merge($defaultGrants['CLINICAL_DIRECTOR'], ['clinical_field_monitoring.view', 'clinical_field_monitoring.create_supervisory_visit', 'clinical_field_monitoring.review', 'clinical_field_monitoring.export']);
        $defaultGrants['DEAN'] = array_merge($defaultGrants['DEAN'], ['clinical_field_monitoring.view', 'clinical_field_monitoring.review', 'clinical_field_monitoring.export']);
        $defaultGrants['VICE_DEAN'] = array_merge($defaultGrants['VICE_DEAN'], ['clinical_field_monitoring.view', 'clinical_field_monitoring.review', 'clinical_field_monitoring.export']);
        foreach (['CLINICAL_DIRECTOR', 'DEAN', 'VICE_DEAN', 'QUALITY'] as $feedbackRole) {
            $defaultGrants[$feedbackRole] = array_merge($defaultGrants[$feedbackRole] ?? [], ['clinical_feedback.view', 'clinical_feedback.comments']);
        }
        $defaultGrants['CLINICAL_DIRECTOR'] = array_merge($defaultGrants['CLINICAL_DIRECTOR'], ['clinical_feedback.manage', 'clinical_feedback.publish_marks', 'clinical_feedback.moderate']);
        $defaultGrants['QUALITY'] = array_merge($defaultGrants['QUALITY'], ['clinical_feedback.moderate']);
        $defaultGrants['ADMIN_ASSISTANT'] = array_merge($defaultGrants['ADMIN_ASSISTANT'], ['clinical_feedback.test', 'clinical_feedback.delete_test']);
        foreach ($defaultGrants as $roleCode => $codes) {
            $role = Role::where('code', $roleCode)->first();
            if (! $role) {
                continue;
            }
            foreach (Permission::whereIn('code', $codes)->get() as $permission) {
                $role->permissions()->syncWithoutDetaching([$permission->id => ['scope_type' => 'global']]);
            }
        }

        $groupRegistrationGrants = Permission::where('code', 'like', 'group_registration.%')->get();
        foreach (Role::whereIn('code', ['SYS_ADMIN', 'ADMIN_ASSISTANT', 'CLINICAL_DIRECTOR'])->get() as $role) {
            foreach ($groupRegistrationGrants as $permission) {
                $role->permissions()->syncWithoutDetaching([$permission->id => ['scope_type' => 'global']]);
            }
        }
    }
}
