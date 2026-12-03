import type { MouseEvent, ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { Mail, Pencil, Trash2 } from 'lucide-react';
import { useI18n } from '@/i18n/I18nContext';
import { gmailComposeUrl } from '@/pages/studentEmail';

type Props = {
  id:string|number; name:string; number:string; photo?:string|null; level:string; group?:string|null;
  registered:boolean; email:string|null; canEdit:boolean; canDelete:boolean; surveyStatus:ReactNode;
  onEdit:(event:MouseEvent<HTMLButtonElement>)=>void; onDelete:(event:MouseEvent<HTMLButtonElement>)=>void;
};
export function StudentDirectoryMobileRow(props:Props) {
  const {locale}=useI18n(); const ar=locale==='ar'; const tr=(a:string,e:string)=>ar?a:e;
  return <article className="student-directory-row">
    <Link to={`/students/${props.id}`} className="student-directory-row-profile" aria-label={`${tr('فتح ملف الطالب','Open student profile')} ${props.name}`}>
      <span className="student-directory-avatar" aria-hidden="true">{props.name.slice(0,1)}{props.photo&&<img src={props.photo} alt="" loading="lazy" decoding="async" onError={e=>{e.currentTarget.style.display='none';}}/>}</span>
      <div className="student-directory-row-info"><h3 title={props.name}>{props.name}</h3><p className="student-directory-number" dir="ltr">{props.number}</p><div className="student-directory-row-meta"><span>{props.level}</span>{props.group&&<b dir="auto">{props.group}</b>}<span className={props.registered?'student-directory-registered':'student-directory-unregistered'}>{props.registered?tr('مسجل','Registered'):tr('غير مسجل','Unregistered')}</span></div>{props.surveyStatus&&<div className="student-directory-survey-status">{props.surveyStatus}</div>}</div>
    </Link>
    <div className="student-directory-row-actions">
      {props.email?<a href={gmailComposeUrl({to:props.email})} target="_blank" rel="noopener noreferrer" aria-label={`${tr('مراسلة الطالب','Email student')} ${props.name}`} title={tr('فتح رسالة في Gmail','Open Gmail draft')}><Mail/></a>:<button disabled aria-label={tr('لا يوجد بريد','No email')} title={tr('لا يوجد بريد','No email')}><Mail/><span className="sr-only">{tr('لا يوجد بريد','No email')}</span></button>}
      {props.canEdit&&<button type="button" onClick={props.onEdit} aria-label={tr('تعديل بيانات الطالب','Edit student')} title={tr('تعديل بيانات الطالب','Edit student')}><Pencil/></button>}
      {props.canDelete&&<button type="button" className="student-directory-delete" onClick={props.onDelete} aria-label={tr('حذف الطالب','Delete student')} title={tr('حذف الطالب','Delete student')}><Trash2/></button>}
    </div>
  </article>;
}
