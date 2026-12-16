import { useEffect, useMemo, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, BarChart3, BookOpenCheck, Building2, CheckCircle2, ClipboardCheck, Download, FileSpreadsheet, GraduationCap, Loader2, RefreshCw, Search, Stethoscope, Users, X } from 'lucide-react';
import { apiFetch, apiUrl } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { PageHeader } from '@/components/ui/PageHeader';
import { Button } from '@/components/ui/Button';
import { ErrorState } from '@/components/ui/ErrorState';
import { LoadingState } from '@/components/ui/LoadingState';
import { Modal } from '@/components/ui/Modal';

type Category = 'academic' | 'clinical' | 'quality' | 'monitoring';
type ReportDefinition = { key:string; category:Category; title:string; description:string };
type SummaryPayload = {
  courses?:Array<{id:number;code:string;name_ar:string;name_en:string|null;academic_level:string}>;
  academic_years:Array<{id:number;code:string;is_current:boolean;status:string}>;
  clinical_periods?:Array<{id:number;academic_year_id:number;code:string;name_ar:string;name_en:string|null;sequence:number}>;
  metrics:{students:number;academically_registered:number;students_in_groups:number;students_in_published_schedule:number;active_supervisors:number;vacant_schedule_rows:number;course_reports_pending_approval:number};
  reports:ReportDefinition[];
  generated_at:string;
};
type GenderBatchCount = { academic_level:string; batch_year:number|null; female:number; male:number; unspecified:number; total:number };
type GenderSummaryPayload = { female:number; male:number; unspecified:number; total:number; batches:GenderBatchCount[] };
type DistributionMatrix = {title:string;status:string;version_id:number;weeks:Array<{number:number;start:string|null;end:string|null;activity:string}>;rows:string[][];total_rows:number;breaks:string[]};
type PreviewPayload = { definition:ReportDefinition; columns:string[]; rows:Array<Array<string|number|null>>; total:number; preview_limit:number; audit_site_ids?:number[]; audit_columns?:Array<{month:string;academic_level:string|null}>;matrices?:DistributionMatrix[];matrix_total?:number };
type TrainingSiteAudit = {
  site:{id:number;name_ar:string};month:string;month_label:string;academic_level:string|null;academic_level_label:string;total:number;
  students:Array<{student_id:number;university_number:string;student_name:string;courses:string;subgroups:string;training_start:string;training_end:string}>;
};

const reportCopy: Record<string, { ar: string; en: string; descriptionAr: string; descriptionEn: string }> = {
  student_gender: { ar:'أعداد الطلبة حسب الجنس والدفعة', en:'Student counts by gender and cohort', descriptionAr:'أعداد الطالبات والطلاب حسب السنة السريرية والدفعة، مع تنزيل قائمة كل دفعة.', descriptionEn:'Female and male student counts by clinical year and cohort, with downloadable student lists.' },
  clinical_distribution_matrix: { ar:'جدول التوزيع السريري — 12 أسبوعًا', en:'Clinical distribution — 12-week table', descriptionAr:'جدول المشرفين والمواقع والمجموعات على 12 أسبوعًا، مع تصدير Excel وPDF مستقل لكل مساق وفترة.',descriptionEn:'Supervisors, sites and groups across 12 weeks, with separate Excel sheets and PDF tables for each course and period.' },
  student_directory: { ar: 'دليل الطلبة الأكاديمي', en: 'Academic student directory', descriptionAr: 'قائمة الطلبة حسب السنة والحالة الأكاديمية والمجموعة الرئيسية.', descriptionEn: 'Students by year, academic status, and main group.' },
  group_rosters: { ar: 'قوائم مجموعات الطلبة', en: 'Student group rosters', descriptionAr: 'كشف الطلبة المسجلين في المجموعات الرئيسية لكل عام وسنة سريرية.', descriptionEn: 'Students registered in main groups for each academic and clinical year.' },
  clinical_schedule: { ar: 'الجدول السريري المنشور', en: 'Published clinical schedule', descriptionAr: 'أماكن دوام الطلبة والمجموعات والمستشفيات والأطباء في الجداول المنشورة.', descriptionEn: 'Student, group, hospital, and physician placements in published schedules.' },
  clinical_training_sites_sep_nov_2026: { ar: 'إحصائية طلبة التدريب السريري في المراكز التدريبية', en: 'Clinical trainees by training site', descriptionAr: 'ملخص شهري للأعداد، وتصدير مرتب يفصل كل شهر ومركز مع أسماء الطلبة وأرقامهم.', descriptionEn: 'Monthly totals on screen, with exports organized into clear month and training-site sections.' },
  supervisors_hospitals: { ar: 'المستشفيات والمشرفون', en: 'Hospitals and supervisors', descriptionAr: 'دليل المشرفين السريريين والمستشفيات المرتبطين بها وحالة الحساب.', descriptionEn: 'Clinical supervisors, their linked hospitals, and account status.' },
  grades: { ar: 'علامات المساقات السريرية', en: 'Clinical course grades', descriptionAr: 'العلامة السريرية والأوسكي والامتحان الكتابي وحالة الاعتماد.', descriptionEn: 'Clinical, OSCE, and written scores with approval status.' },
  attendance: { ar: 'الحضور والغياب', en: 'Attendance', descriptionAr: 'سجل حضور الطلبة للجلسات السريرية مع الملاحظات والأعذار.', descriptionEn: 'Student attendance in clinical sessions with notes and excuses.' },
  clinical_assessments: { ar: 'التقييمات السريرية', en: 'Clinical assessments', descriptionAr: 'تقييمات الطلبة ودرجاتها والمشرف الذي قام بالتقييم وحالة الإرسال.', descriptionEn: 'Student assessments, scores, assessor, and submission status.' },
  course_reports: { ar: 'متابعة تقارير المساقات', en: 'Course report tracking', descriptionAr: 'حالة التقارير السنوية للمساقات: مسودة أو مرسلة أو معتمدة أو معادة.', descriptionEn: 'Annual course report status: draft, submitted, approved, or returned.' },
  quality_plans: { ar: 'خطط التحسين والجودة', en: 'Quality and improvement plans', descriptionAr: 'متابعة ملاحظات الجودة وإجراءات التحسين والمسؤوليات والمواعيد.', descriptionEn: 'Quality findings, improvement actions, owners, and due dates.' },
  data_gaps: { ar: 'نواقص البيانات والتشغيل', en: 'Data and operational gaps', descriptionAr: 'تقرير رقابي يجمع الطلبة دون مجموعات أو توزيع، والمشرفين دون مستشفيات، والتكليفات دون طبيب.', descriptionEn: 'Students without groups or placements, supervisors without hospitals, and assignments without physicians.' },
};

const categories:Array<{id:Category;ar:string;en:string}> = [
  {id:'academic',ar:'التقارير الأكاديمية',en:'Academic reports'}, {id:'clinical',ar:'التقارير السريرية',en:'Clinical reports'}, {id:'quality',ar:'تقارير الجودة',en:'Quality reports'}, {id:'monitoring',ar:'التقارير الرقابية',en:'Monitoring reports'},
];
const reportIcons:Record<string,typeof Users> = {
  student_gender:Users,
  student_directory:Users, group_rosters:GraduationCap, clinical_schedule:Stethoscope,
  clinical_training_sites_sep_nov_2026:Building2,
  supervisors_hospitals:Building2, grades:BookOpenCheck, attendance:CheckCircle2,
  clinical_assessments:ClipboardCheck, course_reports:FileSpreadsheet, quality_plans:BarChart3,
  data_gaps:AlertTriangle,
};

export function ReportsDashboard() {
  const { can } = useAuth();
  const { locale } = useI18n();
  const ar = locale === 'ar';
  const tr = (arabic:string, english:string) => ar ? arabic : english;
  const [yearId,setYearId] = useState('');
  const [level,setLevel] = useState('');
  const [periodId,setPeriodId] = useState('');
  const [courseId,setCourseId] = useState('');
  const [scheduleVersion,setScheduleVersion] = useState('working');
  const [selectedKey,setSelectedKey] = useState('data_gaps');
  const [searchInput,setSearchInput] = useState('');
  const [search,setSearch] = useState('');
  const [monthFrom,setMonthFrom] = useState('2026-09');
  const [monthTo,setMonthTo] = useState('2026-11');
  const [downloadKey,setDownloadKey] = useState('');
  const [downloadError,setDownloadError] = useState('');
  const [genderListDownloadKey,setGenderListDownloadKey] = useState('');
  const [genderListDownloadError,setGenderListDownloadError] = useState('');
  const [audit,setAudit] = useState<{siteId:number;siteName:string;month:string;level:string|null;levelLabel:string;expected:number}|null>(null);
  const initializedCurrentYear=useRef(false);

  useEffect(()=>{const timer=window.setTimeout(()=>setSearch(searchInput.trim()),300);return()=>window.clearTimeout(timer)},[searchInput]);
  const baseParams=useMemo(()=>{const p=new URLSearchParams();if(yearId)p.set('academic_year_id',yearId);if(periodId)p.set('clinical_period_id',periodId);if(level)p.set('academic_level',level);return p},[level,periodId,yearId]);
  const summaryQuery=useQuery({queryKey:['report-center-summary',yearId,periodId,level],queryFn:()=>apiFetch<SummaryPayload>(`/report-center/summary?${baseParams}`),enabled:can('reports.view'),placeholderData:previous=>previous});
  const genderParams=useMemo(()=>{const p=new URLSearchParams();if(yearId)p.set('academic_year_id',yearId);if(level)p.set('academic_level',level);return p},[level,yearId]);
  const genderSummaryQuery=useQuery({queryKey:['report-center-student-gender-summary',yearId,level],queryFn:()=>apiFetch<GenderSummaryPayload>(`/report-center/student-gender-summary?${genderParams}`),enabled:can('reports.view')&&selectedKey==='student_gender'});
  const previewParams=useMemo(()=>{const p=new URLSearchParams(baseParams);if(search)p.set('search',search);if(selectedKey==='clinical_distribution_matrix'){if(courseId)p.set('course_id',courseId);p.set('schedule_version',scheduleVersion)}if(selectedKey==='clinical_training_sites_sep_nov_2026'){p.delete('academic_level');p.set('month_from',monthFrom);p.set('month_to',monthTo)}return p},[baseParams,monthFrom,monthTo,search,selectedKey,courseId,scheduleVersion]);
  const previewQuery=useQuery({queryKey:['report-center-preview',selectedKey,yearId,periodId,level,search,monthFrom,monthTo,courseId,scheduleVersion],queryFn:()=>apiFetch<PreviewPayload>(`/report-center/${selectedKey}/preview?${previewParams}`),enabled:can('reports.view')&&Boolean(selectedKey)&&selectedKey!=='student_gender'&&(selectedKey!=='clinical_training_sites_sep_nov_2026'||monthFrom<=monthTo)});
  const auditParams=useMemo(()=>{const p=new URLSearchParams(baseParams);p.delete('academic_level');if(audit){p.set('training_site_id',String(audit.siteId));p.set('month',audit.month);if(audit.level)p.set('academic_level',audit.level)}return p},[audit,baseParams]);
  const auditQuery=useQuery({queryKey:['clinical-training-site-audit',audit?.siteId,audit?.month,audit?.level,yearId,periodId,level],queryFn:()=>apiFetch<TrainingSiteAudit>(`/report-center/clinical-training-sites-2026/details?${auditParams}`),enabled:Boolean(audit)});

  useEffect(()=>{if(!initializedCurrentYear.current&&summaryQuery.data?.academic_years.length){initializedCurrentYear.current=true;const current=summaryQuery.data.academic_years.find(y=>y.is_current);if(current)setYearId(String(current.id))}},[summaryQuery.data]);

  if(!can('reports.view'))return <ErrorState title={tr('لا تملك صلاحية عرض التقارير', 'You do not have permission to view reports')} message={tr('اطلب صلاحية عرض التقارير من مدير النظام.', 'Request the reports permission from the system administrator.')}/>;
  if(summaryQuery.isLoading)return <LoadingState/>;
  if(summaryQuery.isError||!summaryQuery.data)return <ErrorState title={tr('تعذر تحميل مركز التقارير', 'Could not load the report center')} onRetry={()=>summaryQuery.refetch()}/>;

  const summary=summaryQuery.data;
  const visiblePeriods=(summary.clinical_periods??[]).filter(period=>!yearId||String(period.academic_year_id)===yearId);
  const reportLabel = (report: ReportDefinition) => {
    const copy = reportCopy[report.key];
    return { title: copy ? (ar ? copy.ar : copy.en) : report.title, description: copy ? (ar ? copy.descriptionAr : copy.descriptionEn) : report.description };
  };
  const selectedReport=selectedKey==='student_gender'
    ? {key:'student_gender',category:'academic' as const,title:reportCopy.student_gender.ar,description:reportCopy.student_gender.descriptionAr}
    : summary.reports.find(report=>report.key===selectedKey)??summary.reports[0];
  const selectedCopy=selectedReport?reportLabel(selectedReport):null;
  const activeFilterCount=[yearId,selectedKey==='student_gender'?'':periodId,level,courseId].filter(Boolean).length;
  const resetFilters=()=>{setYearId('');setPeriodId('');setLevel('');setCourseId('');setScheduleVersion('working');setSearchInput('');setSearch('')};

  const download=async(format:'xlsx'|'pdf')=>{
    const key=`${selectedKey}-${format}`;setDownloadKey(key);setDownloadError('');
    try{
      const params=new URLSearchParams(previewParams);params.set('format',format);
      const response=await fetch(apiUrl(`/report-center/${selectedKey}/export?${params}`),{credentials:'include',headers:{Accept:format==='pdf'?'application/pdf':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'}});
      if(!response.ok){const body=await response.json().catch(()=>null);throw new Error(body?.message||tr('تعذر إنشاء ملف التقرير.', 'Could not create the report file.'));}
      const blob=await response.blob();const url=URL.createObjectURL(blob);const link=document.createElement('a');link.href=url;
      const disposition=response.headers.get('content-disposition')||'';const utf=disposition.match(/filename\*=UTF-8''([^;]+)/i);const plain=disposition.match(/filename="?([^";]+)"?/i);
      link.download=utf?decodeURIComponent(utf[1]):plain?.[1]||`${selectedKey}-${new Date().toISOString().slice(0,10)}.${format}`;
      document.body.appendChild(link);link.click();link.remove();URL.revokeObjectURL(url);
    }catch(error){setDownloadError(error instanceof Error?error.message:tr('تعذر تنزيل التقرير.', 'Could not download the report.'));}finally{setDownloadKey('');}
  };

  const downloadGenderStudents=async(batch:GenderBatchCount,gender:'female'|'male')=>{
    const key=`${batch.academic_level}-${batch.batch_year??'unknown'}-${gender}`;
    setGenderListDownloadKey(key);setGenderListDownloadError('');
    try{
      const params=new URLSearchParams({academic_level:batch.academic_level,batch_year:batch.batch_year===null?'unknown':String(batch.batch_year),gender});
      if(yearId)params.set('academic_year_id',yearId);
      const response=await fetch(apiUrl(`/report-center/student-gender-students?${params}`),{credentials:'include',headers:{Accept:'text/csv'}});
      if(!response.ok){const body=await response.json().catch(()=>null);throw new Error(body?.message||tr('تعذر تنزيل قائمة الطلبة.','Could not download the student list.'));}
      const blob=await response.blob();const url=URL.createObjectURL(blob);const link=document.createElement('a');link.href=url;
      const disposition=response.headers.get('content-disposition')||'';const utf=disposition.match(/filename\*=UTF-8''([^;]+)/i);const plain=disposition.match(/filename="?([^";]+)"?/i);
      link.download=utf?decodeURIComponent(utf[1]):plain?.[1]||`students-${gender}-${key}.csv`;
      document.body.appendChild(link);link.click();link.remove();URL.revokeObjectURL(url);
    }catch(error){setGenderListDownloadError(error instanceof Error?error.message:tr('تعذر تنزيل قائمة الطلبة.','Could not download the student list.'));}finally{setGenderListDownloadKey('');}
  };

  return <div className="space-y-4 pb-20">
    <PageHeader title={tr('التقارير السنوية والإحصائيات', 'Annual reports and statistics')} description={tr('صورة موحدة عن العمل الأكاديمي والسريري، مع تقارير جاهزة للمعاينة والتصدير.', 'A unified view of academic and clinical operations with ready-to-export reports.')}/>

    <section className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm md:grid-cols-2 xl:grid-cols-[1.35fr_1fr_1fr_1fr_auto] xl:items-end">
      <FilterField label={tr('التقرير','Report')}><select value={selectedKey} onChange={e=>{const value=e.target.value;setSelectedKey(value);if(value==='clinical_training_sites_sep_nov_2026')setLevel('');if(value==='student_gender')setPeriodId('');setSearchInput('');setSearch('')}} className="input">{categories.map(group=><optgroup key={group.id} label={ar?group.ar:group.en}>{group.id==='academic'&&<option value="student_gender">{tr(reportCopy.student_gender.ar,reportCopy.student_gender.en)}</option>}{summary.reports.filter(report=>report.category===group.id).map(report=><option key={report.key} value={report.key}>{reportLabel(report).title}</option>)}</optgroup>)}</select></FilterField>
        <FilterField label={tr('العام الأكاديمي','Academic year')}><select value={yearId} onChange={e=>{setYearId(e.target.value);setPeriodId('')}} className="input"><option value="">{tr('جميع الأعوام', 'All years')}</option>{summary.academic_years.map(y=><option key={y.id} value={y.id}>{y.code}{y.is_current?tr(' — الحالي',' — Current'):''}</option>)}</select></FilterField>
        {selectedKey!=='student_gender'&&<FilterField label={tr('الفترة السريرية','Clinical period')}><select value={periodId} onChange={e=>setPeriodId(e.target.value)} disabled={!visiblePeriods.length} className="input disabled:bg-slate-50 disabled:text-slate-400"><option value="">{tr('جميع الفترات','All periods')}</option>{visiblePeriods.map(period=><option key={period.id} value={period.id}>{period.code} — {ar?period.name_ar:period.name_en||period.name_ar}</option>)}</select></FilterField>}
        <FilterField label={tr('السنة السريرية','Clinical year')}><select value={level} onChange={e=>{setLevel(e.target.value);setCourseId('')}} disabled={selectedKey==='clinical_training_sites_sep_nov_2026'} className="input disabled:bg-slate-50 disabled:text-slate-400"><option value="">{tr('جميع السنوات', 'All years')}</option><option value="fourth">{tr('السنة الرابعة','Fourth year')}</option><option value="fifth">{tr('السنة الخامسة','Fifth year')}</option><option value="sixth">{tr('السنة السادسة','Sixth year')}</option></select></FilterField>
      <button onClick={resetFilters} disabled={!activeFilterCount&&!searchInput} className="flex h-10 items-center justify-center gap-1.5 rounded-xl border border-slate-200 px-3 text-xs font-bold text-slate-500 transition hover:border-teal-200 hover:bg-teal-50 hover:text-teal-700 disabled:cursor-default disabled:opacity-40"><X className="h-4 w-4"/>{tr('مسح','Clear')}</button>
    </section>
    {selectedKey==='clinical_distribution_matrix'&&<section className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 sm:grid-cols-2"><FilterField label={tr('المساق','Course')}><select className="input" value={courseId} onChange={e=>setCourseId(e.target.value)}><option value="">{tr('جميع المساقات','All courses')}</option>{(summary.courses??[]).filter(course=>!level||course.academic_level===level).map(course=><option key={course.id} value={course.id}>{course.code} — {ar?course.name_ar:course.name_en||course.name_ar}</option>)}</select></FilterField><FilterField label={tr('نسخة الجدول','Schedule version')}><select className="input" value={scheduleVersion} onChange={e=>setScheduleVersion(e.target.value)}><option value="working">{tr('جدول العمل الحالي كما في شاشة التوزيع','Current working schedule, as shown in Distribution')}</option><option value="published">{tr('الجدول المنشور فقط','Published schedule only')}</option></select></FilterField></section>}
    {selectedKey==='student_gender' ? <section id="report-preview" className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
      <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-slate-50/60 p-4">
        <div className="flex items-start gap-3"><span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-teal-700 text-white"><Users className="h-5 w-5"/></span><div><h2 className="text-sm font-black text-slate-800">{tr('تقرير أعداد الطلبة حسب الجنس والدفعة','Student counts by gender and cohort')}</h2><p className="mt-1 text-xs leading-5 text-slate-500">{tr('اختر العام الأكاديمي والسنة السريرية أعلاه لتصفية الدفعات.','Use the academic year and clinical year filters above to narrow the cohorts.')}</p></div></div>
      </div>
      {genderListDownloadError&&<div role="alert" className="border-b border-red-200 bg-red-50 px-4 py-3 text-xs font-bold text-red-700">{genderListDownloadError}</div>}
      {genderSummaryQuery.isError?<div className="p-4"><ErrorState title={tr('تعذر تحميل تقرير الجنس','Could not load the gender report')} onRetry={()=>genderSummaryQuery.refetch()}/></div>:genderSummaryQuery.isLoading?<div className="p-8 text-center text-xs font-bold text-slate-500">{tr('جارٍ تحميل التقرير...','Loading report...')}</div>:!genderSummaryQuery.data?.batches.length?<div className="p-8 text-center text-xs font-bold text-slate-500">{tr('لا توجد دفعات مطابقة للفلاتر الحالية.','No cohorts match the selected filters.')}</div>:<div className="overflow-x-auto"><table className="w-full min-w-[880px] text-xs"><thead className="bg-slate-50 text-slate-500"><tr><th className="px-4 py-3 text-start">{tr('السنة السريرية','Clinical year')}</th><th className="px-4 py-3 text-start">{tr('الدفعة','Cohort')}</th><th className="px-4 py-3 text-center">{tr('الإناث','Female')}</th><th className="px-4 py-3 text-center">{tr('الذكور','Male')}</th><th className="px-4 py-3 text-center">{tr('غير محدد','Unspecified')}</th><th className="px-4 py-3 text-center">{tr('الإجمالي','Total')}</th><th className="px-4 py-3 text-start">{tr('قوائم الطلبة','Student lists')}</th></tr></thead><tbody className="divide-y divide-slate-100">{genderSummaryQuery.data.batches.map(batch=>{const keyBase=`${batch.academic_level}-${batch.batch_year??'unknown'}`;const levelLabels:Record<string,string>={fourth:tr('الرابعة','Fourth'),fifth:tr('الخامسة','Fifth'),sixth:tr('السادسة','Sixth')};return <tr key={keyBase} className="hover:bg-teal-50/30"><td className="px-4 py-3 font-bold text-slate-700">{tr('السنة','Year')} {levelLabels[batch.academic_level]??batch.academic_level}</td><td className="px-4 py-3 font-bold text-slate-700">{batch.batch_year??tr('غير معروف','Unspecified')}</td><td className="px-4 py-3 text-center font-black text-pink-700">{batch.female}</td><td className="px-4 py-3 text-center font-black text-sky-700">{batch.male}</td><td className="px-4 py-3 text-center font-bold text-slate-500">{batch.unspecified}</td><td className="px-4 py-3 text-center font-black text-teal-800">{batch.total}</td><td className="px-4 py-3">{can('reports.export')?<div className="flex flex-wrap gap-1.5"><Button size="sm" variant="outline" disabled={Boolean(genderListDownloadKey)} onClick={()=>downloadGenderStudents(batch,'female')}><Download className="me-1 h-3.5 w-3.5"/>{genderListDownloadKey===`${keyBase}-female`?tr('جارٍ التنزيل','Downloading'):tr('قائمة الإناث','Female list')}</Button><Button size="sm" variant="outline" disabled={Boolean(genderListDownloadKey)} onClick={()=>downloadGenderStudents(batch,'male')}><Download className="me-1 h-3.5 w-3.5"/>{genderListDownloadKey===`${keyBase}-male`?tr('جارٍ التنزيل','Downloading'):tr('قائمة الذكور','Male list')}</Button></div>:<span className="text-slate-400">—</span>}</td></tr>})}</tbody><tfoot className="border-t border-slate-200 bg-slate-50 font-black"><tr><td className="px-4 py-3" colSpan={2}>{tr('الإجمالي حسب الفلاتر','Filtered total')}</td><td className="px-4 py-3 text-center text-pink-700">{genderSummaryQuery.data.female}</td><td className="px-4 py-3 text-center text-sky-700">{genderSummaryQuery.data.male}</td><td className="px-4 py-3 text-center text-slate-500">{genderSummaryQuery.data.unspecified}</td><td className="px-4 py-3 text-center text-teal-800">{genderSummaryQuery.data.total}</td><td/></tr></tfoot></table></div>}
    </section> : <section id="report-preview" className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
      <div className="border-b border-slate-200 bg-slate-50/60 p-4"><div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between"><div className="flex min-w-0 items-start gap-3">{selectedReport&&(()=>{const Icon=reportIcons[selectedReport.key]||FileSpreadsheet;return <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-teal-600 text-white"><Icon className="h-5 w-5"/></span>})()}<div className="min-w-0"><h2 className="text-base font-black text-slate-900">{selectedCopy?.title??tr('معاينة التقرير','Report preview')}</h2><p className="mt-1 max-w-2xl text-[11px] leading-5 text-slate-500">{selectedCopy?.description}</p></div></div><div className="flex shrink-0 flex-wrap gap-2">{can('reports.export')&&<><Button variant="outline" disabled={Boolean(downloadKey)||previewQuery.isLoading} onClick={()=>download('xlsx')}>{downloadKey.endsWith('xlsx')?<Loader2 className="ms-1 h-4 w-4 animate-spin"/>:<FileSpreadsheet className="ms-1 h-4 w-4"/>}Excel</Button><Button disabled={Boolean(downloadKey)||previewQuery.isLoading} onClick={()=>download('pdf')}>{downloadKey.endsWith('pdf')?<Loader2 className="ms-1 h-4 w-4 animate-spin"/>:<Download className="ms-1 h-4 w-4"/>}PDF</Button></>}</div></div>
        {selectedKey==='clinical_training_sites_sep_nov_2026'&&<div className="mt-4 rounded-2xl border border-teal-100 bg-teal-50/50 p-3"><div className="grid gap-3 sm:grid-cols-2"><FilterField label={tr('من شهر','From month')}><input aria-label={tr('من شهر','From month')} type="month" value={monthFrom} max={monthTo} onChange={e=>setMonthFrom(e.target.value)} className="input bg-white"/></FilterField><FilterField label={tr('إلى شهر','To month')}><input aria-label={tr('إلى شهر','To month')} type="month" value={monthTo} min={monthFrom} onChange={e=>setMonthTo(e.target.value)} className="input bg-white"/></FilterField></div><p className="mt-2 text-[11px] font-bold text-teal-800">{tr('ملف Excel يحتوي ملخصًا وورقة مستقلة لكل شهر، وPDF مقسم حسب الشهر ثم المركز.','Excel contains a summary plus one sheet per month; PDF is grouped by month and then training site.')}</p></div>}
        <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"><label className="flex h-10 w-full items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 sm:max-w-sm"><Search className="h-4 w-4 text-slate-400"/><input value={searchInput} onChange={e=>setSearchInput(e.target.value)} className="w-full bg-transparent text-xs font-bold outline-none" placeholder={tr('بحث في نتائج هذا التقرير...','Search this report...')}/>{searchInput&&<button onClick={()=>setSearchInput('')} aria-label={tr('مسح البحث','Clear search')}><X className="h-4 w-4 text-slate-400"/></button>}</label><div className="flex items-center gap-2 text-[10px] text-slate-400"><RefreshCw className="h-3.5 w-3.5"/>{tr('آخر تحديث:','Last updated:')} {new Date(summary.generated_at).toLocaleString(locale==='ar'?'ar-PS':'en-GB',{dateStyle:'short',timeStyle:'short'})}</div></div>
      </div>
      {downloadError&&<div className="border-b border-red-200 bg-red-50 px-4 py-3 text-xs font-bold text-red-700">{downloadError}</div>}
      {selectedKey==='clinical_training_sites_sep_nov_2026'&&monthFrom>monthTo&&<div className="border-b border-amber-200 bg-amber-50 px-4 py-3 text-xs font-bold text-amber-800">{tr('شهر النهاية يجب أن يكون بعد شهر البداية.','The end month must be after the start month.')}</div>}
      {previewQuery.isLoading?<div className="flex min-h-48 items-center justify-center"><Loader2 className="h-6 w-6 animate-spin text-teal-600"/></div>:previewQuery.isError?<div className="p-6"><ErrorState title={tr('تعذر تحميل معاينة التقرير','Could not load report preview')} onRetry={()=>previewQuery.refetch()}/></div>:selectedKey==='clinical_distribution_matrix'&&previewQuery.data?.matrices?<DistributionMatrixPreview data={previewQuery.data} ar={ar}/>:previewQuery.data&&!previewQuery.data.rows.length?<div className="p-12 text-center"><FileSpreadsheet className="mx-auto h-9 w-9 text-slate-300"/><p className="mt-3 text-sm font-black text-slate-700">{tr('لا توجد بيانات مطابقة','No matching data')}</p><p className="mt-1 text-xs text-slate-500">{tr('غيّر العام أو الفترة الشهرية أو عبارة البحث.','Change the academic year, month range, or search term.')}</p></div>:previewQuery.data&&<><div className="overflow-x-auto"><table className="w-full min-w-max text-start text-xs"><thead><tr className="border-b border-slate-200 bg-slate-50 text-slate-500">{previewQuery.data.columns.map(column=><th key={column} className="whitespace-nowrap px-4 py-3 font-bold">{column}</th>)}</tr></thead><tbody className="divide-y divide-slate-100">{previewQuery.data.rows.map((row,index)=><tr key={index} className="hover:bg-teal-50/30">{row.map((value,cell)=>{const auditColumn=previewQuery.data?.audit_columns?.[cell-1];const siteName=String(row[0]??'');const siteId=previewQuery.data?.audit_site_ids?.[index];const levelLabels:Record<string,string>={fourth:tr('السنة الرابعة','Fourth year'),fifth:tr('السنة الخامسة','Fifth year'),sixth:tr('السنة السادسة','Sixth year')};const auditable=selectedKey==='clinical_training_sites_sep_nov_2026'&&Boolean(auditColumn)&&siteId!==undefined;return <td key={cell} className="max-w-72 px-4 py-3 align-top text-slate-700">{auditable?<button type="button" onClick={()=>setAudit({siteId,siteName,month:auditColumn!.month,level:auditColumn!.academic_level,levelLabel:auditColumn!.academic_level?levelLabels[auditColumn!.academic_level]:tr('جميع السنوات','All years'),expected:Number(value??0)})} className="inline-flex min-w-10 items-center justify-center rounded-lg bg-teal-50 px-2.5 py-1.5 font-black text-teal-700 transition hover:bg-teal-100 focus:outline-none focus:ring-2 focus:ring-teal-500" title={tr('عرض الطلبة المحتسبين','View counted students')}>{String(value??0)}</button>:value===null||value===''?'—':String(value)}</td>})}</tr>)}</tbody></table></div><div className="border-t border-slate-100 px-4 py-3 text-xs text-slate-500">{tr('إجمالي المراكز:','Total sites:')} <strong className="text-teal-700">{previewQuery.data.total}</strong>{selectedKey==='clinical_training_sites_sep_nov_2026'&&<span className="ms-2 text-teal-700">· {tr('اضغط على أي رقم شهري لعرض الطلبة المحتسبين','Select any monthly count to view the included students')}</span>}{previewQuery.data.total>previewQuery.data.preview_limit&&tr(' · صدّر الملف لعرض جميع النتائج',' · Export the file to view all results')}</div></>}
    </section>}
    <Modal isOpen={Boolean(audit)} onClose={()=>setAudit(null)} title={audit?`${audit.siteName} — ${auditQuery.data?.month_label??''} — ${audit.levelLabel}`:tr('تفاصيل العدد','Count details')} maxWidth="2xl">
      {auditQuery.isLoading?<div className="flex min-h-40 items-center justify-center"><Loader2 className="h-6 w-6 animate-spin text-teal-600"/></div>:auditQuery.isError?<ErrorState title={tr('تعذر تحميل قائمة الطلبة','Could not load the student list')} onRetry={()=>auditQuery.refetch()}/>:auditQuery.data&&<div className="space-y-3"><div className="flex items-center justify-between rounded-xl bg-slate-50 px-4 py-3 text-xs"><span className="font-bold text-slate-600">{tr('الطلبة المحتسبون في هذا الرقم','Students included in this count')}</span><strong className="rounded-lg bg-teal-600 px-3 py-1.5 text-white">{auditQuery.data.total}</strong></div>{audit&&audit.expected!==auditQuery.data.total&&<p className="rounded-xl bg-amber-50 p-3 text-xs font-bold text-amber-800">{tr('تغيرت البيانات بعد تحميل التقرير. أغلق النافذة وحدّث التقرير للمقارنة.','Data changed after the report loaded. Close this window and refresh the report before comparing.')}</p>}<div className="max-h-[55vh] overflow-auto rounded-xl border border-slate-200"><table className="w-full min-w-[760px] text-xs"><thead className="sticky top-0 bg-slate-50 text-slate-500"><tr><th className="px-3 py-2.5 text-start">{tr('الرقم الجامعي','Student number')}</th><th className="px-3 py-2.5 text-start">{tr('اسم الطالب','Student name')}</th><th className="px-3 py-2.5 text-start">{tr('المساق','Course')}</th><th className="px-3 py-2.5 text-start">{tr('المجموعة','Group')}</th><th className="px-3 py-2.5 text-start">{tr('بداية التدريب','Training start')}</th><th className="px-3 py-2.5 text-start">{tr('نهاية التدريب','Training end')}</th></tr></thead><tbody className="divide-y divide-slate-100">{auditQuery.data.students.map(student=><tr key={student.student_id}><td className="px-3 py-3 font-bold text-slate-600">{student.university_number}</td><td className="px-3 py-3 font-black text-slate-800">{student.student_name}</td><td className="px-3 py-3 text-slate-600">{student.courses||'—'}</td><td className="px-3 py-3 text-slate-600">{student.subgroups||'—'}</td><td className="px-3 py-3 text-slate-600">{student.training_start}</td><td className="px-3 py-3 text-slate-600">{student.training_end}</td></tr>)}</tbody></table></div></div>}
    </Modal>
  </div>;
}

function FilterField({label,children}:{label:string;children:React.ReactNode}){return <label className="space-y-1.5"><span className="block text-[11px] font-bold text-slate-500">{label}</span>{children}</label>}

function DistributionMatrixPreview({data,ar}:{data:PreviewPayload;ar:boolean}){
 const statuses:Record<string,string> = ar?{published:'منشور',manual:'قيد الإعداد',draft:'مسودة',suggested:'مقترح'}:{published:'Published',manual:'Working copy',draft:'Draft',suggested:'Suggested'};
 return <div className="space-y-5 p-4" dir={ar?'rtl':'ltr'}>{!data.matrices?.length&&<p className="p-8 text-center text-sm text-slate-500">{ar?'لا يوجد توزيع مطابق للاختيار.':'No matching schedules.'}</p>}{data.matrices?.map((matrix,index)=><section key={`${matrix.version_id}-${index}`} className="overflow-hidden rounded-xl border border-slate-200"><header className="bg-slate-50 p-3"><h3 className="text-sm font-bold text-slate-800">{matrix.title}</h3><p className="mt-1 text-xs text-slate-500">{statuses[matrix.status]??matrix.status}</p>{matrix.breaks.length>0&&<p className="mt-1 text-xs text-slate-500">{matrix.breaks.join(' · ')}</p>}</header><div className="overflow-x-auto"><table className="w-full min-w-[1200px] table-fixed text-center text-xs"><colgroup><col className="w-[14%]"/><col className="w-[20%]"/><col className="w-[6%]"/>{matrix.weeks.map(week=><col key={week.number} className="w-[5%]"/>)}</colgroup><thead className="bg-slate-50 text-slate-600"><tr>{[ar?'المستشفى / الموقع':'Hospital / site',ar?'المشرف السريري':'Supervisor',ar?'أيام الدوام':'Workdays'].map(label=><th key={label} className="border border-slate-200 p-2">{label}</th>)}{matrix.weeks.map(week=><th className="border border-slate-200 p-2" key={week.number}>{ar?'الأسبوع':'Week'} {week.number}<span className="mt-1 block text-[9px] font-normal" dir="ltr">{week.start?.slice(5)||'—'}<br/>{week.end?.slice(5)||'—'}</span>{week.activity&&<span className="block text-[9px] font-normal">{week.activity}</span>}</th>)}</tr></thead><tbody>{matrix.rows.map((row,i)=><tr key={i}>{row.map((cell,j)=><td key={j} className="break-words whitespace-pre-wrap border border-slate-200 px-2 py-3 text-slate-700">{cell||'—'}</td>)}</tr>)}</tbody></table></div>{matrix.total_rows>matrix.rows.length&&<p className="p-2 text-xs text-slate-500">{ar?'المعاينة مختصرة؛ التصدير يشمل جميع الصفوف.':'Preview is shortened; exports contain all rows.'}</p>}</section>)}{(data.matrix_total??0)>(data.matrices?.length??0)&&<p className="text-xs text-slate-500">{ar?'صدّر الملف لعرض جميع الجداول.':'Export to include all schedules.'}</p>}</div>;
}
