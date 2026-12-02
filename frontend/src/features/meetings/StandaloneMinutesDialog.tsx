import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { apiFetch } from '@/api/client';
import { useI18n } from '@/i18n/I18nContext';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';

export function StandaloneMinutesDialog({ onClose }: { onClose: () => void }) {
  const { locale } = useI18n(); const ar = locale === 'ar'; const tr = (a:string,e:string) => ar?a:e;
  const queryClient = useQueryClient(); const navigate = useNavigate();
  const [form, setForm] = useState({meeting_type:'',meeting_date:new Date().toLocaleDateString('en-CA'),location:'',chairperson:'',attendees:'',agenda:'',discussion_summary:'',decisions_summary:''});
  const save = useMutation({ mutationFn:()=>apiFetch<{id:number}>('/meetings/minutes',{method:'POST',body:form}), onSuccess: async data => { await queryClient.invalidateQueries({queryKey:['meetings']}); navigate(`/meetings/${data.id}`); onClose(); } });
  const labels:Record<keyof typeof form,string> = {meeting_type:tr('عنوان المحضر','Minutes title'),meeting_date:tr('تاريخ الاجتماع','Meeting date'),location:tr('المكان','Location'),chairperson:tr('رئيس الجلسة','Chairperson'),attendees:tr('الحضور','Attendees'),agenda:tr('جدول الأعمال','Agenda'),discussion_summary:tr('نص المحضر وملخص النقاش','Minutes and discussion'),decisions_summary:tr('القرارات والتوصيات','Decisions and recommendations')};
  const field='mt-1.5 w-full rounded-lg border border-slate-200 px-3 py-2.5 text-sm font-normal outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100';
  return <Modal isOpen onClose={onClose} title={tr('إضافة محضر مستقل','Add standalone minutes')} maxWidth="2xl" footer={<><Button type="button" variant="outline" onClick={onClose}>{tr('إلغاء','Cancel')}</Button><Button type="submit" form="standalone-minutes-form" isLoading={save.isPending}>{tr('حفظ المحضر','Save minutes')}</Button></>}><form id="standalone-minutes-form" className="space-y-4" onSubmit={(event:FormEvent)=>{event.preventDefault();save.mutate();}}>
    <div className="grid gap-3 sm:grid-cols-2">{(['meeting_type','meeting_date','location','chairperson'] as const).map(key=><label key={key} className="text-xs font-bold">{labels[key]}<input required={key==='meeting_type'||key==='meeting_date'} type={key==='meeting_date'?'date':'text'} maxLength={255} value={form[key]} onChange={e=>setForm({...form,[key]:e.target.value})} className={field}/></label>)}</div>
    {(['attendees','agenda','discussion_summary','decisions_summary'] as const).map(key=><label key={key} className="block text-xs font-bold">{labels[key]}<textarea rows={key==='discussion_summary'?6:2} required={key==='discussion_summary'&&!form.decisions_summary.trim()} maxLength={10000} value={form[key]} onChange={e=>setForm({...form,[key]:e.target.value})} className={field}/></label>)}
    {save.isError&&<p role="alert" className="text-sm text-red-700">{save.error.message}</p>}
  </form></Modal>;
}
