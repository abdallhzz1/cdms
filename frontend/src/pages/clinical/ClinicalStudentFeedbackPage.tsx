import { formatClinicalFeedback } from '@/i18n/clinicalFeedbackMessages';
import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, LockKeyhole, MessageSquare, Check, ChevronDown, Search, Settings2 } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { clinicalPortalFetch, clinicalFeedbackEnvelope, clinicalPeriodKey, type FeedbackRotation } from '@/api/clinicalFeedback';
import { ApiError } from '@/api/client';

const base = '/clinical-student-feedback';
const field = 'min-h-11 w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-teal-600';
const button = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-teal-800 px-4 text-sm font-bold text-white disabled:opacity-40';

type Metric = 'experience' | 'supervision' | 'attendance' | 'respect';
type RatingSummary = { responses: number; experience: number | null; supervision: number | null; attendance: number | null; respect: number | null; rating_counts?: Partial<Record<Metric, number>> };
type WeekReport = RatingSummary & { id: string; from_week: number; to_week: number };
type Report = WeekReport & { supervisor_ar: string; supervisor_en: string; weeks?: WeekReport[] };
type Comment = { id: string; window_id: number; supervisor_key: string; from_week: number; to_week: number; text: string; supervisor_ar?: string; supervisor_en?: string };

export function ClinicalStudentFeedbackPage() {
  const { can } = useAuth();
  const { locale, t } = useI18n();
  const ar = locale === 'ar';
  const [period, setPeriod] = useState('');
  const [cohort, setCohort] = useState('');
  const [rotation, setRotation] = useState('');
  const [tab, setTab] = useState('');
  const [page, setPage] = useState(1);
  const [copied, setCopied] = useState(false);
  const [search, setSearch] = useState('');
  const allowed = ['view', 'comments', 'manage', 'publish_marks'].some(key => can(`clinical_feedback.${key}`));
  const options = useQuery({ queryKey: ['clinical-feedback-options'], queryFn: () => clinicalPortalFetch<{ student_url: string; minimum_responses: number; rotations: FeedbackRotation[] }>(`${base}/options`), enabled: allowed });
  const rotations = options.data?.rotations ?? [];
  const preferred = rotations.find(r => r.is_enabled) ?? rotations[0];
  const periods = [...new Map(rotations.map(r => [clinicalPeriodKey(r), r])).entries()];
  const activePeriod = periods.some(([key]) => key === period) ? period : preferred ? clinicalPeriodKey(preferred) : '';
  const inPeriod = rotations.filter(r => clinicalPeriodKey(r) === activePeriod);
  const cohorts = [...new Set(inPeriod.map(r => r.academic_level))];
  const activeCohort = cohorts.includes(cohort) ? cohort : inPeriod.find(r => r.is_enabled)?.academic_level ?? cohorts[0];
  const courses = inPeriod.filter(r => r.academic_level === activeCohort);
  const selected = courses.find(r => String(r.id) === rotation) ?? courses.find(r => r.is_enabled) ?? courses[0];
  const selectedId = selected?.id;
  useEffect(() => {
    if (!selectedId) return;
    setPeriod(activePeriod); setCohort(activeCohort); setRotation(String(selectedId));
  }, [activePeriod, activeCohort, selectedId]);
  useEffect(() => { setPage(1); setSearch(''); }, [selectedId]);
  const tabs = [
    can('clinical_feedback.view') ? ['reports', t('clinicalFeedback.results')] : null,
    can('clinical_feedback.comments') ? ['comments', t('clinicalFeedback.comments')] : null,
    can('clinical_feedback.manage') || can('clinical_feedback.publish_marks') ? ['settings', t('clinicalFeedback.access_and_publication')] : null,
  ].filter((value): value is string[] => value !== null);
  const active = tabs.find(item => item[0] === tab)?.[0] ?? tabs[0]?.[0];
  const reports = useQuery({ queryKey: ['clinical-feedback-reports', selected?.window_id], queryFn: () => clinicalPortalFetch<Report[]>(`${base}/reports?window_id=${selected?.window_id}`), enabled: Boolean(selected?.window_id) && active === 'reports' && can('clinical_feedback.view'), refetchInterval: 5_000 });
  const comments = useQuery({ queryKey: ['clinical-feedback-comments', selected?.window_id, page], queryFn: () => clinicalFeedbackEnvelope<Comment[]>(`${base}/comments?window_id=${selected?.window_id}&page=${page}`), enabled: Boolean(selected?.window_id) && active === 'comments' && can('clinical_feedback.comments'), refetchInterval: 5_000 });
  if (!allowed) return <p className="p-6 text-sm text-slate-500">{t('clinicalFeedback.you_do_not_have_access_to_this_workspace')}</p>;

  const level = (value: string) => ({ fourth: t('clinicalFeedback.fourth_year'), fifth: t('clinicalFeedback.fifth_year'), sixth: t('clinicalFeedback.sixth_year') }[value] ?? value);
  const periodLabel = (item: FeedbackRotation) => {
    const name = ar ? item.period_ar : item.period_en;
    return `${(ar ? name.replace(/^الفترة\s+السريرية\s*/, '') : name.replace(/^Clinical\s+period\s*/i, 'Period ')).trim() || name} · ${item.year}`;
  };
  const empty = <p className="rounded-2xl border border-slate-200 bg-white px-4 py-10 text-center text-sm leading-7 text-slate-500">{t('clinicalFeedback.no_responses_yet')}</p>;
  const filteredReports = (reports.data ?? []).filter(report => !search.trim() || `${report.supervisor_ar ?? ''} ${report.supervisor_en ?? ''}`.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase()));
  const lastPage = Number(comments.data?.meta.last_page ?? 1);
  return <main className="@container mx-auto min-w-0 max-w-6xl space-y-3 pb-10 sm:space-y-4" aria-label={t('clinicalFeedback.student_clinical_feedback')}>
    <header className="flex items-center justify-between gap-3">
      <h1 className="min-w-0 text-lg font-black leading-7 sm:text-2xl">{t('clinicalFeedback.student_clinical_feedback')}</h1>
      <button type="button" title={t('clinicalFeedback.copy_student_link')} aria-label={copied ? t('clinicalFeedback.student_link_copied') : t('clinicalFeedback.copy_student_link')} className="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-teal-900" onClick={async () => { try { await navigator.clipboard.writeText(`${window.location.origin}/portal/clinical-assessments`); setCopied(true); } catch { setCopied(false); } }}>
        {copied ? <Check className="h-4 w-4" /> : <Link className="h-4 w-4" />}<span>{copied ? t('clinicalFeedback.copied_short') : t('clinicalFeedback.student_link_short')}</span>
      </button>
    </header>
    {options.isPending ? <p role="status">{t('clinicalFeedback.loading')}</p> : options.isError ? <Failure error={options.error} /> : <>
      <div className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white">
        {selected && <div className="grid min-w-0 grid-cols-2 gap-2.5 p-3 @2xl:grid-cols-[minmax(0,1fr)_140px_minmax(0,1fr)] sm:p-4">
          <label className="min-w-0 text-[11px] font-bold text-slate-500">{t('clinicalFeedback.clinical_period')}<select className={`${field} mt-1 text-xs`} value={activePeriod} onChange={e => { setPeriod(e.target.value); setCohort(''); setRotation(''); setPage(1); }}>{periods.map(([key, r]) => <option key={key} value={key} title={`${ar ? r.period_ar : r.period_en} · ${r.year}`}>{periodLabel(r)}</option>)}</select></label>
          <label className="min-w-0 text-[11px] font-bold text-slate-500">{t('clinicalFeedback.cohort')}<select className={`${field} mt-1 text-xs`} value={activeCohort} onChange={e => { setCohort(e.target.value); setRotation(''); setPage(1); }}>{cohorts.map(value => <option key={value} value={value}>{level(value)}</option>)}</select></label>
          <label className="col-span-2 min-w-0 text-[11px] font-bold text-slate-500 @2xl:col-span-1">{t('clinicalFeedback.course')}<select className={`${field} mt-1 text-xs`} value={selected.id} onChange={e => { setRotation(e.target.value); setPage(1); }}>{courses.map(r => <option key={r.id} value={r.id}>{ar ? r.course_ar : r.course_en}</option>)}</select></label>
        </div>}
        <div role="tablist" aria-label={t('clinicalFeedback.feedback_sections')} className="flex min-w-0 items-center gap-1 border-t border-slate-100 px-2 sm:px-3">
          {tabs.map(([key, label]) => <button key={key} type="button" role="tab" aria-label={label} title={label} aria-selected={active === key} onClick={() => setTab(key)} className={`inline-flex min-h-12 min-w-11 items-center justify-center gap-2 border-b-2 px-3 text-xs font-bold sm:text-sm ${key === 'settings' ? 'ms-auto' : ''} ${active === key ? 'border-teal-700 text-teal-900' : 'border-transparent text-slate-500 hover:text-slate-800'}`}>
            {key === 'settings' && <Settings2 className="h-4 w-4" />}<span className={key === 'settings' ? 'hidden sm:inline' : ''}>{label}</span>
          </button>)}
        </div>
      </div>
      <section role="tabpanel" aria-label={tabs.find(item => item[0] === active)?.[1]} className="min-w-0">
        {!selected ? empty : active === 'settings' ? <Publication key={`${selected.id}-${selected.window_id}-${selected.from_week}-${selected.is_enabled}`} rotation={selected} /> : !selected.window_id ? empty : active === 'reports' ? reports.isLoading ? <p role="status">{t('clinicalFeedback.loading')}</p> : reports.isError ? <Failure error={reports.error} /> : !reports.data?.length ? empty : <div className="space-y-3">
          {reports.data.length > 1 && <label className="flex min-h-11 min-w-0 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 text-slate-400"><Search className="h-4 w-4 shrink-0" /><input type="search" maxLength={150} aria-label={t('clinicalFeedback.find_supervisor')} placeholder={t('clinicalFeedback.find_supervisor')} value={search} onChange={e => setSearch(e.target.value)} className="min-w-0 flex-1 rounded-lg bg-transparent py-2 text-sm text-slate-800 outline-none" /></label>}
          {filteredReports.length ? filteredReports.map(report => <SupervisorFeedbackReport key={report.id} report={report} />) : <p className="py-8 text-center text-sm text-slate-500">{t('clinicalFeedback.no_matching_supervisor')}</p>}
          <details className="px-1 text-xs leading-6 text-slate-500"><summary className="w-fit cursor-pointer py-2">{t('clinicalFeedback.about_averages')}</summary><p>{t('clinicalFeedback.available_ratings_only')}</p></details>
        </div> : comments.isLoading ? <p role="status">{t('clinicalFeedback.loading')}</p> : comments.isError ? <Failure error={comments.error} /> : !comments.data?.data.length ? empty : <div className="space-y-3">
          <p className="px-1 text-xs leading-6 text-slate-500">{t('clinicalFeedback.comments_as_submitted')}</p>
          <FeedbackComments comments={comments.data.data} />
          {lastPage > 1 && <nav aria-label={t('clinicalFeedback.comment_pages')} className="flex items-center justify-between gap-2"><button type="button" className="min-h-11 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-teal-800 disabled:opacity-30" disabled={page <= 1} onClick={() => setPage(value => value - 1)}>{t('clinicalFeedback.previous')}</button><span className="text-xs text-slate-500">{formatClinicalFeedback(t, 'page_of', { page, total: lastPage })}</span><button type="button" className="min-h-11 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-teal-800 disabled:opacity-30" disabled={page >= lastPage} onClick={() => setPage(value => value + 1)}>{t('clinicalFeedback.next')}</button></nav>}
        </div>}
      </section>
    </>}
    <p className="flex items-start gap-1.5 px-1 text-[11px] leading-5 text-slate-500"><LockKeyhole className="mt-0.5 h-3.5 w-3.5 shrink-0" />{t('clinicalFeedback.privacy_summary')}</p>
  </main>;
}

function Ratings({ summary, compact = false }: { summary: RatingSummary; compact?: boolean }) {
  const { t } = useI18n();
  const metrics: [Metric, string][] = [['experience', 'training_value'], ['supervision', 'supervision'], ['attendance', 'supervisor_attendance'], ['respect', 'respect_and_questions']];
  return <dl className="grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-4">{metrics.map(([key, label]) => <div key={key} className="min-w-0">
    <dt className="text-[11px] leading-5 text-slate-500">{t('clinicalFeedback.' + label)}</dt><dd className={`mt-0.5 font-black text-teal-900 ${compact ? 'text-sm' : 'text-lg'}`}><bdi dir="ltr">{summary[key] != null ? summary[key] + ' / 5' : '—'}</bdi></dd>
    {summary.rating_counts && summary.rating_counts[key] !== summary.responses && <dd className="text-[10px] leading-4 text-slate-400">{formatClinicalFeedback(t, 'ratings_count', { count: summary.rating_counts[key] ?? 0 })}</dd>}
  </div>)}</dl>;
}

function SupervisorFeedbackReport({ report }: { report: Report }) {
  const { locale, t } = useI18n();
  const range = (from: number, to: number) => from === to ? formatClinicalFeedback(t, 'week_number', { number: from }) : formatClinicalFeedback(t, 'week_range', { from, to });
  return <article className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white px-4 pt-4 sm:px-5">
    <header className="mb-4 flex flex-wrap items-center justify-between gap-2"><h2 className="text-sm font-black leading-6 sm:text-base">{locale === 'ar' ? report.supervisor_ar : report.supervisor_en || report.supervisor_ar}</h2><p className="rounded-lg bg-slate-50 px-2 py-1 text-[11px] text-slate-500">{formatClinicalFeedback(t, 'response_count', { count: report.responses })}</p></header>
    <div className="pb-4"><Ratings summary={report} /></div>
    {Boolean(report.weeks?.length) && <details className="group border-t border-slate-100"><summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 text-xs font-bold text-teal-800 [&::-webkit-details-marker]:hidden"><span>{t('clinicalFeedback.week_details')} <span className="ms-1 font-normal text-slate-400">({report.weeks!.length})</span></span><ChevronDown className="h-4 w-4 shrink-0 transition-transform group-open:rotate-180" /></summary><div className="divide-y divide-slate-100 pb-2">{report.weeks!.map(week => <section key={week.id} aria-label={range(week.from_week, week.to_week)} className="py-3"><div className="mb-2 flex flex-wrap justify-between gap-2 text-xs"><h3 className="font-bold text-slate-700">{range(week.from_week, week.to_week)}</h3><p className="text-[11px] text-slate-500">{formatClinicalFeedback(t, 'response_count', { count: week.responses })}</p></div><Ratings summary={week} compact /></section>)}</div></details>}
  </article>;
}

function FeedbackComments({ comments }: { comments: Comment[] }) {
  const { locale, t } = useI18n();
  const groups = new Map<string, Comment[]>();
  for (const comment of comments) {
    const key = comment.supervisor_key ?? `${comment.window_id}|${comment.supervisor_ar}|${comment.supervisor_en}`;
    groups.set(key, [...(groups.get(key) ?? []), comment]);
  }
  return <div className="space-y-3">{[...groups].map(([key, rows]) => <article key={key} className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white px-4 sm:px-5">
    <h2 className="flex items-center gap-2 border-b border-slate-100 py-3 text-sm font-black leading-6"><MessageSquare className="h-4 w-4 shrink-0 text-teal-700" />{locale === 'ar' ? rows[0].supervisor_ar : rows[0].supervisor_en || rows[0].supervisor_ar}</h2>
    <div className="divide-y divide-slate-100">{rows.map(comment => <div key={comment.id} className="py-3"><p className="mb-1.5 text-[11px] font-bold text-slate-400">{comment.from_week === comment.to_week ? formatClinicalFeedback(t, 'week_number', { number: comment.from_week }) : formatClinicalFeedback(t, 'week_range', { from: comment.from_week, to: comment.to_week })}</p><p dir="auto" className="whitespace-pre-wrap break-words text-sm leading-7 text-slate-800">{comment.text}</p></div>)}</div>
  </article>)}</div>;
}

function Failure({ error }: { error: unknown }) {
  const { t } = useI18n();
  return <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm leading-6 text-red-700">{error instanceof ApiError ? error.message : t('clinicalFeedback.could_not_complete')}</p>;
}

function Publication({ rotation }: { rotation: FeedbackRotation }) {
  const { can } = useAuth(); const { t } = useI18n();
  const client = useQueryClient();
  const [enabled, setEnabled] = useState(rotation.is_enabled); const [start, setStart] = useState(rotation.from_week);
  const [from, setFrom] = useState(rotation.from_week); const [to, setTo] = useState(rotation.weeks);
  const [message, setMessage] = useState('');
  const refresh = async () => { await client.invalidateQueries({ queryKey: ['clinical-feedback-options'] }); await client.invalidateQueries({ queryKey: ['clinical-feedback-reports'] }); };
  const save = useMutation({ mutationFn: () => clinicalPortalFetch(`${base}/rotations/${rotation.id}`, { method: 'PUT', body: { is_enabled: enabled, from_week: start } }), onSuccess: async () => { setMessage(t('clinicalFeedback.settings_saved')); await refresh(); } });
  const publish = useMutation({ mutationFn: () => clinicalPortalFetch<{ published: number }>(`${base}/windows/${rotation.window_id}/marks`, { method: 'POST', body: { from_week: from, to_week: to } }), onSuccess: async () => { setMessage(formatClinicalFeedback(t, 'weeks_published', { from, to })); await refresh(); } });
  const weeks = Array.from({ length: rotation.weeks }, (_, n) => n + 1);
  return <div className="grid gap-3 lg:grid-cols-2">
    {can('clinical_feedback.manage') && <form className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5" onSubmit={e => { e.preventDefault(); save.mutate(); }}><h2 className="text-sm font-black">{t('clinicalFeedback.student_course_access')}</h2><label className="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" checked={enabled} onChange={e => setEnabled(e.target.checked)} className="h-4 w-4 accent-teal-800" />{t('clinicalFeedback.enable_this_course_and_period_in_the_student_portal')}</label><label className="block max-w-xs text-xs font-bold text-slate-500">{t('clinicalFeedback.starting_at_week')}<select className={`${field} mt-1.5`} value={start} onChange={e => setStart(Number(e.target.value))}>{weeks.map(n => <option key={n}>{n}</option>)}</select></label><p className="text-xs leading-6 text-slate-500">{t('clinicalFeedback.enabling_access_does_not_automatically_publish_marks_or_change_any_g')}</p><button className={button} disabled={save.isPending}>{t('clinicalFeedback.save_settings')}</button>{save.isError && <Failure error={save.error} />}</form>}
    {can('clinical_feedback.publish_marks') && <form className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5" onSubmit={e => { e.preventDefault(); publish.mutate(); }}><h2 className="text-sm font-black">{t('clinicalFeedback.publish_student_marks')}</h2><div className="grid max-w-md grid-cols-2 gap-3"><label className="text-xs font-bold text-slate-500">{t('clinicalFeedback.from_week')}<select className={`${field} mt-1.5`} value={from} onChange={e => { const n = Number(e.target.value); setFrom(n); setTo(v => Math.max(v, n)); }}>{weeks.filter(n => n >= rotation.from_week).map(n => <option key={n}>{n}</option>)}</select></label><label className="text-xs font-bold text-slate-500">{t('clinicalFeedback.to_week')}<select className={`${field} mt-1.5`} value={to} onChange={e => setTo(Number(e.target.value))}>{weeks.filter(n => n >= from).map(n => <option key={n}>{n}</option>)}</select></label></div><p className="text-xs leading-6 text-slate-500">{t('clinicalFeedback.publication_covers_students_in_this_course_and_period_each_mark_is_v')}</p><button className={button} disabled={!rotation.window_id || !rotation.is_enabled || publish.isPending}>{t('clinicalFeedback.publish_selected_marks')}</button>{publish.isError && <Failure error={publish.error} />}</form>}
    {message && <p role="status" className="col-span-full flex items-start gap-2 rounded-xl bg-teal-50 p-3 text-sm leading-6 text-teal-900"><Check className="mt-1 h-4 w-4 shrink-0" />{message}</p>}
  </div>;
}
