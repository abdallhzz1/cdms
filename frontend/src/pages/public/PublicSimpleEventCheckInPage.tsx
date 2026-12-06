import { useEffect, useState, type FormEvent } from 'react';
import { useParams } from 'react-router-dom';
import { useMutation, useQuery } from '@tanstack/react-query';
import { CalendarDays, CheckCircle2, MapPin } from 'lucide-react';
import { apiFetch, ApiError } from '@/api/client';
import { useI18n } from '@/i18n/I18nContext';

type Event = { title_ar: string; title_en: string; location_ar: string; location_en: string; starts_at: string; check_in_enabled: boolean; device_status?: 'available' | 'registered' | 'voided' };

export function PublicSimpleEventCheckInPage() {
  const { publicId } = useParams();
  const { locale, setLocale } = useI18n();
  const ar = locale === 'ar'; const tr = (a: string, e: string) => ar ? a : e;
  const path = `/public/student-events/simple/${publicId}`;
  const event = useQuery({ queryKey: ['simple-event-check-in', publicId], queryFn: () => apiFetch<Event>(path), retry: false, refetchInterval: 15_000 });
  const [type, setType] = useState<'student' | 'guest' | 'staff'>('student');
  const [name, setName] = useState(''); const [number, setNumber] = useState('');
  const [year, setYear] = useState('');
  const [phone, setPhone] = useState(''); const [workplace, setWorkplace] = useState('');
  const save = useMutation({ mutationFn: () => apiFetch<{ recorded: boolean; already_recorded: boolean }>(path, {
    method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' },
    body: { attendee_type: type, name: name.trim(), ...(type === 'student' ? { university_number: number.trim(), academic_level: year } : { phone: phone.trim(), workplace: workplace.trim() || null }) },
  }), onError: error => { if (error instanceof ApiError && error.status === 422) void event.refetch(); } });
  useEffect(() => { setType('student'); setName(''); setNumber(''); setPhone(''); setWorkplace(''); setYear(''); save.reset(); }, [publicId, save.reset]);
  const submit = (e: FormEvent) => { e.preventDefault(); if (!save.isPending) save.mutate(); };
  const field = 'mt-1.5 min-h-12 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-base outline-none focus:border-teal-700';
  const failure = (error: unknown) => error instanceof ApiError
    ? String(Object.values(error.errors).flat().find(value => typeof value === 'string') ?? error.message)
    : tr('تعذر الاتصال. حاول مرة أخرى.', 'Could not connect. Please try again.');
  return <main dir={ar ? 'rtl' : 'ltr'} className="min-h-dvh bg-slate-50 px-4 py-6 text-slate-900 sm:py-12">
    <div className="mx-auto max-w-md space-y-4">
      <header className="flex items-center justify-between gap-3"><p className="text-xs font-bold text-teal-900">{tr('كلية الطب · جامعة الخليل', 'College of Medicine · Hebron University')}</p><button type="button" aria-label={tr('Switch to English', 'التبديل للعربية')} onClick={() => setLocale(ar ? 'en' : 'ar')} className="min-h-11 min-w-11 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold">{ar ? 'EN' : 'عربي'}</button></header>
      <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        {event.isPending ? <p role="status" className="py-8 text-center text-sm text-slate-500">{tr('جارٍ تحميل الفعالية…', 'Loading event…')}</p> : event.isError ? <div className="space-y-4"><p role="alert" className="text-sm leading-7 text-rose-800">{event.error instanceof ApiError && event.error.status === 404 ? tr('رابط الحضور غير متاح لهذه الفعالية.', 'This event check-in link is not available.') : failure(event.error)}</p><button type="button" onClick={() => void event.refetch()} className="min-h-11 rounded-xl border border-slate-200 px-4 text-sm font-bold">{tr('إعادة المحاولة', 'Retry')}</button></div> : event.data && <>
          <p className="text-xs font-bold text-teal-700">{tr('حضور الفعالية', 'Event check-in')}</p><h1 className="mt-2 break-words text-xl font-black leading-8">{ar ? event.data.title_ar : event.data.title_en}</h1>
          <div className="mt-3 space-y-2 text-xs leading-5 text-slate-500"><p className="flex items-start gap-2"><CalendarDays className="h-4 w-4 shrink-0" />{new Intl.DateTimeFormat(ar ? 'ar-PS' : 'en-GB', { timeZone: 'Asia/Hebron', dateStyle: 'medium', timeStyle: 'short' }).format(new Date(event.data.starts_at))}</p><p className="flex items-start gap-2"><MapPin className="h-4 w-4 shrink-0" />{ar ? event.data.location_ar : event.data.location_en}</p></div>
          {event.data.device_status === 'voided' ? <p role="status" className="mt-6 rounded-xl bg-rose-50 p-4 text-center text-sm leading-7 text-rose-800">{tr('أُلغي تسجيل الحضور من هذا الجهاز. يرجى مراجعة منظّم الفعالية.', 'The check-in from this browser was voided. Please contact the event organizer.')}</p> : save.isSuccess || event.data.device_status === 'registered' ? <div role="status" className="mt-6 rounded-xl bg-teal-50 p-5 text-center text-teal-900"><CheckCircle2 className="mx-auto h-8 w-8" /><h2 className="mt-3 font-bold">{!save.isSuccess ? tr('تم تسجيل الحضور من هذا الجهاز لهذه الفعالية', 'This browser has already checked in to this event') : save.data.already_recorded ? tr('حضورك مسجّل مسبقًا', 'You are already checked in') : tr('تم تسجيل حضورك بنجاح', 'Your attendance is recorded')}</h2></div> : !event.data.check_in_enabled ? <p role="status" className="mt-6 rounded-xl bg-slate-50 p-4 text-center text-sm leading-7 text-slate-600">{tr('تسجيل الحضور مغلق حاليًا.', 'Check-in is currently closed.')}</p> : <form onSubmit={submit} className="mt-5 space-y-4">
            <div role="group" aria-label={tr('صفة الحاضر', 'Attendee type')} className="grid grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1">{(['student', 'staff', 'guest'] as const).map(value => <button key={value} type="button" disabled={save.isPending} aria-pressed={type === value} onClick={() => { setType(value); save.reset(); }} className={`min-h-11 rounded-lg px-1.5 py-2 text-xs font-bold sm:text-sm ${type === value ? 'bg-teal-800 text-white' : 'text-slate-600'}`}>{value === 'student' ? tr('طالب', 'Student') : value === 'staff' ? tr('موظف الجامعة', 'University staff') : tr('ضيف خارجي', 'Guest')}</button>)}</div>
            <label className="block text-sm font-bold">{tr('الاسم الكامل', 'Full name')}<input disabled={save.isPending} required minLength={2} maxLength={150} autoComplete="name" value={name} onChange={e => setName(e.target.value)} className={field} /></label>
            {type === 'student' ? <><label className="block text-sm font-bold">{tr('الرقم الجامعي', 'University number')}<input disabled={save.isPending} required inputMode="numeric" pattern="[0-9٠-٩۰-۹]{4,20}" maxLength={20} dir="ltr" value={number} onChange={e => setNumber(e.target.value)} className={field} /></label>
              <label className="block text-sm font-bold">{tr('السنة الدراسية', 'Academic year')}<select required disabled={save.isPending} value={year} onChange={e => setYear(e.target.value)} className={field}><option value="">{tr('اختر السنة', 'Select year')}</option>{(['first','second','third','fourth','fifth','sixth'] as const).map((value, index) => <option key={value} value={value}>{ar ? ['الأولى','الثانية','الثالثة','الرابعة','الخامسة','السادسة'][index] : `Year ${index + 1}`}</option>)}</select></label>
            </> : <>
              <label className="block text-sm font-bold">{tr('رقم الهاتف', 'Phone number')}<input disabled={save.isPending} required type="tel" maxLength={32} autoComplete="tel" dir="ltr" value={phone} onChange={e => setPhone(e.target.value)} className={field} /></label>
              <label className="block text-sm font-bold">{type === 'staff' ? tr('الكلية أو القسم (اختياري)', 'Faculty or department (optional)') : tr('جهة العمل (اختياري)', 'Workplace (optional)')}<input disabled={save.isPending} maxLength={255} autoComplete="organization" value={workplace} onChange={e => setWorkplace(e.target.value)} className={field} /></label>
            </>}
            {save.isError && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-sm leading-6 text-rose-800">{failure(save.error)}</p>}
            <p className="text-xs leading-6 text-slate-500">{tr('التسجيل لشخص واحد فقط من هذا الجهاز لكل فعالية.', 'One person can check in per event from this browser.')}</p>
            <button type="submit" disabled={save.isPending} className="min-h-12 w-full rounded-xl bg-teal-800 px-4 text-sm font-bold text-white disabled:opacity-50">{save.isPending ? tr('جارٍ التسجيل…', 'Saving…') : tr('تسجيل الحضور', 'Check in')}</button>
          </form>}
        </>}
      </section>
    </div>
  </main>;
}
