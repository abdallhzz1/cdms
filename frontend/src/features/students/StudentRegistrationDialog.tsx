import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiFetch, ApiError } from '@/api/client';
import { useI18n } from '@/i18n/I18nContext';
import { Modal } from '@/components/ui/Modal';
import { Button } from '@/components/ui/Button';
import { LoadingState } from '@/components/ui/LoadingState';
import { ErrorState } from '@/components/ui/ErrorState';

type Cohort = {value:string;label_ar:string;label_en:string};
type Preview = {total_count:number;registered_count:number;unregistered_count:number;change_count:number;version:string};
export function StudentRegistrationDialog({cohorts,initialLevel,onClose}:{cohorts:Cohort[];initialLevel:string;onClose:()=>void}) {
  const {locale}=useI18n(); const ar=locale==='ar'; const tr=(a:string,e:string)=>ar?a:e;
  const queryClient=useQueryClient();
  const [level,setLevel]=useState(cohorts.some(item=>item.value===initialLevel)?initialLevel:'');
  const [status,setStatus]=useState('registered');
  const [result,setResult]=useState<number|null>(null);
  const [error,setError]=useState('');
  const allowed=cohorts.some(item=>item.value===level);
  const preview=useQuery({queryKey:['student-registration-preview',level,status],queryFn:()=>apiFetch<Preview>(`/students/registration-status/preview?${new URLSearchParams({academic_level:level,status})}`),enabled:allowed,staleTime:0,refetchOnWindowFocus:false});
  const action=useMutation({mutationFn:()=>apiFetch<{updated_count:number}>('/students/registration-status',{method:'PUT',body:{academic_level:level,status,version:preview.data!.version}}),onSuccess:async response=>{
    setResult(response.updated_count);setError('');
    await Promise.all(['directory','student','group-registration-cycles','report-center-summary','report-center-preview','student-email-recipients'].map(key=>queryClient.invalidateQueries({queryKey:[key]})));
  },onError:async failure=>{setError(failure.message);if(failure instanceof ApiError&&failure.errors.version)await preview.refetch();}});
  const close=()=>{if(!action.isPending)onClose();};
  const statusLabel=status==='registered'?tr('مسجل','Registered'):tr('غير مسجل','Unregistered');
  const field='mt-1.5 h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100';
  return <Modal isOpen onClose={close} title={tr('تغيير حالة تسجيل الدفعة','Change cohort registration status')} maxWidth="lg" footer={<><Button variant="outline" onClick={close} disabled={action.isPending}>{result===null?tr('إلغاء','Cancel'):tr('إغلاق','Close')}</Button>{result===null&&<Button onClick={()=>action.mutate()} isLoading={action.isPending} disabled={!allowed||preview.isFetching||preview.isError||!preview.data?.change_count}>{tr('تأكيد التغيير','Confirm change')}</Button>}</>}>
    {result!==null?<p role="status" className="rounded-xl bg-teal-50 p-4 text-sm font-bold text-teal-900">{tr('تم تحديث حالة التسجيل لـ','Registration status updated for ')} {result} {tr('طالب إلى','students to')} «{statusLabel}».</p>:<div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2"><label className="text-xs font-bold">{tr('الدفعة','Cohort')}<select aria-label={tr('دفعة تعديل التسجيل','Registration cohort')} value={level} disabled={action.isPending} onChange={e=>{setLevel(e.target.value);setError('');}} className={field}><option value="">{tr('اختر الدفعة','Choose cohort')}</option>{cohorts.map(item=><option key={item.value} value={item.value}>{ar?item.label_ar:item.label_en}</option>)}</select></label>
      <label className="text-xs font-bold">{tr('الحالة المطلوبة','New status')}<select value={status} disabled={action.isPending} onChange={e=>{setStatus(e.target.value);setError('');}} className={field}><option value="registered">{tr('مسجل','Registered')}</option><option value="unregistered">{tr('غير مسجل','Unregistered')}</option></select></label></div>
      {allowed&&(preview.isPending?<LoadingState/>:preview.isError?<ErrorState onRetry={()=>preview.refetch()}/>:preview.data&&<section className="space-y-2 rounded-xl border border-slate-200 p-4 text-sm"><p>{tr('إجمالي طلبة الدفعة ضمن صلاحياتك:','Total cohort students within your access:')} <strong>{preview.data.total_count}</strong></p><p>{tr('مسجل:','Registered:')} {preview.data.registered_count} — {tr('غير مسجل:','Unregistered:')} {preview.data.unregistered_count}</p><p className="border-t border-slate-200 pt-3 font-bold text-teal-900">{preview.data.change_count?tr(`سيتم تحويل ${preview.data.change_count} طالب إلى «${statusLabel}».`,`${preview.data.change_count} students will be changed to “${statusLabel}”.`):tr('جميع الطلبة بالحالة المطلوبة بالفعل.','All students already have this status.')}</p></section>)}
      <p className="text-xs leading-6 text-slate-500">{tr('يشمل التغيير الدفعة المختارة ضمن صلاحياتك، بما فيها الطلبة في بقية الصفحات. البحث والفلاتر في الدليل لا تحصر هذه العملية.','This changes the selected cohort within your access, including other pages. Directory search and filters do not limit this operation.')}</p>
      {error&&<p role="alert" className="text-sm text-red-700">{error}</p>}
    </div>}
  </Modal>;
}
