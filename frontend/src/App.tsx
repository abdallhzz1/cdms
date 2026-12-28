import { Routes, Route, Navigate, useParams } from 'react-router-dom';
import { MainLayout } from '@/components/layout/MainLayout';
import { ClinicalStudentAssessmentsPage } from '@/pages/public/ClinicalStudentAssessmentsPage';
import { ClinicalStudentFeedbackPage } from '@/pages/clinical/ClinicalStudentFeedbackPage';
import { FoundationHome } from '@/pages/FoundationHome';
import { LoginPage } from '@/pages/LoginPage';
import { NotFound } from '@/pages/NotFound';
import { ProtectedRoute } from '@/auth/ProtectedRoute';
import { useAuth } from '@/auth/AuthContext';
import { BasicLectureSessionPage } from '@/pages/basic/BasicAttendancePage';
import { BasicAttendanceLegacyRedirect, BasicAttendanceSetup } from '@/pages/basic/BasicAttendanceWorkspace';
import { BasicAttendanceCatalogPage } from '@/pages/basic/BasicAttendanceCatalogPage';
import { BasicAttendanceOverviewPage } from '@/pages/basic/BasicAttendanceOverviewPage';
import { PublicLectureAttendancePage } from '@/pages/basic/PublicLectureAttendancePage';

import { ClinicalDashboard } from '@/pages/ClinicalDashboard';
import { ReportsDashboard } from '@/pages/ReportsDashboard';
import { DirectoryPage } from '@/pages/DirectoryPage';
import { StudentProfilePage } from '@/pages/StudentProfilePage';
import { StudentGroupsPage } from '@/pages/StudentGroupsPage';
import { StaffProfilePage } from '@/pages/StaffProfilePage';
import { MyProfilePage } from '@/pages/MyProfilePage';
import { CoursesPage } from '@/pages/CoursesPage';
import { CourseDetailsPage } from '@/pages/CourseDetailsPage';
import { GradesPage } from '@/pages/GradesPage';
import { RtaAssignmentsPage } from '@/pages/RtaAssignmentsPage';

// New Clinical Module
import { DistributionPage } from '@/pages/clinical/DistributionPage';
import { ClinicalSchedulePage } from '@/pages/clinical/ClinicalSchedulePage';
import { AttendanceMasterPage } from '@/pages/clinical/AttendanceMasterPage';
import { AssessmentsMasterPage } from '@/pages/clinical/AssessmentsMasterPage';
import { SupervisorPortalPage } from '@/pages/clinical/SupervisorPortalPage';
import { SupervisorAttendancePage } from '@/pages/clinical/SupervisorAttendancePage';
import { UniversityAttendanceAdminPage } from '@/pages/clinical/UniversityAttendanceAdminPage';
import { SupervisorQrAttendanceWorkspace } from '@/pages/clinical/SupervisorQrAttendanceWorkspace';
import { SupervisorAssessmentsPage } from '@/pages/clinical/SupervisorAssessmentsPage';
import { SupervisorOscePage } from '@/pages/clinical/SupervisorOscePage';
import { AssessmentCriteriaPage } from '@/pages/clinical/AssessmentCriteriaPage';
import { DeptHeadProfilePage } from '@/pages/department/DeptHeadProfilePage';
import { ClinicalSupervisorsDirectoryPage } from '@/pages/clinical/ClinicalSupervisorsDirectoryPage';
import { ClinicalSupervisorProfilePage } from '@/pages/clinical/ClinicalSupervisorProfilePage';
import { ClinicalSupervisorEvaluationsPage } from '@/pages/clinical/ClinicalSupervisorEvaluationsPage';
import { AdvisingDashboardPage } from '@/pages/advising/AdvisingDashboardPage';
import { AdvisingAssignmentsPage } from '@/pages/advising/AdvisingAssignmentsPage';
import { EarlyWarningPage } from '@/pages/advising/EarlyWarningPage';
import { AdvisingFormsPage } from '@/pages/advising/AdvisingFormsPage';
import { AdvisingLogsPage } from '@/pages/advising/AdvisingLogsPage';
import { AdvisingDetailsPage } from '@/pages/AdvisingDetailsPage';
import { TasksPage } from '@/pages/TasksPage';
// New Quality Module
import { QualityDashboardPage } from '@/pages/quality/QualityDashboardPage';
import { SurveysPage } from '@/pages/quality/SurveysPage';
import { SurveyDetailsPage } from '@/pages/quality/SurveyDetailsPage';
import { ImprovementPlansPage } from '@/pages/quality/ImprovementPlansPage';
import { KpiPage } from '@/pages/quality/KpiPage';
import { QualityOperationsPage } from '@/pages/quality/QualityOperationsPage';
import { MeetingsPage } from '@/pages/MeetingsPage';
import { MeetingDetailsPage } from '@/pages/MeetingDetailsPage';
import { MeetingRepositoriesPage } from '@/pages/MeetingRepositoriesPage';
import { ConfidentialFinancialVaultsPage } from '@/pages/ConfidentialFinancialVaultsPage';
import { ClinicalFinancialCalculationPage } from '@/pages/ClinicalFinancialCalculationPage';
import { AcademicCalendarPage } from '@/pages/AcademicCalendarPage';
import { EvaluationFormsPage } from '@/pages/EvaluationFormsPage';
import { ExternalElectivesPage } from '@/pages/ExternalElectivesPage';
import { ResearchProjectsPage } from '@/pages/ResearchProjectsPage';
import { SkillLogbookPage } from '@/pages/SkillLogbookPage';
import { StaffAllocationsPage } from '@/pages/StaffAllocationsPage';
import { DepartmentHeadEvaluationsPage } from '@/pages/DepartmentHeadEvaluationsPage';
import { PartnershipsPage } from '@/pages/PartnershipsPage';
import { UsersPage } from '@/pages/UsersPage';
import { AuditLogsPage } from '@/pages/AuditLogsPage';
import { ActiveSessionsPage } from '@/pages/admin/ActiveSessionsPage';
import { PermissionMatrixPage } from '@/pages/admin/PermissionMatrixPage';
import { ApprovalWorkflowsPage } from '@/pages/admin/ApprovalWorkflowsPage';
import { ApprovalsPage } from '@/pages/ApprovalsPage';
import { DepartmentsManagementPage } from '@/pages/admin/DepartmentsManagementPage';
import { SystemHealthPage } from '@/pages/admin/SystemHealthPage';
import { SystemSettingsPage } from '@/pages/admin/SystemSettingsPage';
import { AdminClinicalAssessmentsPage } from '@/pages/admin/AdminClinicalAssessmentsPage';
import { InboxPage } from '@/pages/InboxPage';
import { OutboxPage } from '@/pages/OutboxPage';
import { CorrespondenceDetailsPage } from '@/pages/CorrespondenceDetailsPage';
import { PublicClinicalSchedulePage } from '@/pages/public/PublicClinicalSchedulePage';
import { PublicStudentRegistrationPage } from '@/pages/PublicStudentRegistrationPage';
import { PublicQualitySurveyPage } from '@/pages/public/PublicQualitySurveyPage';
import { PublicMeetingRepositoryPage } from '@/pages/public/PublicMeetingRepositoryPage';
import { ProtectedFinancialDocumentPage } from '@/pages/public/ProtectedFinancialDocumentPage';
import { NotificationsPage } from '@/pages/NotificationsPage';
import { StudentPoliciesPage } from '@/pages/StudentPoliciesPage';
import { StudentPolicyCampaignPage } from '@/pages/StudentPolicyCampaignPage';
import { PublicStudentPolicyPage } from '@/pages/public/PublicStudentPolicyPage';
import { PublicClinicalAttendancePage } from '@/pages/public/PublicClinicalAttendancePage';
import { StudentEventsPage } from '@/pages/StudentEventsPage';
import { PublicStudentEventCheckInPage } from '@/pages/public/PublicStudentEventCheckInPage';
import { PublicSimpleEventCheckInPage } from '@/pages/public/PublicSimpleEventCheckInPage';
import { ClinicalFieldMonitoringPage } from '@/pages/ClinicalFieldMonitoringPage';

function SurveyTabRedirect({ tab }: { tab: 'responses' | 'participation' }) {
  const { id } = useParams();
  return <Navigate to={`/quality/surveys/${id}?tab=${tab}`} replace />;
}

function DefaultAuthenticatedHome() {
  const { user } = useAuth();
  const roles = user?.roles ?? [];
  if (roles.length > 0 && roles.every(role => ['BASIC_LECTURER', 'BASIC_ATTENDANCE_ADMIN'].includes(role))) return <Navigate to="/basic-attendance" replace />;
  const isSupervisorOnly = roles.length === 1 && roles.includes('CLINICAL_SUPERVISOR');

  return isSupervisorOnly
    ? <Navigate to="/supervisor/portal" replace />
    : <FoundationHome />;
}

export function App() {
  return (
    <Routes>
      <Route path="/portal/clinical-assessments" element={<ClinicalStudentAssessmentsPage />} />
      <Route path="/login" element={<LoginPage />} />
      <Route path="/lecture-attendance" element={<PublicLectureAttendancePage />} />
      <Route path="/event-check-in" element={<PublicStudentEventCheckInPage />} />
      <Route path="/event-check-in/:publicId" element={<PublicSimpleEventCheckInPage />} />
      <Route path="/public/student-registration" element={<PublicStudentRegistrationPage />} />
      <Route path="/survey/:publicId" element={<PublicQualitySurveyPage />} />
      <Route path="/shared/meeting-repositories/:token" element={<PublicMeetingRepositoryPage />} />
      <Route path="/secure/financial-documents/:token" element={<ProtectedFinancialDocumentPage />} />
      <Route path="/student-registration" element={<PublicStudentRegistrationPage />} />
      <Route path="/student-registration/:publicId" element={<PublicStudentRegistrationPage />} />
      <Route path="/public/student-registration/:publicId" element={<PublicStudentRegistrationPage />} />
      <Route path="/portal/clinical-schedule" element={<PublicClinicalSchedulePage />} />
      <Route path="/portal/student-lookup" element={<PublicClinicalSchedulePage />} />
      <Route path="/clinical-attendance" element={<PublicClinicalAttendancePage />} />
      <Route path="/portal/student-policies/:publicId" element={<PublicStudentPolicyPage />} />
      <Route
        path="/*"
        element={
          <ProtectedRoute>
            <MainLayout>
              <Routes>
                <Route path="/" element={<DefaultAuthenticatedHome />} />
                
                {/* Academic Affairs & Plans */}
                <Route path="/courses" element={<CoursesPage />} />
                <Route path="/basic-attendance" element={<BasicAttendanceCatalogPage />} />
                 <Route path="/basic-attendance/semester-report" element={<BasicAttendanceOverviewPage />} />
                 <Route path="/basic-attendance/monthly-report" element={<BasicAttendanceOverviewPage />} />
                <Route path="/basic-attendance/courses/:courseId" element={<BasicAttendanceCatalogPage />} />
                <Route path="/basic-attendance/students" element={<Navigate to="/basic-attendance" replace />} />
                <Route path="/basic-attendance/reports" element={<Navigate to="/basic-attendance" replace />} />
                <Route path="/basic-attendance/setup/:kind" element={<BasicAttendanceSetup />} />
                <Route path="/basic-attendance/sections/:sectionId" element={<BasicAttendanceCatalogPage />} />
                <Route path="/basic-attendance/sections/:sectionId/lectures" element={<BasicAttendanceCatalogPage />} />
                <Route path="/basic-attendance/sections/:sectionId/roster" element={<BasicAttendanceLegacyRedirect />} />
                <Route path="/basic-attendance/sections/:sectionId/report" element={<BasicAttendanceCatalogPage />} />
                <Route path="/basic-attendance/sessions/:sessionId" element={<BasicLectureSessionPage />} />
                <Route path="/study-plans/*" element={<Navigate to="/courses" replace />} />
                <Route path="/courses/:courseId" element={<CourseDetailsPage />} />
                <Route path="/grades" element={<GradesPage />} />
                <Route path="/rta-assignments" element={<ProtectedRoute requiredPermission="rta_assignments.manage"><RtaAssignmentsPage /></ProtectedRoute>} />
                
                {/* Students & Staff */}
                <Route path="/directory" element={<DirectoryPage kind="students" />} />
                <Route path="/events" element={<ProtectedRoute requiredPermission="student_events.view"><StudentEventsPage /></ProtectedRoute>} />
                <Route path="/students/:id" element={<StudentProfilePage />} />
                <Route path="/students/groups" element={<StudentGroupsPage />} />
                <Route path="/student-policies" element={<ProtectedRoute requiredAnyPermission={['student_policies.view','student_policies.manage']}><StudentPoliciesPage /></ProtectedRoute>} />
                <Route path="/student-policies/:id" element={<ProtectedRoute requiredAnyPermission={['student_policies.view','student_policies.manage']}><StudentPolicyCampaignPage /></ProtectedRoute>} />
                <Route path="/distribution/groups" element={<StudentGroupsPage />} />
                <Route path="/staff/:id" element={<StaffProfilePage />} />
                <Route path="/profile" element={<MyProfilePage />} />
                <Route path="/notifications" element={<NotificationsPage />} />
                <Route path="/approvals" element={<ProtectedRoute requiredPermission="approvals.view"><ApprovalsPage /></ProtectedRoute>} />

                {/* Technical administration screens are governed by the same
                    permissions exposed in the admin matrix. */}
                <Route 
                  path="/users" 
                  element={
                    <ProtectedRoute requiredPermission="users.manage">
                      <UsersPage />
                    </ProtectedRoute>
                  } 
                />
                <Route 
                  path="/audit-logs" 
                  element={
                    <ProtectedRoute requiredPermission="audit.view">
                      <AuditLogsPage />
                    </ProtectedRoute>
                  } 
                />
                <Route 
                  path="/admin/sessions" 
                  element={
                    <ProtectedRoute requiredPermission="users.manage">
                      <ActiveSessionsPage />
                    </ProtectedRoute>
                  } 
                />
                <Route 
                  path="/admin/permissions" 
                  element={
                    <ProtectedRoute requiredPermission="roles.manage">
                      <PermissionMatrixPage />
                    </ProtectedRoute>
                  } 
                />
                <Route path="/admin/approval-workflows" element={<ProtectedRoute requiredPermission="approval_workflows.view"><ApprovalWorkflowsPage /></ProtectedRoute>} />
                <Route 
                  path="/admin/departments" 
                  element={
                    <ProtectedRoute requiredPermission="departments.manage">
                      <DepartmentsManagementPage />
                    </ProtectedRoute>
                  } 
                />
                <Route 
                  path="/admin/health" 
                  element={
                    <ProtectedRoute requiredPermission="settings.manage">
                      <SystemHealthPage />
                    </ProtectedRoute>
                  } 
                />
                <Route 
                  path="/admin/settings" 
                  element={
                    <ProtectedRoute requiredPermission="settings.manage">
                      <SystemSettingsPage />
                    </ProtectedRoute>
                  } 
                />

                {/* Clinical Training Module */}
                <Route path="/distribution" element={<DistributionPage />} />
                {/* Legacy workbench routes -> redirect to DistributionPage (which has full workbench) */}
                <Route path="/distribution/workbench" element={<DistributionPage />} />
                <Route path="/distribution/workbench/:versionId" element={<DistributionPage />} />
                {/* Legacy roster routes -> redirect to clinical schedule */}
                <Route path="/distribution/:siteId" element={<Navigate to="/clinical/schedule" replace />} />
                <Route path="/clinical/schedule" element={<ProtectedRoute requiredPermission="clinical_schedule.view"><ClinicalSchedulePage /></ProtectedRoute>} />
                <Route path="/supervisor/portal" element={<SupervisorPortalPage />} />
                <Route path="/supervisor/schedule" element={<Navigate to="/supervisor/portal" replace />} />
                <Route path="/supervisor/attendance" element={<SupervisorAttendancePage />} />
                <Route path="/supervisor/attendance/qr" element={<SupervisorQrAttendanceWorkspace />} />
                <Route path="/supervisor/assessments" element={<SupervisorAssessmentsPage />} />
                <Route path="/supervisor/osce" element={<SupervisorOscePage />} />
                <Route path="/assessments/criteria" element={<ProtectedRoute requiredPermission="assessment.criteria.manage"><AssessmentCriteriaPage /></ProtectedRoute>} />
                {/* Legacy roster routes -> redirect to clinical schedule */}
                <Route path="/departments/:id/roster" element={<Navigate to="/clinical/schedule" replace />} />
                <Route path="/training-sites/:id/roster" element={<Navigate to="/clinical/schedule" replace />} />
                <Route path="/clinical/dashboard" element={<ClinicalDashboard />} />
                <Route path="/attendance" element={<ProtectedRoute requiredPermission="attendance.review"><AttendanceMasterPage /></ProtectedRoute>} />
                <Route path="/attendance/university" element={<ProtectedRoute requiredAnyPermission={['university_lectures.manage','university_lectures.attendance.view','university_lectures.attendance.manage','university_lectures.attendance.correct_approved','attendance.record']}><UniversityAttendanceAdminPage /></ProtectedRoute>} />
                <Route path="/assessments" element={<ProtectedRoute requiredPermission="assessment.review"><AssessmentsMasterPage /></ProtectedRoute>} />
                <Route path="/clinical-student-feedback" element={<ProtectedRoute requiredAnyPermission={["clinical_feedback.view", "clinical_feedback.comments", "clinical_feedback.manage", "clinical_feedback.publish_marks"]}><ClinicalStudentFeedbackPage /></ProtectedRoute>} />
                <Route path="/clinical-field-monitoring" element={<ProtectedRoute requiredPermission="clinical_field_monitoring.view"><ClinicalFieldMonitoringPage /></ProtectedRoute>} />
                <Route path="/admin/clinical-assessments" element={<ProtectedRoute requiredRole="SYS_ADMIN"><AdminClinicalAssessmentsPage /></ProtectedRoute>} />
                
                {/* Correspondence & Tasks */}
                <Route path="/inbox" element={<InboxPage />} />
                <Route path="/outbox" element={<OutboxPage />} />
                <Route path="/correspondence/:id" element={<CorrespondenceDetailsPage />} />
                <Route path="/tasks" element={<TasksPage />} />
                
                {/* Quality Module */}
                <Route path="/quality" element={<QualityDashboardPage />} />
                <Route path="/quality/surveys" element={<SurveysPage />} />
                <Route path="/quality/surveys/:id" element={<SurveyDetailsPage />} />
                <Route path="/quality/surveys/:id/responses" element={<SurveyTabRedirect tab="responses" />} />
                <Route path="/quality/surveys/:id/participation" element={<SurveyTabRedirect tab="participation" />} />
                <Route path="/quality/improvement" element={<ImprovementPlansPage />} />
                <Route path="/quality/kpis" element={<KpiPage />} />
                <Route path="/quality/operations" element={<QualityOperationsPage />} />
                <Route path="/meetings" element={<MeetingsPage />} />
                <Route path="/meetings/repositories" element={<MeetingRepositoriesPage />} />
                <Route path="/finance/confidential-documents" element={<ProtectedRoute requiredPermission="confidential_finance.manage"><ConfidentialFinancialVaultsPage /></ProtectedRoute>} />
                <Route path="/finance/clinical-calculation" element={<ProtectedRoute requiredPermission="finance.clinical_calculation.view"><ClinicalFinancialCalculationPage /></ProtectedRoute>} />
                <Route path="/meetings/:id" element={<MeetingDetailsPage />} />
                <Route path="/academic/calendar" element={<ProtectedRoute requiredPermission="academic_years.view"><AcademicCalendarPage /></ProtectedRoute>} />

                <Route path="/evaluations" element={<EvaluationFormsPage />} />
                <Route path="/operational/reports" element={<ReportsDashboard />} />
                
                {/* Misc */}
                {/* Advising */}
                <Route path="/advising" element={<AdvisingDashboardPage />} />
                <Route path="/advising/assignments" element={<AdvisingAssignmentsPage />} />
                <Route path="/advising/forms" element={<AdvisingFormsPage />} />
                <Route path="/advising/logs" element={<AdvisingLogsPage />} />
                <Route path="/advising/records/:id" element={<AdvisingDetailsPage />} />
                <Route path="/advising/early-warning" element={<EarlyWarningPage />} />
                <Route path="/external-electives" element={<ExternalElectivesPage />} />
                <Route path="/research-projects" element={<ResearchProjectsPage />} />
                <Route path="/skill-logbook" element={<SkillLogbookPage />} />
                <Route path="/department-heads" element={<StaffAllocationsPage />} />
                <Route path="/department-head-evaluations" element={<DepartmentHeadEvaluationsPage />} />
                <Route path="/staff-allocations" element={<Navigate to="/department-heads" replace />} />
                <Route path="/dept-heads/:id" element={<DeptHeadProfilePage />} />
                <Route path="/dept-heads/me" element={<Navigate to="/profile?section=professional" replace />} />
                
                <Route path="/clinical-supervisors" element={<ClinicalSupervisorsDirectoryPage />} />
                <Route path="/clinical-supervisor-evaluations" element={<ClinicalSupervisorEvaluationsPage />} />
                <Route path="/clinical-supervisors/me" element={<ClinicalSupervisorProfilePage />} />
                <Route path="/clinical-supervisors/:id" element={<ClinicalSupervisorProfilePage />} />
                <Route path="/partnerships" element={<PartnershipsPage />} />
                
                <Route path="*" element={<NotFound />} />
              </Routes>
            </MainLayout>
          </ProtectedRoute>
        }
      />
    </Routes>
  );
}
