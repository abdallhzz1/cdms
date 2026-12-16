<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class LogicalPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $roleMapping = [
            'CLINICAL_DIRECTOR' => [
                'approval_workflows.view', 'approvals.view', 'approvals.decide',
                'academic_years.view', 'academic_years.manage',
                'advising.view', 'advising.export_pdf',
                'assessment.view', 'assessment.review',
                'attendance.view', 'attendance.review', 'attendance.excuse', 'attendance.qr.reopen_finalized',
                'university_lectures.manage',
                'correspondence.view', 'correspondence.create', 'correspondence.submit', 'correspondence.forward', 'correspondence.approve', 'correspondence.close',
                'course_report.manage', 'course_report.approve',
                'courses.view', 'courses.manage',
                'departments.view',
                'distribution.view', 'distribution.create', 'distribution.generate', 'distribution.update', 'distribution.schedule_rows.manage', 'distribution.student_portal.manage', 'distribution.validate', 'distribution.approve', 'distribution.publish', 'distribution.revise', 'distribution.unpublish', 'distribution.delete', 'distribution.override',
                'grades.view', 'grades.create', 'grades.update', 'grades.approve', 'grades.lock',
                'groups.view', 'groups.manage',
                'kpi.manage',
                'meetings.manage', 'meetings.approve_minutes',
                'partnerships.view', 'partnerships.manage',
                'people.view', 'people.manage',
                'performance.view',
                'department_head_evaluations.view', 'department_head_evaluations.create', 'department_head_evaluations.approve', 'department_head_evaluations.export',
                'clinical_supervisor_evaluations.view', 'clinical_supervisor_evaluations.create', 'clinical_supervisor_evaluations.approve', 'clinical_supervisor_evaluations.export',
                'quality.view',
                'reports.view', 'reports.export',
                'rotations.view', 'rotations.create', 'rotations.update', 'rotations.delete',
                'students.view', 'students.create', 'students.update', 'students.delete', 'students.export',
                'tasks.view', 'tasks.manage',
                'training_sites.view', 'training_sites.manage',
            ],
            'ADMIN_ASSISTANT' => [
                'academic_years.view',
                'advising.view',
                'assessment.view', 'assessment.review',
                'attendance.view', 'attendance.review', 'attendance.record',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward', 'correspondence.close',
                'courses.view',
                'departments.view',
                'distribution.view', 'distribution.create', 'distribution.generate', 'distribution.update', 'distribution.validate',
                'grades.view', 'grades.create', 'grades.update',
                'groups.view', 'groups.manage',
                'meetings.manage',
                'partnerships.view',
                'people.view', 'people.manage',
                'reports.view', 'reports.export',
                'rotations.view',
                'students.view', 'students.create', 'students.update', 'students.export',
                'tasks.view', 'tasks.manage',
                'training_sites.view',
            ],
            'CLINICAL_SUPERVISOR' => [
                'supervisor.workspace.view',
                'assessment.view', 'assessment.create', 'assessment.submit',
                'attendance.view', 'attendance.record',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward',
                'courses.view',
                'distribution.view',
                'grades.view',
                'people.view',
                'students.view',
                'tasks.view',
            ],
            'DEPARTMENT_HEAD' => [
                'approvals.view', 'approvals.decide',
                'academic_years.view',
                'assessment.view', 'assessment.review',
                'attendance.view', 'attendance.review',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward', 'correspondence.approve', 'correspondence.close',
                'courses.view',
                'departments.view',
                'distribution.view',
                'grades.view', 'grades.approve',
                'groups.view',
                'meetings.manage',
                'people.view',
                'performance.view',
                'reports.view', 'reports.export',
                'rotations.view',
                'students.view',
                'tasks.view', 'tasks.manage',
            ],
            'ACADEMIC_ADVISOR' => [
                'advising.view', 'advising.manage', 'advising.export_pdf',
                'assessment.view', 'assessment.review',
                'attendance.view', 'attendance.review',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward',
                'courses.view',
                'grades.view',
                'people.view',
                'students.view',
            ],
            'QUALITY' => [
                'courses.view',
                'kpi.manage',
                'performance.view',
                'quality.view', 'quality.manage',
                'reports.view', 'reports.export',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward',
            ],
            'DEAN' => [
                'approval_workflows.view', 'approvals.view', 'approvals.decide',
                'academic_years.view',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward', 'correspondence.approve', 'correspondence.close',
                'course_report.approve',
                'courses.view',
                'distribution.view', 'distribution.publish',
                'grades.view',
                'meetings.manage', 'meetings.approve_minutes',
                'performance.view',
                'department_head_evaluations.view', 'department_head_evaluations.create', 'department_head_evaluations.approve', 'department_head_evaluations.export',
                'clinical_supervisor_evaluations.view', 'clinical_supervisor_evaluations.create', 'clinical_supervisor_evaluations.approve', 'clinical_supervisor_evaluations.export',
                'reports.view', 'reports.export',
            ],
            'VICE_DEAN' => [
                'approvals.view', 'approvals.decide',
                'academic_years.view',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward', 'correspondence.approve', 'correspondence.close',
                'course_report.approve',
                'courses.view',
                'distribution.view', 'distribution.approve',
                'grades.view', 'grades.approve',
                'meetings.manage', 'meetings.approve_minutes',
                'performance.view',
                'reports.view', 'reports.export',
            ],
            'RTA' => [
                'students.view', 'grades.view', 'grades.create', 'grades.update',
                'reports.view', 'reports.export',
                'attendance.view', 'attendance.review', 'attendance.record', 'courses.view',
                'university_lectures.manage',
                'assessment.review',
                'clinical_schedule.view', 'tasks.view',
                'correspondence.view', 'correspondence.create', 'correspondence.update', 'correspondence.submit', 'correspondence.forward',
            ],
        ];

        // The schedule is a separately configurable screen, but fresh
        // installations keep the historical visibility defaults.
        foreach ($roleMapping as &$permissionCodes) {
            if (in_array('distribution.view', $permissionCodes, true)) {
                $permissionCodes[] = 'clinical_schedule.view';
            }
        }
        unset($permissionCodes);

        foreach ($roleMapping as $roleCode => $permCodes) {
            $role = Role::where('code', $roleCode)->first();
            if (!$role) continue;

            $permIds = Permission::whereIn('code', $permCodes)->pluck('id')->toArray();
            
            // Sync without detaching existing ones (like sys admin's bootstrap ones)
            // But since these roles are clean, we can just sync.
            // We need to provide the pivot data ['scope_type' => 'global'] for now,
            // or rely on the backend enforcing scope natively. The backend checks RoleScope or scope_type.
            // Based on RolePermissionSeeder, they used syncWithoutDetaching with scope_type => global.
            
            $syncData = [];
            foreach ($permIds as $id) {
                $syncData[$id] = ['scope_type' => 'global'];
            }
            
            $role->permissions()->syncWithoutDetaching($syncData);
        }
    }
}
