import { useState, type ReactNode } from 'react';
import { Search, SlidersHorizontal, X } from 'lucide-react';
import { useI18n } from '@/i18n/I18nContext';

type Cohort = {value:string;label_ar:string;label_en:string};
type Survey = {id:number;title:string};
type Props = {
  cohorts:Cohort[]; level:string; onLevel:(value:string)=>void;
  search:string; onSearch:(value:string)=>void; onClearSearch:()=>void;
  groups:string[]; group:string; onGroup:(value:string)=>void;
  gender:string; onGender:(value:string)=>void;
  perPage:string; onPerPage:(value:string)=>void; count:number;
  surveys:Survey[]; survey:string; onSurvey:(value:string)=>void;
  participation:string; onParticipation:(value:string)=>void; onSurveySummary:()=>void;
  scopeNotice:ReactNode;
};

export function StudentDirectoryToolbar(props:Props) {
  const {locale}=useI18n(); const ar=locale==='ar'; const tr=(a:string,e:string)=>ar?a:e;
  const [expanded,setExpanded]=useState(false);
  const active=[props.group,props.gender,props.survey].filter(Boolean).length;
  return <section className="student-directory-toolbar" aria-label={tr('البحث والتصنيف','Search and filters')}>
    <div className="student-directory-searchline">
      <div className="student-directory-search"><Search aria-hidden="true" className="h-4 w-4"/><input value={props.search} onChange={e=>props.onSearch(e.target.value)} aria-label={tr('البحث في دليل الطلبة','Search student directory')} placeholder={tr('اسم الطالب أو رقمه الجامعي','Student name or university ID')}/>{props.search&&<button type="button" onClick={props.onClearSearch} aria-label={tr('مسح البحث','Clear search')}><X className="h-4 w-4"/></button>}</div>
      <button type="button" className="student-directory-filter-toggle" aria-label={tr('الفلاتر','Filters')} aria-expanded={expanded} aria-controls="student-directory-filters" onClick={()=>setExpanded(value=>!value)}><SlidersHorizontal className="h-4 w-4"/>{active>0&&<span>{active}</span>}</button>
    </div>
    <div className="student-directory-cohortline">
      <select value={props.level} onChange={e=>props.onLevel(e.target.value)} aria-label={tr('تصنيف حسب الدفعة','Filter by cohort')} className="student-directory-cohort-select" disabled={!props.cohorts.length}>{props.cohorts.map(item=><option key={item.value} value={item.value}>{ar?item.label_ar:item.label_en}</option>)}</select>
      <div className="student-directory-cohort-tabs">{props.cohorts.map(item=><button key={item.value} type="button" aria-pressed={props.level===item.value} onClick={()=>props.onLevel(item.value)}>{ar?item.label_ar:item.label_en}</button>)}</div>
      <span className="student-directory-count">{tr('المعروض:','Shown:')} <b>{props.count}</b></span>
    </div>
    <div id="student-directory-filters" className="student-directory-extra-filters" data-expanded={expanded}>
      <label>{tr('المجموعة الرئيسية','Main group')}<select value={props.group} onChange={e=>props.onGroup(e.target.value)} aria-label={tr('تصنيف حسب المجموعة الرئيسية','Filter by main group')}><option value="">{tr('كل المجموعات الرئيسية','All main groups')}</option>{props.groups.map(item=><option key={item} value={item}>{item}</option>)}</select></label>
      <label>{tr('الجنس','Gender')}<select value={props.gender} onChange={e=>props.onGender(e.target.value)} aria-label={tr('تصنيف حسب الجنس','Filter by gender')}><option value="">{tr('كل الطلبة','All genders')}</option><option value="female">{tr('الطالبات','Female')}</option><option value="male">{tr('الطلاب','Male')}</option><option value="unspecified">{tr('غير محدد','Unspecified')}</option></select></label>
      {props.surveys.length>0&&<label>{tr('متابعة استبيان','Survey participation')}<select value={props.survey} onChange={e=>props.onSurvey(e.target.value)}><option value="">{tr('بدون تصنيف استبيان','No survey filter')}</option>{props.surveys.map(item=><option key={item.id} value={item.id}>{item.title}</option>)}</select></label>}
      {props.survey&&<><label>{tr('حالة المشاركة','Participation')}<select value={props.participation} onChange={e=>props.onParticipation(e.target.value)}><option value="">{tr('الكل','All')}</option><option value="completed">{tr('أجاب','Completed')}</option><option value="pending">{tr('لم يجب','Pending')}</option></select></label><button type="button" onClick={props.onSurveySummary} className="student-directory-text-action">{tr('ملخص الدفعات','Cohort summary')}</button></>}
      <label>{tr('عدد الصفوف','Rows per page')}<select value={props.perPage} onChange={e=>props.onPerPage(e.target.value)}>{['25','50','100','200'].map(value=><option key={value} value={value}>{value}</option>)}</select></label>
      {active>0&&<button type="button" className="student-directory-text-action" onClick={()=>{props.onGroup('');props.onGender('');props.onSurvey('');props.onParticipation('');}}>{tr('مسح الفلاتر','Clear filters')}</button>}
    </div>
    {props.scopeNotice}
  </section>;
}
