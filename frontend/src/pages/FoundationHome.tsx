import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ArrowUpRight, CalendarDays, CheckCircle2, ClipboardCheck, FileText, GraduationCap, Mail, RefreshCw, Settings, ShieldCheck, Users, type LucideIcon } from 'lucide-react';
import { apiFetch } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { LoadingState } from '@/components/ui/LoadingState';
import { ErrorState } from '@/components/ui/ErrorState';

type AttentionItem = { key: string; label_ar: string; label_en: string; count: number; route: string; severity: 'notice' | 'review' | 'urgent' };
type DashboardOverview = {
  profile: { name: string; focus: string; assigned_levels: string[]; academic_year?: { id: number; code: string } | null };
  attention: AttentionItem[];
};
type Shortcut = { key: string; route: string; ar: string; en: string; permission: string; icon: LucideIcon };
const shortcuts: Shortcut[] = [
  { key: 'students', route: '/directory', ar: 'دليل الطلبة', en: 'Students', permission: 'students.view', icon: Users },
  { key: 'attendance', route: '/attendance', ar: 'الحضور والغياب', en: 'Attendance', permission: 'attendance.review', icon: ClipboardCheck },
  { key: 'assessments', route: '/assessments', ar: 'التقييمات السريرية', en: 'Clinical assessments', permission: 'assessment.review', icon: GraduationCap },
  { key: 'visits', route: '/clinical-field-monitoring', ar: 'الزيارات الميدانية', en: 'Field visits', permission: 'clinical_field_monitoring.view', icon: ClipboardCheck },
  { key: 'schedule', route: '/clinical/schedule', ar: 'الجدول السريري', en: 'Clinical schedule', permission: 'clinical_schedule.view', icon: CalendarDays },
  { key: 'distribution', route: '/distribution', ar: 'التوزيع السريري', en: 'Clinical distribution', permission: 'distribution.view', icon: CalendarDays },
  { key: 'grades', route: '/grades', ar: 'العلامات والاعتماد', en: 'Grades', permission: 'grades.view', icon: GraduationCap },
  { key: 'reports', route: '/operational/reports', ar: 'التقارير والإحصائيات', en: 'Reports', permission: 'reports.view', icon: FileText },
  { key: 'approvals', route: '/approvals', ar: 'مركز الاعتمادات', en: 'Approvals', permission: 'approvals.view', icon: ShieldCheck },
  { key: 'mail', route: '/inbox', ar: 'المراسلات', en: 'Mail', permission: 'correspondence.view', icon: Mail },
  { key: 'tasks', route: '/tasks', ar: 'مهامي', en: 'My tasks', permission: 'tasks.view', icon: CheckCircle2 },
  { key: 'meetings', route: '/meetings', ar: 'محاضر الاجتماعات', en: 'Meetings', permission: 'meetings.manage', icon: CalendarDays },
  { key: 'advising', route: '/advising', ar: 'الإرشاد الأكاديمي', en: 'Academic advising', permission: 'advising.view', icon: Users },
  { key: 'quality', route: '/quality', ar: 'الجودة والاعتماد', en: 'Quality', permission: 'quality.view', icon: ClipboardCheck },
  { key: 'users', route: '/users', ar: 'المستخدمون', en: 'Users', permission: 'users.manage', icon: Users },
  { key: 'permissions', route: '/admin/permissions', ar: 'الصلاحيات', en: 'Permissions', permission: 'roles.manage', icon: ShieldCheck },
  { key: 'settings', route: '/admin/settings', ar: 'إعدادات النظام', en: 'Settings', permission: 'settings.manage', icon: Settings },
];
const priorities: Record<string, string[]> = {
  system: ['users', 'permissions', 'settings', 'approvals', 'reports', 'tasks'],
  clinical_leadership: ['approvals', 'schedule', 'attendance', 'assessments', 'visits', 'reports'],
  faculty_leadership: ['approvals', 'reports', 'visits', 'grades', 'meetings', 'mail'],
  department: ['assessments', 'schedule', 'grades', 'visits', 'attendance', 'approvals'],
  cohort: ['attendance', 'assessments', 'visits', 'students', 'schedule', 'mail'],
  operations: ['students', 'distribution', 'grades', 'attendance', 'meetings', 'mail'],
  advising: ['advising', 'students', 'tasks', 'mail'],
  quality: ['quality', 'reports', 'tasks', 'mail'],
};

export function FoundationHome() {
  const { user, can } = useAuth();
  const { locale } = useI18n();
  const ar = locale === 'ar';
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const [showAllAttention, setShowAllAttention] = useState(false);
  const dashboardQuery = useQuery({
    queryKey: ['role-dashboard-overview', user?.id],
    queryFn: () => apiFetch<DashboardOverview>('/dashboard/overview'),
    enabled: Boolean(user), staleTime: 60_000, refetchOnWindowFocus: true,
  });
  const dashboard = dashboardQuery.data;
  const order = priorities[dashboard?.profile.focus ?? ''] ?? priorities.operations;
  const rank = (key: string) => { const index = order.indexOf(key); return index < 0 ? order.length : index; };
  const links = shortcuts.filter(item => can(item.permission)).sort((a, b) => rank(a.key) - rank(b.key)).slice(0, 6);
  const attention = [...(dashboard?.attention ?? [])].filter(item => item.count > 0)
    .sort((a, b) => ({ urgent: 0, review: 1, notice: 2 }[a.severity] - { urgent: 0, review: 1, notice: 2 }[b.severity]));
  const levelName = (level: string) => ({ fourth: tr('الرابعة', 'Fourth year'), fifth: tr('الخامسة', 'Fifth year'), sixth: tr('السادسة', 'Sixth year') } as Record<string, string>)[level] ?? level;
  const number = (value: number) => new Intl.NumberFormat(ar ? 'ar-PS' : 'en-GB').format(value);

  return <main dir={ar ? 'rtl' : 'ltr'} aria-label={tr('مساحة العمل اليومية', 'Daily workspace')} className="mx-auto w-full min-w-0 max-w-5xl space-y-5 pb-8 sm:space-y-6">
    <header className="flex items-start justify-between gap-3 border-b border-slate-200 pb-4">
      <div className="min-w-0">
        <h1 className="text-xl font-black text-slate-900 sm:text-2xl">{tr('لوحة التحكم', 'Dashboard')}</h1>
        <p className="mt-1 break-words text-sm text-slate-600">{tr('مرحباً،', 'Welcome,')} {dashboard?.profile.name ?? user?.name}</p>
        {dashboard && <div className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-slate-500">
          {dashboard.profile.academic_year && <span>{dashboard.profile.academic_year.code}</span>}
          {dashboard.profile.assigned_levels.length > 0 && <span>{tr('الدفعات:', 'Cohorts:')} {dashboard.profile.assigned_levels.map(levelName).join(ar ? '، ' : ', ')}</span>}
        </div>}
      </div>
      <button type="button" onClick={() => dashboardQuery.refetch()} disabled={!user || dashboardQuery.isFetching} aria-label={tr('تحديث البيانات', 'Refresh dashboard')} className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 disabled:opacity-40"><RefreshCw aria-hidden="true" className={`h-4 w-4 ${dashboardQuery.isFetching ? 'animate-spin' : ''}`} /></button>
    </header>
    {links.length > 0 && <nav aria-label={tr('وصول سريع', 'Quick access')}>
      <h2 className="mb-3 text-xs font-bold text-slate-500">{tr('وصول سريع', 'Quick access')}</h2>
      <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 sm:gap-3">{links.map(({ key, route, ar: arabic, en, icon: Icon }) => <Link key={key} to={route} className="flex min-h-20 min-w-0 flex-col items-start justify-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-3 transition hover:border-teal-300 hover:bg-teal-50/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 sm:min-h-24 sm:px-4">
        <Icon aria-hidden="true" className="h-5 w-5 shrink-0 text-teal-700" /><span className="text-xs font-bold leading-5 text-slate-800 sm:text-sm">{ar ? arabic : en}</span>
      </Link>)}</div>
    </nav>}
    <section aria-label={tr('ما يحتاج متابعتك', 'Needs your attention')} className="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <h2 className="border-b border-slate-100 px-4 py-3 text-sm font-bold text-slate-900">{tr('ما يحتاج متابعتك', 'Needs your attention')}</h2>
      {dashboardQuery.isLoading ? <LoadingState /> : dashboardQuery.isError ? <ErrorState title={tr('تعذر تحميل المتابعات', 'Could not load follow-ups')} onRetry={() => dashboardQuery.refetch()} />
        : attention.length ? <>
          <div className="divide-y divide-slate-100">{attention.slice(0, showAllAttention ? attention.length : 4).map(item => <Link key={item.key} to={item.route} className="flex min-h-14 min-w-0 items-center gap-3 px-4 py-3 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-teal-600">
            <span className={`grid h-7 min-w-7 shrink-0 place-items-center rounded-lg px-1.5 text-xs font-bold tabular-nums ${item.severity === 'urgent' ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-700'}`}>{number(item.count)}</span>
            <span className="min-w-0 flex-1 text-xs font-medium leading-5 text-slate-700 sm:text-sm">{ar ? item.label_ar : item.label_en}</span>
            <ArrowUpRight aria-hidden="true" className="h-4 w-4 shrink-0 text-slate-400 rtl:-scale-x-100" />
          </Link>)}</div>
          {attention.length > 4 && <button type="button" aria-expanded={showAllAttention} onClick={() => setShowAllAttention(value => !value)} className="min-h-11 w-full border-t border-slate-100 px-4 text-xs font-bold text-teal-800 hover:bg-slate-50">{showAllAttention ? tr('عرض أقل', 'Show less') : tr(`عرض المتابعات المتبقية (${number(attention.length - 4)})`, `Show remaining follow-ups (${number(attention.length - 4)})`)}</button>}
        </> : <p className="flex items-center gap-2 px-4 py-5 text-xs text-slate-500"><CheckCircle2 aria-hidden="true" className="h-4 w-4 shrink-0 text-teal-700" />{tr('لا توجد أعمال تحتاج متابعة حالياً.', 'Nothing needs follow-up right now.')}</p>}
    </section>
  </main>;
}
