import { useEffect, useState } from 'react';
import { ZoomIn } from 'lucide-react';
import { Link } from 'react-router-dom';
import { Modal } from './Modal';

type Props = {
  photoUrl?: string | null;
  name: string;
  subtitle?: string | null;
  enlargeLabel: string;
  profileHref?: string;
  profileLabel?: string;
  noPhotoLabel?: string;
  size?: 'sm' | 'md';
  shape?: 'rounded' | 'circle';
  loading?: 'eager' | 'lazy';
};

export function ProfilePhotoLightbox({ photoUrl, name, subtitle, enlargeLabel, profileHref, profileLabel, noPhotoLabel = 'No photo is available for this student.', size = 'md', shape = 'rounded', loading = 'eager' }: Props) {
  const [open, setOpen] = useState(false);
  const [failed, setFailed] = useState(false);
  useEffect(() => setFailed(false), [photoUrl]);
  const photo = photoUrl && !failed ? photoUrl : null;
  const sizeClass = `${size === 'sm' ? 'h-9 w-9' : 'h-10 w-10'} ${shape === 'circle' ? 'rounded-full' : 'rounded-xl'}`;

  return <>
    <button type="button" onClick={() => setOpen(true)} aria-label={enlargeLabel} title={enlargeLabel} className={`group relative grid shrink-0 place-items-center overflow-hidden border border-slate-200 ${photo?'bg-white':'border-teal-100 bg-teal-50 text-xs font-black text-teal-700'} ${sizeClass}`}>
      {photo?<><img src={photo} alt={name} loading={loading} onError={() => setFailed(true)} className="h-full w-full object-cover" /><span className="absolute inset-0 hidden place-items-center bg-white/80 text-teal-700 group-hover:grid"><ZoomIn className="h-4 w-4" /></span></>:name.trim().charAt(0)||'—'}
    </button>
    <Modal isOpen={open} onClose={() => setOpen(false)} title={name} maxWidth="lg" backdropTone="light">
      <div className="space-y-3">
        {subtitle && <p dir="ltr" className="text-center font-mono text-xs font-bold text-slate-500">{subtitle}</p>}
        {photo?<div className="flex min-h-64 items-center justify-center rounded-2xl border border-slate-200 bg-white p-3 shadow-sm"><img src={photo} alt={name} className="max-h-[65vh] max-w-full rounded-xl object-contain" /></div>:<p className="rounded-xl bg-slate-50 p-5 text-center text-sm text-slate-500">{noPhotoLabel}</p>}
        {profileHref&&<Link to={profileHref} onClick={()=>setOpen(false)} className="flex min-h-11 items-center justify-center rounded-xl bg-teal-800 px-4 text-sm font-bold text-white hover:bg-teal-900">{profileLabel||'Open student profile'}</Link>}
      </div>
    </Modal>
  </>;
}
