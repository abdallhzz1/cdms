import { useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowRight, Check, CircleAlert, Save } from 'lucide-react';
import { apiFetch, ApiError } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { SupervisorStudentPhoto } from '@/components/clinical/SupervisorStudentPhoto';
import { Button } from '@/components/ui/Button';
import { ErrorState } from '@/components/ui/ErrorState';
import { LoadingState } from '@/components/ui/LoadingState';
import { Modal } from '@/components/ui/Modal';
import { PageHeader } from '@/components/ui/PageHeader';
import { assessmentForGroup, miniOsceForGroup, formatDate, groupName, groupSupervisorAssignments, studentName, supervisorErrorMessage, templateForStudent, today, workspaceQueryKey, type Assessment, type AssessmentTemplate, type Student, type SupervisorGroup, type Workspace } from './supervisorWorkspace';

const labels: Record<string, { ar: string; en: string }> = {
  draft: { ar: 'غير مرسل', en: 'Not submitted' }, submitted: { ar: 'مرسل لمساعد البحث والتدريس', en: 'Sent to the research and teaching assistant' },
  approved: { ar: 'معتمد', en: 'Approved' }, returned: { ar: 'معاد للتعديل', en: 'Returned' },
};
const entryMaxFor = (group: SupervisorGroup, template: AssessmentTemplate) => group.clinicalEntryMaxScore ?? Number(template.total_score);
const periodKeyFor = (group: SupervisorGroup) => `${group.academicYear}:${group.clinicalPeriodAr}`;
const miniStudentsFor = (group: SupervisorGroup) => group.students.filter(student => group.miniOsceMode === 'legacy' || group.miniAssignmentIds?.[student.id]);
const validMiniScore = (value: string, max: number) => value.trim() !== '' && Number.isFinite(Number(value)) && Number(value) >= 0 && Number(value) <= max && Math.abs(Number(value) * 100 - Math.round(Number(value) * 100)) < 1e-7;
type AssessmentSlot = { key: string; number: number; startDate: string; endDate: string; groups: SupervisorGroup[] };
const preferCurrent = <T extends { startDate: string; endDate: string }>(items: T[], date: string): T | undefined =>
  items.filter(item => item.startDate <= date && date <= item.endDate).sort((a, b) => b.startDate.localeCompare(a.startDate))[0]
  ?? items.filter(item => item.startDate > date).sort((a, b) => a.startDate.localeCompare(b.startDate))[0]
  ?? [...items].sort((a, b) => b.endDate.localeCompare(a.endDate))[0];

function CriteriaGuideButton({ template, entryMax, ar }: { template: AssessmentTemplate; entryMax: number; ar: boolean }) {
  const [open, setOpen] = useState(false); const tr = (a: string, e: string) => ar ? a : e;
  return <><button type="button" onClick={() => setOpen(true)} className="inline-grid h-9 w-9 shrink-0 place-items-center rounded-full border border-teal-200 bg-teal-50 text-teal-700 hover:bg-teal-100" aria-label={tr('عرض تقسيمة العلامة', 'View score breakdown')} title={tr('عرض تقسيمة العلامة', 'View score breakdown')}><CircleAlert className="h-4 w-4" /></button>
    <Modal isOpen={open} onClose={() => setOpen(false)} title={tr('تقسيمة علامة التقييم', 'Assessment score breakdown')} maxWidth="md">
      <p className="mb-3 text-xs leading-5 text-slate-500">{tr(`استخدم هذه التقسيمة كدليل عند وضع العلامة النهائية من ${entryMax}. لا تُدخل درجة كل بند بشكل منفصل.`, `Use this breakdown as guidance when entering the final score out of ${entryMax}. Criteria are not scored separately.`)}</p>
      <div className="divide-y divide-slate-100 rounded-2xl border border-slate-200">{template.criteria.map((criterion, index) => <div key={criterion.id} className="flex items-center justify-between gap-3 px-4 py-3 text-xs"><span className="font-bold text-slate-700">{index + 1}. {ar ? criterion.name_ar : criterion.name_en || criterion.name_ar}</span><span className="shrink-0 rounded-lg bg-teal-50 px-2 py-1 font-black text-teal-800">{Math.round(Number(criterion.max_score) * entryMax / Number(template.total_score) * 100) / 100} / {entryMax}</span></div>)}</div>
      <p className="mt-3 text-[11px] font-bold text-slate-500">{tr(`النطاق: ${template.course_id ? 'المساق المحدد' : 'كل المساقات'} · ${template.batch_year ? `دفعة ${template.batch_year}` : 'كل الدفعات'}`, `Scope: ${template.course_id ? 'selected course' : 'all courses'} · ${template.batch_year ? `cohort ${template.batch_year}` : 'all cohorts'}`)}</p>
    </Modal></>;
}

function AssessmentStudentRow({ student, group, template, existing, score, disabled, ar, onScoreChange }: {
  student: Student; group: SupervisorGroup; template: AssessmentTemplate; existing?: Assessment;
  score: string; disabled: boolean; ar: boolean; onScoreChange: (value: string) => void;
}) {
  const tr = (a: string, e: string) => ar ? a : e;
  const locked = ['submitted', 'approved'].includes(existing?.status ?? '');
  const status = labels[existing?.status ?? 'draft'] ?? labels.draft;
  const entryMax = entryMaxFor(group, template);
  const displayedMax = existing?.max_score != null ? Number(existing.max_score) : entryMax;
  const invalidScore = !locked && score !== '' && (!Number.isFinite(Number(score)) || Number(score) < 0 || Number(score) > displayedMax);

  return <div className="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2.5 gap-y-2 px-3 py-2.5 lg:grid-cols-[minmax(0,1fr)_150px] lg:gap-3 lg:px-4 lg:py-3">
    <div className="flex min-w-0 items-start gap-2.5"><SupervisorStudentPhoto student={student} ar={ar}/><div className="min-w-0 flex-1"><p className="whitespace-normal break-words text-sm font-black leading-5 text-slate-900 lg:text-xs">{studentName(student, ar)}</p><div className="mt-1 flex flex-wrap items-center gap-2"><span dir="ltr" className="text-[10px] font-semibold text-slate-500">{student.university_number}</span><span className={`rounded-lg px-2 py-0.5 text-[10px] font-bold ${existing?.status === 'returned' ? 'bg-amber-50 text-amber-700' : locked ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{ar ? status.ar : status.en}</span></div>{existing?.return_reason && <p className="mt-1 text-[10px] font-bold text-amber-700">{tr('سبب الإعادة:', 'Return reason:')} {existing.return_reason}</p>}</div></div>
    <div className="flex items-center gap-1.5 rounded-xl bg-slate-50 px-2 py-1.5 lg:justify-center lg:bg-transparent lg:p-0"><span className="sr-only lg:not-sr-only lg:text-[11px] lg:font-black lg:text-slate-600">{tr('العلامة', 'Score')}</span><div className="flex items-center gap-1.5"><CriteriaGuideButton template={template} entryMax={displayedMax} ar={ar}/><div dir="ltr" className="inline-flex items-center gap-1"><input aria-label={tr(`العلامة من ${displayedMax}`, `Score out of ${displayedMax}`)} disabled={disabled} type="number" min="0" max={displayedMax} step="0.01" value={score} onChange={event => onScoreChange(event.target.value)} className={`h-9 w-[4.25rem] rounded-lg border bg-white px-1 text-center text-sm font-black outline-none focus:border-teal-400 disabled:bg-slate-100 ${invalidScore ? 'border-rose-400' : 'border-slate-200'}`}/><span className="text-[11px] font-black text-slate-500">/ {displayedMax}</span></div></div></div>
  </div>;
}

function MiniOsceGroup({ group, drafts, savedFor, pending, onChange, onSubmit }: {
  group: SupervisorGroup; drafts: Record<string, string>; savedFor: (studentId: number) => { score: number | string } | undefined;
  pending: boolean; onChange: (key: string, value: string) => void; onSubmit: () => void;
}) {
  const { t, locale } = useI18n(); const ar = locale === 'ar';
  const label = (key: string) => t(`supervisorMiniGroup.${key}`);
  const students = miniStudentsFor(group);
  const valid = students.length > 0 && students.every(student => validMiniScore(drafts[`${group.key}:${student.id}`] ?? '', group.miniOsceMaxScore));
  const changed = students.some(student => { const saved = savedFor(student.id); return !saved || Number(saved.score) !== Number(drafts[`${group.key}:${student.id}`]); });
  return <section aria-label={label('title')} className="border-t border-teal-100 bg-teal-50/40 p-3 sm:p-4">
    <h3 className="text-xs font-black text-teal-900">{label('title')} — {label('outOf')} {group.miniOsceMaxScore}</h3>
    <div className="mt-3 grid gap-2 sm:grid-cols-2">{students.map(student => {
      const key = `${group.key}:${student.id}`;
      return <label key={student.id} className="flex min-w-0 flex-wrap items-center gap-2 rounded-xl bg-white p-3">
        <span className="min-w-0 flex-1 break-words text-xs font-bold">{studentName(student, ar)}</span>
        <span className="flex shrink-0 items-center gap-2"><input aria-label={`${label('title')} ${studentName(student, ar)}`} type="number" min="0" max={group.miniOsceMaxScore} step="0.01" value={drafts[key] ?? ''} disabled={pending} onChange={event => onChange(key, event.target.value)} style={{ fontSize: 16 }} className="h-11 w-20 rounded-lg border border-slate-200 px-2 text-center disabled:opacity-50"/><bdi dir="ltr" className="text-xs">/ {group.miniOsceMaxScore}</bdi></span>
      </label>;
    })}</div>
    <footer className="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-teal-100 pt-3">
      <p className="text-xs leading-6 text-slate-600">{!valid ? `${label('incomplete')} 0–${group.miniOsceMaxScore}.` : changed ? label('ready') : label('submitted')}</p>
      <Button size="sm" disabled={!valid || !changed} isLoading={pending} onClick={onSubmit} className="min-h-11 w-full justify-center sm:w-auto"><Save className="h-4 w-4" />{valid && !changed ? label('submitted') : label('submit')}</Button>
    </footer>
  </section>;
}

export function SupervisorAssessmentsPage() {
  const { user, can } = useAuth(); const { locale, t } = useI18n(); const ar = locale === 'ar'; const tr = (a: string, e: string) => ar ? a : e; const queryClient = useQueryClient(); const [params] = useSearchParams();
  const isSupervisor = (user?.roles ?? []).some(role => String(role).toUpperCase() === 'CLINICAL_SUPERVISOR');
  const workspace = useQuery({ queryKey: workspaceQueryKey, queryFn: () => apiFetch<Workspace>('/operational/my-supervisor-workspace'), enabled: isSupervisor && can('supervisor.workspace.view') && can('assessment.create') });
  const groups = useMemo(() => groupSupervisorAssignments(workspace.data?.assignments ?? [], true), [workspace.data?.assignments]);
  const periods = useMemo(() => { const map = new Map<string, { key: string; ar: string; en: string; startDate: string; endDate: string }>(); groups.forEach(group => { const key = periodKeyFor(group); const period = map.get(key); if (!period) map.set(key, { key, ar: group.clinicalPeriodAr, en: group.clinicalPeriodEn, startDate: group.startDate, endDate: group.endDate }); else { if (group.startDate < period.startDate) period.startDate = group.startDate; if (group.endDate > period.endDate) period.endDate = group.endDate; } }); return [...map.values()].sort((a, b) => a.startDate.localeCompare(b.startDate)); }, [groups]);
  const [periodChoice, setPeriodChoice] = useState(''); const [slotChoice, setSlotChoice] = useState(''); const [groupChoice, setGroupChoice] = useState(''); const [scores, setScores] = useState<Record<string, string>>({}); const [miniDrafts, setMiniDrafts] = useState<Record<string, string>>({}); const [notice, setNotice] = useState('');
  const requestedGroup = groups.find(group => group.key === params.get('group'));
  const selectedPeriod = periods.find(period => period.key === periodChoice) ?? periods.find(period => period.key === (requestedGroup && periodKeyFor(requestedGroup))) ?? preferCurrent(periods, today());
  const periodGroups = useMemo(() => groups.filter(group => periodKeyFor(group) === selectedPeriod?.key), [groups, selectedPeriod?.key]);
  const slots = useMemo(() => {
    const map = new Map<string, AssessmentSlot>();
    periodGroups.forEach(group => {
      if (group.assessmentFrequency === 'period') {
        const key = 'period';
        const slot = map.get(key);
        if (slot) { slot.groups.push(group); if (group.startDate < slot.startDate) slot.startDate = group.startDate; if (group.endDate > slot.endDate) slot.endDate = group.endDate; }
        else map.set(key, { key, number: 0, startDate: group.startDate, endDate: group.endDate, groups: [group] });
      } else group.evaluationWeeks.forEach(item => {
        const key = `week:${item.number}:${item.start_date}:${item.end_date}`;
        const slot = map.get(key);
        if (slot) slot.groups.push(group);
        else map.set(key, { key, number: item.number, startDate: item.start_date, endDate: item.end_date, groups: [group] });
      });
    });
    return [...map.values()].sort((a, b) => a.startDate.localeCompare(b.startDate) || a.number - b.number);
  }, [periodGroups]);
  const requestedWeek = Number(params.get('week'));
  const linkedSlots = requestedGroup && !periodChoice ? slots.filter(slot => slot.groups.some(group => group.key === requestedGroup.key)) : slots;
  const linkedSlot = params.has('week') ? preferCurrent(linkedSlots.filter(slot => slot.number === requestedWeek), today()) : requestedGroup ? preferCurrent(linkedSlots, today()) : undefined;
  const selectedSlot = slots.find(slot => slot.key === slotChoice) ?? (!periodChoice ? linkedSlot : undefined) ?? preferCurrent(slots, today());
  const selectedGroup = selectedSlot?.groups.find(group => group.key === groupChoice) ?? selectedSlot?.groups[0];
  const week = selectedSlot?.number ?? 0;
  const visibleGroups = useMemo(() => selectedGroup ? [selectedGroup] : [], [selectedGroup]);
  const selectedWeek = selectedSlot && { start_date: selectedSlot.startDate, end_date: selectedSlot.endDate };
  const futureWeek = !!selectedSlot && selectedSlot.number > 0 && selectedSlot.startDate > today();
  const existingFor = (group: SupervisorGroup, studentId: number): Assessment | undefined => assessmentForGroup(workspace.data?.assessments ?? [], group, studentId, week);
  const savedMiniFor = (group: SupervisorGroup, studentId: number) => miniOsceForGroup(workspace.data?.mini_osce_scores ?? [], group, studentId);

  useEffect(() => { if (!workspace.data) return; setScores(current => { const next = { ...current }; visibleGroups.forEach(group => group.students.forEach(student => { const key = `${group.key}:${week}:${student.id}`; if (next[key] === undefined) { const score = existingFor(group, student.id)?.score; next[key] = score === null || score === undefined ? '' : String(score); } })); return next; }); setMiniDrafts(current => { const next = { ...current }; visibleGroups.forEach(group => group.students.forEach(student => { const key = `${group.key}:${student.id}`; const saved = savedMiniFor(group, student.id); if (next[key] === undefined) next[key] = saved ? String(saved.score) : ''; })); return next; }); }, [workspace.data, visibleGroups, week]);
  const pendingStudents = (group: SupervisorGroup) => group.students.filter(student => !['submitted', 'approved'].includes(existingFor(group, student.id)?.status ?? ''));
  const studentTemplate = (group: SupervisorGroup, student: Student) => templateForStudent(workspace.data?.assessment_templates ?? [], group, student);
  const enteredStudents = (group: SupervisorGroup) => pendingStudents(group).filter(student => (scores[`${group.key}:${week}:${student.id}`] ?? '').trim() !== '');
  const payloadFor = (group: SupervisorGroup) => { const entered = enteredStudents(group); const template = entered.length ? studentTemplate(group, entered[0]) : null; if (!template || entered.some(student => !validScoreFor(group, student))) throw new ApiError(tr('أدخل علامة صحيحة لطالب واحد على الأقل قبل الإرسال.', 'Enter at least one valid score before submitting.'), 422); return { assignment_id: group.assignmentId, ...(week > 0 ? { evaluation_week: week } : {}), template_id: template.id, assessments: entered.map(student => ({ student_id: student.id, template_id: studentTemplate(group, student)!.id, score: Number(scores[`${group.key}:${week}:${student.id}`]) })) }; };
  const validScoreFor = (group: SupervisorGroup, student: Student) => { const template = studentTemplate(group, student); if (!template) return false; const raw = scores[`${group.key}:${week}:${student.id}`]; const value = Number(raw); const oldMax = existingFor(group, student.id)?.max_score; return raw !== undefined && raw.trim() !== '' && Number.isFinite(value) && value >= 0 && value <= (oldMax == null ? entryMaxFor(group, template) : Number(oldMax)); };
  const groupComplete = (group: SupervisorGroup) => { if (futureWeek || (week === 0 && group.startDate > today())) return false; const entered = enteredStudents(group); return entered.length > 0 && entered.every(student => validScoreFor(group, student)); };
  const save = useMutation({
    onMutate: () => setNotice(''),
    mutationFn: async (group: SupervisorGroup) => {
      const payload = payloadFor(group);
      const savedWeek = week;
      const receipt = await apiFetch<{batch_uuid:string;assessments:Assessment[]}>('/operational/my-supervisor-assessment-batches', { method: 'POST', body: payload });
      const verified = receipt.batch_uuid ? await apiFetch<{batch_uuid:string;assessments:Assessment[]}>(`/operational/my-supervisor-assessment-batches/${receipt.batch_uuid}`) : null;
      const submitted = verified?.assessments ?? [];
      const expected = payload.assessments;
      const confirmed = receipt.assessments?.length === expected.length && submitted.length === expected.length
        && expected.every(row => {
          const saved = submitted.find(item => item.student_id === row.student_id);
          return saved && receipt.assessments.some(item => item.id === saved.id)
            && group.studentAllAssignmentIds[row.student_id]?.includes(Number(saved.student_clinical_assignment_id))
            && ['submitted', 'approved'].includes(saved.status)
            && Math.abs(Number(saved.score) - row.score) < 0.001;
        });
      if (!confirmed) throw new ApiError(tr(
        'تعذر تأكيد ظهور كل العلامات بعد الإرسال. قد تكون حُفظت بالفعل؛ حدّث الصفحة وتحقق منها قبل محاولة الإرسال مجددًا.',
        'Could not verify all submitted marks. They may already be saved; refresh and check before retrying.',
      ), 409);
      return { count: submitted.length, batchUuid: receipt.batch_uuid, savedWeek };
    },
    onSuccess: async (result, group) => {
      await queryClient.invalidateQueries({ queryKey: workspaceQueryKey });
      setNotice(result.savedWeek === 0
        ? tr(`تأكد حفظ ${result.count} تقييم لفترة ${group.group}. رقم العملية: ${result.batchUuid}`, `Verified ${result.count} period assessments for ${group.group}. Receipt: ${result.batchUuid}`)
        : tr(`تأكد حفظ ${result.count} تقييم للأسبوع ${result.savedWeek}. رقم العملية: ${result.batchUuid}`, `Verified ${result.count} assessments for week ${result.savedWeek}. Receipt: ${result.batchUuid}`));
    },
    onError: async () => { await queryClient.invalidateQueries({ queryKey: workspaceQueryKey }); },
  });
  const miniSave = useMutation({
    onMutate: () => setNotice(''),
    mutationFn: async (group: SupervisorGroup) => {
      const students = miniStudentsFor(group);
      if (!students.length || students.some(student => !validMiniScore(miniDrafts[`${group.key}:${student.id}`] ?? '', group.miniOsceMaxScore))) throw new ApiError(t('supervisorMiniGroup.incomplete'), 422);
      const scores = students.map(student => ({ assignment_id: group.miniAssignmentIds?.[student.id] ?? group.studentAssignmentIds[student.id], student_id: student.id, score: Number(miniDrafts[`${group.key}:${student.id}`]) }));
      const receipt = await apiFetch<{ scores: Array<{ student_id: number; assignment_id: number; score: number; max_score: number }> }>('/operational/my-supervisor-mini-osce-batches', { method: 'POST', body: { assignment_id: group.assignmentId, scores } });
      const fresh = await apiFetch<Workspace>('/operational/my-supervisor-workspace');
      queryClient.setQueryData(workspaceQueryKey, fresh);
      const confirmed = receipt.scores?.length === scores.length && scores.every(row => {
        const saved = miniOsceForGroup(fresh.mini_osce_scores ?? [], group, row.student_id);
        const acknowledged = receipt.scores.find(item => item.student_id === row.student_id && item.assignment_id === row.assignment_id);
        return saved && acknowledged && Math.abs(Number(saved.score) - row.score) < 0.001
          && Math.abs(Number(acknowledged.score) - row.score) < 0.001 && Number(saved.max_score) === Number(acknowledged.max_score);
      });
      if (!confirmed) throw new ApiError(t('supervisorMiniGroup.verificationFailed'), 409);
    },
    onSuccess: () => setNotice(t('supervisorMiniGroup.verified')),
    onError: async () => { await queryClient.invalidateQueries({ queryKey: workspaceQueryKey }); },
  });
  if (!isSupervisor) return <ErrorState title={tr('تقييمات المشرف', 'Supervisor assessments')} message={tr('هذه الشاشة مخصصة للمشرف السريري.', 'This page is for clinical supervisors.')} />;
  if (!can('supervisor.workspace.view') || !can('assessment.create')) return <ErrorState title={tr('صلاحية التقييم غير مفعلة', 'Assessment permission is disabled')} />;
  if (workspace.isLoading) return <LoadingState />; if (workspace.isError || !workspace.data) return <ErrorState onRetry={() => workspace.refetch()} />;
  return <div className="mx-auto w-full min-w-0 max-w-7xl space-y-3 pb-32 sm:space-y-5 lg:pb-16">
    <Link to="/supervisor/portal" className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold"><ArrowRight className="h-4 w-4" />{tr('الرجوع للوحة المشرف', 'Back to dashboard')}</Link>
    <PageHeader className="!mb-0" title={tr('التقييم السريري', 'Clinical assessment')} description={tr('المساق يحدد إن كان التقييم أسبوعياً أو مرة لكل فترة تدريب.', 'The course determines whether assessment is weekly or once per training period.')} />
    {!groups.length ? <ErrorState title={tr('لا توجد مجموعات تكليف', 'No assigned groups')} /> : <>
      <section className="min-w-0 space-y-2 rounded-2xl border border-slate-200 bg-white p-2.5 shadow-sm sm:space-y-3 sm:p-3">
        <div className="grid grid-cols-2 gap-2 sm:gap-3">
          <div><label htmlFor="assessment-period" className="mb-1 block text-[10px] font-black text-slate-500 sm:text-[11px]">{tr('الفترة السريرية', 'Clinical period')}</label><select id="assessment-period" value={selectedPeriod?.key ?? ''} onChange={event => { setPeriodChoice(event.target.value); setSlotChoice(''); setNotice(''); }} className="h-10 w-full min-w-0 rounded-lg border border-slate-200 bg-white px-2 text-[11px] font-bold outline-none focus:border-teal-500 sm:px-3 sm:text-xs">{periods.map(period => <option key={period.key} value={period.key}>{ar ? period.ar : period.en}</option>)}</select></div>
          <div><label htmlFor="assessment-week" className="mb-1 block text-[10px] font-black text-slate-500 sm:text-[11px]">{tr('الأسبوع', 'Week')}</label><select id="assessment-week" value={selectedSlot?.key ?? ''} onChange={event => { setSlotChoice(event.target.value); setNotice(''); }} className="h-10 w-full min-w-0 rounded-lg border border-slate-200 bg-white px-2 text-[11px] font-bold outline-none focus:border-teal-500 sm:px-3 sm:text-xs">{slots.map(slot => { const title = slot.number === 0 ? tr('تقييم الفترة', 'Period assessment') : `${tr(`الأسبوع ${slot.number}`, `Week ${slot.number}`)} (${formatDate(slot.startDate, ar).slice(0, 5)})`; return <option key={slot.key} value={slot.key}>{title}</option>; })}</select></div>
        </div>
        {selectedSlot && selectedSlot.groups.length > 1 && <div><label htmlFor="assessment-group" className="mb-1 block text-[10px] font-black text-slate-500 sm:text-[11px]">{tr('المجموعة', 'Group')}</label><select id="assessment-group" value={selectedGroup?.key ?? ''} onChange={event => { setGroupChoice(event.target.value); setNotice(''); }} className="h-10 w-full min-w-0 rounded-lg border border-slate-200 bg-white px-2 text-[11px] font-bold outline-none focus:border-teal-500 sm:px-3 sm:text-xs">{selectedSlot.groups.map(group => <option key={group.key} value={group.key}>{groupName(group, ar)} · {ar ? group.siteAr : group.siteEn}</option>)}</select></div>}
        {selectedSlot && <p dir="ltr" className="text-[11px] font-bold text-slate-600">{formatDate(selectedSlot.startDate, ar)} — {formatDate(selectedSlot.endDate, ar)}</p>}
      </section>
      {!slots.length && <ErrorState title={tr('لا توجد أسابيع تقييم لهذه الفترة', 'No assessment weeks for this period')} />}
      {futureWeek && <p className="rounded-2xl border border-amber-200 bg-amber-50 p-3 text-sm font-bold text-amber-800">{tr('هذا الأسبوع لم يبدأ بعد. سيُفعّل إدخال العلامات عند بدايته.', 'This week has not started yet. Score entry becomes available when it starts.')}</p>}{notice && <p role="status" className="break-all rounded-2xl border border-emerald-200 bg-emerald-50 p-3 text-sm font-bold text-emerald-800">{notice}</p>}
      {save.isError && <p role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-3 text-sm font-bold text-red-700">{supervisorErrorMessage(save.error, ar, tr('تعذر إرسال التقييم. تأكد من علامة كل طالب وسقف المساق.', 'Unable to submit. Check each score against the course entry scale.'))}</p>}
      {miniSave.isError && <p role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-3 text-sm font-bold text-red-700">{supervisorErrorMessage(miniSave.error, ar, tr('تعذر حفظ الميني أوسكي.', 'Could not save mini OSCE.'))}</p>}
      <div className="space-y-4">{visibleGroups.map(group => {
        const groupFuture = futureWeek || (week === 0 && group.startDate > today());
        const template = group.students.map(student => studentTemplate(group, student)).find(Boolean);
        const pending = pendingStudents(group);
        const hasMini = group.miniOsceMaxScore > 0 && miniStudentsFor(group).length > 0;
         const pendingCount = pending.length;
         const entered = enteredStudents(group);
         const enteredCount = entered.length;
        const fullySubmitted = pendingCount === 0;
        const completed = group.students.length - pendingCount + pending.filter(student => validScoreFor(group, student)).length;
         const firstInvalid = entered.find(student => !validScoreFor(group, student));
        const disabledReason = firstInvalid && !studentTemplate(group, firstInvalid) ? tr(`لا يوجد نموذج تقييم معتمد للطالب ${studentName(firstInvalid, ar)}.`, `No approved template is available for ${studentName(firstInvalid, ar)}.`)
          : !template ? tr('لا يوجد نموذج تقييم معتمد لهذه المجموعة.', 'No approved assessment template is available for this group.')
          : groupFuture ? tr('لم يبدأ موعد التقييم بعد.', 'The assessment time has not started yet.')
          : fullySubmitted ? tr('جميع تقييمات المجموعة مرسلة بالفعل.', 'All assessments in this group have already been submitted.')
           : firstInvalid ? !studentTemplate(group, firstInvalid)
             ? tr(`لا يوجد نموذج تقييم معتمد للطالب ${studentName(firstInvalid, ar)}.`, `No approved template is available for ${studentName(firstInvalid, ar)}.`)
             : tr(`علامة ${studentName(firstInvalid, ar)} يجب أن تكون من 0 إلى ${existingFor(group, firstInvalid.id)?.max_score ?? entryMaxFor(group, studentTemplate(group, firstInvalid)!)}.`, `${studentName(firstInvalid, ar)} needs a score from 0 to ${existingFor(group, firstInvalid.id)?.max_score ?? entryMaxFor(group, studentTemplate(group, firstInvalid)!)}.`)
           : enteredCount === 0 ? tr('أدخل علامة طالب واحد على الأقل للإرسال.', 'Enter a score for at least one student to submit.')
          : '';
        return <section key={group.key} className="min-w-0 rounded-2xl border border-slate-200 bg-white shadow-sm lg:overflow-hidden">
          <header className="border-b border-slate-200 px-3.5 py-3.5 sm:px-4"><div className="flex min-w-0 items-start justify-between gap-2"><div className="min-w-0"><h2 className="break-words text-sm font-black leading-6 text-slate-900">{groupName(group, ar)}</h2><p className="mt-0.5 text-[10px] text-slate-500">{ar ? group.siteAr : group.siteEn} · {group.batchYear ? tr(`دفعة ${group.batchYear}`, `Cohort ${group.batchYear}`) : tr('كل الدفعات', 'All cohorts')} · {template ? tr(`العلامة حسب نموذج كل طالب`, `Score per student's template`) : ''}</p>{selectedWeek && <p className="mt-1 text-[11px] font-bold text-teal-800">{week === 0 ? tr('تقييم الفترة', 'Period assessment') : tr(`الأسبوع ${week}`, `Week ${week}`)} · <span dir="ltr">{formatDate(week === 0 ? group.startDate : selectedWeek.start_date, ar)} — {formatDate(week === 0 ? group.endDate : selectedWeek.end_date, ar)}</span></p>}</div><span className="shrink-0 rounded-lg bg-teal-50 px-2 py-1.5 text-[10px] font-black text-teal-800">{completed}/{group.students.length} {tr('جاهز', 'ready')}</span></div><div className="mt-3 h-1.5 overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-teal-600 transition-all" style={{ width: `${group.students.length ? Math.round(completed / group.students.length * 100) : 0}%` }}/></div></header>
          {!template ? <p className="p-5 text-sm font-bold text-amber-700">{tr('لا يوجد نموذج تقييم معتمد لهذا المساق والدفعة.', 'No approved assessment template exists for this course and cohort.')}</p> : <>
            <div className="hidden grid-cols-[minmax(0,1fr)_150px] gap-3 border-b border-slate-100 bg-slate-50 px-4 py-2.5 text-[10px] font-black text-slate-500 lg:grid"><span>{tr('الطالب والحالة', 'Student and status')}</span><span className="text-center">{tr('العلامة', 'Score')}</span></div>
            <div className="divide-y divide-slate-100">{group.students.map(student => { const key = `${group.key}:${week}:${student.id}`; const existing = existingFor(group, student.id); const studentForm = studentTemplate(group, student); return studentForm ? <AssessmentStudentRow key={student.id} student={student} group={group} template={studentForm} existing={existing} score={scores[key] ?? ''} disabled={groupFuture || ['submitted', 'approved'].includes(existing?.status ?? '')} ar={ar} onScoreChange={value => setScores(current => ({ ...current, [key]: value }))}/> : <p key={student.id} className="px-4 py-3 text-xs font-bold text-amber-700">{studentName(student, ar)} · {tr('لا يوجد نموذج تقييم معتمد', 'No approved assessment template')}</p>; })}</div>
          </>}
           <footer aria-label={tr('إرسال تقييم المجموعة', 'Group submission')} className={`${visibleGroups.length === 1 && !hasMini ? 'fixed inset-x-0 bottom-0 z-30 border-teal-200 bg-white/95 shadow-[0_-8px_24px_rgba(15,23,42,0.1)] backdrop-blur lg:static lg:border-teal-100 lg:bg-slate-50/70 lg:shadow-none lg:backdrop-blur-none' : 'border-teal-100 bg-slate-50/70'} border-t px-3 py-2.5 pb-[calc(0.625rem+env(safe-area-inset-bottom))] lg:flex lg:items-center lg:justify-between lg:gap-3 lg:px-4 lg:py-3`}><p className={`mb-1.5 line-clamp-2 text-[11px] font-bold leading-4 lg:mb-0 lg:line-clamp-none ${disabledReason ? 'text-slate-600' : 'text-teal-800'}`}>{disabledReason || (enteredCount < pendingCount ? tr('سيُرسل التقييم للطلاب المدخلة علاماتهم فقط، ويمكن إرسال البقية لاحقًا.', 'Only entered scores will be submitted. You can submit the remaining students later.') : tr('راجع العلامات ثم أرسل تقييم المجموعة.', 'Review the scores before submitting the group.'))}</p><Button size="md" variant={fullySubmitted ? 'secondary' : 'primary'} disabled={!template || !groupComplete(group)} isLoading={save.isPending && save.variables?.key === group.key} onClick={() => save.mutate(group)} className={`w-full shrink-0 gap-2 leading-6 lg:w-auto ${fullySubmitted ? 'disabled:opacity-100' : ''}`}>{!(save.isPending && save.variables?.key === group.key) && (fullySubmitted ? <Check className="h-4 w-4 shrink-0" /> : <Save className="h-4 w-4 shrink-0" />)}<span>{fullySubmitted ? tr('تم إرسال تقييم المجموعة', 'Group assessment submitted') : enteredCount > 0 && (enteredCount < group.students.length || pendingCount < group.students.length) ? tr(`إرسال ${enteredCount} تقييم جديد`, `Submit ${enteredCount} new assessment${enteredCount === 1 ? '' : 's'}`) : tr('إرسال تقييم المجموعة', 'Submit group assessment')}</span></Button></footer>
          {template && hasMini && <MiniOsceGroup group={group} drafts={miniDrafts} savedFor={studentId => savedMiniFor(group, studentId)} pending={miniSave.isPending} onChange={(key, value) => setMiniDrafts(current => ({ ...current, [key]: value }))} onSubmit={() => miniSave.mutate(group)} />}
        </section>;
      })}</div>
    </>}
  </div>;
}
