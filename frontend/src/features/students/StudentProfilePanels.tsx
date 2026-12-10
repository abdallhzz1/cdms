import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { apiFetch, apiFetchEnvelope } from '@/api/client';
import { useI18n } from '@/i18n/I18nContext';

export const profileCard = 'rounded-2xl border border-slate-200 bg-white p-4 sm:p-6';
const control = 'min-h-11 rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold disabled:opacity-40';
export const named = (item: any, ar: boolean) => (ar ? item?.name_ar || item?.full_name_ar || item?.name_en || item?.full_name_en : item?.name_en || item?.full_name_en || item?.name_ar || item?.full_name_ar) || item?.name || '—';
export const dateLabel = (value: string | null | undefined, ar: boolean, calendar = true) => {
  if (!value) return '—';
  const day = calendar ? value.match(/^\d{4}-\d{2}-\d{2}/)?.[0] : null;
  const date = new Date(day ? `${day}T12:00:00` : value);
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString(ar ? 'ar' : 'en-GB');
};
export function ProfileDataState({ pending, error, retry, empty }: { pending: boolean; error: boolean; retry: () => void; empty?: boolean }) {
  const { locale } = useI18n(); const ar = locale === 'ar';
  if (pending) return <p role="status" className="py-6 text-sm text-slate-500">{ar ? 'جارٍ تحميل البيانات…' : 'Loading data…'}</p>;
  if (error) return <div role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-700">{ar ? 'تعذر تحميل البيانات.' : 'Could not load data.'}<button type="button" className="min-h-11 px-3 underline" onClick={retry}>{ar ? 'إعادة المحاولة' : 'Retry'}</button></div>;
  return empty ? <p className="py-6 text-center text-sm text-slate-500">{ar ? 'لا توجد سجلات متاحة.' : 'No records available.'}</p> : null;
}
function Pages({ page, last, total, fetching, setPage }: { page: number; last: number; total: number; fetching: boolean; setPage: (p: number) => void }) {
  const { locale } = useI18n(); const ar = locale === 'ar';
  return <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4"><span className="text-xs text-slate-500">{ar ? 'إجمالي السجلات: ' : 'Total records: '}{total}</span>{last > 1 && <div className="flex items-center gap-2"><button className={control} disabled={page <= 1 || fetching} onClick={() => setPage(page - 1)}>{ar ? 'السابق' : 'Previous'}</button><bdi className="text-xs" dir="ltr">{page} / {last}</bdi><button className={control} disabled={page >= last || fetching} onClick={() => setPage(page + 1)}>{ar ? 'التالي' : 'Next'}</button></div>}</footer>;
}

export function StudentAcademicPanel({ studentId }: { studentId: string }) {
  const { locale } = useI18n(); const ar = locale === 'ar'; const [page, setPage] = useState(1);
  const query = useQuery({ queryKey: ['student-enrollments', studentId, page], queryFn: () => apiFetchEnvelope<any[]>(`/student-course-enrollments?student_id=${studentId}&include_grades=1&per_page=20&page=${page}`) });
  const status = (value: string) => ({ draft: ar ? 'مسودة' : 'Draft', submitted: ar ? 'بانتظار الاعتماد' : 'Awaiting approval', approved: ar ? 'معتمد' : 'Approved', published: ar ? 'منشور' : 'Published', locked: ar ? 'مغلق' : 'Locked', returned: ar ? 'معاد للمراجعة' : 'Returned' }[value] || value);
  return <section className={`${profileCard} space-y-4`}><h2 className="text-base font-bold">{ar ? 'المساقات والعلامات' : 'Courses and grades'}</h2><ProfileDataState pending={query.isLoading} error={query.isError} retry={() => query.refetch()} empty={!query.data?.data.length} />{query.data && !query.isError && <><div className="divide-y divide-slate-100">{query.data.data.map(item => <article key={item.id} className="flex flex-wrap items-center justify-between gap-3 py-4"><div className="min-w-0"><h3 className="text-sm font-bold leading-6">{named(item.course, ar)}</h3><p className="mt-1 text-xs text-slate-500"><bdi>{item.course?.code}</bdi> · <bdi>{item.academic_year?.code || '—'}</bdi>{item.semester ? ` · ${item.semester}` : ''}</p><p className="mt-1 text-xs text-slate-500">{item.status === 'dropped' ? (ar ? 'منسحب' : 'Dropped') : item.status === 'completed' ? (ar ? 'مكتمل' : 'Completed') : (ar ? 'مسجل' : 'Enrolled')}</p></div><div className="text-end">{item.grade_entry?.score != null && item.grade_entry?.max_score > 0 ? <bdi dir="ltr" className="text-lg font-bold text-teal-800">{Number(item.grade_entry.score).toFixed(1)} / {Number(item.grade_entry.max_score)}</bdi> : <p className="text-sm text-slate-500">{ar ? 'لم تُرصد علامة' : 'No mark recorded'}</p>}{item.grade_entry?.status && <p className="mt-1 text-xs text-slate-500">{status(item.grade_entry.status)}</p>}</div></article>)}</div><Pages page={page} setPage={setPage} last={Number(query.data.meta.last_page || 1)} total={Number(query.data.meta.total ?? query.data.data.length)} fetching={query.isFetching} /></>}</section>;
}

function TrainingLocations({ item, ar }: { item: any; ar: boolean }) {
  const locations = item.supervisor?.work_locations;
  const dayNames: Record<string, string> = ar
    ? { sunday: 'الأحد', monday: 'الاثنين', tuesday: 'الثلاثاء', wednesday: 'الأربعاء', thursday: 'الخميس', friday: 'الجمعة', saturday: 'السبت' }
    : { sunday: 'Sunday', monday: 'Monday', tuesday: 'Tuesday', wednesday: 'Wednesday', thursday: 'Thursday', friday: 'Friday', saturday: 'Saturday' };
  if (!locations?.length) return <>{named(item.training_site, ar)}</>;
  return <div className="space-y-2">{locations.map((location: any, index: number) => {
    const days = (location.days || []).filter((day: any) => day.status === 'work').map((day: any) => dayNames[day.day] || day.day);
    return <div key={`${location.training_site?.id}-${index}`}><p>{named(location.training_site, ar)}</p>{days.length > 0 && <p className="mt-1 text-xs leading-6 text-slate-500">{days.join(ar ? '، ' : ', ')}</p>}</div>;
  })}</div>;
}

export function StudentClinicalPanel({ studentId }: { studentId: string }) {
  const { locale } = useI18n(); const ar = locale === 'ar'; const [period, setPeriod] = useState(''); const [page, setPage] = useState(1);
  const query = useQuery({ queryKey: ['student-clinical-schedule', studentId], queryFn: () => apiFetch<any[]>(`/students/${studentId}/current-clinical-schedule`) });
  const items = query.data || []; const periods = [...new Map(items.filter(i => i.clinical_period).map(i => [String(i.clinical_period.id), i])).entries()];
  const filtered = items.filter(i => !period || String(i.clinical_period?.id) === period); const visible = filtered.slice((page - 1) * 10, page * 10);
  return <section className={`${profileCard} space-y-4`}><header className="flex flex-wrap items-center justify-between gap-3"><h2 className="text-base font-bold">{ar ? 'التدريب السريري' : 'Clinical training'}</h2>{periods.length > 0 && <label className="min-w-0 text-xs text-slate-500">{ar ? 'الفترة السريرية' : 'Clinical period'}<select aria-label={ar ? 'الفترة السريرية' : 'Clinical period'} className={`${control} ms-2 max-w-full text-base sm:text-sm`} value={period} onChange={e => { setPeriod(e.target.value); setPage(1); }}><option value="">{ar ? 'جميع الفترات' : 'All periods'}</option>{periods.map(([id, item]) => <option key={id} value={id}>{named(item.clinical_period, ar)} · {item.academic_year?.code || '—'}</option>)}</select></label>}</header><p className="text-xs leading-6 text-slate-500">{ar ? 'من جداول التوزيع الحالية المنشورة، مع الاحتفاظ بفترات التدريب السابقة.' : 'From current published distributions, including previous training periods.'}</p><ProfileDataState pending={query.isLoading} error={query.isError} retry={() => query.refetch()} empty={!filtered.length} />{!query.isError && <div className="space-y-3">{visible.map(item => <article key={item.assignment_id} className="rounded-xl border border-slate-200 p-4"><header className="flex flex-wrap items-start justify-between gap-2"><div className="min-w-0"><h3 className="text-sm font-bold leading-6">{named(item.course, ar)}</h3><p className="mt-1 text-xs text-slate-500">{named(item.clinical_period, ar)} · <bdi>{item.academic_year?.code || '—'}</bdi></p></div><bdi className="rounded-lg bg-teal-50 px-2 py-1 text-xs font-bold text-teal-800">{[item.group?.name, item.subgroup?.name].filter(Boolean).join(' / ') || '—'}</bdi></header><dl className="mt-4 grid gap-3 text-sm sm:grid-cols-2"><div><dt className="text-xs text-slate-500">{ar ? 'المشرف' : 'Supervisor'}</dt><dd className="mt-1 break-words">{named(item.supervisor, ar)}</dd></div><div><dt className="text-xs text-slate-500">{ar ? 'المركز التدريبي' : 'Training site'}</dt><dd className="mt-1 break-words"><TrainingLocations item={item} ar={ar} /></dd></div><div><dt className="text-xs text-slate-500">{ar ? 'الأسابيع' : 'Weeks'}</dt><dd className="mt-1"><bdi dir="ltr">{item.block?.from_week ?? '—'}–{item.block?.to_week ?? '—'}</bdi></dd></div><div><dt className="text-xs text-slate-500">{ar ? 'التاريخ' : 'Dates'}</dt><dd className="mt-1"><bdi>{dateLabel(item.block?.start_date, ar)} — {dateLabel(item.block?.end_date, ar)}</bdi></dd></div></dl></article>)}</div>}{query.data && !query.isError && <Pages page={page} setPage={setPage} last={Math.max(1, Math.ceil(filtered.length / 10))} total={filtered.length} fetching={query.isFetching} />}</section>;
}

export function StudentAttendancePanel({ studentId }: { studentId: string }) {
  const { locale } = useI18n(); const ar = locale === 'ar'; const [page, setPage] = useState(1);
  const query = useQuery({ queryKey: ['student-attendance-records', studentId], queryFn: () => apiFetch<{ items: any[]; summary: Record<string, Record<string, number>>; total: number }>(`/attendance-records/student-history/${studentId}`) });
  const statuses = [
    ['present', ar ? 'حاضر' : 'Present', 'bg-emerald-50 text-emerald-800'],
    ['absent', ar ? 'غائب' : 'Absent', 'bg-rose-50 text-rose-800'],
    ['excused', ar ? 'بعذر' : 'Excused', 'bg-sky-50 text-sky-800'],
    ['late', ar ? 'متأخر' : 'Late', 'bg-amber-50 text-amber-800'],
  ];
  const sources = [
    ['clinical', ar ? 'السريري' : 'Clinical', 'bg-teal-50'],
    ['university', ar ? 'محاضرات الجامعة' : 'University lectures', 'bg-indigo-50'],
    ['field', ar ? 'الجولات الميدانية' : 'Field visits', 'bg-violet-50'],
  ];
  const items = query.data?.items ?? [];
  const pageSize = 20; const visibleItems = items.slice((page - 1) * pageSize, page * pageSize);
  const sourceLabel = (source: string) => sources.find(([key]) => key === source)?.[1] || source;
  const statusClass = (status: string) => statuses.find(([key]) => key === status)?.[2] || 'bg-slate-100 text-slate-700';
  const statusLabel = (status: string) => statuses.find(([key]) => key === status)?.[1] || (ar ? 'لم يرصد' : 'Not recorded');
  return <section className={`${profileCard} space-y-4`}>
    <header><h2 className="text-base font-bold">{ar ? 'سجل الحضور والغياب' : 'Attendance and absence'}</h2><p className="mt-1 text-xs leading-6 text-slate-500">{ar ? 'يعرض السجل التدريبات السريرية ومحاضرات الجامعة وملاحظات الجولات الميدانية. الأعداد أدناه هي سجلات وليست أيامًا فريدة.' : 'Includes clinical sessions, university lectures and field visit observations. Counts below are records, not unique days.'}</p></header>
    <ProfileDataState pending={query.isLoading} error={query.isError} retry={() => query.refetch()} />
    {query.data && !query.isError && <>
      <div className="grid gap-2 sm:grid-cols-3">{sources.map(([source,label,bg]) => <section key={source} className={`rounded-xl p-3 ${bg}`}><h3 className="text-xs font-black text-slate-800">{label}</h3><div className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1">{statuses.map(([status,statusText]) => <p key={status} className="flex justify-between gap-2 text-[11px] text-slate-600"><span>{statusText}</span><bdi className="font-bold text-slate-800">{query.data.summary[source]?.[status] ?? 0}</bdi></p>)}</div></section>)}</div>
      <div className="divide-y divide-slate-100">{visibleItems.map(item => <article key={item.id} className="flex flex-wrap items-start justify-between gap-3 py-4"><div className="min-w-0 flex-1"><div className="flex flex-wrap items-center gap-2"><time dateTime={item.date} className="text-xs font-bold text-slate-800">{dateLabel(item.date, ar)}</time><span className="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-600">{sourceLabel(item.source)}</span></div><p className="mt-1 text-sm font-bold leading-6">{item.title || (item.source === 'field' ? (ar ? 'رصد جولة ميدانية' : 'Field visit observation') : item.source === 'university' ? (ar ? 'محاضرة جامعة' : 'University lecture') : (ar ? 'دوام سريري' : 'Clinical attendance'))}</p><p className="mt-1 text-xs leading-6 text-slate-500">{named(item.course, ar)}{item.location ? ` · ${named(item.location, ar)}` : ''}{item.starts_at ? ` · ${String(item.starts_at).slice(0,5)}` : ''}{item.reference ? ` · ${ar ? 'مرجع' : 'Ref'} ${item.reference}` : ''}</p>{item.note && <p className="mt-2 rounded-lg bg-slate-50 p-2 text-xs leading-5 text-slate-600">{item.note}</p>}</div><span className={`shrink-0 rounded-lg px-3 py-2 text-xs font-bold ${statusClass(item.status)}`}>{statusLabel(item.status)}</span></article>)}</div>
      {!items.length && <p className="py-4 text-center text-sm text-slate-500">{ar ? 'لا توجد سجلات حضور مدخلة.' : 'No attendance records entered.'}</p>}
      {items.length > 0 && <Pages page={page} setPage={setPage} last={Math.max(1, Math.ceil(items.length / pageSize))} total={query.data.total} fetching={query.isFetching} />}
    </>}
  </section>;
}

export function StudentAdvisingSummary({ studentId }: { studentId: string }) {
  const { locale } = useI18n(); const ar = locale === 'ar';
  const query = useQuery({ queryKey: ['student-advising-records', studentId], queryFn: () => apiFetch<any[]>(`/advising-records?student_id=${studentId}&per_page=3`) });
  return <section className={`${profileCard} space-y-4`}><h2 className="text-base font-bold">{ar ? 'آخر جلسات الإرشاد' : 'Recent advising sessions'}</h2><ProfileDataState pending={query.isLoading} error={query.isError} retry={() => query.refetch()} empty={!query.data?.length} />{!query.isError && query.data?.map(record => <article key={record.id} className="rounded-xl bg-slate-50 p-4"><header className="flex flex-wrap justify-between gap-2 text-xs text-slate-500"><span>{named(record.advisor, ar)}</span><time dateTime={record.meeting_date}>{dateLabel(record.meeting_date, ar)}</time></header>{record.notes && <p dir="auto" className="mt-2 whitespace-pre-wrap break-words text-sm leading-7">{record.notes}</p>}{record.action_plan && <p dir="auto" className="mt-2 whitespace-pre-wrap break-words text-sm leading-7 text-teal-800">{ar ? 'خطة المتابعة: ' : 'Action plan: '}{record.action_plan}</p>}</article>)}</section>;
}
