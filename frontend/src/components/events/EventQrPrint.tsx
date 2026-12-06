import { useState } from 'react';
import { createPortal } from 'react-dom';
import { Printer } from 'lucide-react';
import letterhead from '@/assets/branding/clinical-letterhead.png';

export function EventQrPrint({ title, location, date, image, url, ar }: { title: string; location: string; date: string; image: string; url: string; ar: boolean }) {
  const [headReady, setHeadReady] = useState(false); const [qrReady, setQrReady] = useState(false);
  return <>
    <button type="button" disabled={!headReady || !qrReady} onClick={() => window.print()} className="mx-auto mb-4 inline-flex min-h-11 items-center gap-2 rounded-xl border border-teal-200 bg-white px-4 py-2 text-xs font-bold text-teal-900 disabled:opacity-40"><Printer className="h-4 w-4" />{ar ? 'طباعة الرمز الثابت' : 'Print fixed QR'}</button>
    {createPortal(<div className="event-qr-paper" dir={ar ? 'rtl' : 'ltr'}>
      <style>{`.event-qr-paper{display:none}@media print{@page{size:A4 portrait;margin:16mm}html,body{background:#fff!important;height:auto!important;overflow:visible!important;margin:0!important}body>*:not(.event-qr-paper){display:none!important}.event-qr-paper{display:block!important;font-family:Arial,sans-serif!important;text-align:center;color:#000!important;break-inside:avoid}.event-qr-paper .letterhead{width:100%;height:auto;max-height:42mm;object-fit:contain}.event-qr-paper h1{font-size:22pt;line-height:1.4;margin:8mm 0 4mm}.event-qr-paper p{font-size:12pt;line-height:1.8;margin:2mm 0}.event-qr-paper .code{display:block;width:108mm;height:108mm;margin:8mm auto}.event-qr-paper .link{font-size:9pt;overflow-wrap:anywhere;direction:ltr;margin-top:8mm}}`}</style>
      <img className="letterhead" src={letterhead} onLoad={() => setHeadReady(true)} alt="Hebron University · College of Medicine · Clinical Department" />
      <h1 style={{ fontSize: title.length > 150 ? '16pt' : title.length > 80 ? '18pt' : '22pt' }}>{title}</h1><p>{date}</p><p>{location}</p><img className="code" src={image} onLoad={() => setQrReady(true)} alt={ar ? 'رمز حضور الفعالية الثابت' : 'Fixed event attendance QR'} />
      <p>{ar ? 'امسح الرمز وسجّل حضورك' : 'Scan the code to check in'}</p><p className="link">{url}</p>
    </div>, document.body)}
  </>;
}
