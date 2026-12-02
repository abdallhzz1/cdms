import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, apiFetch, apiFetchEnvelope } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { MessageSquare } from 'lucide-react';

type Note = { id: number; body: string; author: string | null; created_at: string };
export type AbsenceNoteRecord = { record_id?: number | null; record_type?: 'clinical' | 'university'; absence_notes_count?: number; status: string | null };

export function AttendanceAbsenceNotes({ day }: { day: AbsenceNoteRecord }) {
  const { can } = useAuth();
  const { t, locale } = useI18n();
  const label = (key: string) => t(`attendance.absenceNotes.${key}`);
  const client = useQueryClient();
  const [open, setOpen] = useState(false);
  const [body, setBody] = useState('');
  const [page, setPage] = useState(1);
  const canAdd = day.status === 'absent' && can('attendance.note');
  const url = `/attendance-records/${day.record_type}/${day.record_id}/absence-notes`;
  const queryKey = ['attendance-absence-notes', day.record_type, day.record_id];
  const query = useQuery({ queryKey: [...queryKey, page], queryFn: () => apiFetchEnvelope<Note[]>(`${url}?page=${page}`), enabled: open && Boolean(day.record_id && day.record_type) });
  const save = useMutation({
    mutationFn: () => apiFetch<Note>(url, { method: 'POST', body: { body: body.trim() } }),
    onSuccess: async () => {
      setBody(''); setPage(1);
      await Promise.all([client.invalidateQueries({ queryKey }), client.invalidateQueries({ queryKey: ['attendance-review-group'] }), client.invalidateQueries({ queryKey: ['attendance-period-register'] })]);
    },
  });
  const count = Number(query.data?.meta.total ?? day.absence_notes_count ?? 0);
  const error = (value: unknown) => value instanceof ApiError ? value.message : label('failed');
  if (!day.record_id || !day.record_type || (!canAdd && !count)) return null;
  return <div className="mt-3 border-t border-slate-100 pt-2">
    <button type="button" aria-expanded={open} onClick={() => setOpen(value => !value)} className="inline-flex min-h-11 items-center gap-2 rounded-lg px-2 text-xs font-bold text-teal-800 hover:bg-teal-50">
      <MessageSquare className="h-4 w-4" />{count ? `${label('title')} (${count})` : label('add')}
    </button>
    {open && <section aria-label={label('title')} className="space-y-3 pt-2">
      {query.isLoading ? <p role="status" className="text-slate-500">{label('loading')}</p> : query.isError ? <p role="alert" className="text-red-700">{error(query.error)} <button type="button" className="min-h-11 px-2 underline" onClick={() => query.refetch()}>{label('retry')}</button></p> : <>
        {query.data?.data.map(note => <article key={note.id} className="rounded-lg bg-slate-50 p-3">
          <header className="flex flex-wrap items-center justify-between gap-2 text-[11px] leading-6 text-slate-500"><b>{note.author || label('unavailable')}</b><time dateTime={note.created_at}>{new Date(note.created_at).toLocaleString(locale === 'ar' ? 'ar-PS' : 'en-GB', { dateStyle: 'short', timeStyle: 'short' })}</time></header>
          <p dir="auto" className="mt-1 whitespace-pre-wrap break-words text-sm leading-7 text-slate-700">{note.body}</p>
        </article>)}
        {!count && <p className="text-slate-500">{label('empty')}</p>}
        {Number(query.data?.meta.last_page) > 1 && <nav className="flex items-center justify-between gap-2"><button type="button" className="min-h-11 rounded-lg border px-3 disabled:opacity-40" disabled={page === 1 || query.isFetching} onClick={() => setPage(value => value - 1)}>{label('previous')}</button><bdi dir="ltr">{page} / {Number(query.data?.meta.last_page)}</bdi><button type="button" className="min-h-11 rounded-lg border px-3 disabled:opacity-40" disabled={page >= Number(query.data?.meta.last_page) || query.isFetching} onClick={() => setPage(value => value + 1)}>{label('next')}</button></nav>}
      </>}
      {canAdd && <form className="space-y-2" onSubmit={event => { event.preventDefault(); if (body.trim() && !save.isPending) save.mutate(); }}>
        <label className="block text-xs font-bold text-slate-700">{label('note')}<textarea dir="auto" value={body} onChange={event => setBody(event.target.value)} required maxLength={2000} rows={3} style={{ fontSize: 16 }} className="mt-2 w-full resize-y rounded-xl border border-slate-200 bg-white p-3 leading-7" /></label>
        <p className="text-xs leading-6 text-slate-500">{label('hint')}</p>
        {save.isError && <p role="alert" className="text-xs leading-6 text-red-700">{error(save.error)}</p>}
        <button type="submit" disabled={!body.trim() || save.isPending} className="min-h-11 rounded-xl bg-teal-700 px-4 text-xs font-bold text-white disabled:opacity-40">{label(save.isPending ? 'saving' : 'save')}</button>
      </form>}
    </section>}
  </div>;
}
