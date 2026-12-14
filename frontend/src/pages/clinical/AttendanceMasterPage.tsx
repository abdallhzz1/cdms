import { useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, ChevronLeft, ChevronRight, Mail } from 'lucide-react';
import { ApiError, apiFetch } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { PageHeader } from '@/components/ui/PageHeader';
import { LoadingState } from '@/components/ui/LoadingState';
import { ErrorState } from '@/components/ui/ErrorState';
import { EmptyState } from '@/components/ui/EmptyState';
import { Modal } from '@/components/ui/Modal';
import { SupervisorStudentPhoto } from '@/components/clinical/SupervisorStudentPhoto';
import { AttendanceAbsenceNotes, type AbsenceNoteRecord } from '@/components/clinical/AttendanceAbsenceNotes';

type Named = { id?: number | null; code?: string; name?: string; name_ar?: string; name_en?: string | null };
type Student = { id: number; university_number: string; full_name_ar: string; full_name_en?: string | null; photo_url?: string | null };
type AttendanceGroup = { assignment_id: number; student_group_id?: number | null; student_subgroup_id?: number | null; rotation_id?: number | null; academic_level?: string | null; academic_year?: Named | null; course?: Named | null; group_name?: string | null; subgroup_name?: string | null; batch_year?: number | null; student_count: number };
type AttendanceSubgroup = { key: string; name: string; studentCount: number; entries: AttendanceGroup[] };
type AttendanceMainGroup = { key: string; id: number | null; name: string; academicYear?: Named | null; academicLevel?: string | null; subgroups: AttendanceSubgroup[] };
export function organizeAttendanceGroups(groups: AttendanceGroup[]): AttendanceMainGroup[] {
  const main = new Map<string, AttendanceMainGroup & { subgroupMap: Map<string, AttendanceSubgroup> }>();
  for (const entry of groups) {
    const mainKey = entry.student_group_id != null ? `id:${entry.student_group_id}` : `legacy:${entry.group_name}:${entry.academic_year?.id ?? entry.academic_year?.code}:${entry.academic_level}:${entry.batch_year}`;
    const subKey = entry.student_subgroup_id != null ? `id:${entry.student_subgroup_id}` : `legacy:${entry.subgroup_name}`;
    if (!main.has(mainKey)) main.set(mainKey, { key: mainKey, id: entry.student_group_id ?? null, name: entry.group_name || '—', academicYear: entry.academic_year, academicLevel: entry.academic_level, subgroups: [], subgroupMap: new Map() });
    const parent = main.get(mainKey)!;
    if (!parent.subgroupMap.has(subKey)) parent.subgroupMap.set(subKey, { key: subKey, name: entry.subgroup_name || entry.group_name || '—', studentCount: 0, entries: [] });
    const sub = parent.subgroupMap.get(subKey)!;
    sub.studentCount = Math.max(sub.studentCount, entry.student_count);
    const key = (item: AttendanceGroup) => `${item.rotation_id != null ? `rotation:${item.rotation_id}` : `assignment:${item.assignment_id}`}:${item.batch_year ?? 'all'}`;
    if (!sub.entries.some(item => key(item) === key(entry))) sub.entries.push(entry);
  }
  return [...main.values()].map(group => ({ key: group.key, id: group.id, name: group.name, academicYear: group.academicYear, academicLevel: group.academicLevel, subgroups: [...group.subgroupMap.values()].sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true })) })).sort((a, b) => `${a.academicYear?.code ?? ''}:${a.name}`.localeCompare(`${b.academicYear?.code ?? ''}:${b.name}`, undefined, { numeric: true }));
}
type Day = Omit<AbsenceNoteRecord, 'record_type'> & { record_type?: 'clinical' | 'university' | 'field'; occurrence_key?: string; pending_approval?: boolean; field_conflict?: boolean; field_observations?: Array<{id:number;status:'present'|'absent';recorded_by?:string|null;reference:string}>; date: string; scheduled: boolean; status: 'present' | 'absent' | 'late' | 'excused' | null; lecture_id?: number; lecture_title?: string; starts_at?:string; check_in_at?: string | null; check_out_at?: string | null; recording_source?: string | null; is_incomplete?: boolean; note?: string | null; recorded_by?: string | null; qr_session?: { state: string; check_in_opened_at?: string | null; check_in_closed_at?: string | null; check_out_opened_at?: string | null; finalized_at?: string | null } | null; supervisor?: { full_name_ar?: string; full_name_en?: string | null } | null; training_site?: Named | null };
type StudentWeek = { student_id: number; assigned: boolean; schedule_issue?: 'supervisor_missing' | 'site_missing' | 'no_matching_availability' | null; days: Day[] };
type Period = { key:string; id:number|null; name_ar:string; name_en?:string|null; start_date:string; end_date:string; weeks_count:number; rotation_ids?:number[] };
type Week = { courses?:Named[]; number: number; start_date: string; end_date: string; students: StudentWeek[] };
type Rotation = { id: number; course?: Named | null; clinical_period?: Named | null; weeks: Week[] };
type Subgroup = { id: number; name: string; students: Student[]; weeks: Week[] };
type ReviewGroup = { period:Period; student_group_id: number; subgroups: Subgroup[] };
type WarningEvent = { source: 'clinical' | 'university'; status: string; lecture_title?: string | null; location?: Named | null; note?: string | null };
type WarningDay = { date: string; events: WarningEvent[] };
type Warning = { student: Student & { email: string }; rotation_id: number; course: Named; present_days:number; absent_days: number; clinical_absent_days:number; university_absent_days:number; excused_days:number; late_days:number; attendance_details: Partial<Record<'present'|'absent'|'excused'|'late', WarningDay[]>>; field_observations:Array<{date:string;status:string;location?:Named|null;reference?:string|null}>; excuse_reasons:Array<{date:string;status:string;reason:string;lecture_title?:string|null}>; total_required_days: number; absence_percentage: number; current_threshold: 10 | 20; last_sent: { '10': { sent_at: string } | null; '20': { sent_at: string } | null } };
type Selection = { student: Student; week: Week; row: StudentWeek; course?: Named | null };
const shortDate = (date: string, ar: boolean) => new Intl.DateTimeFormat(ar ? 'ar-PS' : 'en-GB', { day: '2-digit', month: '2-digit' }).format(new Date(`${date.slice(0, 10)}T12:00:00`));
const shortTime = (date: string | null | undefined, ar: boolean) => date ? new Intl.DateTimeFormat(ar ? 'ar-PS' : 'en-GB', { hour: '2-digit', minute: '2-digit' }).format(new Date(date)) : '—';
const nameOf = (value: Named | null | undefined, ar: boolean) => ar ? value?.name_ar || value?.name : value?.name_en || value?.name_ar || value?.name;
const statusOf = (status: Day['status'], tr: (a: string, e: string) => string) => status === 'present' ? tr('حاضر', 'Present') : status === 'absent' ? tr('غائب', 'Absent') : status === 'late' ? tr('متأخر', 'Late') : status === 'excused' ? tr('بعذر', 'Excused') : tr('لم يُرصد', 'Not recorded');
function statusForDay(days:Day[]):Day['status']{
  const statuses=new Set(days.map(day=>day.status).filter(Boolean));
  return statuses.has('absent')?'absent':statuses.has('excused')?'excused':statuses.has('late')?'late':statuses.has('present')?'present':null;
}

export function AttendanceMasterPage() {
  const { can } = useAuth();
  const { locale, t } = useI18n();
  const ar = locale === 'ar';
  const tr = (a: string, e: string) => ar ? a : e;
  const cache = useQueryClient();
  const [mainKey, setMainKey] = useState('');
  const [periodKey, setPeriodKey] = useState('');
  const [subgroupId, setSubgroupId] = useState('');
  const [selection, setSelection] = useState<Selection | null>(null);
  const [params, setParams] = useSearchParams();
  const activeTab = params.get('tab') === 'alerts' ? 'alerts' : 'register';
  const setActiveTab = (tab: 'register' | 'alerts') => { const next = new URLSearchParams(params); next.set('tab', tab); setParams(next); };
  const globalAlerts = activeTab === 'alerts' && params.get('scope') === 'all';
  const threshold = ['10', '20'].includes(params.get('threshold') ?? '') ? params.get('threshold')! : 'all';
  const setThreshold = (value: string) => { const next = new URLSearchParams(params); value === 'all' ? next.delete('threshold') : next.set('threshold', value); setParams(next); };
  const [mailNotice, setMailNotice] = useState('');
  const groupsQuery = useQuery({ queryKey: ['attendance-review-groups'], queryFn: () => apiFetch<AttendanceGroup[]>('/attendance-records/groups'), enabled: can('attendance.review'), staleTime: 5 * 60_000, refetchOnWindowFocus: false });
  const groups = useMemo(() => organizeAttendanceGroups(Array.isArray(groupsQuery.data) ? groupsQuery.data : []), [groupsQuery.data]);
  useEffect(() => { if (groups.length && !groups.some(group => group.key === mainKey)) setMainKey(groups[0].key); }, [groups, mainKey]);
  const main = groups.find(group => group.key === mainKey) ?? groups[0];
  useEffect(() => { if (subgroupId === '' && main?.subgroups.length) { const first = main.subgroups.find(item => item.key.startsWith('id:')); setSubgroupId(first ? first.key.slice(3) : 'all'); } }, [main?.key, main?.subgroups, subgroupId]);
  const periodsQuery = useQuery({ queryKey: ['attendance-register-periods', main?.id, subgroupId], queryFn: () => apiFetch<Period[]>(`/attendance-records/periods?student_group_id=${main!.id}${subgroupId && subgroupId !== 'all' ? `&student_subgroup_id=${subgroupId}` : ''}`), enabled: can('attendance.review') && Boolean(main?.id != null && subgroupId), staleTime: 5 * 60_000, refetchOnWindowFocus: false });
  const periods = periodsQuery.data || [];
  useEffect(() => { if (!periods.length || periods.some(p => p.key === periodKey)) return; const today = new Intl.DateTimeFormat('en-CA', {timeZone:'Asia/Hebron'}).format(new Date()); const current = periods.find(p => p.start_date <= today && p.end_date >= today) || [...periods].reverse().find(p => p.start_date <= today) || periods[0]; setPeriodKey(current.key); setSelection(null); }, [periodsQuery.data, periodKey]);
  const reviewQuery = useQuery({ queryKey: ['attendance-period-register', main?.id, periodKey, subgroupId], queryFn: () => apiFetch<ReviewGroup>(`/attendance-records/period-register?student_group_id=${main!.id}&period_key=${encodeURIComponent(periodKey)}${!subgroupId || subgroupId === 'all' ? '' : `&student_subgroup_id=${subgroupId}`}`), enabled: can('attendance.review') && Boolean(subgroupId && main?.id != null && periods.some(p => p.key === periodKey)), staleTime: 30_000, refetchOnWindowFocus: false });
  const warningRotationIds = reviewQuery.data?.period.rotation_ids ?? [];
  const warningQueryString = new URLSearchParams({ academic_year_id: String(main?.academicYear?.id ?? ''), student_group_id: String(main?.id ?? '') });
  if (subgroupId && subgroupId !== 'all') warningQueryString.set('student_subgroup_id', subgroupId);
  warningRotationIds.forEach(id => warningQueryString.append('rotation_ids[]', String(id)));
  const globalWarningParams = new URLSearchParams();
  if (/^[1-9]\d*$/.test(params.get('academic_year_id') ?? '')) globalWarningParams.set('academic_year_id', params.get('academic_year_id')!);
  const warningsQuery = useQuery({ queryKey: globalAlerts ? ['attendance-warnings', 'all', globalWarningParams.toString()] : ['attendance-warnings', main?.academicYear?.id, main?.id, subgroupId, warningRotationIds], queryFn: () => apiFetch<Warning[]>(`/attendance-warnings?${globalAlerts ? globalWarningParams.toString() : warningQueryString.toString()}`), enabled: can('attendance.review') && (globalAlerts || Boolean(subgroupId && activeTab === 'alerts' && reviewQuery.data && main?.academicYear?.id)), staleTime: 30_000, refetchOnWindowFocus: false });
  const warnings = (warningsQuery.data ?? []).filter(warning => threshold === 'all' || warning.current_threshold === Number(threshold));
  const sendWarning = useMutation({ mutationFn: ({ warning, resend }: { warning: Warning; resend: boolean }) => apiFetch<{ recipient_email: string }>('/attendance-warnings/send', { method: 'POST', body: { student_id: warning.student.id, rotation_id: warning.rotation_id, threshold_percent: warning.current_threshold, resend } }), onSuccess: async result => { setMailNotice(tr(`تم إرسال التنبيه إلى ${result.recipient_email}.`, `Warning sent to ${result.recipient_email}.`)); await cache.invalidateQueries({ queryKey: ['attendance-warnings'] }); }, onError: error => setMailNotice(error instanceof ApiError ? error.message : tr('تعذر إرسال البريد.', 'Unable to send email.')) });
  if (!can('attendance.review')) return <ErrorState title={tr('لا تملك صلاحية عرض سجل الحضور', 'Access denied')} />;
  if (!globalAlerts && groupsQuery.isLoading) return <LoadingState />;
  if (!globalAlerts && groupsQuery.isError) return <ErrorState onRetry={() => groupsQuery.refetch()} />;
  return <div className="mx-auto max-w-[1500px] space-y-5 pb-14">
    <PageHeader title={tr('سجل الحضور والغياب', 'Attendance register')} />
    {['university_lectures.manage','university_lectures.attendance.view','university_lectures.attendance.manage','university_lectures.attendance.correct_approved','attendance.record'].some(can)&&<Link to="/attendance/university" className="inline-flex min-h-10 items-center gap-2 rounded-xl border border-teal-200 bg-teal-50 px-4 text-xs font-black text-teal-900 hover:bg-teal-100">{tr('إعداد ومراجعة حضور محاضرات الجامعة','University lectures: setup and attendance')}</Link>}
    {!groups.length && !globalAlerts ? <EmptyState message={tr('لا توجد مجموعات في توزيع سريري منشور ضمن صلاحياتك.', 'No published groups in your access scope.')} /> : <>
      {!globalAlerts && <section className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 sm:grid-cols-3"><label className="block w-full max-w-lg text-xs font-black text-slate-700">{tr('المجموعة الرئيسية', 'Main group')}<select value={main?.key ?? ''} onChange={event => { const selected=groups.find(group=>group.key===event.target.value);setMainKey(event.target.value);const first=selected?.subgroups.find(item=>item.key.startsWith('id:'));setSubgroupId(first?first.key.slice(3):'all');setSelection(null);setMailNotice(''); }} className="mt-2 h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-900 focus:border-teal-500">{groups.map(group => <option key={group.key} value={group.key}>{group.name} · {group.academicYear?.code ?? '—'}</option>)}</select></label><label className="text-xs font-bold text-slate-700">{t('attendanceRegister.period')}<select className="mt-2 min-h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-base" value={periods.some(p=>p.key===periodKey)?periodKey:''} onChange={e=>{setPeriodKey(e.target.value);setSelection(null);}}><option value="" disabled>—</option>{periods.map(p=><option key={p.key} value={p.key}>{nameOf(p,ar)}</option>)}</select></label><label className="text-xs font-bold text-slate-700">{t('attendanceRegister.subgroup')}<select className="mt-2 min-h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-base" value={subgroupId} onChange={e=>{setSubgroupId(e.target.value);setSelection(null);}}><option value="all">{t('attendanceRegister.allSubgroups')}</option>{main?.subgroups.map(s=><option key={s.key} value={s.key.replace(/^id:/, '')} disabled={!s.key.startsWith('id:')}>{s.name}</option>)}</select></label></section>}
      {!globalAlerts && periodsQuery.isError ? <ErrorState onRetry={()=>periodsQuery.refetch()}/> : !globalAlerts && (periodsQuery.isLoading || reviewQuery.isLoading) ? <LoadingState /> : !globalAlerts && reviewQuery.isError ? <ErrorState onRetry={() => reviewQuery.refetch()} /> : !globalAlerts && !reviewQuery.data?.subgroups.length ? <EmptyState message={tr('لا توجد مجموعات فرعية مكلّفة.', 'No assigned subgroups.')} /> : <>
        <div role="tablist" aria-label={tr('أقسام الحضور', 'Attendance sections')} className="grid grid-cols-2 gap-1 rounded-xl border border-slate-200 bg-white p-1">
          <button type="button" role="tab" aria-selected={activeTab === 'register'} onClick={() => setActiveTab('register')} className={activeTab === 'register' ? 'rounded-lg bg-teal-700 px-4 py-2.5 text-xs font-black text-white' : 'rounded-lg px-4 py-2.5 text-xs font-black text-slate-600 hover:bg-slate-50'}>{tr('سجل الحضور', 'Attendance')}</button>
          <button type="button" role="tab" aria-selected={activeTab === 'alerts'} onClick={() => setActiveTab('alerts')} className={activeTab === 'alerts' ? 'rounded-lg bg-teal-700 px-4 py-2.5 text-xs font-black text-white' : 'rounded-lg px-4 py-2.5 text-xs font-black text-slate-600 hover:bg-slate-50'}>{tr('تنبيهات الغياب', 'Absence alerts')}{warnings.length ? ` (${warnings.length})` : ''}</button>
        </div>
        {activeTab === 'register' && reviewQuery.data && <>
        <p className="text-xs leading-6 text-slate-500">{t('attendanceRegister.sources')}</p>
        {reviewQuery.data.subgroups.filter(s=>subgroupId==='all'||String(s.id)===subgroupId).map(subgroup => <section key={subgroup.id} className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><header className="flex items-center justify-between border-b border-slate-100 px-4 py-3 sm:px-5"><div><h2 className="text-lg font-black text-teal-900">{t('attendanceRegister.subgroup')} <bdi>{subgroup.name}</bdi></h2><p className="text-xs text-slate-500">{subgroup.students.length} {tr('طلاب', 'students')}</p></div><span className="text-xs text-slate-500">{nameOf(reviewQuery.data.period,ar)}</span></header><RotationMatrix key={periodKey} rotation={{id:0,weeks:subgroup.weeks}} students={subgroup.students} ar={ar} tr={tr} onSelect={setSelection} /></section>)}

        </>}
        {activeTab === 'alerts' && <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3 sm:px-5">
            {globalAlerts && <span className="text-xs text-slate-500">{tr('جميع المجموعات ضمن صلاحياتك', 'All groups within your access scope')}</span>}
            <label className="flex items-center gap-2 text-xs font-bold text-slate-700">{tr('مستوى التنبيه', 'Warning level')}
              <select value={threshold} onChange={event => setThreshold(event.target.value)} className="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-xs">
                <option value="all">{tr('جميع التنبيهات', 'All warnings')}</option>
                <option value="10">{tr('أكثر من 10% وحتى 20%', 'Above 10% up to 20%')}</option>
                <option value="20">{tr('أكثر من 20%', 'Above 20%')}</option>
              </select>
            </label>
          </div>
          <header className="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3 sm:px-5"><div><h2 className="flex items-center gap-2 text-sm font-black text-slate-900"><AlertTriangle className="h-4 w-4 text-slate-500" />{tr('تنبيهات الغياب التراكمية', 'Cumulative absence alerts')}</h2><p className="mt-1 text-xs text-slate-500">{tr('الغياب محسوب بالأيام؛ محاضرات الجامعة المتعددة في اليوم نفسه تُحتسب يومًا واحدًا. الرصد الميداني خارج التنبيه.', 'Absence is counted by day; multiple university lectures on one day count once. Field observations are excluded.')}</p></div><span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold text-slate-700">{warnings.length}</span></header>
          {mailNotice && <p role="status" className="m-4 rounded-lg bg-slate-50 p-3 text-xs text-slate-700">{mailNotice}</p>}
          {warningsQuery.isLoading ? <LoadingState /> : warningsQuery.isError ? <div className="p-4"><ErrorState onRetry={() => warningsQuery.refetch()} /></div> : !warnings.length ? <p className="p-5 text-xs text-slate-500">{tr('لا توجد تنبيهات غياب حاليًا.', 'No absence alerts right now.')}</p> : <div className="divide-y divide-slate-100">{warnings.map(warning => {
            const sent = warning.last_sent[String(warning.current_threshold) as '10' | '20'];
            return <article key={`${warning.student.id}-${warning.rotation_id}`} className="space-y-3 px-4 py-4 sm:px-5">
              <div className="flex flex-wrap items-start justify-between gap-3"><div className="min-w-0"><b className="text-sm text-slate-900">{ar ? warning.student.full_name_ar : warning.student.full_name_en || warning.student.full_name_ar}</b><p className="mt-1 text-xs text-slate-600">{nameOf(warning.course, ar)} · {warning.student.university_number}</p><p className="mt-1 text-[11px] text-slate-500">{tr('نسبة الغياب','Absence rate')}: {Number(warning.absence_percentage).toFixed(1)}% · {warning.absent_days}/{warning.total_required_days} {tr('يومًا مطلوبًا','required days')}</p></div><div className="flex flex-wrap items-center gap-2"><span className="rounded-full bg-slate-100 px-2.5 py-1 text-[10px] font-bold text-slate-700">{warning.current_threshold===20?tr('إنذار رسمي','Formal warning'):tr('تنبيه أولي','Initial notice')}</span>{sent&&<span className="text-[10px] text-slate-500">{tr('أُرسل سابقًا','Previously sent')}</span>}{can('attendance.notify')&&<button type="button" disabled={sendWarning.isPending} onClick={()=>{if(window.confirm(tr(`إرسال التنبيه إلى ${warning.student.email}؟`,`Send warning to ${warning.student.email}?`)))sendWarning.mutate({warning,resend:Boolean(sent)});}} className="inline-flex min-h-10 items-center gap-1.5 rounded-lg bg-teal-800 px-3 py-2 text-[11px] font-bold text-white disabled:opacity-50"><Mail className="h-3.5 w-3.5"/>{sent?tr('إعادة الإرسال','Resend'):tr('إرسال التنبيه','Send warning')}</button>}</div></div>
              <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">{([
                ['present', tr('أيام الحضور','Days attended'), warning.present_days],
                ['absent', tr('أيام الغياب','Days absent'), warning.absent_days],
                ['excused', tr('غياب بعذر','Excused days'), warning.excused_days],
                ['late', tr('أيام التأخر','Late days'), warning.late_days],
              ] as const).map(([status,label,count]) => <details key={status} className="group rounded-xl bg-slate-50 px-3 py-2 open:bg-white open:ring-1 open:ring-slate-200"><summary className="cursor-pointer list-none"><span className="block text-[10px] text-slate-500">{label}</span><span className="mt-0.5 block text-sm font-black text-slate-800">{count}</span><span className="mt-1 block text-[9px] font-bold text-teal-800">{tr('اضغط لعرض التفاصيل','Select for details')}</span></summary><div className="mt-2 max-h-52 space-y-2 overflow-auto border-t border-slate-200 pt-2">{(warning.attendance_details?.[status] ?? []).length ? warning.attendance_details?.[status]?.map((day,index)=><div key={`${day.date}-${index}`} className="text-[11px] leading-5 text-slate-600"><bdi className="font-bold">{shortDate(day.date,ar)}</bdi>{day.events.map((event,eventIndex)=><p key={eventIndex}>{event.source==='clinical'?tr('سريري','Clinical'):tr('محاضرة جامعة','University lecture')} · {statusOf(event.status as Day['status'],tr)}{event.lecture_title?` · ${event.lecture_title}`:''}{event.location?` · ${nameOf(event.location,ar)}`:''}{event.note?` · ${event.note}`:''}</p>)}</div>):<p className="text-[11px] text-slate-500">{tr('لا توجد تفاصيل مسجلة.','No recorded details.')}</p>}{status==='absent'&&<div className="border-t border-slate-200 pt-2 text-[10px] text-slate-600"><b>{tr('مصدر أيام الغياب','Absence sources')}</b><p>{tr('سريري','Clinical')}: {warning.clinical_absent_days} · {tr('محاضرات جامعة','University lectures')}: {warning.university_absent_days}</p>{warning.field_observations?.length>0&&<div className="mt-2"><b>{tr('ملاحظات الجولات الميدانية (لا تدخل في نسبة الإنذار)','Field visit observations (excluded from warning rate)')}</b>{warning.field_observations.map((item,i)=><p key={i}><bdi>{shortDate(item.date,ar)}</bdi> · {statusOf(item.status as Day['status'],tr)}{item.location?` · ${nameOf(item.location,ar)}`:''}{item.reference?` · ${item.reference}`:''}</p>)}</div>}</div>}</div></details>)}</div>
              {warning.excuse_reasons?.length>0&&<details className="rounded-xl border border-slate-200 px-3 py-2"><summary className="cursor-pointer text-xs font-bold text-slate-700">{tr('تفاصيل الأعذار وملاحظات الغياب','Excuses and absence notes')} ({warning.excuse_reasons.length})</summary><ul className="mt-2 space-y-2 border-t border-slate-100 pt-2">{warning.excuse_reasons.map((item,index)=><li key={`${item.date}-${index}`} className="text-[11px] leading-5 text-slate-600"><bdi className="font-bold">{shortDate(item.date,ar)}</bdi> · {item.status==='excused'?tr('بعذر','Excused'):tr('غياب','Absent')}{item.lecture_title?` · ${item.lecture_title}`:''} · {item.reason}</li>)}</ul></details>}
            </article>;
          })}</div>}
        </section>}
      </>}
    </>}
    <Modal isOpen={Boolean(selection)} onClose={() => setSelection(null)} title={selection ? `${ar ? selection.student.full_name_ar : selection.student.full_name_en || selection.student.full_name_ar} · ${tr('الأسبوع', 'Week')} ${selection.week.number}` : ''} maxWidth="lg">{selection && <WeekDetails selection={selection} ar={ar} tr={tr} />}</Modal>
  </div>;
}

function RotationMatrix({
  rotation, students, ar, tr, onSelect,
}: {
  rotation: Rotation;
  students: Student[];
  ar: boolean;
  tr: (a: string, e: string) => string;
  onSelect: (selection: Selection) => void;
}) {
  const [mobileWeekIndex, setMobileWeekIndex] = useState(0);

  return <div className="border-b border-slate-100 last:border-0">
    {rotation.course && <div className="flex items-center justify-between gap-2 bg-slate-50 px-4 py-3 sm:px-5">
      <h3 className="text-sm font-black text-slate-900">{nameOf(rotation.course, ar) || tr('مساق غير محدد', 'Unnamed course')}</h3>
      <span dir="ltr" className="text-[11px] text-slate-500">{rotation.course?.code}</span>
    </div>}
    {rotation.weeks.length > 1 && <div className="flex items-center justify-between border-b border-slate-100 px-4 py-2 sm:hidden">
      <label className="text-xs font-bold"><span className="sr-only">{tr('الأسبوع','Week')}</span><select className="min-h-11 rounded-lg border border-slate-200 bg-white px-2 text-sm" value={mobileWeekIndex} onChange={e=>setMobileWeekIndex(Number(e.target.value))}>{rotation.weeks.map((w,i)=><option key={w.number} value={i}>{tr('الأسبوع','Week')} {w.number}</option>)}</select></label>
      <div className="flex gap-1">
        <button type="button" aria-label={tr('الأسبوع السابق', 'Previous week')} disabled={mobileWeekIndex === 0}
          onClick={() => setMobileWeekIndex(index => index - 1)} className="min-h-11 min-w-11 rounded-lg border p-2 disabled:opacity-30"><ChevronRight className={`mx-auto h-4 w-4 ${ar ? '' : 'rotate-180'}`} /></button>
        <button type="button" aria-label={tr('الأسبوع التالي', 'Next week')} disabled={mobileWeekIndex === rotation.weeks.length - 1}
          onClick={() => setMobileWeekIndex(index => index + 1)} className="min-h-11 min-w-11 rounded-lg border p-2 disabled:opacity-30"><ChevronLeft className={`mx-auto h-4 w-4 ${ar ? '' : 'rotate-180'}`} /></button>
      </div>
    </div>}
    <div className="overflow-x-auto">
      <table className="w-full min-w-max border-collapse text-xs">
        <thead><tr className="bg-teal-50/70">
          <th className="sticky start-0 z-10 min-w-[145px] border-b border-e border-slate-200 bg-teal-50 p-3 text-start sm:min-w-[210px]">{tr('الطالب', 'Student')}</th>
          {rotation.weeks.map((week, index) => <th key={week.number} className={`min-w-[110px] border-b border-e border-slate-200 p-2 text-center ${index === mobileWeekIndex ? '' : 'hidden sm:table-cell'}`}>
            {tr('الأسبوع', 'Week')} {week.number}
            <small dir="ltr" className="mt-1 block font-normal text-slate-500">{shortDate(week.start_date, ar)}–{shortDate(week.end_date, ar)}</small><div className="mt-2 space-y-1 text-[10px] font-normal text-slate-600">{week.courses?.map((course,index)=><p key={course.id||index} title={nameOf(course,ar)}>{nameOf(course,ar)}</p>)}</div>
          </th>)}
          <th className="hidden sm:table-cell sm:sticky end-0 z-10 min-w-[74px] border-b border-slate-200 bg-teal-50 p-2 text-center">{tr('مجموع الغياب', 'Total absent')}</th>
        </tr></thead>
        <tbody>{students.map(student => {
          const absenceTotal = new Set(rotation.weeks.flatMap(week => {
            const days=week.students.find(row => row.student_id === student.id)?.days??[];
            const byDate=new Map<string,Day[]>();for(const day of days)byDate.set(day.date,[...(byDate.get(day.date)??[]),day]);
            return [...byDate].filter(([,items])=>statusForDay(items)==='absent').map(([date])=>date);
          })).size;
          return <tr key={student.id} className="border-b border-slate-100 last:border-0">
            <th className="sticky start-0 z-10 border-e border-slate-200 bg-white p-2 text-start font-normal">
              <div className="flex items-center gap-2"><SupervisorStudentPhoto student={student} ar={ar} />
                <span className="min-w-0"><b className="block max-w-[115px] break-words text-[11px] text-slate-900 sm:max-w-[180px]">{ar ? student.full_name_ar : student.full_name_en || student.full_name_ar}</b>
                  <small dir="ltr" className="block text-[9px] text-slate-500">{student.university_number}</small><small className="mt-1 block text-[10px] text-slate-500 sm:hidden">{tr('غياب','Absent')}: {absenceTotal}</small></span></div>
            </th>
            {rotation.weeks.map((week, index) => {
              const row = week.students.find(item => item.student_id === student.id);
              return <td key={week.number} className={`border-e border-slate-100 p-1 text-center ${index === mobileWeekIndex ? '' : 'hidden sm:table-cell'}`}>
                {row?.assigned ? <WeekCell row={row} week={week} student={student} course={rotation.course} ar={ar} tr={tr} onSelect={onSelect} /> : <span className="text-slate-300">—</span>}
              </td>;
            })}
            <td className="hidden sm:table-cell sm:sticky end-0 z-10 bg-white p-2 text-center"><b className={absenceTotal ? 'text-rose-700' : 'text-slate-600'}>{absenceTotal}</b></td>
          </tr>;
        })}</tbody>
      </table>
    </div>
  </div>;
}

function WeekCell({ row, week, student, course, ar, tr, onSelect }: {
  row: StudentWeek; week: Week; student: Student; course?: Named | null; ar: boolean;
  tr: (a: string, e: string) => string; onSelect: (selection: Selection) => void;
}) {
  const { t } = useI18n();
  const byDate=new Map<string,Day[]>();for(const day of row.days)byDate.set(day.date,[...(byDate.get(day.date)??[]),day]);
  const count = (status: Day['status']) => [...byDate.values()].filter(days=>statusForDay(days)===status).length;
  const field = row.days.flatMap(day=>day.field_observations||[]);
  const hasRecorded = row.days.some(day => day.status) || field.length>0;
  const upcoming = row.days.length > 0 && row.days.every(day => !day.status && day.date > new Intl.DateTimeFormat('en-CA', {timeZone:'Asia/Hebron'}).format(new Date()));
  const label = !row.days.length
    ? tr('الجدول غير محدد', 'Schedule missing')
    : !hasRecorded
      ? upcoming ? tr('قادم', 'Upcoming') : tr('لم يُرصد', 'Not recorded')
      : '';
  return <button type="button"
    aria-label={`${ar ? student.full_name_ar : student.full_name_en || student.full_name_ar} · ${tr('الأسبوع', 'Week')} ${week.number}`}
    onClick={() => onSelect({ student, week, row, course })}
    className="min-h-12 w-full rounded-lg px-1 py-2 text-[10px] font-bold hover:bg-teal-50 focus-visible:outline-2 focus-visible:outline-teal-600">
    {label && <span className={row.days.length ? 'text-slate-500' : 'text-amber-700'}>{label}</span>}
    {count('present') > 0 && <span className="block text-teal-800">{count('present')} {tr('حاضر', 'present')}</span>}
    {count('absent') > 0 && <span className="block text-rose-700">{count('absent')} {tr('غائب', 'absent')}</span>}
    {count('late') > 0 && <span className="block text-amber-700">{count('late')} {tr('متأخر', 'late')}</span>}
    {field.length>0 && <span className="block text-indigo-700">{t('attendanceRegister.field')}{row.days.some(day=>day.field_conflict)?' ⚠':''}</span>}
    {row.days.some(day=>day.pending_approval)&&<span className="block text-amber-700">{t('attendanceRegister.pendingLecture')}</span>}
    {count('excused') > 0 && <span className="block text-sky-700">{count('excused')} {tr('بعذر', 'excused')}</span>}
  </button>;
}

function WeekDetails({ selection, ar, tr }: {
  selection: Selection; ar: boolean; tr: (a: string, e: string) => string;
}) {
  const { t } = useI18n();
  const { row, week, course } = selection;
  const issue = row.schedule_issue === 'supervisor_missing'
    ? tr('لم يُحدد مشرف في تكليف الطالب، لذلك لا يمكن تحديد أيام دوامه.', 'No supervisor is assigned, so duty days cannot be determined.')
    : row.schedule_issue === 'site_missing'
      ? tr('لم يُحدد مركز تدريب في التكليف، لذلك لا يمكن تحديد أيام الدوام.', 'No training site is assigned, so duty days cannot be determined.')
      : row.schedule_issue === 'no_matching_availability'
        ? tr('يوجد تكليف، لكن لا يوجد يوم مطابق في جدول دوام المشرف لهذا الأسبوع.', 'The assignment exists, but the supervisor has no matching availability this week.')
        : tr('لا توجد أيام مجدولة أو مرصودة لهذا الأسبوع.', 'No scheduled or recorded days this week.');

  const byDate=new Map<string,Day[]>();for(const day of row.days)byDate.set(day.date,[...(byDate.get(day.date)??[]),day]);
  const dateGroups=[...byDate].sort(([a],[b])=>a.localeCompare(b));
  const dailyStatuses=dateGroups.map(([,days])=>statusForDay(days));
  const totals=(['present','absent','excused','late'] as Day['status'][]).map(status=>({status,count:dailyStatuses.filter(item=>item===status).length}));
  return <div className="space-y-4 text-sm">
    <header className="rounded-xl bg-slate-50 p-3"><p className="font-bold text-slate-900">{nameOf(course, ar) || week.courses?.map(c=>nameOf(c,ar)).join(' · ')}</p><p className="mt-1 text-xs text-slate-500">{tr('الأسبوع','Week')} {week.number} · <bdi>{shortDate(week.start_date, ar)}–{shortDate(week.end_date, ar)}</bdi></p></header>
    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">{totals.map(({status,count})=><div key={status} className={`rounded-lg px-3 py-2 ${attendanceStatusClass(status)}`}><p className="text-[10px] font-medium">{statusOf(status as Day['status'],tr)}</p><b className="mt-0.5 block text-base">{count}</b></div>)}</div>
    {row.schedule_issue && row.days.length>0 && <p className="rounded-xl border border-slate-200 bg-white p-3 text-xs leading-5 text-slate-600">{issue}</p>}
    {!dateGroups.length ? <p className="rounded-xl border border-slate-200 bg-white p-4 text-center text-xs leading-6 text-slate-600">{issue}</p> : <div className="space-y-3">{dateGroups.map(([date,days])=>{
      const universityCount=days.filter(day=>day.record_type==='university').length;
      const dayStatus=statusForDay(days);
      return <section key={date} className="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <header className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-3 py-2.5"><div><b className="text-sm text-slate-900">{new Intl.DateTimeFormat(ar?'ar-PS':'en-GB',{weekday:'long'}).format(new Date(`${date}T12:00:00`))}</b><span className="ms-2 text-xs text-slate-500"><bdi>{shortDate(date,ar)}</bdi></span></div><div className="flex items-center gap-2">{universityCount>0&&<span className="text-[10px] text-slate-500">{universityCount} {tr('محاضرات جامعة','university lectures')}</span>}<span className={`rounded-full px-2.5 py-1 text-[10px] font-bold ${attendanceStatusClass(dayStatus)}`}>{statusOf(dayStatus,tr)}</span></div></header>
        <div className="divide-y divide-slate-100">{days.map((day,index)=><AttendanceDayDetail key={`${day.record_type}-${day.record_id??day.lecture_id??index}`} day={day} ar={ar} tr={tr} t={t}/>)}</div>
      </section>;
    })}</div>}
  </div>;
}

function attendanceStatusClass(status: Day['status']) {
  return status==='present'?'bg-emerald-50 text-emerald-800':status==='absent'?'bg-rose-50 text-rose-800':status==='excused'?'bg-sky-50 text-sky-800':status==='late'?'bg-amber-50 text-amber-800':'bg-slate-100 text-slate-600';
}

function AttendanceDayDetail({day,ar,tr,t}:{day:Day;ar:boolean;tr:(a:string,e:string)=>string;t:(key:string)=>string}){
  const today=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Hebron'}).format(new Date());
  const isFuture=!day.status&&day.date>today;
  const fieldStatus=day.field_observations?.[0]?.status;
  const status=day.pending_approval?t('attendanceRegister.pendingApproval'):isFuture?tr('لم يحن موعده','Upcoming'):day.record_type==='field'&&fieldStatus?statusOf(fieldStatus,tr):statusOf(day.status,tr);
  const effectiveStatus=day.record_type==='field'&&fieldStatus?fieldStatus:day.status;
  const badgeClass=day.pending_approval?'bg-amber-50 text-amber-800':attendanceStatusClass(effectiveStatus);
  const qrState=day.qr_session?.state==='finalized'?tr('معتمدة','Finalized'):day.qr_session?.state==='check_in_open'?tr('الدخول مفتوح','Check-in open'):day.qr_session?.state==='check_in_closed'?tr('الدخول مغلق','Check-in closed'):day.qr_session?.state==='check_out_open'?tr('الخروج مفتوح','Check-out open'):null;
  return <div className="flex gap-3 p-3">
    <span aria-hidden="true" className={`mt-1 h-2.5 w-2.5 shrink-0 rounded-full ${day.pending_approval?'bg-amber-500':effectiveStatus==='present'?'bg-emerald-500':effectiveStatus==='absent'?'bg-rose-500':effectiveStatus==='excused'?'bg-sky-500':effectiveStatus==='late'?'bg-amber-500':'bg-slate-300'}`} />
    <div className="min-w-0 flex-1">
      <div className="flex flex-wrap items-start justify-between gap-2"><div className="min-w-0"><p className="text-sm font-bold text-slate-800">{day.lecture_title?day.lecture_title:nameOf(day.training_site,ar)||tr('موقع غير محدد','Site not specified')}</p><p className="mt-1 text-[10px] text-slate-500">{day.record_type==='university'?tr('محاضرة جامعة','University lecture'):day.record_type==='field'?tr('رصد جولة ميدانية','Field visit observation'):tr('دوام سريري','Clinical attendance')}{day.starts_at?` · ${day.starts_at.slice(0,5)}`:''}</p></div><span className={`shrink-0 rounded-full px-2.5 py-1 text-[10px] font-bold ${badgeClass}`}>{status}</span></div>
      {day.record_type!=='university'&&day.record_type!=='field'&&<p className="mt-1 text-[10px] text-slate-500">{ar?day.supervisor?.full_name_ar:day.supervisor?.full_name_en||day.supervisor?.full_name_ar||tr('مشرف غير محدد','Supervisor not specified')}</p>}
      {(day.check_in_at||day.check_out_at)&&<p className="mt-1 text-[10px] text-slate-500">{tr('الدخول','Check-in')}: {shortTime(day.check_in_at,ar)} · {tr('الخروج','Check-out')}: {shortTime(day.check_out_at,ar)}{day.is_incomplete?` · ${tr('الخروج غير مسجل','Missing check-out')}`:''}</p>}
      {qrState&&<p className="mt-1 text-[10px] text-slate-500">QR · {qrState}</p>}
      {day.note&&<p className="mt-2 whitespace-pre-wrap rounded-lg bg-slate-50 p-2 text-[11px] leading-5 text-slate-700">{tr('ملاحظة','Note')}: {day.note}</p>}
      {day.recorded_by&&<p className="mt-1 text-[10px] text-slate-400">{tr('سجله','Recorded by')} {day.recorded_by}</p>}
      {day.field_observations?.map(observation=><div key={observation.id} className="mt-2 rounded-lg bg-violet-50 p-2 text-[11px] leading-5 text-violet-900"><b>{t('attendanceRegister.fieldVisit')}: {statusOf(observation.status,tr)}</b><p>{observation.recorded_by} · <bdi>{observation.reference}</bdi></p>{day.field_conflict&&<p className="font-bold">{t('attendanceRegister.difference')}</p>}</div>)}
    </div>
    {day.record_type!=='field'&&<AttendanceAbsenceNotes key={`${day.record_type}-${day.record_id}`} day={{...day,record_type:day.record_type}}/>}
  </div>;
}
