import { useState } from 'react';
import { ExternalLink, Mail } from 'lucide-react';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';
import { useI18n } from '@/i18n/I18nContext';
import { gmailBccNeedsPaste, gmailComposeUrl } from '@/pages/studentEmail';

export function staffEmailRecipients(addresses: (string | null | undefined)[]): string[] {
  const unique = new Map<string, string>();
  for (const address of addresses) {
    const email = address?.trim() ?? '';
    if (/^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$/.test(email) && !unique.has(email.toLowerCase())) unique.set(email.toLowerCase(), email);
  }
  return [...unique.values()];
}

/** Opens a draft only; sending remains an explicit action inside Gmail. */
export function StaffBulkEmailAction({ addresses, audience }: { addresses: (string | null | undefined)[]; audience: 'supervisors' | 'heads' }) {
  const { locale } = useI18n(); const ar = locale === 'ar'; const tr = (a:string,e:string) => ar?a:e;
  const [open, setOpen] = useState(false);
  const [copy, setCopy] = useState<{addresses:string;ok:boolean} | null>(null);
  const emails = staffEmailRecipients(addresses);
  const joined = emails.join(',');
  const needsPaste = gmailBccNeedsPaste(emails);
  const title = audience === 'supervisors' ? tr('مراسلة جميع المشرفين','Email all supervisors') : tr('مراسلة جميع رؤساء الأقسام','Email all department heads');
  const className = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-teal-200 bg-white px-3 py-2 text-xs font-bold text-teal-800 hover:bg-teal-50';
  const icon = <Mail className="h-4 w-4 shrink-0"/>;
  function copyAddresses() {
    if (!navigator.clipboard?.writeText) { setCopy({addresses:joined,ok:false}); return; }
    navigator.clipboard.writeText(joined).then(()=>setCopy({addresses:joined,ok:true})).catch(()=>setCopy({addresses:joined,ok:false}));
  }
  if (!emails.length) return <Button variant="outline" disabled aria-label={title} title={tr('لا توجد عناوين بريد صالحة.','No valid email addresses.')}>{icon}<span className="ms-2">{tr('مراسلة الجميع','Email everyone')}</span></Button>;
  if (!needsPaste) return <a className={className} aria-label={title} title={`${title} — ${emails.length}`} href={gmailComposeUrl({bcc:emails})} target="_blank" rel="noopener noreferrer">{icon}{tr('مراسلة الجميع','Email everyone')}</a>;
  return <>
    <button type="button" className={className} aria-label={title} onClick={()=>setOpen(true)}>{icon}{tr('مراسلة الجميع','Email everyone')}</button>
    <Modal isOpen={open} onClose={()=>setOpen(false)} title={title} maxWidth="lg" footer={<a href={gmailComposeUrl()} target="_blank" rel="noopener noreferrer" onClick={copyAddresses} className={className}><ExternalLink className="h-4 w-4"/>{tr('نسخ وفتح Gmail','Copy & open Gmail')}</a>}>
      <div className="space-y-3 text-sm leading-6 text-slate-700">
        <p><strong>{emails.length}</strong> {tr('عنوانًا جاهزًا. القائمة أكبر من سعة رابط Gmail؛ اضغط «نسخ وفتح Gmail»، ثم الصق العناوين في BCC.','addresses ready. This list exceeds Gmail link capacity. Choose “Copy & open Gmail”, then paste the addresses into Bcc.')}</p>
        {copy?.addresses === joined && <p role={copy.ok?'status':'alert'}>{copy.ok?tr('تم نسخ جميع العناوين. الصقها في BCC داخل Gmail.','All addresses copied. Paste them into Gmail Bcc.'):tr('تعذر النسخ التلقائي؛ انسخ العناوين من الحقل أدناه.','Automatic copying failed; copy the addresses from the field below.')}</p>}
        <textarea readOnly value={joined} dir="ltr" onFocus={e=>e.target.select()} aria-label={tr('العناوين للنسخ','Addresses to copy')} className="h-28 w-full rounded-xl border border-slate-200 p-3 text-xs"/>
      </div>
    </Modal>
  </>;
}
