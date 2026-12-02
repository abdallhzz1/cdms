import { brandWorkbook } from '@/lib/reportBranding';
import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import ExcelJS from 'exceljs';
import { CheckCircle2, Clock3, Download, FileCheck2, GraduationCap, RotateCcw, Save, Search, Send } from 'lucide-react';
import { apiFetch, ApiError } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { isDepartmentScopedHead } from '@/features/departments/courseOwnership';
import { useI18n } from '@/i18n/I18nContext';
import { ProfilePhotoLightbox } from '@/components/ui/ProfilePhotoLightbox';

type Level = 'fourth' | 'fifth' | 'sixth';
type AssessmentComponent = { code: 'clinical'|'osce'|'written'; name: string; weight: number|string; max_score: number|string; osce_entry_mode?: 'assistant'|'supervisor'|'committee'|null; mini_osce_mode?:string;mini_osce_max_score?:number|string|null };
type Course = { id: number; code: string; name_ar: string; name_en?: string; academic_level: Level; is_active?: boolean; assessment_components?: AssessmentComponent[] };
type AcademicYear = { id: number; code: string; name?: string; is_current?: boolean };
type GradeOptions = { academic_years: AcademicYear[]; courses: Course[]; assigned_levels: string[] | null };
type GradeEntry = {
  id: number; clinical_score: number | string | null; osce_score: number | string | null;
  written_score: number | string | null; score: number | string | null; status: 'draft'|'submitted'|'approved'|'returned';
  notes?: string | null; return_reason?: string | null;
};
type ClinicalGroup = {group:{id:number;name:string};subgroup:{id:number;name:string}|null};
type RosterRow = {
  clinical_groups?:ClinicalGroup[];
  student: { id: number; university_number: string; full_name_ar: string; full_name_en?: string; academic_level: string; photo_url?:string|null };
  enrollment_id?: number | null; grade_entry?: GradeEntry | null; official_mini_osce_score?:number|null; official_clinical_score?: number | null; clinical_score_outdated?: boolean;
};
type Draft = { osce: string; written: string; notes: string };
type SheetApprovalStatus = { status:string; current_step_order:number; current_step_name_ar?:string|null; current_step_name_en?:string|null; current_role_codes:string[]; acted_by_me:boolean; can_act:boolean };

const levels: { key: Level; ar: string; en: string }[] = [
  { key: 'fourth', ar: 'السنة الرابعة', en: 'Fourth year' },
  { key: 'fifth', ar: 'السنة الخامسة', en: 'Fifth year' },
  { key: 'sixth', ar: 'السنة السادسة', en: 'Sixth year' },
];
const statusLabel = (status: GradeEntry['status'] | undefined, ar: boolean) => ({
  draft: ar ? 'مسودة' : 'Draft', submitted: ar ? 'بانتظار الاعتماد' : 'Pending approval',
  approved: ar ? 'معتمد' : 'Approved', returned: ar ? 'معاد للتعديل' : 'Returned',
}[status ?? 'draft']);
const errorText = (error: unknown, fallback: string) => error instanceof ApiError ? error.message : fallback;

export function GradesPage() {
  const { locale } = useI18n();
  const ar = locale === 'ar';
  const { user, can } = useAuth();
  const queryClient = useQueryClient();
  const departmentScoped = isDepartmentScopedHead(user?.roles);
  const globalRole = user?.roles.some(role => ['SYS_ADMIN','DEAN','VICE_DEAN','CLINICAL_DIRECTOR'].includes(role));
  const assigned = user?.roles.includes('RTA') && !globalRole && !departmentScoped ? (user.assigned_levels ?? []) : null;
  const [level, setLevel] = useState<Level>(levels.find(item => !assigned || assigned.includes(item.key))?.key ?? 'fourth');
  const [yearId, setYearId] = useState('');
  const [courseId, setCourseId] = useState('');
  const [search, setSearch] = useState('');
  const [groupId,setGroupId]=useState('');const [subgroupId,setSubgroupId]=useState('');
  useEffect(()=>{setGroupId('');setSubgroupId('');setNotice(null);},[yearId,courseId,level]);
  const [drafts, setDrafts] = useState<Record<number, Draft>>({});
  const [notice, setNotice] = useState<{ ok: boolean; text: string } | null>(null);
  const [returnReason, setReturnReason] = useState('');
  const [withdrawReason, setWithdrawReason] = useState('');

  const optionsQuery = useQuery({ queryKey: ['grade-options'], queryFn: () => apiFetch<GradeOptions>('/grade-entries/options') });
  const visibleLevels = levels.filter(item => departmentScoped ? (optionsQuery.data?.courses??[]).some(course=>course.academic_level===item.key) : !assigned || assigned.includes(item.key));
  useEffect(()=>{if(departmentScoped&&visibleLevels.length&&!visibleLevels.some(item=>item.key===level)){setLevel(visibleLevels[0].key);setCourseId('');}},[departmentScoped,visibleLevels.map(item=>item.key).join('|'),level]);
  const years = optionsQuery.data?.academic_years ?? [];
  const courses = (optionsQuery.data?.courses ?? []).filter(course => course.academic_level === level && course.is_active !== false);
  useEffect(() => { if (!yearId && years.length) setYearId(String(years.find(year => year.is_current)?.id ?? years[0].id)); }, [years, yearId]);
  useEffect(() => { if (!courses.some(course => String(course.id) === courseId)) setCourseId(courses[0] ? String(courses[0].id) : ''); }, [courses, courseId]);

  const rosterQuery = useQuery({
    queryKey: ['grade-roster', yearId, courseId],
    queryFn: () => apiFetch<RosterRow[]>(`/grade-entries/roster?academic_year_id=${yearId}&course_id=${courseId}`),
    enabled: Boolean(yearId && courseId),
  });
  const roster = rosterQuery.data ?? [];
  const approvalStatusQuery = useQuery({
    queryKey: ['grade-sheet-approval-status', yearId, courseId],
    queryFn: () => apiFetch<SheetApprovalStatus | null>(`/grade-entries/approval-status?academic_year_id=${yearId}&course_id=${courseId}`),
    enabled: Boolean(yearId && courseId),
  });
  useEffect(() => {
    const next: Record<number, Draft> = {};
    roster.forEach(row => { next[row.student.id] = { osce: row.grade_entry?.osce_score == null ? '' : String(row.grade_entry.osce_score), written: row.grade_entry?.written_score == null ? '' : String(row.grade_entry.written_score), notes: row.grade_entry?.notes ?? '' }; });
    setDrafts(next);
  }, [rosterQuery.data]);

  const selectedCourse = courses.find(course => String(course.id) === courseId);
  const component = (code: AssessmentComponent['code']) => selectedCourse?.assessment_components?.find(item => item.code === code);
  const clinicalMax = Number(component('clinical')?.max_score ?? 20);
  const osceMax = Number(component('osce')?.max_score ?? 40);
  const hasOsce = osceMax > 0;
  const miniMax = component('clinical')?.mini_osce_mode === 'direct' ? Number(component('clinical')?.mini_osce_max_score ?? 0) : 0;
  const assistantEntersOsce = hasOsce && !['supervisor','committee'].includes(component('osce')?.osce_entry_mode ?? '');
  const writtenMax = Number(component('written')?.max_score ?? 40);
  const planTotal = miniMax + Number(component('clinical')?.weight ?? 20) + Number(component('osce')?.weight ?? 40) + Number(component('written')?.weight ?? 40);
  const componentLabel = (code: AssessmentComponent['code']) => ({
    clinical: ar ? 'التقييم السريري' : 'Clinical assessment',
    osce: ar ? 'امتحان OSCE' : 'OSCE exam',
    written: ar ? 'الامتحان النظري' : 'Written exam',
  })[code];
  const displayedComponentLabel = (code: AssessmentComponent['code']) => component(code)?.name?.trim() || componentLabel(code);
  const selectedYear = years.find(year => String(year.id) === yearId);
  const sheetStatus = useMemo(() => {
    const statuses = roster.map(row => row.grade_entry?.status??'draft');
    if (!statuses.length) return 'draft';
    if (statuses.includes('submitted')) return 'submitted';
    if (statuses.includes('returned')) return 'returned';
    return statuses.every(status => status === 'approved') ? 'approved' : 'draft';
  }, [roster]);
  const rowEditable = (row: RosterRow) => can('grades.create') && !['submitted', 'approved'].includes(row.grade_entry?.status ?? 'draft');
  const editableRows = roster.filter(rowEditable);
  const hasEditableRows = editableRows.length > 0;
  const hasSubmittedRows = roster.some(row => row.grade_entry?.status === 'submitted');
  const outdatedRows = roster.filter(row => row.clinical_score_outdated);
  const compareNames=(a:string,b:string)=>a.localeCompare(b,ar?'ar':'en',{numeric:true});
  const groupOptions=useMemo(()=>Array.from(new Map(roster.flatMap(row=>(row.clinical_groups??[]).map(pair=>[String(pair.group.id),pair.group] as const))).values()).sort((a,b)=>a.name.localeCompare(b.name,undefined,{numeric:true})),[roster]);
  const subgroupOptions=useMemo(()=>Array.from(new Map(roster.flatMap(row=>(row.clinical_groups??[]).filter(pair=>!groupId||String(pair.group.id)===groupId).flatMap(pair=>pair.subgroup?[[String(pair.subgroup.id),pair.subgroup] as const]:[]))).values()).sort((a,b)=>a.name.localeCompare(b.name,undefined,{numeric:true})),[roster,groupId]);
  const hasUngrouped=roster.some(row=>!row.clinical_groups?.length);
  const displayGroup=(row:RosterRow)=>(row.clinical_groups??[]).filter(pair=>(!groupId||String(pair.group.id)===groupId)&&(!subgroupId||String(pair.subgroup?.id)===subgroupId)).sort((a,b)=>compareNames(a.group.name,b.group.name)||compareNames(a.subgroup?.name??'',b.subgroup?.name??''))[0];
  const filtered = roster.filter(row => {
    const matchesGroup=groupId==='unassigned'?!row.clinical_groups?.length:!groupId||(row.clinical_groups??[]).some(pair=>String(pair.group.id)===groupId);
    const matchesSubgroup=!subgroupId||(row.clinical_groups??[]).some(pair=>String(pair.subgroup?.id)===subgroupId&&(!groupId||String(pair.group.id)===groupId));
    return matchesGroup&&matchesSubgroup&&`${row.student.university_number} ${row.student.full_name_ar} ${row.student.full_name_en??''}`.toLowerCase().includes(search.trim().toLowerCase());
  }).sort((a,b)=>{const left=displayGroup(a),right=displayGroup(b);if(Boolean(left)!==Boolean(right))return left?-1:1;return compareNames(left?.group.name??'',right?.group.name??'')||compareNames(left?.subgroup?.name??'',right?.subgroup?.name??'')||compareNames(a.student.university_number,b.student.university_number);});
  const isFiltered=Boolean(groupId||subgroupId||search.trim());
  const sheetKey = { course_code: selectedCourse?.code, academic_year_id: Number(yearId) };

  const mutation = useMutation({
    mutationFn: ({ path, body }: { path: string; body: unknown }) => apiFetch(path, { method: 'POST', body }),
    onSuccess: async (_, variables) => { setNotice({ ok: true, text: variables.path.includes('withdraw-approval') ? (ar ? 'تم سحب اعتمادك وإعادة الكشف لمساعد البحث والتدريس.' : 'Your approval was withdrawn and the sheet was returned to the research and teaching assistant.') : (ar ? 'تمت العملية بنجاح.' : 'Operation completed successfully.') }); setWithdrawReason(''); await Promise.all([queryClient.invalidateQueries({ queryKey: ['grade-roster', yearId, courseId] }), queryClient.invalidateQueries({ queryKey: ['grade-sheet-approval-status', yearId, courseId] })]); },
    onError: error => setNotice({ ok: false, text: errorText(error, ar ? 'تعذر إتمام العملية.' : 'Operation failed.') }),
  });
  const save = () => {
    if (!selectedCourse) return;
    const invalid = editableRows.some(row => { const item = drafts[row.student.id]; return item && ((assistantEntersOsce && item.osce !== '' && (+item.osce < 0 || +item.osce > osceMax)) || (item.written !== '' && (+item.written < 0 || +item.written > writtenMax))); });
    if (invalid) { setNotice({ ok: false, text: ar ? `علامة OSCE يجب ألا تتجاوز ${osceMax} والنظري ${writtenMax}.` : `OSCE must not exceed ${osceMax} and written must not exceed ${writtenMax}.` }); return; }
    mutation.mutate({ path: '/grade-entries/batch', body: { ...sheetKey, grades: editableRows.map(row => ({ student_id: row.student.id, max_score: 100, osce_score: !hasOsce || !assistantEntersOsce || drafts[row.student.id]?.osce === '' ? null : Number(drafts[row.student.id]?.osce), written_score: drafts[row.student.id]?.written === '' ? null : Number(drafts[row.student.id]?.written), notes: drafts[row.student.id]?.notes || null })) } });
  };
  const totalFor = (row: RosterRow) => {
    const item = drafts[row.student.id];
    if ((miniMax > 0 && row.official_mini_osce_score == null) || row.official_clinical_score == null || !item || (hasOsce && item.osce === '') || item.written === '') return '—';
    return (Number(row.official_clinical_score) + (miniMax > 0 ? Number(row.official_mini_osce_score) : 0) + (hasOsce ? Number(item.osce) : 0) + Number(item.written)).toFixed(2);
  };
  const approvalStatus = approvalStatusQuery.data;
  const currentApprovalStep = ar ? approvalStatus?.current_step_name_ar : approvalStatus?.current_step_name_en || approvalStatus?.current_step_name_ar;
  const canDecideSheet = can('grades.approve') && hasSubmittedRows && !approvalStatusQuery.isLoading && (approvalStatus === null || approvalStatus?.can_act === true);

  const exportExcel = async () => {
    try {
    const workbook = new ExcelJS.Workbook(); workbook.creator = 'Hebron University - Clinical Department';
    const sheet = workbook.addWorksheet(ar ? 'كشف العلامات' : 'Grade Sheet', { views: [{ rightToLeft: ar }] });
    const endColumn = String.fromCharCode(73 + Number(hasOsce) + Number(miniMax > 0));
    sheet.mergeCells(`A1:${endColumn}1`); sheet.getCell('A1').value = ar ? 'جامعة الخليل' : 'Hebron University';
    sheet.mergeCells(`A2:${endColumn}2`); sheet.getCell('A2').value = ar ? 'كلية الطب والعلوم الصحية — الدائرة السريرية' : 'Faculty of Medicine & Health Sciences — Clinical Department';
    sheet.mergeCells(`A3:${endColumn}3`); sheet.getCell('A3').value = `${selectedCourse?.code ?? ''} — ${ar ? selectedCourse?.name_ar : selectedCourse?.name_en || selectedCourse?.name_ar} | ${selectedYear?.code ?? ''}`;
    ['A1','A2','A3'].forEach((cell, i) => { sheet.getCell(cell).alignment = { horizontal: 'center' }; sheet.getCell(cell).font = { bold: true, size: i ? 12 : 16, color: { argb: 'FF167D7A' } }; });
    const header = sheet.addRow([ar?'الرقم الجامعي':'University ID', ar?'اسم الطالب':'Student name', ar?'المجموعة السريرية':'Clinical group', ar?'المجموعة الفرعية':'Subgroup', `${displayedComponentLabel('clinical')} /${clinicalMax}`, ...(miniMax > 0 ? ['Mini OSCE /' + miniMax] : []), ...(hasOsce ? [`${displayedComponentLabel('osce')} /${osceMax}`] : []), `${displayedComponentLabel('written')} /${writtenMax}`, `${ar?'المجموع':'Total'} /${planTotal}`, ar?'الحالة':'Status', ar?'ملاحظات':'Notes']);
    header.eachCell(cell => { cell.font = { bold: true, color: { argb: 'FFFFFFFF' } }; cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF2A9D99' } }; cell.alignment = { horizontal: 'center' }; });
    filtered.forEach(row => sheet.addRow([row.student.university_number, ar ? row.student.full_name_ar : row.student.full_name_en || row.student.full_name_ar, displayGroup(row)?.group.name??'', displayGroup(row)?.subgroup?.name??'', row.official_clinical_score ?? '', ...(miniMax > 0 ? [row.official_mini_osce_score ?? ''] : []), ...(hasOsce ? [drafts[row.student.id]?.osce ?? ''] : []), drafts[row.student.id]?.written ?? '', totalFor(row), statusLabel(row.grade_entry?.status, ar), drafts[row.student.id]?.notes ?? '']));
    sheet.views=[{rightToLeft:ar,state:'frozen',ySplit:4}];
    sheet.autoFilter={from:{row:4,column:1},to:{row:4,column:9+Number(hasOsce)+Number(miniMax>0)}};
    sheet.columns = [{ width: 17 }, { width: 34 }, { width: 18 }, { width: 18 }, { width: 15 }, ...(miniMax > 0 ? [{ width: 15 }] : []), ...(hasOsce ? [{ width: 13 }] : []), { width: 14 }, { width: 16 }, { width: 20 }, { width: 30 }];
    await brandWorkbook(workbook);const buffer = await workbook.xlsx.writeBuffer(); const url = URL.createObjectURL(new Blob([buffer]));
    const anchor = document.createElement('a'); anchor.href = url; anchor.download = `grades-${selectedCourse?.code ?? 'course'}-${selectedYear?.code ?? 'year'}.xlsx`; anchor.click(); URL.revokeObjectURL(url);
    } catch { setNotice({ ok:false, text:ar?'تعذر تصدير كشف العلامات. حاول مرة أخرى.':'Unable to export the grade sheet. Please try again.' }); }
  };

  if (assigned && visibleLevels.length === 0) return <EmptyAssignment ar={ar} />;
  if (optionsQuery.isLoading) return <div className="rounded-3xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-500">{ar ? 'جاري تحميل الأعوام والمساقات المخصصة لك...' : 'Loading your assigned years and courses...'}</div>;
  if (optionsQuery.isError) return <div className="rounded-3xl border border-red-200 bg-red-50 p-5 text-sm font-bold text-red-700"><p>{errorText(optionsQuery.error, ar ? 'تعذر تحميل خيارات العلامات.' : 'Unable to load grade options.')}</p><button onClick={() => optionsQuery.refetch()} className="mt-3 rounded-xl border border-red-200 bg-white px-4 py-2">{ar ? 'إعادة المحاولة' : 'Retry'}</button></div>;
  return <div dir={ar?'rtl':'ltr'} className="mx-auto max-w-[1600px] space-y-4 pb-16">
    <header className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between"><div><h1 className="text-2xl font-black text-slate-900">{ar ? 'إدارة العلامات السريرية' : 'Clinical Grade Management'}</h1><p className="mt-1 text-sm text-slate-500">{ar ? 'كشف رسمي حسب مكونات خطة تقييم المساق.' : 'Official sheet based on this course’s assessment plan.'}</p></div><button onClick={exportExcel} disabled={!filtered.length} className="inline-flex items-center justify-center gap-2 rounded-2xl border border-teal-200 bg-white px-4 py-2.5 text-sm font-bold text-teal-800 disabled:opacity-40"><Download className="h-4 w-4" />{isFiltered?(ar?'تصدير المعروض Excel':'Export shown Excel'):(ar?'تصدير Excel':'Export Excel')}</button></header>
    <section className="rounded-3xl border border-slate-200 bg-white p-4 shadow-sm"><div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
      <Selector label={ar?'العام الأكاديمي':'Academic year'} value={yearId} onChange={setYearId}>{years.map(year=><option key={year.id} value={year.id}>{year.code}{year.is_current?` — ${ar?'الحالي':'Current'}`:''}</option>)}</Selector>
      <Selector label={ar?'الدفعة':'Cohort'} value={level} onChange={value=>setLevel(value as Level)}>{visibleLevels.map(item=><option key={item.key} value={item.key}>{ar?item.ar:item.en}</option>)}</Selector>
      <div className="col-span-2 lg:col-span-1"><Selector label={ar?'المساق':'Course'} value={courseId} onChange={setCourseId}><option value="">{ar?'اختر المساق':'Select course'}</option>{courses.map(course=><option key={course.id} value={course.id}>{course.code} — {ar?course.name_ar:course.name_en||course.name_ar}</option>)}</Selector></div>
    </div></section>
    {notice && <div className={`rounded-2xl border px-4 py-3 text-sm font-bold ${notice.ok?'border-teal-200 bg-teal-50 text-teal-800':'border-red-200 bg-red-50 text-red-700'}`}>{notice.text}</div>}
    {outdatedRows.length > 0 && <div role="alert" className="rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-900">{ar ? `تنبيه: ${outdatedRows.length} من العلامات المرسلة أو المعتمدة لم تعد تطابق تقييمات التوزيع الحالي. راجع الطلبة المعنيين؛ لا يمكن اعتماد كشف غير مطابق قبل تصحيحه وإعادة إرساله.` : `Attention: ${outdatedRows.length} submitted or approved grade(s) no longer match the current distribution assessments. Review these students; an outdated sheet cannot be approved until corrected and resubmitted.`}</div>}
    {approvalStatus?.status==='pending'&&approvalStatus.acted_by_me&&<div className="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-emerald-800"><div className="flex items-start gap-3"><CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0"/><div><p className="text-sm font-black">{ar?'تم اعتماد مرحلة الكشف من قبلك':'You approved your stage of this sheet'}</p><p className="mt-1 text-xs font-bold">{ar?`لا يوجد إجراء مطلوب منك الآن. الكشف بانتظار: ${currentApprovalStep||'المرحلة التالية'}.`:`No further action is required from you. The sheet is awaiting: ${currentApprovalStep||'the next stage'}.`}</p></div></div>{can('grades.approve')&&<div className="mt-3 flex flex-col gap-2 border-t border-emerald-200 pt-3 sm:flex-row"><input value={withdrawReason} onChange={event=>setWithdrawReason(event.target.value)} placeholder={ar?'سبب سحب الاعتماد (إلزامي)...':'Reason for withdrawal (required)...'} className="min-w-0 flex-1 rounded-xl border border-emerald-200 bg-white px-3 py-2 text-xs text-slate-700 outline-none"/><button disabled={mutation.isPending} onClick={()=>withdrawReason.trim().length<3?setNotice({ok:false,text:ar?'اكتب سبب سحب الاعتماد بوضوح.':'Enter a clear withdrawal reason.'}):mutation.mutate({path:'/grade-entries/batch-withdraw-approval',body:{...sheetKey,reason:withdrawReason.trim()}})} className="rounded-xl border border-red-200 bg-white px-4 py-2 text-xs font-black text-red-700 disabled:opacity-40">{ar?'سحب اعتمادي وإعادة الكشف':'Withdraw my approval'}</button></div>}</div>}
    {approvalStatus?.status==='pending'&&!approvalStatus.acted_by_me&&!approvalStatus.can_act&&<div className="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-amber-800"><Clock3 className="mt-0.5 h-5 w-5 shrink-0"/><div><p className="text-sm font-black">{ar?'الكشف قيد الاعتماد':'Sheet approval is in progress'}</p><p className="mt-1 text-xs font-bold">{ar?`المرحلة الحالية: ${currentApprovalStep||'المرحلة التالية'}.`:`Current stage: ${currentApprovalStep||'next stage'}.`}</p></div></div>}
    {approvalStatus?.status==='approved'&&<div className="flex items-start gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-emerald-800"><CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0"/><div><p className="text-sm font-black">{ar?'اكتمل اعتماد كشف العلامات':'Grade sheet approval completed'}</p><p className="mt-1 text-xs font-bold">{ar?'تم اعتماد جميع المراحل المطلوبة، بما فيها الاعتماد النهائي للعمادة.':'All required stages, including the dean’s final approval, are complete.'}</p></div></div>}
    <section className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
      <div className="flex flex-col gap-3 border-b border-slate-100 p-4 sm:flex-row sm:items-center sm:justify-between"><div className="flex items-center gap-3"><div className="rounded-2xl bg-teal-50 p-2.5 text-teal-700"><GraduationCap className="h-5 w-5" /></div><div><p className="font-black text-slate-900">{selectedCourse ? `${selectedCourse.code} — ${ar?selectedCourse.name_ar:selectedCourse.name_en||selectedCourse.name_ar}` : (ar?'اختر المساق':'Select a course')}</p><p className="text-xs text-slate-500">{filtered.length} / {roster.length} {ar?'طالبًا':'students'} · {statusLabel(sheetStatus, ar)}</p></div></div><div className="relative sm:w-72"><Search className="absolute start-3 top-2.5 h-4 w-4 text-slate-400"/><input value={search} onChange={e=>setSearch(e.target.value)} aria-label={ar?'البحث عن طالب':'Search students'} placeholder={ar?'بحث بالاسم أو الرقم...':'Search name or ID...'} className="w-full rounded-2xl border border-slate-200 py-2 ps-9 pe-3 text-sm"/></div></div>
      <div className="grid grid-cols-2 gap-3 border-b border-slate-100 p-4">
        <Selector label={ar?'المجموعة السريرية':'Clinical group'} value={groupId} onChange={value=>{setGroupId(value);setSubgroupId('');}}><option value="">{ar?'جميع المجموعات':'All groups'}</option>{groupOptions.map(group=><option key={group.id} value={group.id}>{group.name} · {roster.filter(row=>row.clinical_groups?.some(pair=>pair.group.id===group.id)).length}</option>)}{hasUngrouped&&<option value="unassigned">{ar?'دون مجموعة':'No group'}</option>}</Selector>
        <Selector label={ar?'المجموعة الفرعية':'Subgroup'} value={subgroupId} onChange={setSubgroupId}><option value="">{ar?'جميع المجموعات الفرعية':'All subgroups'}</option>{subgroupOptions.map(group=><option key={group.id} value={group.id}>{group.name}</option>)}</Selector>
      </div>
      {selectedCourse&&<div className="flex flex-wrap items-center gap-2 border-b border-slate-100 bg-teal-50/50 px-4 py-2.5 text-[11px] font-bold text-teal-900"><span>{ar?'خطة التقييم:':'Assessment plan:'} {clinicalMax}{miniMax>0?` + ${miniMax} Mini OSCE`:''}{hasOsce?` + ${osceMax}`:''} + {writtenMax} = {planTotal}</span><span className="text-teal-500">•</span><span>{ar?'السريري محسوب تلقائيًا من تقييمات المشرف':'Clinical is calculated automatically from supervisor assessments'}</span></div>}
      <GradeTable displayGroup={displayGroup} miniMax={miniMax} ar={ar} rows={filtered} drafts={drafts} setDrafts={setDrafts} totalFor={totalFor} rowEditable={rowEditable} loading={rosterQuery.isLoading} error={rosterQuery.error} clinicalLabel={`${displayedComponentLabel('clinical')} /${clinicalMax}`} osceLabel={`${displayedComponentLabel('osce')} /${osceMax}`} writtenLabel={`${displayedComponentLabel('written')} /${writtenMax}`} osceMax={osceMax} writtenMax={writtenMax} hasOsce={hasOsce} assistantEntersOsce={assistantEntersOsce}/>
      {isFiltered&&<p className="border-t border-slate-100 px-4 py-3 text-xs font-bold text-slate-600">{ar?'التصفية للعرض والتصدير؛ الإرسال والاعتماد يشملان كشف المساق كاملًا.':'Filters apply to viewing and export. Submission and approval cover the full course sheet.'}</p>}
      <div className="flex flex-col gap-3 border-t border-slate-100 bg-slate-50/60 p-4 lg:flex-row lg:items-center lg:justify-between"><p className="text-xs text-slate-500">{ar?'التقييم السريري محسوب تلقائيًا. العلامات المرسلة والمعتمدة مقفلة.':'Clinical marks are calculated automatically. Submitted and approved marks are locked.'}</p><div className="flex flex-wrap gap-2">
        {hasEditableRows&&<><Action onClick={save} disabled={mutation.isPending} icon={<Save className="h-4 w-4"/>}>{ar?'حفظ العلامات الجديدة':'Save new grades'}</Action><Action primary onClick={()=>mutation.mutate({path:'/grade-entries/batch-submit',body:sheetKey})} disabled={mutation.isPending} icon={<Send className="h-4 w-4"/>}>{ar?'إرسال العلامات الجديدة للاعتماد':'Submit new grades'}</Action></>}
        {canDecideSheet&&<><Action primary onClick={()=>mutation.mutate({path:'/grade-entries/batch-approve',body:sheetKey})} disabled={mutation.isPending || outdatedRows.length > 0} icon={<FileCheck2 className="h-4 w-4"/>}>{ar?'اعتماد مرحلتي':'Approve my stage'}</Action><input value={returnReason} onChange={e=>setReturnReason(e.target.value)} placeholder={ar?'سبب الإعادة...':'Return reason...'} className="rounded-2xl border border-slate-200 px-3 py-2 text-xs"/><Action onClick={()=>returnReason.trim().length<3?setNotice({ok:false,text:ar?'اكتب سبب الإعادة بوضوح.':'Enter a clear return reason.'}):mutation.mutate({path:'/grade-entries/batch-return',body:{...sheetKey,reason:returnReason.trim()}})} icon={<RotateCcw className="h-4 w-4"/>}>{ar?'إعادة للتعديل':'Return'}</Action></>}
      </div></div>
    </section>
  </div>;
}

function Selector({label,value,onChange,children}:{label:string;value:string;onChange:(value:string)=>void;children:React.ReactNode}) { return <label className="text-xs font-bold text-slate-600">{label}<select aria-label={label} value={value} onChange={e=>onChange(e.target.value)} className="mt-1.5 w-full rounded-2xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm">{children}</select></label>; }
function Action({children,icon,onClick,disabled,primary=false}:{children:React.ReactNode;icon:React.ReactNode;onClick:()=>void;disabled?:boolean;primary?:boolean}) { return <button onClick={onClick} disabled={disabled} className={`inline-flex items-center gap-2 rounded-2xl px-4 py-2 text-xs font-black disabled:opacity-40 ${primary?'bg-teal-600 text-white':'border border-teal-200 bg-white text-teal-800'}`}>{icon}{children}</button>; }
function ScoreInput({value,disabled,max,onChange,label}:{value:string;disabled:boolean;max:number;onChange:(value:string)=>void;label?:string}) { return <input aria-label={label} type="number" min="0" max={max} step="0.25" value={value} disabled={disabled} onChange={event=>onChange(event.target.value)} className="mx-auto block w-full min-w-0 rounded-xl xl:w-20 border border-slate-200 px-2 py-2 text-center font-bold disabled:bg-slate-50 disabled:text-slate-500"/>; }

function GradeTable({displayGroup,miniMax,ar,rows,drafts,setDrafts,totalFor,rowEditable,loading,error,clinicalLabel,osceLabel,writtenLabel,osceMax,writtenMax,hasOsce,assistantEntersOsce}:{displayGroup:(row:RosterRow)=>ClinicalGroup|undefined;miniMax:number;ar:boolean;rows:RosterRow[];drafts:Record<number,Draft>;setDrafts:React.Dispatch<React.SetStateAction<Record<number,Draft>>>;totalFor:(row:RosterRow)=>string;rowEditable:(row:RosterRow)=>boolean;loading:boolean;error:unknown;clinicalLabel:string;osceLabel:string;writtenLabel:string;osceMax:number;writtenMax:number;hasOsce:boolean;assistantEntersOsce:boolean}) {
  if (loading) return <div className="p-12 text-center text-sm text-slate-400">{ar?'جاري تحميل الكشف...':'Loading grade sheet...'}</div>;
  if (error) return <div role="alert" className="p-8 text-center text-sm font-bold text-red-600">{errorText(error,ar?'تعذر تحميل الكشف.':'Could not load sheet.')}</div>;
  if (!rows.length) return <div className="p-12 text-center text-sm text-slate-500">{ar?'لا يوجد طلبة ضمن الاختيار الحالي.':'No students match the current selection.'}</div>;
  const sections=new Map<string,{pair:ClinicalGroup|undefined;rows:RosterRow[]}>();
  for(const row of rows){const pair=displayGroup(row);const key=`${pair?.group.id??'none'}:${pair?.subgroup?.id??'none'}`;const section=sections.get(key)??{pair,rows:[]};section.rows.push(row);sections.set(key,section);}
  const columnCount=6+Number(hasOsce)+Number(miniMax>0);
  const cell='min-w-0 px-4 py-2 xl:p-3';
  const mobileLabel=(label:string)=><span className="mb-1.5 block text-[11px] font-bold text-slate-500 xl:hidden">{label}</span>;
  return <div className="overflow-x-auto"><table className={`block w-full text-sm xl:table ${miniMax>0?'xl:min-w-[1150px]':hasOsce?'xl:min-w-[1050px]':'xl:min-w-[900px]'}`}>
    <thead className="hidden bg-slate-50 text-xs text-slate-500 xl:table-header-group"><tr><th className="p-3 text-start">{ar?'الطالب':'Student'}</th><th className="p-3">{clinicalLabel}</th>{miniMax>0&&<th className="p-3">Mini OSCE /{miniMax}</th>}{hasOsce&&<th className="p-3">{osceLabel}</th>}<th className="p-3">{writtenLabel}</th><th className="p-3">{ar?'المجموع':'Total'}</th><th className="p-3">{ar?'الحالة':'Status'}</th><th className="p-3 text-start">{ar?'ملاحظات':'Notes'}</th></tr></thead>
    {[...sections.entries()].map(([key,section])=><tbody key={key} className="block divide-y divide-slate-100 xl:table-row-group">
      <tr className="block xl:table-row"><th scope="rowgroup" colSpan={columnCount} className="block border-y border-slate-200 bg-slate-50 px-4 py-3 text-start text-xs font-bold text-slate-700 xl:table-cell">{section.pair?`${ar?'المجموعة':'Group'} ${section.pair.group.name} · ${section.pair.subgroup?.name??(ar?'دون مجموعة فرعية':'No subgroup')}`:(ar?'دون مجموعة':'No group')}<span className="ms-2 font-normal text-slate-500">· {section.rows.length} {ar?'طالب':'students'}</span></th></tr>
      {section.rows.map(row=>{const draft=drafts[row.student.id]??{osce:'',written:'',notes:''};const editable=rowEditable(row);const name=ar?row.student.full_name_ar:row.student.full_name_en||row.student.full_name_ar;const status=row.grade_entry?.status??'draft';return <tr key={row.student.id} className="grid grid-cols-2 items-start gap-y-1 py-3 md:grid-cols-4 xl:table-row xl:py-0 xl:hover:bg-slate-50/60">
        <td className={`${cell} col-span-2 md:col-span-4 xl:min-w-[230px]`}><div className="flex min-w-0 items-center gap-3"><ProfilePhotoLightbox photoUrl={row.student.photo_url} name={name} subtitle={row.student.university_number} enlargeLabel={ar?'تكبير صورة الطالب':'Enlarge student photo'} shape="circle" loading="lazy"/><div className="min-w-0"><p className="font-bold leading-6 text-slate-900">{name}</p><p dir="ltr" className="text-start text-xs tabular-nums text-slate-500">{row.student.university_number}</p>{(row.clinical_groups?.length??0)>1&&<p className="mt-1 text-[10px] text-slate-500">{row.clinical_groups?.map(pair=>pair.subgroup?.name??pair.group.name).join(' · ')}</p>}</div></div></td>
        <td className={`${cell} xl:text-center`}>{mobileLabel(clinicalLabel)}<span className={`inline-flex min-w-16 justify-center rounded-xl px-2 py-2 font-bold tabular-nums ${row.official_clinical_score==null?'bg-slate-100 text-slate-400':'bg-teal-50 text-teal-800'}`}>{row.official_clinical_score??'—'}</span></td>
        {miniMax>0&&<td className={`${cell} font-bold text-teal-800 xl:text-center`}>{mobileLabel(`Mini OSCE /${miniMax}`)}{row.official_mini_osce_score??'—'}</td>}
        {hasOsce&&<td className={cell}>{mobileLabel(osceLabel)}{assistantEntersOsce?<ScoreInput label={`${osceLabel} — ${name}`} value={draft.osce} disabled={!editable} max={osceMax} onChange={value=>setDrafts(prev=>({...prev,[row.student.id]:{...draft,osce:value}}))}/>:<span className="block py-2 font-bold text-teal-800 xl:text-center">{draft.osce||'—'}<small className="block text-[10px] text-slate-500">{ar?'يدخله المشرف':'Supervisor entry'}</small></span>}</td>}
        <td className={cell}>{mobileLabel(writtenLabel)}<ScoreInput label={`${writtenLabel} — ${name}`} value={draft.written} disabled={!editable} max={writtenMax} onChange={value=>setDrafts(prev=>({...prev,[row.student.id]:{...draft,written:value}}))}/></td>
        <td className={`${cell} font-black tabular-nums xl:text-center`}>{mobileLabel(ar?'المجموع':'Total')}<span className="inline-block py-2">{totalFor(row)}</span></td>
        <td className={`${cell} col-span-2 md:col-span-2 xl:text-center`}>{mobileLabel(ar?'الحالة':'Status')}<span className={`inline-block rounded-lg px-2.5 py-1.5 text-[11px] font-bold ${status==='approved'?'bg-teal-50 text-teal-800':status==='submitted'?'bg-amber-50 text-amber-900':status==='returned'?'bg-rose-50 text-rose-800':'bg-slate-100 text-slate-600'}`}>{statusLabel(status,ar)}</span>{row.clinical_score_outdated&&<p className="mt-1 text-[10px] font-bold text-amber-700">{ar?'يلزم مراجعة السريري':'Clinical review needed'}</p>}{row.grade_entry?.return_reason&&<p className="mt-1 text-xs text-red-600">{row.grade_entry.return_reason}</p>}</td>
        <td className={`${cell} col-span-2 md:col-span-2 xl:min-w-[140px]`}>{editable?<details><summary className="cursor-pointer py-2 text-xs font-medium text-slate-500">{ar?'ملاحظات':'Notes'}{draft.notes?' •':''}</summary><input id={`grade-note-${row.student.id}`} aria-label={`${ar?'ملاحظات':'Notes'} — ${name}`} value={draft.notes} onChange={event=>setDrafts(prev=>({...prev,[row.student.id]:{...draft,notes:event.target.value}}))} className="min-h-10 w-full rounded-xl border border-slate-200 px-3 py-2 text-xs"/></details>:draft.notes?<p className="text-xs leading-6 text-slate-600">{draft.notes}</p>:<span className="hidden text-slate-400 xl:inline">—</span>}</td>
      </tr>;})}
    </tbody>)}
  </table></div>;
}
function EmptyAssignment({ar}:{ar:boolean}) { return <div className="rounded-3xl border border-slate-200 bg-white p-16 text-center shadow-sm"><CheckCircle2 className="mx-auto mb-3 h-10 w-10 text-teal-300"/><h1 className="font-black text-slate-900">{ar?'لم تُسند لك دفعة بعد':'No cohort assigned'}</h1><p className="mt-2 text-sm text-slate-500">{ar?'يجب أن يحدد مدير النظام الدفعة المسؤولة عنها من شاشة التكليف.':'An administrator must assign your responsible cohort first.'}</p></div>; }
