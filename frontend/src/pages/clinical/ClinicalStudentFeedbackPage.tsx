import { formatClinicalFeedback } from '@/i18n/clinicalFeedbackMessages';
import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, LockKeyhole, MessageSquare, Check, ChevronDown } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { clinicalPortalFetch, clinicalFeedbackEnvelope, clinicalPeriodKey, type FeedbackRotation } from '@/api/clinicalFeedback';
import { ApiError } from '@/api/client';

const base = '/clinical-student-feedback';
const field = 'min-h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-teal-600';
const button = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-teal-800 px-4 text-sm font-bold text-white disabled:opacity-40';
type Metric = 'experience' | 'supervision' | 'attendance' | 'respect';
type RatingSummary = { responses: number; experience: number | null; supervision: number | null; attendance: number | null; respect: number | null; rating_counts?: Partial<Record<Metric, number>> };
type WeekReport = RatingSummary & { id: string; from_week: number; to_week: number };
type Report = WeekReport & { supervisor_ar: string; supervisor_en: string; weeks?: WeekReport[] };
type Comment = { id: string; version: string; from_week: number; to_week: number; text: string; reviewed_text: string | null; follow_up: string; supervisor_ar?: string; supervisor_en?: string };

export function ClinicalStudentFeedbackPage() {
  const { can } = useAuth(); const { locale, t } = useI18n(); const ar = locale === 'ar';
  const [period, setPeriod] = useState(''); const [cohort, setCohort] = useState('');
  const [rotation, setRotation] = useState(''); const [tab, setTab] = useState(''); const [page, setPage] = useState(1);
  const [copied, setCopied] = useState(false);
  const allowed = ['view', 'comments', 'moderate', 'manage', 'publish_marks'].some(key => can(`clinical_feedback.${key}`));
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
  const tabs = [can('clinical_feedback.view') ? ['reports', t('clinicalFeedback.results')] : null, can('clinical_feedback.comments') || can('clinical_feedback.moderate') ? ['comments', t('clinicalFeedback.comments')] : null, can('clinical_feedback.manage') || can('clinical_feedback.publish_marks') ? ['settings', t('clinicalFeedback.access_and_publication')] : null].filter((t): t is string[] => t !== null);
  const active = tabs.find(t => t[0] === tab)?.[0] ?? tabs[0]?.[0];
  const reports = useQuery({ queryKey: ['clinical-feedback-reports', selected?.window_id], queryFn: () => clinicalPortalFetch<Report[]>(`${base}/reports?window_id=${selected?.window_id}`), enabled: Boolean(selected?.window_id) && active === 'reports' && can('clinical_feedback.view'), refetchInterval: 5_000 });
  const comments = useQuery({ queryKey: ['clinical-feedback-comments', selected?.window_id, page], queryFn: () => clinicalFeedbackEnvelope<Comment[]>(`${base}/comments?window_id=${selected?.window_id}&page=${page}`), enabled: Boolean(selected?.window_id) && active === 'comments', refetchInterval: 5_000 });
  if (!allowed) return <p className="p-6 text-sm text-slate-500">{t('clinicalFeedback.you_do_not_have_access_to_this_workspace')}</p>;
  const level = (value: string) => ({ fourth: t('clinicalFeedback.fourth_year'), fifth: t('clinicalFeedback.fifth_year'), sixth: t('clinicalFeedback.sixth_year') }[value] ?? value);
  const empty = <p className="rounded-xl bg-slate-50 px-4 py-8 text-center text-sm leading-7 text-slate-500">{t('clinicalFeedback.no_responses_yet')}</p>;
  return <main className="@container mx-auto max-w-6xl space-y-5 pb-10" aria-label={t('clinicalFeedback.student_clinical_feedback')}>
    <header className="flex flex-wrap items-start justify-between gap-3"><div><h1 className="text-xl font-black sm:text-2xl">{t('clinicalFeedback.student_clinical_feedback')}</h1><p className="mt-2 text-sm leading-6 text-slate-500">{t('clinicalFeedback.review_the_training_experience_while_protecting_student_identity')}</p></div><button type="button" className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-teal-900" onClick={async () => { try { await navigator.clipboard.writeText(`${window.location.origin}/portal/clinical-assessments`); setCopied(true); } catch { setCopied(false); } }}><Link className="h-4 w-4" />{copied ? t('clinicalFeedback.student_link_copied') : t('clinicalFeedback.copy_student_link')}</button></header>
    <p className="flex items-start gap-2 rounded-xl border border-teal-100 bg-teal-50 p-3 text-xs leading-6 text-teal-900"><LockKeyhole className="mt-1 h-4 w-4 shrink-0" />{t('clinicalFeedback.responses_are_visible_immediately')}</p>
    {options.isPending ? <p role="status">{t('clinicalFeedback.loading')}</p> : options.isError ? <Failure error={options.error} /> : <>
      {selected && <div className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 @3xl:grid-cols-[2fr_1fr_2fr]">
        <label className="block min-w-0 text-xs font-bold text-slate-500">{t('clinicalFeedback.clinical_period')}<select className={`${field} mt-2`} value={activePeriod} onChange={e => { setPeriod(e.target.value); setCohort(''); setRotation(''); setPage(1); }}>{periods.map(([key, r]) => <option key={key} value={key}>{ar ? r.period_ar : r.period_en} · {r.year}</option>)}</select></label>
        <label className="block min-w-0 text-xs font-bold text-slate-500">{t('clinicalFeedback.cohort')}<select className={`${field} mt-2`} value={activeCohort} onChange={e => { setCohort(e.target.value); setRotation(''); setPage(1); }}>{cohorts.map(value => <option key={value} value={value}>{level(value)}</option>)}</select></label>
        <label className="block min-w-0 text-xs font-bold text-slate-500">{t('clinicalFeedback.course')}<select className={`${field} mt-2`} value={selected.id} onChange={e => { setRotation(e.target.value); setPage(1); }}>{courses.map(r => <option key={r.id} value={r.id}>{ar ? r.course_ar : r.course_en}</option>)}</select></label>
      </div>}
      <div role="tablist" aria-label={t('clinicalFeedback.feedback_sections')} className="flex gap-2 overflow-x-auto pb-1">{tabs.map(([key, label]) => <button key={key} type="button" role="tab" aria-selected={active === key} onClick={() => setTab(key)} className={`min-h-11 shrink-0 rounded-xl px-4 text-sm font-bold ${active === key ? 'bg-teal-800 text-white' : 'border border-slate-200 bg-white text-slate-600'}`}>{label}</button>)}</div>
      <section role="tabpanel" aria-label={tabs.find(t => t[0] === active)?.[1]}>
        {!selected ? empty : active === 'settings' ? <Publication key={`${selected.id}-${selected.window_id}-${selected.from_week}-${selected.is_enabled}`} rotation={selected} /> : active === 'reports' ? reports.isLoading ? <p role="status">{t('clinicalFeedback.loading')}</p> : reports.isError ? <Failure error={reports.error} /> : !reports.data?.length || !selected.window_id ? empty : <div className="space-y-3">{reports.data.map(report => <SupervisorFeedbackReport key={report.id} report={report} />)}<p className="px-1 text-xs leading-6 text-slate-500">{t('clinicalFeedback.available_ratings_only')}</p></div> : comments.isLoading ? <p role="status">{t('clinicalFeedback.loading')}</p> : comments.isError ? <Failure error={comments.error} /> : !comments.data?.data.length || !selected.window_id ? empty : <div className="space-y-3">{comments.data.data.map(c => <FeedbackComment key={c.id} comment={c} />)}<div className="flex items-center justify-between gap-3"><button type="button" className="min-h-11 px-3 text-sm font-bold text-teal-800 disabled:opacity-30" disabled={page <= 1} onClick={() => setPage(p => p - 1)}>{t('clinicalFeedback.previous')}</button><span className="text-xs text-slate-500">{page}</span><button type="button" className="min-h-11 px-3 text-sm font-bold text-teal-800 disabled:opacity-30" disabled={page >= Number(comments.data.meta.last_page)} onClick={() => setPage(p => p + 1)}>{t('clinicalFeedback.next')}</button></div></div>}
      </section>
    </>}
  </main>;
}

function Ratings({ summary, compact = false }: { summary: RatingSummary; compact?: boolean }) {
  const { t } = useI18n();
  const metrics: [Metric, string][] = [['experience', 'training_value'], ['supervision', 'supervision'], ['attendance', 'supervisor_attendance'], ['respect', 'respect_and_questions']];
  return <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4">{metrics.map(([key, label]) => <div key={key} className={compact ? 'min-w-0 py-1' : 'min-w-0 rounded-xl bg-slate-50 p-3'}><dt className="text-xs leading-5 text-slate-500">{t('clinicalFeedback.' + label)}</dt><dd className="mt-1 text-base font-black text-teal-900"><bdi dir="ltr">{summary[key] != null ? summary[key] + ' / 5' : '—'}</bdi></dd>{summary.rating_counts && <dd className="mt-0.5 text-[10px] text-slate-500">{formatClinicalFeedback(t, 'ratings_count', { count: summary.rating_counts[key] ?? 0 })}</dd>}</div>)}</dl>;
}

function SupervisorFeedbackReport({ report }: { report: Report }) {
  const { locale, t } = useI18n();
  const range = (from: number, to: number) => from === to ? formatClinicalFeedback(t, 'week_number', { number: from }) : formatClinicalFeedback(t, 'week_range', { from, to });
  return <article className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
    <header className="mb-4 flex flex-wrap items-start justify-between gap-2"><h2 className="text-sm font-black leading-6 sm:text-base">{locale === 'ar' ? report.supervisor_ar : report.supervisor_en || report.supervisor_ar}</h2><p className="text-xs leading-6 text-slate-500">{formatClinicalFeedback(t, 'response_count', { count: report.responses })}</p></header>
    <Ratings summary={report} />
    {Boolean(report.weeks?.length) && <details className="group mt-3 border-t border-slate-100 pt-1"><summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 text-xs font-bold text-teal-800 [&::-webkit-details-marker]:hidden"><span>{t('clinicalFeedback.week_details')} <span className="ms-1 text-slate-400">({report.weeks!.length})</span></span><ChevronDown className="h-4 w-4 shrink-0 transition-transform group-open:rotate-180" /></summary><div className="space-y-3 pb-1">{report.weeks!.map(week => <section key={week.id} aria-label={range(week.from_week, week.to_week)} className="rounded-xl border border-slate-100 px-3 py-2"><div className="mb-2 flex flex-wrap justify-between gap-2 text-xs"><h3 className="font-bold text-slate-700">{range(week.from_week, week.to_week)}</h3><p className="text-slate-500">{formatClinicalFeedback(t, 'response_count', { count: week.responses })}</p></div><Ratings summary={week} compact /></section>)}</div></details>}
  </article>;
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
  return <div className="space-y-4">
    {can('clinical_feedback.manage') && <form className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5" onSubmit={e => { e.preventDefault(); save.mutate(); }}><h2 className="text-sm font-black">{t('clinicalFeedback.student_course_access')}</h2><label className="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" checked={enabled} onChange={e => setEnabled(e.target.checked)} className="h-4 w-4 accent-teal-800" />{t('clinicalFeedback.enable_this_course_and_period_in_the_student_portal')}</label><label className="block max-w-xs text-xs font-bold text-slate-500">{t('clinicalFeedback.starting_at_week')}<select className={`${field} mt-1.5`} value={start} onChange={e => setStart(Number(e.target.value))}>{weeks.map(n => <option key={n}>{n}</option>)}</select></label><p className="text-xs leading-6 text-slate-500">{t('clinicalFeedback.enabling_access_does_not_automatically_publish_marks_or_change_any_g')}</p><button className={button} disabled={save.isPending}>{t('clinicalFeedback.save_settings')}</button>{save.isError && <Failure error={save.error} />}</form>}
    {can('clinical_feedback.publish_marks') && <form className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5" onSubmit={e => { e.preventDefault(); publish.mutate(); }}><h2 className="text-sm font-black">{t('clinicalFeedback.publish_student_marks')}</h2><div className="grid max-w-md grid-cols-2 gap-3"><label className="text-xs font-bold text-slate-500">{t('clinicalFeedback.from_week')}<select className={`${field} mt-1.5`} value={from} onChange={e => { const n = Number(e.target.value); setFrom(n); setTo(v => Math.max(v, n)); }}>{weeks.filter(n => n >= rotation.from_week).map(n => <option key={n}>{n}</option>)}</select></label><label className="text-xs font-bold text-slate-500">{t('clinicalFeedback.to_week')}<select className={`${field} mt-1.5`} value={to} onChange={e => setTo(Number(e.target.value))}>{weeks.filter(n => n >= from).map(n => <option key={n}>{n}</option>)}</select></label></div><p className="text-xs leading-6 text-slate-500">{t('clinicalFeedback.publication_covers_students_in_this_course_and_period_each_mark_is_v')}</p><button className={button} disabled={!rotation.window_id || !rotation.is_enabled || publish.isPending}>{t('clinicalFeedback.publish_selected_marks')}</button>{publish.isError && <Failure error={publish.error} />}</form>}
    {message && <p role="status" className="flex items-start gap-2 rounded-xl bg-teal-50 p-3 text-sm leading-6 text-teal-900"><Check className="mt-1 h-4 w-4 shrink-0" />{message}</p>}
  </div>;
}

function FeedbackComment({ comment }: { comment: Comment }) {
  const { can } = useAuth(); const { locale, t } = useI18n(); const ar = locale === 'ar';
  const client = useQueryClient(); const [version, setVersion] = useState(comment.version); const [text, setText] = useState(comment.reviewed_text ?? comment.text); const [status, setStatus] = useState(comment.follow_up);
  const save = useMutation({ mutationFn: () => clinicalPortalFetch<{ version: string }>(`${base}/comments/${comment.id}`, { method: 'PUT', body: { version, text: text.trim() || null, follow_up: status } }), onSuccess: async result => { setVersion(result.version); await client.invalidateQueries({ queryKey: ['clinical-feedback-comments'] }); } });
  return <article className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5"><p className="flex items-center gap-2 text-xs font-bold text-teal-800"><MessageSquare className="h-4 w-4" />{formatClinicalFeedback(t, 'week_number', { number: `${comment.from_week}${comment.to_week !== comment.from_week ? `–${comment.to_week}` : ''}` })} · {ar ? comment.supervisor_ar : comment.supervisor_en || comment.supervisor_ar}</p><p className="mt-3 whitespace-pre-wrap break-words text-sm leading-7 text-slate-700">{comment.text}</p>{can('clinical_feedback.moderate') && <form className="mt-4 space-y-3 border-t border-slate-100 pt-4" onSubmit={e => { e.preventDefault(); save.mutate(); }}><label className="block text-xs font-bold text-slate-500">{t('clinicalFeedback.redacted_reviewer_copy_remove_names_and_identifying_details')}<textarea className={`${field} mt-2 py-3`} rows={3} maxLength={2000} value={text} onChange={e => setText(e.target.value)} /></label><div className="flex flex-wrap gap-3"><select aria-label={t('clinicalFeedback.follow_up_status')} className={`${field} max-w-xs`} value={status} onChange={e => setStatus(e.target.value)}><option value="new">{t('clinicalFeedback.new')}</option><option value="reviewed">{t('clinicalFeedback.reviewed')}</option><option value="resolved">{t('clinicalFeedback.followed_up')}</option></select><button className={button} disabled={save.isPending}>{t('clinicalFeedback.save_redacted_copy')}</button></div><p className="text-[11px] text-slate-500">{t('clinicalFeedback.an_empty_copy_hides_the_comment_from_readers_the_original_stays_conf')}</p>{save.isError && <Failure error={save.error} />}{save.isSuccess && <p role="status" className="text-xs text-teal-800">{t('clinicalFeedback.saved')}</p>}</form>}</article>;
}
