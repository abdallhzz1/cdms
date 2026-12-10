import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, Settings2 } from 'lucide-react';
import { apiFetch } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { ProfilePhotoLightbox } from '@/components/ui/ProfilePhotoLightbox';
import { PageHeader } from '@/components/ui/PageHeader';
import { LoadingState } from '@/components/ui/LoadingState';
import { ErrorState } from '@/components/ui/ErrorState';
import { EmptyState } from '@/components/ui/EmptyState';
import { Modal } from '@/components/ui/Modal';

type Named = { id: number; code?: string; name_ar?: string; name_en?: string | null; sequence?: number };
type Person = { id: number; full_name_ar: string; full_name_en?: string | null };
type Student = { id: number; university_number: string; full_name_ar: string; full_name_en?: string | null; photo_url?: string | null };
type ReviewSubgroup = { id: number; name: string; student_count: number; week_count: number; students: Student[] };
type ReviewPeriod = { key:string; period:Named|null; startDate:string };
type ReviewGroup = { clinical_periods?:ReviewPeriod[]; key: string; academic_year: Named | null; group_name: string; academic_level: string | null; student_count: number; subgroups: ReviewSubgroup[] };
type ReviewAssessment = { id: number; status: string; score: string | number | null; max_score: string | number; notes: string | null; evaluator: Person | null; can_edit?: boolean; can_clear?: boolean; requires_correction_reason?: boolean; revision?: string };
type ReviewAssignment = { id: number; supervisor: Person | null; training_site: Named | null; max_score: number; template_id: number | null };
type ReviewStudent = { student: Student; supervisors: Person[]; can_enter?: boolean; assessment_assignments?: ReviewAssignment[]; assessments: ReviewAssessment[]; mini_entry?: MiniReviewRow; mini_osce?:{score:number|string;max_score:number|string}|null; ready: boolean };
type ReviewWeek = { mini?: boolean; number: number; start_week?: number; block_code?: string | null; start_date: string | null; end_date: string | null; student_count: number; ready_count: number; students: ReviewStudent[] };
type ReviewRotation = { id: number; course: Named | null; clinical_period: Named | null; weeks: ReviewWeek[] };
type FinalOsceStudent = { student: Student; osce_score: string | number | null; grade_status: string | null; recorded_by: { id: number; name: string } | null; mini_entry?: MiniReviewRow };
type FinalOsceCourse = { course: Named; academic_year: Named | null; max_score: string | number; entry_mode: string; student_count: number; recorded_count: number; students: FinalOsceStudent[] };
type MiniReviewRow = { student: Student; rotation_id: number; assignment_id?: number; mini_score_id?: number|null; can_edit?: boolean; can_clear?: boolean; requires_correction_reason?: boolean; can_enter?: boolean; revision?: string|null; checkpoint_week?: number|null; supervisor: Person|null; score: number|string|null; max_score: number|string };
type MiniExam = { course: Named; academic_year: Named|null; mode: string; max_score: number|string; students: MiniReviewRow[] };
type ReviewEntryPayload = { assignment_id: number; student_id: number; evaluation_week?: number; assessment_id?: number; revision?: string; correction_reason?: string } & ({ score: number; clear?: false } | { clear: true; score?: never });
type ReviewDetail = { subgroup_id: number; rotations: ReviewRotation[]; final_osce?: FinalOsceCourse[]; mini_osce?: MiniExam[] };

const dateLabel = (value: string | null, ar: boolean) => value
  ? new Intl.DateTimeFormat(ar ? 'ar-PS' : 'en-GB', { day: '2-digit', month: '2-digit' }).format(new Date(`${value.slice(0, 10)}T12:00:00`))
  : '—';
const personName = (person: Person | null, ar: boolean) => person ? (ar ? person.full_name_ar : person.full_name_en || person.full_name_ar) : '—';
const courseName = (course: Named | null, ar: boolean) => course ? (ar ? course.name_ar : course.name_en || course.name_ar) || course.code || '—' : '—';
const studentName = (student: Student, ar: boolean) => ar ? student.full_name_ar : student.full_name_en || student.full_name_ar;
const levelName = (level: string | null, ar: boolean) => ({ fourth: ar ? 'السنة الرابعة' : 'Fourth year', fifth: ar ? 'السنة الخامسة' : 'Fifth year', sixth: ar ? 'السنة السادسة' : 'Sixth year' }[level || ''] || level || '');
const slotLabel = (week: ReviewWeek, ar: boolean) => week.mini ? (ar ? 'ميني أوسكي — الأسبوع 13' : 'Mini OSCE — Week 13') : week.number < 0 ? `${ar ? 'فترة' : 'Period'} ${week.block_code || ''}`.trim() : `${ar ? 'الأسبوع' : 'Week'} ${week.number}`;

export function AssessmentsMasterPage() {
  const { can } = useAuth();
  const { locale, t } = useI18n();
  const ar = locale === 'ar';
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const [groupKey, setGroupKey] = useState('');
  const [reviewMode, setReviewMode] = useState<'assessments' | 'osce' | 'mini'>('assessments');
  const allowed = can('assessment.review');
  const groupsQuery = useQuery({
    queryKey: ['clinical-assessment-review-groups'],
    queryFn: () => apiFetch<{ groups: ReviewGroup[] }>('/clinical-assessments/review-groups'),
    enabled: allowed,
  });
  const groups = groupsQuery.data?.groups ?? [];
  const selectedGroup = groups.find(group => group.key === groupKey) ?? groups[0] ?? null;
  const subgroupPeriodQueries = useQueries({ queries: (selectedGroup?.clinical_periods === undefined ? selectedGroup?.subgroups ?? [] : []).map(subgroup => ({
    queryKey: ['clinical-assessment-review-subgroup', subgroup.id],
    queryFn: () => apiFetch<ReviewDetail>(`/clinical-assessments/review-subgroup?subgroup_id=${subgroup.id}`),
    staleTime: 60_000,
    refetchOnWindowFocus: false,
  })) });
  const periods = (selectedGroup?.clinical_periods ?? [...new Map(subgroupPeriodQueries.flatMap(query => (query.data?.rotations ?? [])
    .filter(rotation => rotation.weeks.length > 0)
    .map(rotation => {
      const period = rotation.clinical_period;
      const key = period ? `period:${period.id}` : 'period:none';
      const startDate = rotation.weeks.map(week => week.start_date).filter((date): date is string => Boolean(date)).sort()[0] ?? '';
      return [key, { key, period, startDate }] as const;
    }))).values()]).sort((a, b) => (a.period?.sequence ?? Number.MAX_SAFE_INTEGER) - (b.period?.sequence ?? Number.MAX_SAFE_INTEGER) || a.startDate.localeCompare(b.startDate));
  const [periodChoice, setPeriodChoice] = useState('');
  const selectedPeriod = periods.find(period => period.key === periodChoice) ?? periods[0] ?? null;

  if (!allowed) return <ErrorState title={tr('لا تملك صلاحية مراجعة التقييمات', 'You do not have permission to review assessments')} />;
  if (groupsQuery.isLoading) return <LoadingState />;
  if (groupsQuery.isError) return <ErrorState onRetry={() => groupsQuery.refetch()} />;

  return <div className="w-full min-w-0 space-y-4 pb-12">
    <PageHeader title={tr('مراجعة التقييمات السريرية', 'Clinical assessment review')}>
      {can('assessment.criteria.manage') && <Link to="/assessments/criteria" className="inline-flex min-h-10 items-center gap-2 rounded-xl border border-teal-200 bg-white px-3 text-xs font-bold text-teal-800"><Settings2 className="h-4 w-4" />{tr('نموذج التقييم', 'Assessment template')}</Link>}
    </PageHeader>
    {!groups.length ? <EmptyState message={tr('لا توجد مجموعات في توزيع سريري منشور ضمن السنوات المكلّف بها.', 'No groups exist in a published clinical distribution within your assigned cohorts.')} /> : <>
      <section className="space-y-2 sm:flex sm:items-center sm:gap-4 sm:space-y-0">
        <label htmlFor="assessment-main-group" className="block shrink-0 text-xs font-bold text-slate-600">{tr('المجموعة الرئيسية', 'Main group')}</label>
        <select id="assessment-main-group" value={selectedGroup?.key ?? ''} onChange={event => setGroupKey(event.target.value)} className="h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-900 outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100 sm:max-w-md">
          {groups.map(group => <option key={group.key} value={group.key}>{tr('المجموعة', 'Group')} {group.group_name} · {levelName(group.academic_level, ar)} · {group.academic_year?.code || '—'}</option>)}
        </select>
      </section>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div role="group" aria-label={tr('نوع المراجعة', 'Review type')} className="inline-flex w-full gap-1 rounded-xl border border-slate-200 bg-white p-1 sm:w-auto">
          {([['assessments', tr('تقييمات المشرف', 'Supervisor assessments')], ['osce', tr('OSCE النهائي', 'Final OSCE')], ['mini', tr('الميني أوسكي', 'Mini OSCE')]] as const).map(([mode, title]) =>
            <button key={mode} type="button" aria-pressed={reviewMode === mode} onClick={() => setReviewMode(mode)} className={`min-h-10 flex-1 rounded-lg px-3 text-xs font-bold transition sm:flex-none ${reviewMode === mode ? 'bg-teal-700 text-white' : 'text-slate-600 hover:bg-slate-50'}`}>{title}</button>
          )}
        </div>
        {reviewMode === 'assessments' && periods.length > 0 && <section className="flex min-w-0 flex-1 items-center justify-end gap-2">
          <label htmlFor="clinical-review-period" className="shrink-0 text-xs font-bold text-slate-600">{tr('الفترة السريرية', 'Clinical period')}</label>
          <select id="clinical-review-period" aria-label={tr('الفترة السريرية', 'Clinical period')} value={selectedPeriod?.key ?? ''} onChange={event => setPeriodChoice(event.target.value)} className="h-10 min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800 outline-none focus:border-teal-500 sm:max-w-sm">
            {periods.map(period => <option key={period.key} value={period.key}>{period.period ? courseName(period.period, ar) : tr('جدول سنوي', 'Annual schedule')}</option>)}
          </select>
        </section>}
      </div>
      {reviewMode === 'assessments' && <p className="text-[11px] text-slate-500">{t('assessments.matrix.hint')}</p>}
      {reviewMode === 'osce' && <p className="text-[11px] text-slate-500">{tr('اضغط على خانة العلامة لعرض تفاصيل المساق وحالة الكشف.', 'Select a score cell for course details and grade-sheet status.')}</p>}
      {reviewMode === 'mini' && <p className="text-[11px] text-slate-500">{tr('علامات الميني أوسكي منفصلة عن الأوسكي النهائي، وتُعرض حسب طريقة حسابها في خطة المساق.', 'Mini OSCE scores are separate from the final OSCE and are shown by their course-plan calculation method.')}</p>}
      <section aria-label={tr('المجموعات الفرعية', 'Subgroups')} className="space-y-6">
        {selectedGroup?.subgroups.map(subgroup => <SubgroupSection key={subgroup.id} subgroup={subgroup} ar={ar} mode={reviewMode} periodKey={selectedPeriod?.key ?? null} />)}
      </section>
    </>}
  </div>;
}

function SubgroupSection({ subgroup, ar, mode, periodKey }: { subgroup: ReviewSubgroup; ar: boolean; mode: 'assessments' | 'osce' | 'mini'; periodKey: string | null }) {
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const section = useRef<HTMLElement>(null);
  const [visible, setVisible] = useState(() => typeof IntersectionObserver === 'undefined');
  useEffect(() => {
    if (visible || !section.current) return;
    const observer = new IntersectionObserver(entries => {
      if (entries.some(entry => entry.isIntersecting)) { setVisible(true); observer.disconnect(); }
    }, { rootMargin: '400px' });
    observer.observe(section.current);
    return () => observer.disconnect();
  }, [visible]);
  const detailQuery = useQuery({
    enabled: visible,
    queryKey: ['clinical-assessment-review-subgroup', subgroup.id],
    queryFn: () => apiFetch<ReviewDetail>(`/clinical-assessments/review-subgroup?subgroup_id=${subgroup.id}`),
    staleTime: 60_000,
    refetchOnWindowFocus: false,
  });
  const detail = detailQuery.data;
  const studentCount = mode === 'osce' && detail
    ? new Set([...subgroup.students.map(student => student.id), ...(detail.final_osce ?? []).flatMap(course => course.students.map(row => row.student.id))]).size
    : subgroup.student_count;
  const rotations = (detail?.rotations ?? []).map(rotation => {
    const exams = (detail?.mini_osce ?? []).filter(exam => exam.mode === 'weekly_average' && exam.students.some(row => row.rotation_id === rotation.id));
    const extra: ReviewWeek[] = exams.map((exam, index) => {
      const rows = exam.students.filter(row => row.rotation_id === rotation.id);
      return { mini: true, number: 1000 + index, start_date: null, end_date: null, student_count: rows.length, ready_count: rows.filter(row => row.score !== null).length,
        students: rows.map(row => ({ student: row.student, supervisors: row.supervisor ? [row.supervisor] : [], mini_entry: row, ready: row.score !== null, assessments: row.score === null ? [] : [{ id: -row.student.id, status: 'submitted', score: row.score, max_score: row.max_score, notes: null, evaluator: row.supervisor }] })) };
    });
    return { ...rotation, weeks: [...rotation.weeks, ...extra] };
  });
  const directMini: FinalOsceCourse[] = (detail?.mini_osce ?? []).filter(exam => exam.mode === 'direct').flatMap(exam => [6, 12].map(checkpoint => {
    const rows = exam.students.filter(row => row.checkpoint_week === checkpoint);
    if (!rows.length) return null;
    return { course: { ...exam.course, id: exam.course.id * 100 + checkpoint, name_ar: `ميني أوسكي الأسبوع ${checkpoint} — ${courseName(exam.course, true)}`, name_en: `Week ${checkpoint} Mini OSCE — ${courseName(exam.course, false)}` }, academic_year: exam.academic_year, max_score: exam.max_score, entry_mode: 'supervisor', student_count: rows.length, recorded_count: rows.filter(row => row.score !== null).length,
      students: rows.map(row => ({ student: row.student, osce_score: row.score, grade_status: null, mini_entry: row, recorded_by: row.supervisor ? { id: row.supervisor.id, name: personName(row.supervisor, ar) } : null })) } as FinalOsceCourse;
  }).filter((course): course is FinalOsceCourse => course !== null));
  return <article ref={section} className="overflow-hidden rounded-xl border border-slate-200 bg-white">
    <header className="border-b border-slate-200 px-4 py-4 sm:px-5">
      <h2 className="flex flex-wrap items-baseline gap-2"><span className="text-xs font-bold text-slate-500">{tr('المجموعة الفرعية', 'Subgroup')}</span><b dir="ltr" className="text-2xl font-black tracking-wide text-teal-800">{subgroup.name}</b></h2>
      <p className="mt-1 text-[11px] text-slate-500">{studentCount} {tr('طلاب', 'students')}{mode === 'assessments' && <> · {subgroup.week_count} {tr('مواعيد تقييم', 'assessment slots')}</>}</p>
    </header>
    <div>
      {!visible || detailQuery.isLoading ? <LoadingState /> : detailQuery.isError ? <ErrorState onRetry={() => detailQuery.refetch()} /> : <>
        {mode === 'assessments' ? <>
          {!detail?.rotations.length && <p className="px-3 py-3 text-xs text-slate-500">{tr('لا توجد أسابيع تكليف منشورة لهذه المجموعة بعد.', 'No published assignment weeks for this subgroup yet.')}</p>}
          <AssessmentWeekTable students={subgroup.students} rotations={rotations} ar={ar} label={subgroup.name} periodKey={periodKey} />
        </> : mode === 'osce' ? <FinalOsceTable courses={detail?.final_osce ?? []} students={subgroup.students} label={subgroup.name} ar={ar} /> : <>{directMini.length > 0 && <div><h3 className="px-4 pt-4 text-sm font-bold">{tr('الميني أوسكي — حصة مستقلة', 'Mini OSCE — separate component')}</h3><FinalOsceReview courses={directMini} ar={ar} /></div>}{!directMini.length && <p className="px-4 py-5 text-xs text-slate-500">{tr('لا توجد علامات ميني أوسكي مستقلة لهذه المجموعة الفرعية.', 'No separate Mini OSCE scores exist for this subgroup.')}</p>}</>}
      </>}
    </div>
  </article>;
}

function FinalOsceTable({courses, students, label, ar}: {courses: FinalOsceCourse[]; students: Student[]; label: string; ar: boolean}) {
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const container = useRef<HTMLDivElement>(null);
  const [width, setWidth] = useState(() => Math.max(240, window.innerWidth - 24));
  const [startIndex, setStartIndex] = useState(0);
  const [selection, setSelection] = useState<{studentId: number; columnKey: string} | null>(null);
  const columns = courses.map(course => ({...course, key:`${course.course.id}:${course.academic_year?.id ?? ''}`, marks:new Map(course.students.map(row => [row.student.id, row]))}));
  const roster = [...new Map([...students, ...courses.flatMap(course => course.students.map(row => row.student))].map(student => [student.id, student])).values()]
    .sort((first, second) => first.university_number.localeCompare(second.university_number, 'en', {numeric:true}) || first.id - second.id);
  const studentWidth = width < 640 ? Math.min(176, Math.round(width * .46)) : 216;
  const capacity = Math.max(1, Math.floor((width - studentWidth) / 132));
  const maxStart = Math.max(0, (Math.ceil(columns.length / capacity) - 1) * capacity);
  const pageStart = Math.min(Math.floor(startIndex / capacity) * capacity, maxStart);
  const visibleColumns = columns.slice(pageStart, pageStart + capacity);
  const showYear = new Set(courses.map(course => course.academic_year?.id)).size > 1;
  const selectedCourse = columns.find(course => course.key === selection?.columnKey);
  const selectedRow = selectedCourse?.marks.get(selection?.studentId ?? 0);
  const selectedStudent = roster.find(student => student.id === selection?.studentId);
  const PreviousIcon = ar ? ChevronRight : ChevronLeft;
  const NextIcon = ar ? ChevronLeft : ChevronRight;

  useEffect(() => {
    const element = container.current;
    if (!element) return;
    const measure = () => { const next = element.getBoundingClientRect().width; if (next > 0) setWidth(next); };
    measure();
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(entries => {
      const next = entries[0]?.contentRect.width;
      if (next && next > 0) setWidth(next);
    });
    observer?.observe(element);
    window.addEventListener('resize', measure);
    return () => { observer?.disconnect(); window.removeEventListener('resize', measure); };
  }, [courses.length]);

  if (!courses.length) return <p className="px-4 py-5 text-xs text-slate-500">{tr('لا توجد مساقات لها OSCE نهائي ضمن تكليفات هذه المجموعة الفرعية.', 'No assigned courses have a final OSCE in this subgroup.')}</p>;

  return <>
    <div ref={container} className="min-w-0">
      {columns.length > capacity && <div role="group" aria-label={tr('التنقل بين مساقات الأوسكي', 'OSCE course navigation')} className="flex items-center justify-between gap-2 border-b border-slate-200 px-3 py-2">
        <button type="button" aria-label={tr('المساقات السابقة', 'Previous courses')} disabled={pageStart === 0} onClick={() => setStartIndex(pageStart - capacity)} className="grid h-10 w-10 shrink-0 place-items-center rounded-lg border border-slate-200 text-teal-800 disabled:opacity-30"><PreviousIcon className="h-4 w-4" /></button>
        <p aria-live="polite" className="text-center text-[11px] text-slate-600">{tr('المساقات', 'Courses')} <span dir="ltr" className="inline-block font-bold tabular-nums">{pageStart + 1}–{pageStart + visibleColumns.length} / {columns.length}</span></p>
        <button type="button" aria-label={tr('المساقات التالية', 'Next courses')} disabled={pageStart >= maxStart} onClick={() => setStartIndex(pageStart + capacity)} className="grid h-10 w-10 shrink-0 place-items-center rounded-lg border border-slate-200 text-teal-800 disabled:opacity-30"><NextIcon className="h-4 w-4" /></button>
      </div>}
      <div role="region" aria-label={`${tr('OSCE النهائي', 'Final OSCE')} · ${label}`} tabIndex={0} className="w-full overflow-x-auto overscroll-x-contain focus-visible:outline-2 focus-visible:outline-teal-500">
        <table aria-label={`${tr('OSCE النهائي', 'Final OSCE')} · ${label}`} dir={ar ? 'rtl' : 'ltr'} className="w-full table-fixed border-separate border-spacing-0 text-xs">
          <colgroup><col style={{width:studentWidth}} />{visibleColumns.map(course => <col key={course.key} />)}</colgroup>
          <thead><tr>
            <th scope="col" className="sticky start-0 z-10 border-e border-slate-200 bg-slate-50 px-2 py-3 text-start font-bold text-slate-700 sm:px-3">{tr('الطالب', 'Student')}</th>
            {visibleColumns.map(course => <th key={course.key} scope="col" className="border-e border-slate-200 bg-slate-50 px-2 py-3 text-center last:border-e-0">
              <span className="block break-words text-[11px] font-bold leading-5 text-slate-800">{courseName(course.course, ar)}</span>
              <span dir="ltr" className="mt-1 block text-[10px] font-medium text-slate-500">{course.course.code}{showYear ? ` · ${course.academic_year?.code ?? '—'}` : ''}</span>
              <span className="mt-1 block text-[10px] font-medium text-slate-500">{tr('من', 'Out of')} {Number(course.max_score)}</span>
              <span className="mt-1 block text-[10px] font-medium text-teal-800">{course.students.filter(row => row.osce_score !== null && row.osce_score !== undefined).length}/{course.students.length} {tr('مُدخلة', 'recorded')}</span>
            </th>)}
          </tr></thead>
          <tbody>{roster.map(student => <tr key={student.id}>
            <th scope="row" className="sticky start-0 z-10 border-e border-t border-slate-200 bg-white px-2 py-3 text-start font-normal sm:px-3">
              <div className="flex items-center gap-1.5 sm:gap-2"><ProfilePhotoLightbox photoUrl={student.photo_url} name={studentName(student, ar)} subtitle={student.university_number} enlargeLabel={tr('عرض صورة الطالب وخياراته', 'View student photo and actions')} profileHref={`/students/${student.id}`} profileLabel={tr('فتح ملف الطالب', 'Open student profile')} noPhotoLabel={tr('لا توجد صورة محفوظة لهذا الطالب.', 'No photo is saved for this student.')} size="sm" shape="circle" />
                <div className="min-w-0 flex-1"><span className="block break-words text-[11px] font-bold leading-[1.6] text-slate-900 sm:text-xs">{studentName(student, ar)}</span><span dir="ltr" className={`mt-0.5 block break-all font-mono text-[9px] text-slate-500 sm:text-[10px] ${ar ? 'text-right' : 'text-left'}`}>{student.university_number}</span></div>
              </div>
            </th>
            {visibleColumns.map(course => {
              const row = course.marks.get(student.id);
              const recorded = row?.osce_score !== null && row?.osce_score !== undefined;
              return <td key={course.key} className={`border-e border-t border-slate-200 p-0 text-center last:border-e-0 ${row ? 'bg-white' : 'bg-slate-50'}`}>
                {row ? <button type="button" aria-label={`${studentName(student, ar)} · ${courseName(course.course, ar)} · ${course.academic_year?.code ?? ''} · ${label}`} onClick={() => setSelection({studentId:student.id,columnKey:course.key})} className="flex min-h-16 w-full items-center justify-center px-2 py-3 hover:bg-teal-50 focus-visible:outline-2 focus-visible:outline-teal-500">
                  <span dir="ltr" className={`text-sm font-black tabular-nums ${recorded ? 'text-slate-900' : 'text-slate-400'}`}>{recorded ? Number(row.osce_score) : '—'}</span>
                  {!recorded && <span className="sr-only">{tr('بانتظار الإدخال', 'Not recorded')}</span>}
                </button> : <span className="block px-2 py-4 text-slate-400" title={tr('الطالب غير مكلّف بهذا المساق', 'Student is not assigned to this course')}>—<span className="sr-only">{tr('غير مكلّف بالمساق', 'Not assigned to course')}</span></span>}
              </td>;
            })}
          </tr>)}</tbody>
        </table>
      </div>
    </div>
    <Modal isOpen={Boolean(selectedCourse && selectedRow && selectedStudent)} onClose={() => setSelection(null)} title={`${tr('OSCE النهائي', 'Final OSCE')} · ${label}`} backdropTone="light">
      {selectedCourse && selectedRow && selectedStudent && <div className="space-y-4 p-4">
        <div><h3 className="text-sm font-black text-slate-900">{studentName(selectedStudent, ar)}</h3><p dir="ltr" className={`mt-1 font-mono text-xs text-slate-500 ${ar ? 'text-right' : 'text-left'}`}>{selectedStudent.university_number}</p></div>
        <div className="rounded-xl bg-slate-50 p-3"><h4 className="text-sm font-bold text-slate-800">{courseName(selectedCourse.course, ar)}</h4><p className="mt-1 text-xs text-slate-500">{selectedCourse.course.code} · {selectedCourse.academic_year?.code ?? '—'}</p>
          <p dir="ltr" className="mt-3 text-xl font-black tabular-nums text-teal-800">{selectedRow.osce_score === null || selectedRow.osce_score === undefined ? '—' : Number(selectedRow.osce_score)} / {Number(selectedCourse.max_score)}</p>
        </div>
        {selectedRow.osce_score === null || selectedRow.osce_score === undefined ? <p className="text-xs text-slate-500">{tr('بانتظار إدخال علامة الأوسكي النهائي.', 'Awaiting the final OSCE score.')}</p> : <div className="space-y-2 text-xs text-slate-600">
          {selectedRow.recorded_by && <p>{tr('سجّلها:', 'Recorded by:')} {selectedRow.recorded_by.name}</p>}
          {selectedRow.grade_status && <p>{tr('حالة الكشف:', 'Grade sheet:')} {statusLabel(selectedRow.grade_status, ar)}</p>}
          <p className="text-[11px] leading-5 text-slate-500">{tr('حالة الكشف لا تعني اعتماد علامة الأوسكي بشكل منفصل.', 'The grade-sheet status is not a separate OSCE approval.')}</p>
        </div>}
      </div>}
    </Modal>
  </>;
}

function FinalOsceReview({ courses, ar }: { courses: FinalOsceCourse[]; ar: boolean }) {
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  if (!courses.length) return <p className="px-4 py-5 text-xs text-slate-500">{tr('لا توجد مساقات لها OSCE نهائي ضمن تكليفات هذه المجموعة الفرعية.', 'No assigned courses have a final OSCE in this subgroup.')}</p>;

  const entryModeLabel = (mode: string) => ({
    assistant: tr('مساعد البحث والتدريس', 'Research and teaching assistant'),
    supervisor: tr('المشرف السريري', 'Clinical supervisor'),
    committee: tr('لجنة المشرفين', 'Supervisor panel'),
    legacy_shared: tr('المشرف أو المساعد', 'Supervisor or assistant'),
  }[mode] ?? tr('حسب خطة المساق', 'Per course plan'));

  return <div className="space-y-3 bg-slate-50/50 p-3 sm:p-4">
    {courses.map(course => <section key={`${course.course.id}:${course.academic_year?.id ?? ''}`} className="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <header className="flex flex-wrap items-start justify-between gap-2 border-b border-slate-100 px-3 py-3 sm:px-4">
        <div className="min-w-0"><h3 className="break-words text-sm font-black text-slate-900">{courseName(course.course, ar)}</h3><p className="mt-1 text-[11px] text-slate-500">{course.course.code} · {course.academic_year?.code ?? '—'} · {tr('الإدخال:', 'Entry:')} {entryModeLabel(course.entry_mode)}</p></div>
        <span className="rounded-lg bg-teal-50 px-2.5 py-1.5 text-[11px] font-bold text-teal-800">{course.recorded_count}/{course.student_count} {tr('علامة مُدخلة', 'recorded')}</span>
      </header>
      <div className="divide-y divide-slate-100">{course.students.map(row => <div key={`${row.student.id}:${row.mini_entry?.assignment_id ?? ''}`} className="flex min-w-0 items-center gap-3 px-3 py-3 sm:px-4">
        <ProfilePhotoLightbox photoUrl={row.student.photo_url} name={studentName(row.student, ar)} subtitle={row.student.university_number} enlargeLabel={tr('عرض صورة الطالب وخياراته', 'View student photo and actions')} profileHref={`/students/${row.student.id}`} profileLabel={tr('فتح ملف الطالب', 'Open student profile')} noPhotoLabel={tr('لا توجد صورة محفوظة لهذا الطالب.', 'No photo is saved for this student.')} size="sm" shape="circle" />
        <div className="min-w-0 flex-1"><p className="break-words text-xs font-bold text-slate-900">{studentName(row.student, ar)}</p><p dir="ltr" className={`mt-0.5 font-mono text-[10px] text-slate-500 ${ar ? 'text-right' : 'text-left'}`}>{row.student.university_number}</p>
          {row.osce_score !== null && <p className="mt-1 text-[10px] text-slate-500">{row.recorded_by ? `${row.mini_entry ? tr('المشرف:', 'Supervisor:') : tr('سجّلها:', 'Recorded by:')} ${row.recorded_by.name}${row.grade_status ? ' · ' : ''}` : ''}{row.grade_status ? `${tr('حالة الكشف:', 'Grade sheet:')} ${statusLabel(row.grade_status, ar)}` : ''}</p>}
        </div>
        {row.mini_entry ? <MiniOsceScore row={row.mini_entry} ar={ar} title={courseName(course.course, ar)} /> : <div className="shrink-0 text-end"><p dir="ltr" className={`text-sm font-black tabular-nums ${row.osce_score === null ? 'text-slate-400' : 'text-teal-800'}`}>{row.osce_score === null ? '—' : Number(row.osce_score).toString()} / {Number(course.max_score).toString()}</p><p className="mt-0.5 text-[10px] font-bold text-slate-500">{row.osce_score === null ? tr('بانتظار الإدخال', 'Not recorded') : tr('مُدخلة', 'Recorded')}</p></div>}
      </div>)}</div>
    </section>)}
  </div>;
}

function AssessmentWeekTable({ students, rotations, ar, label, periodKey }: { students: Student[]; rotations: ReviewRotation[]; ar: boolean; label: string; periodKey: string | null }) {
  const { t } = useI18n();
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const matrixRef = useRef<HTMLDivElement>(null);
  const [width, setWidth] = useState(() => Math.max(240, window.innerWidth - 24));
  const [startIndex, setStartIndex] = useState(0);
  const [selection, setSelection] = useState<{ row: ReviewStudent; week: ReviewWeek; rotation: ReviewRotation } | null>(null);
  const saveAssessment = useMutation({
    mutationFn: (payload: ReviewEntryPayload) =>
      apiFetch('/clinical-assessments/review-entry', { method: 'POST', body: payload }),
    onSuccess: async () => {
      await Promise.all([queryClient.invalidateQueries({ queryKey: ['clinical-assessment-review-subgroup'] }), queryClient.invalidateQueries({ queryKey: ['grade-roster'] })]);
      setSelection(null);
    },
  });

  useEffect(() => {
    const container = matrixRef.current;
    if (!container) return;
    const measure = () => {
      const measured = container.getBoundingClientRect().width;
      if (measured > 0) setWidth(measured);
    };
    measure();
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(entries => {
      const measured = entries[0]?.contentRect.width;
      if (measured && measured > 0) setWidth(measured);
    });
    observer?.observe(container);
    window.addEventListener('resize', measure);
    return () => {
      observer?.disconnect();
      window.removeEventListener('resize', measure);
    };
  }, []);

  useEffect(() => { setStartIndex(0); setSelection(null); }, [periodKey]);

  const assignedRotations = rotations.filter(rotation => rotation.weeks.length > 0 && (rotation.clinical_period ? `period:${rotation.clinical_period.id}` : 'period:none') === periodKey);
  const columns = assignedRotations.flatMap(rotation => rotation.weeks.map(week => ({ rotation, week }))).sort((a, b) => {
    if (Boolean(a.week.mini) !== Boolean(b.week.mini)) return a.week.mini ? 1 : -1;
    const first = a.week.start_week ?? (a.week.number > 0 ? a.week.number : 0);
    const second = b.week.start_week ?? (b.week.number > 0 ? b.week.number : 0);
    return first - second || (a.week.start_date ?? '').localeCompare(b.week.start_date ?? '') || a.rotation.id - b.rotation.id;
  });
  const roster = [...new Map([...students, ...columns.flatMap(({ week }) => week.students.map(row => row.student))].map(student => [student.id, student])).values()];
  const studentWidth = width < 640 ? Math.min(176, Math.round(width * 0.46)) : 216;
  const capacity = Math.max(1, Math.floor((width - studentWidth) / (width < 640 ? 72 : 62)));
  const maxStart = Math.max(0, (Math.ceil(columns.length / capacity) - 1) * capacity);
  const pageStart = Math.min(Math.floor(startIndex / capacity) * capacity, maxStart);
  const visibleColumns = columns.slice(pageStart, pageStart + capacity);
  // Header spans must follow contiguous columns after sorting across courses.
  const visibleRotations: {rotation: ReviewRotation; count: number; key: string}[] = [];
  visibleColumns.forEach(({rotation}, index) => {
    const previous = visibleRotations.at(-1);
    if (previous?.rotation.id === rotation.id) previous.count++;
    else visibleRotations.push({rotation, count:1, key:`${rotation.id}:${index}`});
  });
  const paged = columns.length > capacity;
  const studentColumn = 'sticky start-0 z-10 border-e border-slate-200 bg-white px-2 py-3 text-start sm:px-3';
  const PreviousIcon = ar ? ChevronRight : ChevronLeft;
  const NextIcon = ar ? ChevronLeft : ChevronRight;

  return <>
    <div ref={matrixRef} className="min-w-0">
      {paged && <div role="group" aria-label={t('assessments.matrix.weekNavigation')} className="flex items-center justify-between gap-2 border-b border-slate-200 bg-white px-2 py-2 sm:px-3">
        <button type="button" disabled={pageStart === 0} onClick={() => setStartIndex(pageStart - capacity)} aria-label={t('assessments.matrix.previousWeeks')} title={t('assessments.matrix.previousWeeks')} className="grid h-10 w-10 shrink-0 place-items-center rounded-lg border border-slate-200 text-teal-800 hover:bg-teal-50 disabled:cursor-default disabled:opacity-30"><PreviousIcon aria-hidden="true" className="h-4 w-4" /></button>
        <p aria-live="polite" className="min-w-0 text-center text-[11px] font-medium text-slate-600">{t('assessments.matrix.visibleColumns')} <span dir="ltr" className="inline-block font-bold tabular-nums text-slate-800">{pageStart + 1}–{pageStart + visibleColumns.length} / {columns.length}</span></p>
        <button type="button" disabled={pageStart >= maxStart} onClick={() => setStartIndex(pageStart + capacity)} aria-label={t('assessments.matrix.nextWeeks')} title={t('assessments.matrix.nextWeeks')} className="grid h-10 w-10 shrink-0 place-items-center rounded-lg border border-slate-200 text-teal-800 hover:bg-teal-50 disabled:cursor-default disabled:opacity-30"><NextIcon aria-hidden="true" className="h-4 w-4" /></button>
      </div>}
    <div role="region" aria-label={label} tabIndex={0} className="w-full overflow-x-auto overscroll-x-contain focus-visible:outline-2 focus-visible:outline-teal-500">
      <table aria-label={label} dir={ar ? 'rtl' : 'ltr'} className="w-full table-fixed border-separate border-spacing-0 text-xs">
        <colgroup><col style={visibleColumns.length ? { width: studentWidth } : undefined} />{visibleColumns.map(({ rotation, week }) => <col key={`${rotation.id}-${week.number}`} />)}</colgroup>
        <thead><tr>
          <th scope="col" rowSpan={columns.length ? 2 : 1} className={`${studentColumn} !bg-slate-50 text-slate-700`}>{t('assessments.matrix.student')}</th>
          {visibleRotations.map(({ rotation, count, key }) => <th key={key} scope="colgroup" colSpan={count} className="break-words border-e border-slate-200 bg-slate-50/60 px-1 py-2 text-center text-[11px] font-medium text-slate-500 last:border-e-0">
            {t('assessments.matrix.course')} {courseName(rotation.course, ar)}{rotation.clinical_period && <span className="hidden sm:inline"> · {courseName(rotation.clinical_period, ar)}</span>}
          </th>)}
        </tr>{columns.length > 0 && <tr>{visibleColumns.map(({ rotation, week }) => <th key={`${rotation.id}-${week.number}`} scope="col" className="border-e border-t border-slate-200 bg-teal-50/50 px-1 py-2.5 text-center last:border-e-0">
            <span dir="ltr" className="mb-1 block text-[10px] font-medium text-slate-500" title={`${dateLabel(week.start_date, ar)} — ${dateLabel(week.end_date, ar)}`}>{dateLabel(week.start_date, ar)}</span>
            <span className="block text-[10px] font-bold text-slate-800 sm:text-[11px]">{slotLabel(week, ar)}</span>
          </th>)}</tr>}</thead>
        <tbody>{roster.map(student => <tr key={student.id}>
          <th scope="row" className={`${studentColumn} border-t border-slate-200 font-normal`}>
            <div className="flex items-center gap-1.5 sm:gap-2"><ProfilePhotoLightbox photoUrl={student.photo_url} name={studentName(student, ar)} subtitle={student.university_number} enlargeLabel={tr('عرض صورة الطالب وخياراته', 'View student photo and actions')} profileHref={`/students/${student.id}`} profileLabel={tr('فتح ملف الطالب', 'Open student profile')} noPhotoLabel={tr('لا توجد صورة محفوظة لهذا الطالب.', 'No photo is saved for this student.')} size="sm" shape="circle" />
              <div className="min-w-0 flex-1"><span className="block break-words text-[11px] font-bold leading-[1.6] text-slate-900 sm:text-xs">{studentName(student, ar)}</span><span dir="ltr" className={`mt-0.5 block break-all font-mono text-[9px] text-slate-500 sm:text-[10px] ${ar ? 'text-right' : 'text-left'}`}>{student.university_number}</span></div>
            </div>
          </th>
          {visibleColumns.map(({ rotation, week }) => {
            const row = week.students.find(item => item.student.id === student.id);
            const official = row?.assessments.filter(assessment => ['submitted', 'approved'].includes(assessment.status)) ?? [];
            return <td key={`${rotation.id}-${week.number}`} className={`border-e border-t border-slate-200 p-0 text-center last:border-e-0 ${row ? 'bg-white' : 'bg-slate-50'}`}>
              {row ? <button type="button" onClick={() => { saveAssessment.reset(); setSelection({ row, week, rotation }); }} title={!official.length && !can('assessment.review') ? (row.assessments.length ? t('assessments.matrix.notSubmitted') : t('assessments.matrix.pending')) : undefined} aria-label={`${studentName(student, ar)} · ${slotLabel(week, ar)} · ${label} · ${courseName(rotation.course, ar)}`} className="flex min-h-16 w-full flex-col items-center justify-center gap-1 px-1 py-2 hover:bg-teal-50 focus-visible:outline-2 focus-visible:outline-teal-500">
                <span dir="ltr" className={`break-words text-sm font-black tabular-nums ${official.length ? 'text-slate-900' : 'text-slate-400'}`}>{official.length ? official.map(assessment => assessment.score === null ? '—' : (week.mini ? Number(assessment.score) + ' / ' + Number(assessment.max_score) : Number(assessment.score).toString())).join(' · ') : '—'}</span>
                {!official.length && <span className="sr-only">{row.assessments.length ? t('assessments.matrix.notSubmitted') : t('assessments.matrix.pending')}</span>}
              </button> : <span className="block px-2 py-4 text-slate-400" title={t('assessments.matrix.notAssigned')}>—<span className="sr-only">{t('assessments.matrix.notAssigned')}</span></span>}
            </td>;
          })}
        </tr>)}</tbody>
      </table>
      {!roster.length && <p className="p-4 text-xs text-slate-500">{t('assessments.matrix.noStudents')}</p>}
    </div>
    </div>
    <Modal isOpen={Boolean(selection)} onClose={() => setSelection(null)} title={`${selection ? slotLabel(selection.week, ar) : ''} · ${label}${selection ? ` · ${courseName(selection.rotation.course, ar)}` : ''}`} backdropTone="light">
      {selection && <>
        <StudentAssessmentRow row={selection.row} ar={ar} />
        {selection.week.mini && selection.row.mini_entry && <MiniOsceForm row={selection.row.mini_entry} ar={ar} onSaved={() => setSelection(null)} />}
        {can('assessment.review') && selection.row.can_enter !== false && !selection.week.mini && (!selection.row.assessments.length || selection.row.assessments.some(assessment => assessment.can_edit)) && <ReviewAssessmentForm
          key={`${selection.row.student.id}:${selection.rotation.id}:${selection.week.number}`}
          row={selection.row}
          week={selection.week}
          ar={ar}
          loading={saveAssessment.isPending}
          error={saveAssessment.error instanceof Error ? saveAssessment.error.message : null}
          onSubmit={payload => saveAssessment.mutate(payload)}
        />}
      </>}
    </Modal>
  </>;
}

function ReviewAssessmentForm({ row, week, ar, loading, error, onSubmit }: {
  row: ReviewStudent;
  week: ReviewWeek;
  ar: boolean;
  loading: boolean;
  error: string | null;
  onSubmit: (payload: ReviewEntryPayload) => void;
}) {
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const editable = row.assessments.find(item => item.can_edit);
  const assignments = (row.assessment_assignments ?? []).filter(item => !editable || item.supervisor?.id === editable.evaluator?.id);
  const [correctionReason, setCorrectionReason] = useState('');
  const [assignmentId, setAssignmentId] = useState(String(assignments[0]?.id ?? ''));
  const [score, setScore] = useState(editable?.score === null || editable?.score === undefined ? '' : String(Number(editable.score)));
  const assignment = assignments.find(item => String(item.id) === assignmentId) ?? assignments[0];
  const prior = row.assessments.find(item => ['draft', 'returned'].includes(item.status) && item.evaluator?.id === assignment?.supervisor?.id);
  const maxScore = Number(editable?.max_score ?? prior?.max_score ?? assignment?.max_score ?? 0);

  if (!assignments.length) return <p className="border-t border-slate-200 px-4 py-3 text-xs text-amber-800">{tr('لا يوجد تكليف حالي يحدد المشرف لهذا الطالب.', 'No current assignment identifies the supervisor for this student.')}</p>;

  return <form className="space-y-3 border-t border-slate-200 bg-slate-50 px-4 py-4" onSubmit={event => {
    event.preventDefault();
    if (!assignment || maxScore <= 0) return;
    onSubmit({ assignment_id: assignment.id, student_id: row.student.id, ...(week.number > 0 ? { evaluation_week: week.number } : {}), score: Number(score), ...(editable ? {assessment_id:editable.id,revision:editable.revision} : {}), ...(editable?.requires_correction_reason ? {correction_reason:correctionReason.trim()} : {}) });
  }}>
    <h6 className="text-xs font-black text-slate-800">{editable?.requires_correction_reason ? tr('تصحيح تقييم المشرف', 'Correct supervisor assessment') : editable ? tr('تعديل التقييم الذي أدخلته', 'Edit your assessment') : tr('إدخال تقييم باسم المشرف السريري', 'Enter assessment for clinical supervisor')}</h6>
    {assignments.length > 1 && <label className="block space-y-1 text-[11px] font-bold text-slate-600">{tr('المشرف المكلّف', 'Assigned supervisor')}<select value={assignmentId} onChange={event => setAssignmentId(event.target.value)} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-900">{assignments.map(item => <option key={item.id} value={item.id}>{item.supervisor ? personName(item.supervisor, ar) : '—'}{item.training_site ? ` · ${courseName(item.training_site, ar)}` : ''}</option>)}</select></label>}
    {assignment && <p className="text-[11px] text-slate-600">{tr('سيُسجّل باسم:', 'Recorded for:')} <b className="text-slate-800">{personName(assignment.supervisor, ar)}</b></p>}
    {maxScore <= 0 ? <p className="text-xs text-amber-800">{tr('لا يوجد نموذج تقييم معتمد لهذا المساق والدفعة.', 'No active assessment template is configured for this course and cohort.')}</p> : <>
      <label className="block space-y-1 text-[11px] font-bold text-slate-600">{tr('العلامة', 'Score')}<span dir="ltr" className="ms-1 text-slate-400">/ {maxScore}</span><input type="number" required min="0" max={maxScore} step="0.01" value={score} onChange={event => setScore(event.target.value)} className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-bold text-slate-900" /></label>
    </>}
    {editable?.requires_correction_reason && <CorrectionReasonField value={correctionReason} onChange={setCorrectionReason} ar={ar} />}
    {error && <p role="alert" className="text-xs font-bold text-red-700">{error}</p>}
    <div className="flex flex-wrap items-start gap-2"><button type="submit" disabled={loading || maxScore <= 0 || !score || (editable?.requires_correction_reason && correctionReason.trim().length < 10)} className="min-h-11 rounded-lg bg-teal-700 px-4 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-50">{loading ? tr('جارٍ الحفظ…', 'Saving…') : editable?.requires_correction_reason ? tr('حفظ التصحيح', 'Save correction') : editable ? tr('حفظ التعديل', 'Save changes') : tr('حفظ وإرسال التقييم', 'Save and submit assessment')}</button>
      {editable?.can_clear && editable.score !== null && <ClearScoreAction ar={ar} loading={loading} onClear={() => onSubmit({ assignment_id: assignment.id, student_id: row.student.id, ...(week.number > 0 ? { evaluation_week: week.number } : {}), assessment_id: editable.id, revision: editable.revision, clear: true })} />}
    </div>
  </form>;
}

function CorrectionReasonField({ value, onChange, ar }: { value: string; onChange: (value: string) => void; ar: boolean }) {
  return <label className="block space-y-1 text-xs font-bold text-slate-600">{ar ? 'سبب تصحيح العلامة' : 'Reason for correcting the score'}<textarea required minLength={10} maxLength={1000} value={value} onChange={event => onChange(event.target.value)} rows={3} className="block w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-base font-normal text-slate-900" /><span className="block text-[11px] font-normal leading-5 text-slate-500">{ar ? '10 أحرف على الأقل. يُحفظ السبب والعلامة السابقة باسمك في سجل التدقيق.' : 'At least 10 characters. Your reason and the previous score are saved in the audit log.'}</span></label>;
}

function ClearScoreAction({ ar, loading, onClear }: { ar: boolean; loading: boolean; onClear: () => void }) {
  const [confirming, setConfirming] = useState(false);
  if (!confirming) return <button type="button" disabled={loading} onClick={() => setConfirming(true)} className="min-h-11 rounded-lg border border-rose-200 bg-white px-4 text-xs font-bold text-rose-700 disabled:opacity-50">{ar ? 'تفريغ العلامة' : 'Clear score'}</button>;
  return <div className="w-full space-y-2 rounded-lg border border-rose-100 bg-rose-50 p-3">
    <p className="text-xs leading-6 text-rose-900">{ar ? 'ستعود الخانة فارغة ولن تُحتسب علامة صفر.' : 'The cell will be empty and will not count as a zero.'}</p>
    <div className="flex flex-wrap gap-2"><button type="button" disabled={loading} onClick={onClear} className="min-h-11 rounded-lg bg-rose-700 px-4 text-xs font-bold text-white disabled:opacity-50">{loading ? (ar ? 'جارٍ التفريغ…' : 'Clearing…') : (ar ? 'تأكيد التفريغ' : 'Confirm clearing')}</button><button type="button" disabled={loading} onClick={() => setConfirming(false)} className="min-h-11 rounded-lg border border-slate-200 bg-white px-4 text-xs font-bold text-slate-700 disabled:opacity-50">{ar ? 'إلغاء' : 'Cancel'}</button></div>
  </div>;
}

function MiniOsceScore({row, ar, title}: {row: MiniReviewRow; ar: boolean; title: string}) {
  const {can} = useAuth();
  const [open, setOpen] = useState(false);
  const value = `${row.score === null ? '—' : Number(row.score)} / ${Number(row.max_score)}`;
  const editable = can('assessment.review') && row.can_enter !== false && row.assignment_id && (row.score === null || row.can_edit);
  if (!editable) return <span dir="ltr" className="shrink-0 text-sm font-black tabular-nums text-slate-700">{value}</span>;
  return <>
    <button type="button" aria-label={`${studentName(row.student, ar)} · ${title}`} onClick={() => setOpen(true)} className="min-h-11 min-w-16 shrink-0 rounded-lg border border-teal-100 bg-teal-50 px-3 text-sm font-black tabular-nums text-teal-800 hover:bg-teal-100"><span dir="ltr">{value}</span></button>
    <Modal isOpen={open} onClose={() => setOpen(false)} title={title} backdropTone="light">
      <p className="px-4 py-3 text-sm font-bold text-slate-900">{studentName(row.student, ar)}</p>
      <MiniOsceForm row={row} ar={ar} onSaved={() => setOpen(false)} />
    </Modal>
  </>;
}

function MiniOsceForm({row, ar, onSaved}: {row: MiniReviewRow; ar: boolean; onSaved: () => void}) {
  const {can} = useAuth();
  const queryClient = useQueryClient();
  const [score, setScore] = useState(row.score === null ? '' : String(Number(row.score)));
  const [correctionReason, setCorrectionReason] = useState('');
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  const save = useMutation({
    mutationFn: (clear: boolean) => apiFetch('/clinical-assessments/review-mini-osce', {method:'POST',body:{
      assignment_id:row.assignment_id,student_id:row.student.id,...(clear ? {clear:true} : {score:Number(score)}),
      ...(row.mini_score_id ? {mini_score_id:row.mini_score_id,revision:row.revision} : {}),
      ...(row.requires_correction_reason ? {correction_reason:correctionReason.trim()} : {}),
    }}),
    onSuccess: async () => {
      await Promise.all([queryClient.invalidateQueries({queryKey:['clinical-assessment-review-subgroup']}), queryClient.invalidateQueries({queryKey:['grade-roster']})]);
      onSaved();
    },
  });
  if (!can('assessment.review') || row.can_enter === false || !row.assignment_id || (row.score !== null && !row.can_edit)) return null;
  return <form className="space-y-3 border-t border-slate-200 bg-slate-50 px-4 py-4" onSubmit={event => {event.preventDefault();save.mutate(false);}}>
    <h6 className="text-xs font-black text-slate-800">{row.requires_correction_reason ? tr('تصحيح ميني أوسكي المشرف', 'Correct supervisor Mini OSCE') : row.score === null ? tr('إدخال الميني أوسكي', 'Enter Mini OSCE') : tr('تعديل الميني أوسكي الذي أدخلته', 'Edit your Mini OSCE')}</h6>
    <p className="text-[11px] text-slate-600">{tr('سيُسجّل باسم:', 'Recorded for:')} <b>{personName(row.supervisor, ar)}</b></p>
    <label className="block space-y-1 text-xs font-bold text-slate-600">{tr('العلامة', 'Score')}<span dir="ltr" className="ms-1 text-slate-400">/ {Number(row.max_score)}</span><input type="number" min="0" max={Number(row.max_score)} step="0.01" required value={score} onChange={event => setScore(event.target.value)} className="h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-base font-bold text-slate-900" /></label>
    {row.requires_correction_reason && <CorrectionReasonField value={correctionReason} onChange={setCorrectionReason} ar={ar} />}
    {save.error && <p role="alert" className="text-xs font-bold text-red-700">{save.error instanceof Error ? save.error.message : tr('تعذر الحفظ.', 'Unable to save.')}</p>}
    <div className="flex flex-wrap items-start gap-2"><button type="submit" disabled={save.isPending || !score || Number(row.max_score) <= 0 || (row.requires_correction_reason && correctionReason.trim().length < 10)} className="min-h-11 rounded-lg bg-teal-700 px-4 text-xs font-bold text-white disabled:opacity-50">{save.isPending ? tr('جارٍ الحفظ…', 'Saving…') : row.requires_correction_reason ? tr('حفظ التصحيح', 'Save correction') : row.score === null ? tr('حفظ وإرسال التقييم', 'Save and submit assessment') : tr('حفظ التعديل', 'Save changes')}</button>
      {row.can_clear && row.mini_score_id && row.score !== null && <ClearScoreAction ar={ar} loading={save.isPending} onClear={() => save.mutate(true)} />}
    </div>
  </form>;
}

function StudentAssessmentRow({ row, ar }: { row: ReviewStudent; ar: boolean }) {
  const tr = (arabic: string, english: string) => ar ? arabic : english;
  return <article className="px-3 py-3">
    <div className="flex min-w-0 items-start justify-between gap-2"><div className="min-w-0"><h5 className="break-words text-xs font-black text-slate-900">{studentName(row.student, ar)}</h5><p dir="ltr" className={`mt-0.5 font-mono text-[10px] text-slate-500 ${ar ? 'text-right' : 'text-left'}`}>{row.student.university_number}</p></div><span className={`shrink-0 rounded-lg px-2 py-1 text-[10px] font-bold ${row.ready ? 'bg-teal-50 text-teal-800' : 'bg-slate-100 text-slate-600'}`}>{row.ready ? tr('مرسل', 'Submitted') : row.assessments.length ? tr('غير مرسل', 'Not submitted') : tr('بانتظار التقييم', 'Awaiting assessment')}</span></div>
    {!row.assessments.length ? <p className="mt-2 text-[11px] leading-5 text-slate-500">{tr('لم يصل تقييم بعد', 'No assessment received yet')}{row.supervisors.length ? ` · ${row.supervisors.map(person => personName(person, ar)).join('، ')}` : ''}</p> : <div className="mt-2 space-y-1.5">{row.assessments.map(assessment => <div key={assessment.id} className="rounded-lg bg-slate-50 px-3 py-2 text-[11px]"><div className="flex flex-wrap items-center justify-between gap-1"><span className="min-w-0 break-words text-slate-600">{personName(assessment.evaluator, ar)}</span><span className="flex shrink-0 items-center gap-2"><b dir="ltr" className="text-xs text-slate-900">{assessment.score === null ? '—' : Number(assessment.score).toFixed(1)} / {Number(assessment.max_score).toFixed(0)}</b><span className={assessment.status === 'returned' ? 'font-bold text-amber-700' : assessment.status === 'draft' ? 'font-bold text-slate-500' : 'font-bold text-teal-800'}>{statusLabel(assessment.status, ar)}</span></span></div>{assessment.notes && <details className="mt-1 text-slate-600"><summary className="cursor-pointer font-bold text-teal-800">{tr('ملاحظة المشرف', 'Supervisor note')}</summary><p className="mt-1 whitespace-pre-wrap leading-5">{assessment.notes}</p></details>}</div>)}</div>}
    {row.mini_osce && <p className="mt-2 rounded-lg bg-teal-50 px-3 py-2 text-xs font-bold text-teal-900">{tr('ميني أوسكي لهذه الفترة', 'Mini OSCE for this period')}: {Number(row.mini_osce.score)} / {Number(row.mini_osce.max_score)}</p>}
  </article>;
}

function statusLabel(status: string, ar: boolean): string {
  const labels: Record<string, [string, string]> = { submitted: ['مرسل', 'Submitted'], approved: ['معتمد', 'Approved'], returned: ['معاد', 'Returned'], draft: ['مسودة', 'Draft'], published: ['منشور', 'Published'], locked: ['مقفل', 'Locked'], archived: ['مؤرشف', 'Archived'], under_review: ['قيد المراجعة', 'Under review'], rejected: ['مرفوض', 'Rejected'], closed: ['مغلق', 'Closed'] };
  const value = labels[status] ?? ['غير محدد', 'Unspecified'];
  return ar ? value[0] : value[1];
}
