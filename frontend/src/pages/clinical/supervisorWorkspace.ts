import { ApiError } from '@/api/client';

export type AttendanceStatus = 'present' | 'absent' | 'late' | 'excused';
export type Workplace = {training_site_id:number;training_site:{id:number;name_ar:string;name_en?:string|null};days:string[];scheduled_dates:string[]};
export type Student = { id:number; university_number:string; full_name_ar:string; full_name_en?:string|null; batch_year?:number|null; photo_url?:string|null };
export type EvaluationWeek = { number:number; start_date:string; end_date:string };
export type Criterion = { id:number; code:string; name_ar:string; name_en?:string|null; max_score:string|number };
export type AssessmentTemplate = { id:number; name_ar:string; name_en?:string|null; course_id?:number|null; batch_year?:number|null; version:number; is_active?:boolean; total_score:string|number; criteria:Criterion[] };
export type Assignment = { training_sites?:Workplace[]; id:number;mini_osce_eligible?:boolean; distribution_version_id:number; rotation_block_id:number|null; assessment_period_block_id?:number|null; assessment_period_start_week?:number|null; assessment_period_end_week?:number|null; training_site_id:number|null; student_subgroup_id:number|null; session_start_date?:string|null; session_end_date?:string|null; scheduled_dates?:string[]; evaluation_weeks?:EvaluationWeek[]; student:Student; student_subgroup?:{name:string;group?:{name:string}}|null; rotation_block?:{block_code:string;from_week?:number|null;to_week?:number|null;rotation?:{id?:number;name?:string;start_date?:string|null;course?:{id:number;code?:string;name_ar?:string;name_en?:string;assessment_components?:{code:string;max_score:number|string|null;entry_max_score:number|string|null;assessment_frequency?:'weekly'|'period'|null;mini_osce_max_score?:number|string|null;mini_osce_mode?:string;osce_entry_mode?:string|null}[]};academic_year?:{code:string};clinical_period?:{id:number;code:string;name_ar:string;name_en?:string|null;sequence:number}|null}}|null; training_site?:{name_ar:string;name_en?:string|null}|null; department?:{name_ar:string;name_en?:string|null}|null };
export type AttendanceRecord = { student_id:number; status:AttendanceStatus; excuse_note?:string|null; session?:{rotation_block_id:number|null;session_date:string}|null };
export type CriterionScore = { criterion_id:number; code?:string; name_ar?:string; name_en?:string|null; max_score:number; score?:number|null };
export type Assessment = { id:number; student_id:number; student_clinical_assignment_id?:number|null; assessment_rotation_id?:number|null; evaluation_week?:number|null; assessment_kind?:'weekly'|'period'; week_start?:string|null; week_end?:string|null; score:string|number|null; max_score:string|number|null; criteria_scores?:CriterionScore[]|null; status:string; notes?:string|null; return_reason?:string|null; created_at:string; student?:Student; session?:{rotation_block_id:number|null;session_date:string}|null };
export type SupervisorStudentNote = { id:number; supervisor_person_id:number; student_id:number; student_clinical_assignment_id?:number|null; rotation_block_id?:number|null; training_site_id?:number|null; note_date:string; note:string; created_at:string; updated_at:string };
export type MiniOsceScore = { student_id:number;rotation_block_id:number;distribution_version_id?:number|null;score:number|string;max_score:number|string;rotation_id?:number|null;from_week?:number|null;to_week?:number|null };
export type SupervisorWorkSchedule = { training_site_id:number; training_site?:{name_ar:string;name_en?:string|null}|null; valid_from:string|null; valid_until:string|null; days:{day:string;status:string;note?:string|null}[] };
export type UniversityAgendaLecture = {id:number;title:string;starts_at:string;ends_at:string;scheduled_dates:string[];group:{name:string;academic_year?:{code:string}}};
export type Workspace = { supervisor:{full_name_ar:string;full_name_en:string}; assignments:Assignment[]; work_schedules?:SupervisorWorkSchedule[]; university_lectures?:UniversityAgendaLecture[]; university_lecture_notices?:UniversityAgendaLecture[]; attendance_records:AttendanceRecord[]; assessments:Assessment[]; mini_osce_scores?:MiniOsceScore[]; student_notes:SupervisorStudentNote[]; assessment_templates:AssessmentTemplate[]; schedule_configured:boolean };
export type SupervisorGroup = { trainingSites?:Workplace[]; key:string; assignmentId:number; studentAssignmentIds:Record<number,number>; studentAllAssignmentIds:Record<number,number[]>; distributionVersionId:number; rotationId:number|null; rotationBlockId:number|null; rotationBlockIds:number[]; siteId:number|null; courseId:number|null; clinicalEntryMaxScore?:number|null; assessmentFrequency:'weekly'|'period'; miniOsceMaxScore:number;miniOsceMode?:string;miniAssignmentIds?:Record<number,number>; batchYear?:number|null; courseAr:string; courseEn:string; courseCode:string; subgroup:string; group:string; clinicalPeriodAr:string;clinicalPeriodEn:string;periodAr:string;periodEn:string;siteAr:string;siteEn:string;departmentAr:string;departmentEn:string;academicYear:string;startDate:string;endDate:string;scheduledDates:string[];evaluationWeeks:EvaluationWeek[];students:Student[] };

export const workspaceQueryKey = ['supervisor-workspace'] as const;
export const dateValue = (date:Date) => `${date.getFullYear()}-${String(date.getMonth()+1).padStart(2,'0')}-${String(date.getDate()).padStart(2,'0')}`;
export const today = () => dateValue(new Date());
export const groupSiteForDate = (group:SupervisorGroup,date:string,ar:boolean) => {
  const site=group.trainingSites?.find(location=>location.scheduled_dates.includes(date))?.training_site;
  return site?(ar?site.name_ar:site.name_en||site.name_ar):(ar?group.siteAr:group.siteEn);
};
export const clampDate = (group:SupervisorGroup,value:string) => group.startDate&&value<group.startDate?group.startDate:group.endDate&&value>group.endDate?group.endDate:value;
export const normalizeArabicDisplayText = (value:string) => value.normalize('NFKC').replace(/[\u200B-\u200F\u202A-\u202E\u2060-\u206F\uFEFF]/g, '');
export const studentName = (student:Student,ar:boolean) => normalizeArabicDisplayText(ar ? student.full_name_ar : student.full_name_en || student.full_name_ar);
export const groupName = (group:SupervisorGroup,ar:boolean) => `${ar?group.courseAr:group.courseEn} — ${group.group} (${group.subgroup})`;
export const formatDate = (value:string,_ar:boolean) => { const [year,month,day]=String(value).slice(0,10).split('-'); return year&&month&&day?`${day}/${month}/${year}`:String(value); };
export const formatWeekday = (value:string,ar:boolean) => new Intl.DateTimeFormat(ar?'ar-PS':'en-GB',{weekday:'long'}).format(new Date(`${value}T12:00:00`));
export const preferredDate = (dates:string[]) => dates.find(date=>date>=today()) ?? dates.at(-1) ?? '';
export const templateForGroup = (templates:AssessmentTemplate[],group:SupervisorGroup) => {
  const batch=group.batchYear??null;
  const scopes:[[number|null,number|null],[number|null,null],[null,number|null],[null,null]]=[
    [group.courseId,batch],[group.courseId,null],[null,batch],[null,null],
  ];
  for(const [courseId,batchYear] of scopes){
    const match=templates.filter(item=>item.is_active!==false&&(item.course_id??null)===courseId&&(item.batch_year??null)===batchYear)
      .sort((a,b)=>b.version-a.version)[0];
    if(match)return match;
  }
  return undefined;
};
export const templateForStudent = (templates:AssessmentTemplate[], group:SupervisorGroup, student:Student) => templateForGroup(templates, { ...group, batchYear:student.batch_year??null });

export function assessmentForGroup(assessments:Assessment[],group:SupervisorGroup,studentId:number,week:number):Assessment|undefined{
  return assessments.filter(item=>{
    if(item.student_id!==studentId)return false;
    const sameAssignment=group.studentAllAssignmentIds[studentId]?.includes(Number(item.student_clinical_assignment_id));
    if(!sameAssignment)return false;
    if(week!==0)return item.evaluation_week===week;
    return item.assessment_kind==='period';
  })
    .sort((a,b)=>Number(['submitted','approved'].includes(b.status))-Number(['submitted','approved'].includes(a.status)) || b.id-a.id)[0];
}

export function miniOsceForGroup(scores:MiniOsceScore[],group:SupervisorGroup,studentId:number):MiniOsceScore|undefined{
  return scores.find(item=>item.student_id===studentId && item.distribution_version_id===group.distributionVersionId
    && group.rotationBlockIds.includes(item.rotation_block_id));
}

export function supervisorErrorMessage(error:unknown,ar:boolean,fallback:string){
  if(!(error instanceof ApiError))return fallback;
  const first=Object.values(error.errors??{}).flatMap(value=>Array.isArray(value)?value:[value]).find(value=>typeof value==='string');
  const message=String(first??error.message??'');
  if(!ar)return message||fallback;
  if(message.includes('Every student in the selected group'))return 'يجب رصد جميع طلبة المجموعة قبل الإرسال.';
  if(message.includes('already has')||message.includes('مرسل أو معتمد'))return 'يوجد تقييم أسبوعي مرسل أو معتمد مسبقاً ولا يمكن تكراره.';
  return message||fallback;
}

export function groupSupervisorAssignments(assignments:Assignment[], mergeAssessmentPeriods = false):SupervisorGroup[]{
  const map=new Map<string,SupervisorGroup>();
  for(const item of assignments){
    const block=item.rotation_block,rotation=block?.rotation;
    const clinicalEntryMax = rotation?.course?.assessment_components?.find(component=>component.code==='clinical')?.entry_max_score;
    const clinicalComponent = rotation?.course?.assessment_components?.find(component=>component.code==='clinical');
    const periodMode = mergeAssessmentPeriods && clinicalComponent?.assessment_frequency === 'period';
    const anchorBlock = periodMode ? item.assessment_period_block_id ?? item.rotation_block_id : item.rotation_block_id;
    // A subgroup's official register is not split by the students' cohort years.
    const key=[item.distribution_version_id,anchorBlock??'x',item.training_site_id??'x',item.student_subgroup_id??'x'].join('-');
    const fallbackWeeks:EvaluationWeek[]=[];
    if(!(item.evaluation_weeks??[]).length&&rotation?.start_date&&block?.from_week&&block?.to_week){for(let week=Number(block.from_week);week<=Number(block.to_week);week++){const start=new Date(`${String(rotation.start_date).slice(0,10)}T12:00:00`);start.setDate(start.getDate()+(week-1)*7);const end=new Date(start);end.setDate(end.getDate()+6);fallbackWeeks.push({number:week,start_date:dateValue(start),end_date:dateValue(end)});}}
    if(!map.has(key))map.set(key,{key,assignmentId:item.id,studentAssignmentIds:{},studentAllAssignmentIds:{},distributionVersionId:item.distribution_version_id,rotationId:rotation?.id??null,rotationBlockId:anchorBlock,rotationBlockIds:[],siteId:item.training_site_id,courseId:rotation?.course?.id??null,clinicalEntryMaxScore:clinicalEntryMax == null?null:Number(clinicalEntryMax),assessmentFrequency:clinicalComponent?.assessment_frequency==='period'?'period':'weekly',miniOsceMaxScore:Number(clinicalComponent?.mini_osce_max_score??0),miniOsceMode:clinicalComponent?.mini_osce_mode??'legacy',miniAssignmentIds:{},batchYear:item.student.batch_year??null,courseAr:rotation?.course?.name_ar??rotation?.name??'المساق السريري',courseEn:rotation?.course?.name_en??rotation?.name??'Clinical course',courseCode:rotation?.course?.code??'',subgroup:item.student_subgroup?.name??'—',group:item.student_subgroup?.group?.name??item.student_subgroup?.name??'—',clinicalPeriodAr:rotation?.clinical_period?.name_ar??'جدول سنوي',clinicalPeriodEn:rotation?.clinical_period?.name_en??rotation?.clinical_period?.name_ar??'Annual schedule',periodAr:block?.from_week&&block?.to_week?`الأسبوع ${block.from_week}–${block.to_week}`:block?.block_code??'الفترة الحالية',periodEn:block?.from_week&&block?.to_week?`Week ${block.from_week}–${block.to_week}`:block?.block_code??'Current period',siteAr:item.training_site?.name_ar??'غير محدد',siteEn:item.training_site?.name_en??item.training_site?.name_ar??'Not specified',departmentAr:item.department?.name_ar??'غير محدد',departmentEn:item.department?.name_en??item.department?.name_ar??'Not specified',academicYear:rotation?.academic_year?.code??'—',startDate:item.session_start_date??'',endDate:item.session_end_date??'',scheduledDates:item.scheduled_dates??[],evaluationWeeks:(item.evaluation_weeks??[]).length?item.evaluation_weeks!:fallbackWeeks,students:[]});
    const group=map.get(key)!;
    if(item.training_sites?.length){
      group.trainingSites??=[];
      for(const location of item.training_sites){
        const existing=group.trainingSites.find(site=>site.training_site_id===location.training_site_id&&site.days.join()===location.days.join());
        if(existing)existing.scheduled_dates=[...new Set([...existing.scheduled_dates,...location.scheduled_dates])].sort();
        else group.trainingSites.push({...location,scheduled_dates:[...location.scheduled_dates]});
      }
      group.siteAr=[...new Set(group.trainingSites.map(location=>location.training_site.name_ar))].join(' / ');
      group.siteEn=[...new Set(group.trainingSites.map(location=>location.training_site.name_en||location.training_site.name_ar))].join(' / ');
    }
    if(item.mini_osce_eligible)(group.miniAssignmentIds??={})[item.student.id]=item.id;
    if(group.students.length && group.batchYear !== (item.student.batch_year ?? null))group.batchYear=null;
    if(item.rotation_block_id===anchorBlock){group.assignmentId=item.id;group.studentAssignmentIds[item.student.id]=item.id;}
    else group.studentAssignmentIds[item.student.id] ??= item.id;
    (group.studentAllAssignmentIds[item.student.id] ??= []).push(item.id);
    if(item.rotation_block_id != null && !group.rotationBlockIds.includes(item.rotation_block_id))group.rotationBlockIds.push(item.rotation_block_id);
    for(const evaluationWeek of item.evaluation_weeks??fallbackWeeks){if(!group.evaluationWeeks.some(week=>week.number===evaluationWeek.number))group.evaluationWeeks.push(evaluationWeek);}
    group.evaluationWeeks.sort((a,b)=>a.number-b.number);
    if(item.session_start_date && (!group.startDate || item.session_start_date<group.startDate))group.startDate=item.session_start_date;
    if(item.session_end_date && (!group.endDate || item.session_end_date>group.endDate))group.endDate=item.session_end_date;
    group.scheduledDates=[...new Set([...group.scheduledDates,...(item.scheduled_dates??[])])].sort();
    if(!group.students.some(student=>student.id===item.student.id))group.students.push(item.student);
  }
  return [...map.values()];
}
