<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

/**
 * Base permissions from
 * Clinical_Department_Permission_Matrix_Workflows_v1.xlsx (`Permissions`
 * sheet), extended by later feature-specific permissions. Description_key
 * points at frontend/src/i18n/locales/{en,ar}.ts (Prompt 02 §7: no
 * hardcoded label text in the database). Not invented: Prompt 02 §9
 * explicitly requires using the approved document's exact list rather than
 * guessing a permission set from imagination.
 *
 * NOTE: this does NOT seed role_permissions (which role gets which
 * permission) — see RolePermissionSeeder.php's own doc comment for why
 * that is deliberately minimal in this phase.
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['code' => 'students.view', 'module' => 'Students', 'action' => 'VIEW', 'description_key' => 'permissions.students_view.description'],
            ['code' => 'students.create', 'module' => 'Students', 'action' => 'CREATE', 'description_key' => 'permissions.students_create.description'],
            ['code' => 'students.update', 'module' => 'Students', 'action' => 'UPDATE', 'description_key' => 'permissions.students_update.description'],
            ['code' => 'students.delete', 'module' => 'Students', 'action' => 'DELETE', 'description_key' => 'permissions.students_delete.description'],
            ['code' => 'students.export', 'module' => 'Students', 'action' => 'EXPORT', 'description_key' => 'permissions.students_export.description'],
            ['code' => 'grades.view', 'module' => 'Grades', 'action' => 'VIEW', 'description_key' => 'permissions.grades_view.description'],
            ['code' => 'grades.create', 'module' => 'Grades', 'action' => 'CREATE', 'description_key' => 'permissions.grades_create.description'],
            ['code' => 'grades.update', 'module' => 'Grades', 'action' => 'UPDATE', 'description_key' => 'permissions.grades_update.description'],
            ['code' => 'grades.lock', 'module' => 'Grades', 'action' => 'LOCK', 'description_key' => 'permissions.grades_lock.description'],
            ['code' => 'grades.approve', 'module' => 'Grades', 'action' => 'APPROVE', 'description_key' => 'permissions.grades_approve.description'],
            ['code' => 'distribution.view', 'module' => 'Distribution', 'action' => 'VIEW', 'description_key' => 'permissions.distribution_view.description'],
            ['code' => 'clinical_schedule.view', 'module' => 'Distribution', 'action' => 'VIEW_CLINICAL_SCHEDULE', 'description_key' => 'permissions.clinical_schedule_view.description'],
            ['code' => 'distribution.create', 'module' => 'Distribution', 'action' => 'CREATE', 'description_key' => 'permissions.distribution_create.description'],
            ['code' => 'distribution.generate', 'module' => 'Distribution', 'action' => 'GENERATE', 'description_key' => 'permissions.distribution_generate.description'],
            ['code' => 'distribution.update', 'module' => 'Distribution', 'action' => 'UPDATE', 'description_key' => 'permissions.distribution_update.description'],
            ['code' => 'distribution.schedule_rows.manage', 'module' => 'Distribution', 'action' => 'MANAGE_SCHEDULE_ROWS', 'description_key' => 'permissions.distribution_schedule_rows_manage.description'],
            ['code' => 'distribution.student_portal.manage', 'module' => 'Distribution', 'action' => 'MANAGE_STUDENT_PORTAL', 'description_key' => 'permissions.distribution_student_portal_manage.description'],
            ['code' => 'distribution.validate', 'module' => 'Distribution', 'action' => 'VALIDATE', 'description_key' => 'permissions.distribution_validate.description'],
            ['code' => 'distribution.approve', 'module' => 'Distribution', 'action' => 'APPROVE', 'description_key' => 'permissions.distribution_approve.description'],
            ['code' => 'distribution.publish', 'module' => 'Distribution', 'action' => 'PUBLISH', 'description_key' => 'permissions.distribution_publish.description'],
            ['code' => 'distribution.delete', 'module' => 'Distribution', 'action' => 'DELETE', 'description_key' => 'permissions.distribution_delete.description'],
            ['code' => 'distribution.override', 'module' => 'Distribution', 'action' => 'OVERRIDE', 'description_key' => 'permissions.distribution_override.description'],
            ['code' => 'attendance.view', 'module' => 'Attendance', 'action' => 'VIEW', 'description_key' => 'permissions.attendance_view.description'],
            ['code' => 'attendance.review', 'module' => 'Attendance', 'action' => 'REVIEW', 'description_key' => 'permissions.attendance_review.description'],
            ['code' => 'attendance.record', 'module' => 'Attendance', 'action' => 'RECORD', 'description_key' => 'permissions.attendance_record.description'],
            ['code' => 'attendance.note', 'module' => 'Attendance', 'action' => 'NOTE', 'description_key' => 'permissions.attendance_note.description'],
            ['code' => 'attendance.qr.reopen_finalized', 'module' => 'Attendance', 'action' => 'REOPEN_FINALIZED_QR', 'description_key' => 'permissions.attendance_qr_reopen_finalized.description'],
            ['code' => 'attendance.excuse', 'module' => 'Attendance', 'action' => 'EXCUSE', 'description_key' => 'permissions.attendance_excuse.description'],
            ['code' => 'attendance.notify', 'module' => 'Attendance', 'action' => 'NOTIFY', 'description_key' => 'permissions.attendance_notify.description'],
            ['code' => 'university_lectures.manage', 'module' => 'University Lectures', 'action' => 'MANAGE', 'description_key' => 'permissions.university_lectures_manage.description'],
            ['code' => 'university_lectures.attendance.view', 'module' => 'University Lectures', 'action' => 'VIEW_ATTENDANCE', 'description_key' => 'permissions.university_lectures_attendance_view.description'],
            ['code' => 'university_lectures.attendance.manage', 'module' => 'University Lectures', 'action' => 'MANAGE_ATTENDANCE', 'description_key' => 'permissions.university_lectures_attendance_manage.description'],
            ['code' => 'university_lectures.attendance.correct_approved', 'module' => 'University Lectures', 'action' => 'CORRECT_APPROVED', 'description_key' => 'permissions.university_lectures_attendance_correct_approved.description'],
            ['code' => 'university_lectures.delete_with_attendance', 'module' => 'University Lectures', 'action' => 'DELETE_WITH_ATTENDANCE', 'description_key' => 'permissions.university_lectures_delete_with_attendance.description'],
            ['code' => 'assessment.view', 'module' => 'Assessment', 'action' => 'VIEW', 'description_key' => 'permissions.assessment_view.description'],
            ['code' => 'assessment.review', 'module' => 'Assessment', 'action' => 'REVIEW', 'description_key' => 'permissions.assessment_review.description'],
            ['code' => 'assessment.create', 'module' => 'Assessment', 'action' => 'CREATE', 'description_key' => 'permissions.assessment_create.description'],
            ['code' => 'assessment.submit', 'module' => 'Assessment', 'action' => 'SUBMIT', 'description_key' => 'permissions.assessment_submit.description'],
            ['code' => 'assessment.criteria.manage', 'module' => 'Assessment', 'action' => 'MANAGE_CRITERIA', 'description_key' => 'permissions.assessment_criteria_manage.description'],
            ['code' => 'supervisor.workspace.view', 'module' => 'Assessment', 'action' => 'VIEW_OWN_WORKSPACE', 'description_key' => 'permissions.supervisor_workspace_view.description'],
            ['code' => 'courses.view', 'module' => 'Courses', 'action' => 'VIEW', 'description_key' => 'permissions.courses_view.description'],
            ['code' => 'courses.manage', 'module' => 'Courses', 'action' => 'MANAGE', 'description_key' => 'permissions.courses_manage.description'],
            ['code' => 'course_report.manage', 'module' => 'Course Reports', 'action' => 'MANAGE', 'description_key' => 'permissions.course_report_manage.description'],
            ['code' => 'course_report.approve', 'module' => 'Course Reports', 'action' => 'APPROVE', 'description_key' => 'permissions.course_report_approve.description'],
            ['code' => 'advising.view', 'module' => 'Advising', 'action' => 'VIEW', 'description_key' => 'permissions.advising_view.description'],
            ['code' => 'advising.manage', 'module' => 'Advising', 'action' => 'MANAGE', 'description_key' => 'permissions.advising_manage.description'],
            ['code' => 'advising.assign', 'module' => 'Advising', 'action' => 'ASSIGN_ADVISORS', 'description_key' => 'permissions.advising_assign.description'],
            ['code' => 'advising.export_pdf', 'module' => 'Advising', 'action' => 'EXPORT_PDF', 'description_key' => 'permissions.advising_export_pdf.description'],
            ['code' => 'quality.manage', 'module' => 'Quality', 'action' => 'MANAGE', 'description_key' => 'permissions.quality_manage.description'],
            ['code' => 'quality.view', 'module' => 'Quality', 'action' => 'VIEW', 'description_key' => 'permissions.quality_view.description'],
            ['code' => 'kpi.manage', 'module' => 'KPIs', 'action' => 'MANAGE', 'description_key' => 'permissions.kpi_manage.description'],
            ['code' => 'performance.view', 'module' => 'Performance', 'action' => 'VIEW', 'description_key' => 'permissions.performance_view.description'],
            ['code' => 'clinical_supervisor_evaluations.view', 'module' => 'Clinical Supervisor Evaluations', 'action' => 'VIEW', 'description_key' => 'permissions.clinical_supervisor_evaluations_view.description'],
            ['code' => 'clinical_supervisor_evaluations.create', 'module' => 'Clinical Supervisor Evaluations', 'action' => 'CREATE', 'description_key' => 'permissions.clinical_supervisor_evaluations_create.description'],
            ['code' => 'clinical_supervisor_evaluations.approve', 'module' => 'Clinical Supervisor Evaluations', 'action' => 'APPROVE', 'description_key' => 'permissions.clinical_supervisor_evaluations_approve.description'],
            ['code' => 'clinical_supervisor_evaluations.export', 'module' => 'Clinical Supervisor Evaluations', 'action' => 'EXPORT', 'description_key' => 'permissions.clinical_supervisor_evaluations_export.description'],
            ['code' => 'department_head_evaluations.view', 'module' => 'Department Head Evaluations', 'action' => 'VIEW', 'description_key' => 'permissions.department_head_evaluations_view.description'],
            ['code' => 'department_head_evaluations.create', 'module' => 'Department Head Evaluations', 'action' => 'CREATE', 'description_key' => 'permissions.department_head_evaluations_create.description'],
            ['code' => 'department_head_evaluations.approve', 'module' => 'Department Head Evaluations', 'action' => 'APPROVE', 'description_key' => 'permissions.department_head_evaluations_approve.description'],
            ['code' => 'department_head_evaluations.export', 'module' => 'Department Head Evaluations', 'action' => 'EXPORT', 'description_key' => 'permissions.department_head_evaluations_export.description'],
            ['code' => 'correspondence.view', 'module' => 'Correspondence', 'action' => 'VIEW', 'description_key' => 'permissions.correspondence_view.description'],
            ['code' => 'correspondence.create', 'module' => 'Correspondence', 'action' => 'CREATE', 'description_key' => 'permissions.correspondence_create.description'],
            ['code' => 'correspondence.update', 'module' => 'Correspondence', 'action' => 'UPDATE', 'description_key' => 'permissions.correspondence_update.description'],
            ['code' => 'correspondence.submit', 'module' => 'Correspondence', 'action' => 'SUBMIT', 'description_key' => 'permissions.correspondence_submit.description'],
            ['code' => 'correspondence.forward', 'module' => 'Correspondence', 'action' => 'FORWARD', 'description_key' => 'permissions.correspondence_forward.description'],
            ['code' => 'meetings.manage', 'module' => 'Meetings', 'action' => 'MANAGE', 'description_key' => 'permissions.meetings_manage.description'],
            ['code' => 'meetings.approve_minutes', 'module' => 'Meetings', 'action' => 'APPROVE', 'description_key' => 'permissions.meetings_approve_minutes.description'],
            ['code' => 'tasks.view', 'module' => 'Tasks', 'action' => 'VIEW', 'description_key' => 'permissions.tasks_view.description'],
            ['code' => 'tasks.manage', 'module' => 'Tasks', 'action' => 'MANAGE', 'description_key' => 'permissions.tasks_manage.description'],
            ['code' => 'reports.view', 'module' => 'Reports', 'action' => 'VIEW', 'description_key' => 'permissions.reports_view.description'],
            ['code' => 'reports.export', 'module' => 'Reports', 'action' => 'EXPORT', 'description_key' => 'permissions.reports_export.description'],
            ['code' => 'departments.view', 'module' => 'Departments', 'action' => 'VIEW', 'description_key' => 'permissions.departments_view.description'],
            ['code' => 'departments.manage', 'module' => 'Departments', 'action' => 'MANAGE', 'description_key' => 'permissions.departments_manage.description'],
            ['code' => 'users.manage', 'module' => 'Security', 'action' => 'MANAGE_USERS', 'description_key' => 'permissions.users_manage.description'],
            ['code' => 'roles.manage', 'module' => 'Security', 'action' => 'MANAGE_ROLES', 'description_key' => 'permissions.roles_manage.description'],
            ['code' => 'audit.view', 'module' => 'Security', 'action' => 'VIEW_AUDIT', 'description_key' => 'permissions.audit_view.description'],
            ['code' => 'settings.manage', 'module' => 'System', 'action' => 'MANAGE_SETTINGS', 'description_key' => 'permissions.settings_manage.description'],
            ['code' => 'approval_workflows.view', 'module' => 'Approval Workflows', 'action' => 'VIEW', 'description_key' => 'permissions.approval_workflows_view.description'],
            ['code' => 'approval_workflows.manage', 'module' => 'Approval Workflows', 'action' => 'MANAGE', 'description_key' => 'permissions.approval_workflows_manage.description'],
            ['code' => 'approvals.view', 'module' => 'Approvals', 'action' => 'VIEW', 'description_key' => 'permissions.approvals_view.description'],
            ['code' => 'approvals.decide', 'module' => 'Approvals', 'action' => 'DECIDE', 'description_key' => 'permissions.approvals_decide.description'],
            ['code' => 'student_policies.view', 'module' => 'Student Policies', 'action' => 'VIEW', 'description_key' => 'permissions.student_policies_view.description'],
            ['code' => 'student_policies.manage', 'module' => 'Student Policies', 'action' => 'MANAGE', 'description_key' => 'permissions.student_policies_manage.description'],
            ['code' => 'student_events.view', 'module' => 'StudentEvents', 'action' => 'view', 'description_key' => 'permissions.student_events_view.description'],
            ['code' => 'student_events.manage', 'module' => 'StudentEvents', 'action' => 'manage', 'description_key' => 'permissions.student_events_manage.description'],
            ['code' => 'student_events.attendance.manage', 'module' => 'StudentEvents', 'action' => 'attendance_manage', 'description_key' => 'permissions.student_events_attendance_manage.description'],
            ['code' => 'student_events.delete', 'module' => 'StudentEvents', 'action' => 'delete', 'description_key' => 'permissions.student_events_delete.description'],
            ['code' => 'clinical_feedback.view', 'module' => 'Clinical Student Feedback', 'action' => 'VIEW', 'description_key' => 'permissions.clinical_feedback_view.description'],
            ['code' => 'clinical_feedback.comments', 'module' => 'Clinical Student Feedback', 'action' => 'COMMENTS', 'description_key' => 'permissions.clinical_feedback_comments.description'],
            ['code' => 'clinical_feedback.moderate', 'module' => 'Clinical Student Feedback', 'action' => 'MODERATE', 'description_key' => 'permissions.clinical_feedback_moderate.description'],
            ['code' => 'clinical_feedback.manage', 'module' => 'Clinical Student Feedback', 'action' => 'MANAGE', 'description_key' => 'permissions.clinical_feedback_manage.description'],
            ['code' => 'clinical_feedback.test', 'module' => 'Clinical Student Feedback', 'action' => 'TEST', 'description_key' => 'permissions.clinical_feedback_test.description'],
            ['code' => 'clinical_feedback.delete_test', 'module' => 'Clinical Student Feedback', 'action' => 'DELETE_TEST', 'description_key' => 'permissions.clinical_feedback_delete_test.description'],
            ['code' => 'clinical_feedback.publish_marks', 'module' => 'Clinical Student Feedback', 'action' => 'PUBLISH_MARKS', 'description_key' => 'permissions.clinical_feedback_publish_marks.description'],
            ['code' => 'clinical_field_monitoring.view', 'module' => 'Clinical Field Monitoring', 'action' => 'VIEW', 'description_key' => 'permissions.clinical_field_monitoring_view.description'],
            ['code' => 'clinical_field_monitoring.create_assistant', 'module' => 'Clinical Field Monitoring', 'action' => 'CREATE_ASSISTANT', 'description_key' => 'permissions.clinical_field_monitoring_create_assistant.description'],
            ['code' => 'clinical_field_monitoring.create_department_report', 'module' => 'Clinical Field Monitoring', 'action' => 'CREATE_DEPARTMENT_REPORT', 'description_key' => 'permissions.clinical_field_monitoring_create_department_report.description'],
            ['code' => 'clinical_field_monitoring.create_supervisory_visit', 'module' => 'Clinical Field Monitoring', 'action' => 'CREATE_SUPERVISORY_VISIT', 'description_key' => 'permissions.clinical_field_monitoring_create_supervisory_visit.description'],
            ['code' => 'clinical_field_monitoring.review', 'module' => 'Clinical Field Monitoring', 'action' => 'REVIEW', 'description_key' => 'permissions.clinical_field_monitoring_review.description'],
            ['code' => 'clinical_field_monitoring.export', 'module' => 'Clinical Field Monitoring', 'action' => 'EXPORT', 'description_key' => 'permissions.clinical_field_monitoring_export.description'],
            ['code' => 'clinical_field_monitoring.manage', 'module' => 'Clinical Field Monitoring', 'action' => 'MANAGE', 'description_key' => 'permissions.clinical_field_monitoring_manage.description'],
            ['code' => 'clinical_field_monitoring.delete', 'module' => 'Clinical Field Monitoring', 'action' => 'DELETE', 'description_key' => 'permissions.clinical_field_monitoring_delete.description'],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(['code' => $permission['code']], $permission);
        }
    }
}
