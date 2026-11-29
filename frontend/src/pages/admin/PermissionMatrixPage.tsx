import { useEffect, useMemo, useState, type ComponentType } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import {
  BarChart3,
  BookOpen,
  CalendarDays,
  Check,
  ChevronDown,
  ClipboardCheck,
  FolderGit2,
  GraduationCap,
  LayoutGrid,
  Loader2,
  LockKeyhole,
  Monitor,
  Search,
  Shield,
  ShieldCheck,
  Users,
} from 'lucide-react';
import { apiFetch } from '@/api/client';
import { ErrorState } from '@/components/ui/ErrorState';
import { LoadingState } from '@/components/ui/LoadingState';
import { PageHeader } from '@/components/ui/PageHeader';
import { Modal } from '@/components/ui/Modal';
import { useI18n } from '@/i18n/I18nContext';

type Icon = ComponentType<{ className?: string }>;
type Role = { id: number; code: string; name: string; users_count: number };
type Permission = { id: number; code: string; module: string; action: string };
type MatrixPermission = { permission_id: number; granted: boolean };
type MatrixRole = { role_id: number; permissions: MatrixPermission[] };
type MatrixResponse = { roles: Role[]; permissions: Permission[]; matrix: MatrixRole[] };
type DirectAccessUser = {
  id: number;
  name: string;
  email: string;
  roles: string[];
  direct_granted: boolean;
  role_granted: boolean;
};
type DirectAccessResponse = {
  permission: { id: number; code: string };
  users: DirectAccessUser[];
};
type LocalizedLabel = { ar: string; en: string };

const ROLE_LABELS: Record<string, { label: LocalizedLabel; icon: Icon }> = {
  BASIC_LECTURER: { label: { ar: 'محاضر الدائرة الأساسية', en: 'Basic Sciences Lecturer' }, icon: GraduationCap },
  BASIC_ATTENDANCE_ADMIN: { label: { ar: 'مسؤول حضور الدائرة الأساسية', en: 'Basic Attendance Administrator' }, icon: ClipboardCheck },
  SYS_ADMIN: { label: { ar: 'مدير النظام التقني', en: 'System Administrator' }, icon: Monitor },
  CLINICAL_DIRECTOR: { label: { ar: 'مدير الدائرة السريرية', en: 'Clinical Director' }, icon: ShieldCheck },
  DEPARTMENT_HEAD: { label: { ar: 'رئيس القسم الأكاديمي', en: 'Academic Department Head' }, icon: GraduationCap },
  CLINICAL_SUPERVISOR: { label: { ar: 'المشرف السريري', en: 'Clinical Supervisor' }, icon: Users },
  DEAN: { label: { ar: 'عميد الكلية', en: 'Dean' }, icon: Shield },
  VICE_DEAN: { label: { ar: 'نائب العميد', en: 'Vice Dean' }, icon: Shield },
  RTA: { label: { ar: 'مساعد البحث والتدريس', en: 'Research and Teaching Assistant' }, icon: ClipboardCheck },
  ACADEMIC_ADVISOR: { label: { ar: 'المرشد الأكاديمي', en: 'Academic Advisor' }, icon: BookOpen },
  QUALITY: { label: { ar: 'مسؤول الجودة والاعتماد', en: 'Quality and Accreditation Officer' }, icon: BarChart3 },
  ADMIN_ASSISTANT: { label: { ar: 'المساعد الإداري', en: 'Administrative Assistant' }, icon: FolderGit2 },
};

const MODULES: Record<string, { label: LocalizedLabel; icon: Icon }> = {
  BasicAttendance: { label: { ar: 'حضور محاضرات الدائرة الأساسية', en: 'Basic Sciences Lecture Attendance' }, icon: ClipboardCheck },
  People: { label: { ar: 'الكادر والمشرفون', en: 'Staff and Supervisors' }, icon: Users },
  'Clinical Supervisors': { label: { ar: 'بروفايلات المشرفين والمتابعة والأعذار', en: 'Supervisor Profiles, Follow-up and Excuses' }, icon: ShieldCheck },
  Students: { label: { ar: 'شؤون الطلبة', en: 'Student Affairs' }, icon: GraduationCap },
  Grades: { label: { ar: 'العلامات الأكاديمية', en: 'Academic Grades' }, icon: ClipboardCheck },
  Distribution: { label: { ar: 'التوزيع والجدول السريري', en: 'Clinical Distribution and Schedule' }, icon: CalendarDays },
  Rotations: { label: { ar: 'التوزيع والجدول السريري', en: 'Clinical Distribution and Schedule' }, icon: CalendarDays },
  Courses: { label: { ar: 'المساقات والخطط الدراسية', en: 'Courses and Study Plans' }, icon: BookOpen },
  'Course Reports': { label: { ar: 'تقارير المساقات السريرية', en: 'Clinical Course Reports' }, icon: BookOpen },
  Attendance: { label: { ar: 'الحضور والغياب', en: 'Attendance' }, icon: ClipboardCheck },
  'University Lectures': { label: { ar: 'محاضرات الجامعة', en: 'University Lectures' }, icon: CalendarDays },
  StudentEvents: { label: { ar: 'فعاليات الكلية', en: 'College Events' }, icon: CalendarDays },
  Assessment: { label: { ar: 'التقييم والإشراف السريري', en: 'Clinical Assessment and Supervision' }, icon: ShieldCheck },
  'Clinical Supervisor Evaluations': { label: { ar: 'تقييم المشرفين السريريين', en: 'Clinical Supervisor Evaluations' }, icon: ClipboardCheck },
  'Department Head Evaluations': { label: { ar: 'تقييم رؤساء الأقسام', en: 'Department Head Evaluations' }, icon: ClipboardCheck },
  Correspondence: { label: { ar: 'المراسلات', en: 'Correspondence' }, icon: FolderGit2 },
  Meetings: { label: { ar: 'الاجتماعات', en: 'Meetings' }, icon: CalendarDays },
  Tasks: { label: { ar: 'المهام والتكليفات', en: 'Tasks and Assignments' }, icon: FolderGit2 },
  Reports: { label: { ar: 'التقارير والإحصائيات', en: 'Reports and Statistics' }, icon: BarChart3 },
  Quality: { label: { ar: 'الجودة والاعتماد', en: 'Quality and Accreditation' }, icon: BarChart3 },
  KPIs: { label: { ar: 'مؤشرات الأداء', en: 'Performance Indicators' }, icon: BarChart3 },
  Performance: { label: { ar: 'تقارير الأداء', en: 'Performance Reports' }, icon: BarChart3 },
  Advising: { label: { ar: 'الإرشاد الأكاديمي', en: 'Academic Advising' }, icon: BookOpen },
  Security: { label: { ar: 'المستخدمون والصلاحيات', en: 'Users and Permissions' }, icon: Shield },
  System: { label: { ar: 'إعدادات النظام', en: 'System Settings' }, icon: Monitor },
  'Approval Workflows': { label: { ar: 'إعداد مسارات الاعتماد', en: 'Approval Workflow Setup' }, icon: ShieldCheck },
  Approvals: { label: { ar: 'مركز الاعتمادات', en: 'Approval Center' }, icon: ShieldCheck },
  'Academic Years': { label: { ar: 'الأعوام الأكاديمية', en: 'Academic Years' }, icon: CalendarDays },
  AcademicYears: { label: { ar: 'الأعوام الأكاديمية', en: 'Academic Years' }, icon: CalendarDays },
  Departments: { label: { ar: 'الأقسام الأكاديمية', en: 'Academic Departments' }, icon: LayoutGrid },
  Groups: { label: { ar: 'المجموعات الطلابية', en: 'Student Groups' }, icon: Users },
  'Training Sites': { label: { ar: 'المستشفيات ومواقع التدريب', en: 'Hospitals and Training Sites' }, icon: ShieldCheck },
  Partnerships: { label: { ar: 'الشراكات السريرية', en: 'Clinical Partnerships' }, icon: ShieldCheck },
  GroupRegistration: { label: { ar: 'تسجيل مجموعات الطلبة', en: 'Student Group Registration' }, icon: GraduationCap },
  'Confidential Finance': { label: { ar: 'الخزنة المالية السرية', en: 'Confidential Finance Vault' }, icon: LockKeyhole },
  'Clinical Student Feedback': { label: { ar: 'تقييمات الطلبة والتغذية الراجعة السرية', en: 'Student Marks and Confidential Feedback' }, icon: LockKeyhole },
  'Student Policies': { label: { ar: 'سياسات وتعهدات الطلبة', en: 'Student Policies and Acknowledgements' }, icon: ClipboardCheck },
};

const PERMISSION_LABELS: Record<string, string> = {
  'clinical_feedback.view': 'عرض نتائج التغذية الراجعة المجمعة للطلبة',
  'clinical_feedback.comments': 'قراءة ملاحظات الطلبة بعد تنقيحها',
  'clinical_feedback.moderate': 'مراجعة الملاحظات السرية وتنقيح الهوية وتوثيق المتابعة',
  'clinical_feedback.manage': 'تفعيل بوابة التقييمات وإدارة إتاحتها',
  'clinical_feedback.test': 'فحص بوابة التقييمات لطالب موجود بحساب إداري',
  'clinical_feedback.delete_test': 'حذف ردود الفحص والتجارب الإدارية الخاصة بك',
  'clinical_feedback.publish_marks': 'نشر التقييمات السريرية الرسمية للطلبة',
  'clinical_supervisors.view': 'عرض المستشفيات وبروفايلات المشرفين',
  'clinical_supervisors.update': 'تعديل بيانات بروفايل المشرف الرسمية والمهنية',
  'supervisor_documents.view': 'عرض وتنزيل الوثائق المهنية للمشرف',
  'supervisor_documents.upload': 'رفع وثائق مهنية بالنيابة عن المشرف',
  'supervisor_documents.delete': 'حذف الوثائق المهنية للمشرف',
  'supervisor_records.view': 'عرض سجلات المتابعة والأعذار والملاحظات الداخلية',
  'supervisor_records.create': 'تسجيل غياب أو ملاحظة أو رفع عذر وملف بالنيابة عن المشرف',
  'supervisor_records.review': 'مراجعة أعذار المشرفين وقبولها أو رفضها',
  'supervisor_records.delete': 'حذف سجل متابعة أو عذر مع توثيق السبب',
  'basic_attendance.amend_finalized': 'إلحاق طالب بكشف محاضرة معتمد وتحديد حضوره أو غيابه',
  'students.view': 'عرض دليل الطلبة',
  'students.create': 'إضافة الطلبة واستيراد كشوفاتهم',
  'students.update': 'تعديل بيانات الطلبة',
  'students.delete': 'حذف سجلات الطلبة',
  'students.export': 'تصدير كشوفات الطلبة',
  'grades.view': 'عرض سجل العلامات',
  'grades.create': 'إدخال العلامات',
  'grades.update': 'تعديل العلامات',
  'grades.lock': 'قفل العلامات ومنع تعديلها',
  'grades.approve': 'اعتماد العلامات',
  'rta_assignments.manage': 'إدارة تكليفات مساعدي البحث والتدريس',
  'distribution.view': 'عرض شاشة التوزيع السريري',
  'clinical_schedule.view': 'عرض الجدول السريري المنشور',
  'distribution.create': 'إنشاء توزيع سريري',
  'distribution.generate': 'توليد التوزيع آليًا',
  'distribution.update': 'تعديل التوزيع السريري',
  'distribution.schedule_rows.manage': 'إدارة صفوف الأطباء والشواغر',
  'distribution.student_portal.manage': 'إدارة بوابة استعلام الطلبة',
  'distribution.validate': 'فحص تعارضات التوزيع',
  'distribution.approve': 'اعتماد التوزيع السريري',
  'distribution.publish': 'نشر التوزيع السريري',
  'distribution.revise': 'إنشاء نسخة لتعديل جدول منشور',
  'distribution.unpublish': 'إلغاء نشر الجدول',
  'distribution.delete': 'حذف التوزيع السريري',
  'distribution.override': 'تجاوز قيود التوزيع استثنائيًا',
  'rotations.view': 'عرض الدورات السريرية',
  'rotations.create': 'إنشاء جدول أسابيع المساق',
  'rotations.update': 'تعديل إعدادات جدول المساق',
  'rotations.delete': 'حذف دورة سريرية',
  'attendance.view': 'عرض سجل الحضور والغياب',
  'attendance.review': 'مراجعة سجل الحضور الشامل',
  'attendance.record': 'تسجيل حضور الطلبة',
  'attendance.note': 'إضافة ملاحظات الغياب دون تعديل الحضور',
  'attendance.qr.reopen_finalized': 'إعادة فتح جلسة QR معتمدة',
  'attendance.excuse': 'توثيق أعذار الغياب',
  'attendance.notify': 'إرسال إنذارات الغياب',
  'university_lectures.attendance.view': 'عرض كشوف حضور جميع محاضرات الجامعة',
  'university_lectures.attendance.correct_approved': 'تصحيح كشف حضور معتمد (للمساعد الإداري فقط)',
  'university_lectures.attendance.manage': 'تسجيل الحضور وفتح وإغلاق QR لجميع محاضرات الجامعة',
  'university_lectures.manage': 'إعداد ومراجعة محاضرات الجامعة',
  'student_events.view': 'عرض فعاليات الكلية وكشوفها',
  'student_events.manage': 'إضافة وتعديل ونشر وأرشفة فعاليات الكلية',
  'student_events.attendance.manage': 'عرض الباركود وتصحيح حضور الفعاليات',
  'student_events.delete': 'حذف أي فعالية وكشف حضورها نهائيًا',
  'university_lectures.delete_with_attendance': 'حذف محاضرة الجامعة وكشوف حضورها نهائيًا (للمساعد الإداري فقط)',
  'assessment.view': 'عرض بوابة التقييم السريري',
  'assessment.review': 'مراجعة التقييمات وإدخالها نيابةً عن المشرف السريري',
  'assessment.create': 'إدخال تقييم سريري',
  'assessment.submit': 'تسليم التقييم السريري',
  'assessment.criteria.manage': 'إدارة معايير نموذج التقييم',
  'supervisor.workspace.view': 'عرض مساحة عمل المشرف السريري',
  'courses.view': 'عرض المساقات',
  'courses.manage': 'إدارة المساقات والخطط الدراسية',
  'course_report.manage': 'إعداد تقارير المساقات السريرية',
  'course_report.approve': 'اعتماد تقارير المساقات',
  'advising.view': 'عرض الإرشاد الأكاديمي',
  'advising.manage': 'إدارة جلسات الإرشاد',
  'advising.assign': 'تعيين المرشدين الأكاديميين',
  'advising.export_pdf': 'تصدير تقارير الإرشاد',
  'quality.view': 'عرض مركز الجودة والاعتماد',
  'quality.manage': 'إدارة أعمال الجودة والتحسين',
  'kpi.manage': 'إدارة مؤشرات الأداء',
  'performance.view': 'عرض تقارير الأداء',
  'clinical_supervisor_evaluations.view': 'عرض تقييمات المشرفين السريريين',
  'clinical_supervisor_evaluations.create': 'إنشاء وتعديل تقييم مشرف سريري',
  'clinical_supervisor_evaluations.approve': 'اعتماد تقييم مشرف سريري',
  'clinical_supervisor_evaluations.export': 'تصدير تقييم مشرف سريري',
  'department_head_evaluations.view': 'عرض تقييمات رؤساء الأقسام',
  'department_head_evaluations.create': 'إنشاء وتعديل تقييم رئيس قسم',
  'department_head_evaluations.approve': 'اعتماد تقييم رئيس قسم',
  'department_head_evaluations.export': 'تصدير تقييم رئيس قسم',
  'correspondence.view': 'عرض المراسلات',
  'correspondence.create': 'إنشاء معاملة جديدة',
  'correspondence.update': 'تعديل المعاملات',
  'correspondence.submit': 'إرسال المراسلات',
  'correspondence.forward': 'تحويل المعاملات',
  'meetings.manage': 'إدارة الاجتماعات والمحاضر',
  'meetings.approve_minutes': 'اعتماد محاضر الاجتماعات',
  'approval_workflows.view': 'عرض إعداد مسارات الاعتماد',
  'approval_workflows.manage': 'تعديل مسارات الاعتماد',
  'approvals.view': 'عرض مركز الاعتمادات',
  'approvals.decide': 'اتخاذ قرار الاعتماد',
  'tasks.view': 'عرض المهام والتكليفات',
  'tasks.manage': 'إدارة وإسناد المهام',
  'reports.view': 'عرض التقارير والإحصائيات',
  'reports.export': 'تصدير التقارير',
  'users.view': 'عرض المستخدمين',
  'users.manage': 'إدارة المستخدمين والجلسات',
  'roles.manage': 'إدارة أدوار وصلاحيات النظام',
  'audit.view': 'عرض سجل العمليات',
  'settings.manage': 'إدارة إعدادات النظام',
  'academic_years.view': 'عرض الأعوام الأكاديمية',
  'academic_years.manage': 'إدارة الأعوام والتقويم الأكاديمي',
  'departments.view': 'عرض الأقسام الأكاديمية',
  'departments.manage': 'إدارة الأقسام الأكاديمية',
  'people.view': 'عرض الكادر والمشرفين',
  'people.manage': 'إدارة الكادر والمشرفين',
  'groups.view': 'عرض المجموعات الطلابية',
  'groups.manage': 'إدارة المجموعات الطلابية',
  'training_sites.view': 'عرض المستشفيات ومواقع التدريب',
  'training_sites.manage': 'إدارة المستشفيات ومواقع التدريب',
  'partnerships.view': 'عرض الشراكات السريرية',
  'partnerships.manage': 'إدارة الشراكات السريرية',
  'group_registration.view': 'عرض تسجيل مجموعات الطلبة',
  'group_registration.manage_roster': 'إدارة قائمة الطلبة المسجلين',
  'group_registration.manage_groups': 'إدارة الدورات والمجموعات الفرعية',
  'group_registration.open_close': 'فتح وإغلاق بوابة التسجيل',
  'group_registration.override': 'تسجيل أو سحب طالب إداريًا',
  'group_registration.export': 'تصدير نتائج التسجيل',
  'confidential_finance.manage': 'دخول وإدارة الخزنة المالية السرية',
  'student_policies.view': 'عرض سياسات وتعهدات الطلبة',
  'student_policies.manage': 'إدارة سياسات وتعهدات الطلبة',
};

const ACTION_LABELS: Record<string, string> = {
  VIEW: 'عرض', CREATE: 'إضافة', UPDATE: 'تعديل', DELETE: 'حذف', MANAGE: 'إدارة',
  APPROVE: 'اعتماد', EXPORT: 'تصدير', PUBLISH: 'نشر', SUBMIT: 'تسليم', LOCK: 'قفل',
  GENERATE: 'توليد', VALIDATE: 'تحقق', OVERRIDE: 'تجاوز', RECORD: 'تسجيل', NOTIFY: 'إشعار',
};

function normalizedModule(module: string) {
  return module === 'Rotations' ? 'Distribution' : module;
}

function moduleInfo(module: string) {
  return MODULES[module] ?? { label: { ar: 'صلاحيات إضافية', en: 'Additional Permissions' }, icon: LayoutGrid };
}

function humanizePermission(permission: Permission) {
  const supervisorLabels: Record<string, string> = {
    'clinical_feedback.view': 'View aggregate student feedback',
    'clinical_feedback.comments': 'Read redacted student comments',
    'clinical_feedback.moderate': 'Review confidential comments, redact identity and follow up',
    'clinical_feedback.manage': 'Configure student portal access',
    'clinical_feedback.test': 'Test an existing student portal through staff authentication',
    'clinical_feedback.delete_test': 'Delete your staff test responses and sessions',
    'clinical_feedback.publish_marks': 'Publish official clinical assessment marks to students',
    'clinical_supervisors.view': 'View hospitals and supervisor profiles',
    'clinical_supervisors.update': 'Edit official and professional supervisor profile data',
    'supervisor_documents.view': 'View and download professional documents',
    'supervisor_documents.upload': 'Upload professional documents on behalf of supervisors',
    'supervisor_documents.delete': 'Delete professional documents',
    'supervisor_records.view': 'View follow-up records, excuses and internal notes',
    'supervisor_records.create': 'Record absences, notes, excuses and files on behalf of supervisors',
    'supervisor_records.review': 'Review, approve or reject supervisor excuses',
    'supervisor_records.delete': 'Delete follow-up records with an audited reason',
  };
  if (supervisorLabels[permission.code]) return supervisorLabels[permission.code];
  const tokens = permission.code.split('.');
  const action = tokens.pop() || permission.action;
  const actionLabels: Record<string, string> = {
    view: 'View', create: 'Create', update: 'Update', delete: 'Delete', manage: 'Manage', approve: 'Approve', export: 'Export',
    publish: 'Publish', submit: 'Submit', lock: 'Lock', generate: 'Generate', validate: 'Validate', override: 'Override', record: 'Record',
    notify: 'Send notifications', decide: 'Make decisions', revise: 'Revise', unpublish: 'Unpublish', assign: 'Assign', close: 'Close', forward: 'Forward',
  };
  const subject = tokens.join(' ').replace(/_/g, ' ').replace(/\b\w/g, (character) => character.toUpperCase());
  return `${actionLabels[action] || action.replace(/_/g, ' ')} ${subject}`.trim();
}

export function PermissionMatrixPage() {
  const { locale, t } = useI18n();
  const ar = locale === 'ar';
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const roleLabel = (code?: string) => code && ROLE_LABELS[code] ? ROLE_LABELS[code].label[locale] : tr('دور مستخدم', 'User Role');
  const moduleLabel = (module: string) => moduleInfo(module).label[locale];
  const localizedPermissionLabel = (permission: Permission) => ar
    ? (PERMISSION_LABELS[permission.code] || `${ACTION_LABELS[permission.action] ?? 'استخدام'} ${moduleLabel(normalizedModule(permission.module))}`)
    : t(`permissions.${permission.code.replace(/\./g, '_')}.description`, humanizePermission(permission));
  const [selectedRoleId, setSelectedRoleId] = useState<number | null>(null);
  const [matrix, setMatrix] = useState<MatrixRole[]>([]);
  const [search, setSearch] = useState('');
  const [selectedModule, setSelectedModule] = useState('ALL');
  const [expandedModules, setExpandedModules] = useState<Set<string>>(new Set());
  const [pending, setPending] = useState<Set<string>>(new Set());
  const [accessOpen, setAccessOpen] = useState(false);
  const [userSearch, setUserSearch] = useState('');
  const [notice, setNotice] = useState<{ text: string; error?: boolean } | null>(null);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-permission-matrix'],
    queryFn: () => apiFetch<MatrixResponse>('/admin/permissions/matrix'),
  });

  const roles = data?.roles ?? [];
  const permissions = data?.permissions ?? [];

  const directAccessQuery = useQuery({
    queryKey: ['admin-confidential-finance-users', userSearch],
    queryFn: () => apiFetch<DirectAccessResponse>(`/admin/permissions/confidential-finance-users?search=${encodeURIComponent(userSearch.trim())}`),
    enabled: accessOpen,
  });

  const directAccessMutation = useMutation({
    mutationFn: (body: { userId: number; granted: boolean }) =>
      apiFetch<{ user_id: number; permission_id: number; granted: boolean }>(`/admin/permissions/confidential-finance-users/${body.userId}/toggle`, {
        method: 'POST',
        body: { granted: body.granted },
      }),
    onSuccess: () => {
      setNotice({ text: tr('تم تحديث وصول المستخدم للخزنة', 'User vault access updated') });
      void directAccessQuery.refetch();
      window.setTimeout(() => setNotice(null), 1800);
    },
    onError: () => {
      setNotice({ text: tr('تعذر تحديث وصول المستخدم', 'Could not update user access'), error: true });
      window.setTimeout(() => setNotice(null), 3500);
    },
  });

  useEffect(() => {
    if (!data) return;
    setMatrix(data.matrix);
    setSelectedRoleId((current) => current ?? data.roles[0]?.id ?? null);
  }, [data]);

  const toggleMutation = useMutation({
    mutationFn: (body: { role_id: number; permission_id: number; granted: boolean }) =>
      apiFetch<{ role_id: number; permission_id: number; granted: boolean }>('/admin/permissions/toggle', { method: 'POST', body }),
    onSuccess: (result) => {
      setMatrix((current) => current.map((role) => role.role_id !== result.role_id ? role : {
        ...role,
        permissions: role.permissions.map((permission) => permission.permission_id === result.permission_id
          ? { ...permission, granted: Boolean(result.granted) }
          : permission),
      }));
      setPending((current) => {
        const next = new Set(current);
        next.delete(`${result.role_id}:${result.permission_id}`);
        return next;
      });
      setNotice({ text: tr('تم حفظ التغيير', 'Permission updated') });
      window.setTimeout(() => setNotice(null), 1800);
    },
    onError: (_error, variables) => {
      setPending((current) => {
        const next = new Set(current);
        next.delete(`${variables.role_id}:${variables.permission_id}`);
        return next;
      });
      setNotice({ text: tr('تعذر حفظ التغيير، أُعيدت الحالة السابقة', 'Could not save the change; the previous setting was restored'), error: true });
      void refetch();
      window.setTimeout(() => setNotice(null), 3500);
    },
  });

  const selectedRole = roles.find((role) => role.id === selectedRoleId) ?? roles[0];
  const selectedMatrix = matrix.find((role) => role.role_id === selectedRole?.id);
  const grantedIds = useMemo(() => new Set(
    selectedMatrix?.permissions.filter((permission) => permission.granted).map((permission) => permission.permission_id) ?? [],
  ), [selectedMatrix]);

  const moduleOptions = useMemo(() => Array.from(new Set(permissions.map((permission) => normalizedModule(permission.module)))), [permissions]);
  const groupedPermissions = useMemo(() => {
    const query = search.trim().toLocaleLowerCase(locale);
    const groups = new Map<string, Permission[]>();
    permissions.forEach((permission) => {
      const module = normalizedModule(permission.module);
      if (selectedModule !== 'ALL' && module !== selectedModule) return;
      if (query && !localizedPermissionLabel(permission).toLocaleLowerCase(locale).includes(query)) return;
      groups.set(module, [...(groups.get(module) ?? []), permission]);
    });
    return Array.from(groups.entries());
  }, [permissions, search, selectedModule, locale]);

  useEffect(() => {
    if (expandedModules.size === 0 && moduleOptions[0]) setExpandedModules(new Set([moduleOptions[0]]));
  }, [expandedModules.size, moduleOptions]);

  const togglePermission = (permission: Permission) => {
    if (!selectedRole) return;
    const key = `${selectedRole.id}:${permission.id}`;
    if (pending.has(key)) return;
    const currentlyGranted = grantedIds.has(permission.id);
    if (selectedRole.code === 'SYS_ADMIN' && permission.code === 'roles.manage' && currentlyGranted) {
      setNotice({ text: tr('هذه صلاحية أساسية لمدير النظام ولا يمكن تعطيلها', 'This core permission cannot be disabled for the system administrator'), error: true });
      window.setTimeout(() => setNotice(null), 3000);
      return;
    }
    if (['university_lectures.delete_with_attendance','university_lectures.attendance.correct_approved'].includes(permission.code) && selectedRole.code !== 'ADMIN_ASSISTANT') return;
    setPending((current) => new Set(current).add(key));
    setMatrix((current) => current.map((role) => role.role_id !== selectedRole.id ? role : {
      ...role,
      permissions: role.permissions.map((item) => item.permission_id === permission.id
        ? { ...item, granted: !currentlyGranted }
        : item),
    }));
    toggleMutation.mutate({ role_id: selectedRole.id, permission_id: permission.id, granted: !currentlyGranted });
  };

  if (isLoading) return <LoadingState />;
  if (isError) return <ErrorState onRetry={() => refetch()} />;

  const selectedRoleInfo = ROLE_LABELS[selectedRole?.code] ?? { label: { ar: 'دور مستخدم', en: 'User Role' }, icon: Users };
  const SelectedRoleIcon = selectedRoleInfo.icon;

  return (
    <div className="mx-auto max-w-6xl space-y-4 pb-16">
      <PageHeader title={tr('إدارة الصلاحيات', 'Permission Management')} description={tr('حدد صلاحيات كل دور في النظام.', 'Set the permissions assigned to each system role.')}>
        <button type="button" onClick={() => setAccessOpen(true)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-4 text-sm font-bold text-slate-700 shadow-sm hover:border-teal-200 hover:bg-teal-50">
          <LockKeyhole className="me-2 h-4 w-4 text-teal-700" />{tr('وصول فردي للخزنة', 'Individual vault access')}
        </button>
      </PageHeader>

      {notice && (
        <div className={`fixed bottom-5 left-5 z-50 flex items-center gap-2 rounded-2xl px-4 py-3 text-xs font-bold text-white shadow-xl ${notice.error ? 'bg-rose-600' : 'bg-slate-900'}`}>
          {notice.error ? <Shield className="h-4 w-4" /> : <Check className="h-4 w-4 text-emerald-300" />}
          {notice.text}
        </div>
      )}

      <Modal isOpen={accessOpen} onClose={() => { setAccessOpen(false); setUserSearch(''); }} title={tr('الوصول الفردي للخزنة المالية', 'Individual Financial Vault Access')} maxWidth="xl">
        <label className="relative block">
          <Search className="absolute start-3.5 top-3.5 h-4 w-4 text-slate-400" />
          <input autoFocus value={userSearch} onChange={(event) => setUserSearch(event.target.value)} placeholder={tr('ابحث بالاسم أو البريد...', 'Search name or email...')} className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 ps-10 pe-3 text-xs font-bold text-slate-800 outline-none focus:border-teal-500 focus:bg-white" />
        </label>
        <div className="mt-3 max-h-96 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200">
          {directAccessQuery.isLoading && <div className="flex items-center justify-center gap-2 py-10 text-xs font-bold text-slate-400"><Loader2 className="h-4 w-4 animate-spin" />{tr('جاري تحميل المستخدمين...', 'Loading users...')}</div>}
          {directAccessQuery.isError && <button type="button" onClick={() => directAccessQuery.refetch()} className="w-full py-10 text-center text-xs font-bold text-rose-600">{tr('تعذر التحميل — اضغط للمحاولة مجدداً', 'Could not load — click to retry')}</button>}
          {!directAccessQuery.isLoading && !directAccessQuery.isError && directAccessQuery.data?.users.length === 0 && <div className="py-10 text-center text-xs font-bold text-slate-400">{tr('لا يوجد مستخدم مطابق.', 'No matching user found.')}</div>}
          {directAccessQuery.data?.users.map((account) => {
            const inherited = account.role_granted;
            const active = inherited || account.direct_granted;
            const saving = directAccessMutation.isPending && directAccessMutation.variables?.userId === account.id;
            return <button key={account.id} type="button" disabled={inherited || saving} onClick={() => directAccessMutation.mutate({ userId: account.id, granted: !account.direct_granted })} className="flex w-full items-center gap-3 px-3 py-3 text-start transition hover:bg-slate-50 disabled:cursor-default">
              <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-slate-100 text-xs font-black text-slate-600">{account.name.trim().charAt(0) || '?'}</span>
              <span className="min-w-0 flex-1"><span className="block truncate text-xs font-black text-slate-800">{account.name}</span><span className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[10px] font-medium text-slate-400"><span>{account.email}</span>{account.roles.map((code) => <span key={code} className="rounded-md bg-slate-100 px-1.5 py-0.5 font-bold text-slate-500">{roleLabel(code)}</span>)}</span></span>
              {inherited && <span className="shrink-0 rounded-lg bg-sky-50 px-2 py-1 text-[10px] font-black text-sky-700">{tr('من الدور', 'From role')}</span>}
              {saving && <Loader2 className="h-4 w-4 animate-spin text-teal-600" />}
              <span role="switch" aria-checked={active} className={`relative h-6 w-11 shrink-0 rounded-full transition ${active ? 'bg-teal-600' : 'bg-slate-200'} ${inherited ? 'opacity-60' : ''}`}><span className={`absolute top-1 grid h-4 w-4 place-items-center rounded-full bg-white shadow-sm transition-all ${active ? 'start-6' : 'start-1'}`}>{active && <Check className="h-2.5 w-2.5 text-teal-700" />}</span></span>
            </button>;
          })}
        </div>
      </Modal>

      <section className="rounded-3xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4">
        <label className="mb-2 block text-xs font-black text-slate-700 sm:hidden" htmlFor="permission-role">{tr('الدور الوظيفي', 'Role')}</label>
        <select
          id="permission-role"
          value={selectedRole?.id ?? ''}
          onChange={(event) => setSelectedRoleId(Number(event.target.value))}
          className="h-12 w-full rounded-2xl border border-slate-200 bg-slate-50 px-3 text-sm font-bold text-slate-800 outline-none focus:border-teal-500 sm:hidden"
        >
          {roles.map((role) => <option key={role.id} value={role.id}>{roleLabel(role.code)}</option>)}
        </select>

        <div className="hidden gap-2 sm:grid sm:grid-cols-2 lg:grid-cols-5">
          {roles.map((role) => {
            const info = ROLE_LABELS[role.code] ?? { label: { ar: 'دور مستخدم', en: 'User Role' }, icon: Users };
            const RoleIcon = info.icon;
            const active = role.id === selectedRole?.id;
            const count = matrix.find((item) => item.role_id === role.id)?.permissions.filter((item) => item.granted).length ?? 0;
            return (
              <button key={role.id} type="button" onClick={() => setSelectedRoleId(role.id)} className={`min-h-20 rounded-2xl border p-3 text-start transition ${active ? 'border-teal-600 bg-teal-600 text-white shadow-md shadow-teal-700/15' : 'border-slate-200 bg-white text-slate-700 hover:border-teal-200 hover:bg-teal-50/40'}`}>
                <span className="flex items-start justify-between gap-2">
                  <RoleIcon className="h-4 w-4 shrink-0" />
                  <span className="text-xs font-black leading-5">{info.label[locale]}</span>
                </span>
                <span className={`mt-2 block text-[10px] font-bold ${active ? 'text-white/80' : 'text-slate-400'}`}>{tr(`${count} صلاحية · ${role.users_count} مستخدم`, `${count} permissions · ${role.users_count} users`)}</span>
              </button>
            );
          })}
        </div>
      </section>

      <section className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
        <div className="border-b border-slate-100 p-4 sm:p-5">
          <div className="flex items-center gap-3">
            <span className="grid h-10 w-10 shrink-0 place-items-center rounded-2xl bg-teal-50 text-teal-700"><SelectedRoleIcon className="h-5 w-5" /></span>
            <div className="min-w-0 flex-1">
              <h2 className="truncate text-sm font-black text-slate-900">{selectedRoleInfo.label[locale]}</h2>
              <p className="mt-0.5 text-[11px] font-medium text-slate-500">{tr(`${grantedIds.size} من ${permissions.length} صلاحية مفعّلة`, `${grantedIds.size} of ${permissions.length} permissions enabled`)}</p>
            </div>
            <div className="hidden h-2 w-32 overflow-hidden rounded-full bg-slate-100 sm:block">
              <div className="h-full rounded-full bg-teal-600" style={{ width: `${permissions.length ? (grantedIds.size / permissions.length) * 100 : 0}%` }} />
            </div>
          </div>

          <div className="mt-4 grid gap-2 sm:grid-cols-[minmax(0,1fr)_260px]">
            <label className="relative block">
              <Search className="absolute start-3.5 top-3.5 h-4 w-4 text-slate-400" />
              <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder={tr('ابحث باسم الشاشة أو العملية...', 'Search by screen or operation...')} className="h-11 w-full rounded-2xl border border-slate-200 bg-slate-50 ps-10 pe-3 text-xs font-bold text-slate-800 outline-none focus:border-teal-500 focus:bg-white" />
            </label>
            <select value={selectedModule} onChange={(event) => setSelectedModule(event.target.value)} className="h-11 rounded-2xl border border-slate-200 bg-slate-50 px-3 text-xs font-bold text-slate-700 outline-none focus:border-teal-500">
              <option value="ALL">{tr('كل أقسام النظام', 'All system sections')}</option>
              {moduleOptions.map((module) => <option key={module} value={module}>{moduleLabel(module)}</option>)}
            </select>
          </div>
        </div>

        <div className="space-y-2 bg-slate-50/60 p-2 sm:p-4">
          {groupedPermissions.length === 0 && <div className="py-14 text-center text-sm font-bold text-slate-400">{tr('لا توجد صلاحيات مطابقة للبحث.', 'No permissions match your search.')}</div>}
          {groupedPermissions.map(([module, items]) => {
            const info = moduleInfo(module);
            const ModuleIcon = info.icon;
            const grantedCount = items.filter((item) => grantedIds.has(item.id)).length;
            const expanded = search.trim() !== '' || selectedModule !== 'ALL' || expandedModules.has(module);
            return (
              <article key={module} className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
                <button type="button" onClick={() => setExpandedModules((current) => { const next = new Set(current); next.has(module) ? next.delete(module) : next.add(module); return next; })} className="flex w-full items-center gap-3 p-3.5 text-start sm:p-4">
                  <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-teal-50 text-teal-700"><ModuleIcon className="h-4 w-4" /></span>
                  <span className="min-w-0 flex-1">
                    <span className="block text-xs font-black text-slate-900">{info.label[locale]}</span>
                    <span className="mt-0.5 block text-[10px] font-bold text-slate-400">{tr(`${grantedCount} من ${items.length} مفعّلة`, `${grantedCount} of ${items.length} enabled`)}</span>
                  </span>
                  <ChevronDown className={`h-4 w-4 text-slate-400 transition ${expanded ? 'rotate-180' : ''}`} />
                </button>

                {expanded && (
                  <div className="divide-y divide-slate-100 border-t border-slate-100">
                    {items.map((permission) => {
                      const granted = grantedIds.has(permission.id);
                      const key = `${selectedRole?.id}:${permission.id}`;
                      const saving = pending.has(key);
                      const locked = selectedRole?.code === 'SYS_ADMIN' && permission.code === 'roles.manage';
                      const assistantOnly = ['university_lectures.delete_with_attendance','university_lectures.attendance.correct_approved'].includes(permission.code) && selectedRole?.code !== 'ADMIN_ASSISTANT';
                      return (
                        <button key={permission.id} type="button" disabled={saving||assistantOnly} onClick={() => togglePermission(permission)} className="flex w-full items-center gap-3 px-4 py-3 text-start transition hover:bg-slate-50 disabled:cursor-wait disabled:opacity-70 sm:px-5">
                          <span className="min-w-0 flex-1 text-xs font-bold text-slate-700">{localizedPermissionLabel(permission)}{locked && <span className="ms-2 rounded-md bg-slate-100 px-1.5 py-0.5 text-[9px] text-slate-500">{tr('أساسية', 'Core')}</span>}{assistantOnly && <span className="ms-2 rounded-md bg-slate-100 px-1.5 py-0.5 text-[9px] text-slate-500">{tr('للمساعد الإداري فقط', 'Admin assistant only')}</span>}</span>
                          {saving && <Loader2 className="h-4 w-4 animate-spin text-teal-600" />}
                          <span role="switch" aria-checked={granted} className={`relative h-6 w-11 shrink-0 rounded-full transition ${granted ? 'bg-teal-600' : 'bg-slate-200'}`}>
                            <span className={`absolute top-1 grid h-4 w-4 place-items-center rounded-full bg-white shadow-sm transition-all ${granted ? 'start-6' : 'start-1'}`}>{granted && <Check className="h-2.5 w-2.5 text-teal-700" />}</span>
                          </span>
                        </button>
                      );
                    })}
                  </div>
                )}
              </article>
            );
          })}
        </div>
      </section>
    </div>
  );
}
