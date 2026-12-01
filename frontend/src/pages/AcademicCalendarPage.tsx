import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Download, Pencil, Plus, X } from 'lucide-react';
import { ApiError, apiFetch, apiFetchEnvelope, downloadApiFile } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { Button } from '@/components/ui/Button';
import './AcademicCalendarPage.css';

type Level = 'third' | 'fourth' | 'fifth' | 'sixth';
type Status = 'planned' | 'active' | 'closed';
const levels: Level[] = ['third', 'fourth', 'fifth', 'sixth'];
const semesterFields = ['semester1_start', 'semester1_end', 'semester2_start', 'semester2_end', 'summer_start', 'summer_end'] as const;
type Year = { id: number; code: string; start_date: string; end_date: string; is_current: boolean; status: Status; notes: string | null; version: string } & Record<typeof semesterFields[number], string | null>;
type Entry = { id: number; academic_year_id: number; name: string; event_type: string; start_date: string; end_date: string; affected_levels: Level[]; show_day: boolean; is_rollover: boolean; suspends_clinical_training: boolean; notes: string | null; version: string };
type Row = { key: string; date_label: string; day_label: string; show_day: boolean; events: Entry[] };
type LevelDate = { academic_level: Level; start_date: string; end_date: string; weeks_count: number };
type Period = { id: number; code: string; name_ar: string; name_en: string | null; sequence: number; status: Status; notes: string | null; start_date?: string; end_date?: string; weeks_count?: number; level_dates: LevelDate[]; version: string; rotations_count: number };
type Editor = { kind: 'entry'; value?: Entry } | { kind: 'year'; value?: Year } | { kind: 'period'; value?: Period };
const emptyEntry = { name: '', event_type: 'exam', start_date: '', end_date: '', affected_levels: [] as Level[], show_day: true, is_rollover: false, suspends_clinical_training: false, notes: '' };
function errorText(error: unknown, fallback: string) {
  if (error instanceof ApiError) {
    const details = Object.values(error.errors).flat().filter((v): v is string => typeof v === 'string');
    return details.length ? details.join(' ') : error.message;
  }
  return error instanceof Error ? error.message : fallback;
}
function CalendarDialog({ title, children, onClose, busy }: { title: string; children: ReactNode; onClose: () => void; busy: boolean }) {
  const ref = useRef<HTMLDialogElement>(null);
  const { t } = useI18n();
  useEffect(() => {
    const dialog = ref.current; dialog?.showModal();
    const previous = document.body.style.overflow; document.body.style.overflow = 'hidden';
    return () => { dialog?.close(); document.body.style.overflow = previous; };
  }, []);
  return <dialog ref={ref} className="exam-dialog" aria-labelledby="exam-dialog-title" onCancel={e => { e.preventDefault(); if (!busy) onClose(); }}>
    <div className="exam-dialog-heading"><h2 id="exam-dialog-title">{title}</h2><button type="button" className="exam-icon" disabled={busy} aria-label={t('common.close')} onClick={onClose}><X size={20} /></button></div>{children}
  </dialog>;
}
export function AcademicCalendarPage() {
  const { t, locale, direction } = useI18n();
  const label = (key: string) => t(`academicExam.${key}`);
  const { can } = useAuth(); const manage = can('academic_years.manage'); const client = useQueryClient();
  const [yearId, setYearId] = useState<number>(); const [level, setLevel] = useState('all'); const [page, setPage] = useState(1);
  const [tab, setTab] = useState<'calendar' | 'setup'>('calendar'); const [editor, setEditor] = useState<Editor>();
  const [busy, setBusy] = useState(false); const [error, setError] = useState('');
  const [pdfLocale, setPdfLocale] = useState(locale); const [pdfBusy, setPdfBusy] = useState(false);
  const years = useQuery({ queryKey: ['academic-calendar-years'], queryFn: async () => {
    const result: Year[] = []; let current = 1, last = 1;
    do { const response = await apiFetchEnvelope<Year[]>(`/academic-years?per_page=100&page=${current}`); result.push(...response.data); last = Number(response.meta.last_page || 1); current++; } while (current <= last);
    return result;
  } });
  useEffect(() => { if (years.data?.length && (!yearId || !years.data.some(y => y.id === yearId))) setYearId((years.data.find(y => y.is_current) || years.data[0]).id); }, [years.data, yearId]);
  const year = years.data?.find(y => y.id === yearId);
  const table = useQuery({ queryKey: ['academic-exam-table', yearId, level, locale, page], enabled: !!yearId && tab === 'calendar', queryFn: () => apiFetchEnvelope<Row[]>(`/academic-calendar/${yearId}/table?academic_level=${level}&locale=${locale}&page=${page}&per_page=24`) });
  const overview = useQuery({ queryKey: ['academic-exam-setup', yearId], enabled: !!yearId && tab === 'setup' && manage, queryFn: () => apiFetch<{ periods: Period[] }>(`/academic-calendar-overview/${yearId}`) });
  const periods = overview.data?.periods || [];
  async function refresh() { await Promise.all(['academic-calendar-years', 'academic-exam-table', 'academic-exam-setup'].map(key => client.invalidateQueries({ queryKey: [key] }))); }
  function open(value: Editor) { setError(''); setEditor(value); }
  async function save(path: string, method: string, body: unknown) {
    setBusy(true); setError('');
    try { const result = await apiFetch<{ id: number }>(path, { method, body }); if (editor?.kind === 'year') { setYearId(result.id); setPage(1); } setEditor(undefined); await refresh(); }
    catch (e) { setError(errorText(e, label('error'))); } finally { setBusy(false); }
  }
  async function remove(path: string, version: string) {
    setBusy(true); setError('');
    try { await apiFetch(path, { method: 'DELETE', body: { version } }); setEditor(undefined); setPage(1); await refresh(); }
    catch (e) { setError(errorText(e, label('error'))); } finally { setBusy(false); }
  }
  const lastPage = Number(table.data?.meta.last_page || 1);
  useEffect(() => { if (table.data && page > lastPage) setPage(lastPage); }, [table.data, page, lastPage]);
  const state = (query: { isPending: boolean; isError: boolean; error: unknown; refetch: () => unknown }) => query.isPending ? <p className="exam-state" role="status">{label('loading')}</p> : query.isError ? <div className="exam-state" role="alert"><p>{errorText(query.error, label('error'))}</p><Button variant="outline" onClick={() => query.refetch()}>{label('retry')}</Button></div> : null;
  return <div className="exam-calendar" dir={direction}>
    <header className="exam-page-heading"><h1>{label('title')}</h1><p>{label('subtitle')}</p></header>
    <div className="exam-topbar"><label className="exam-field exam-year-select">{label('year')}<select value={yearId || ''} disabled={years.isPending || busy} onChange={e => { setYearId(Number(e.target.value)); setPage(1); setError(''); }}>
      {!yearId && <option value="">—</option>}{years.data?.map(y => <option key={y.id} value={y.id}>{y.code}{y.is_current ? ` · ${label('current')}` : ''}</option>)}
    </select></label>{manage && <nav className="exam-tabs" aria-label={label('title')}>{(['calendar', 'setup'] as const).map(key => <button key={key} className={tab === key ? 'selected' : ''} aria-pressed={tab === key} onClick={() => { setTab(key); setError(''); }}>{label(key)}</button>)}</nav>}</div>
    {state(years)}{years.data?.length === 0 && <div className="exam-state"><p>{label('noYears')}</p>{manage && <Button onClick={() => open({ kind: 'year' })}>{label('newYear')}</Button>}</div>}
    {error && !editor && <p className="exam-error" role="alert">{error}</p>}
    {year && tab === 'calendar' && <>
      <div className="exam-toolbar"><label className="exam-field">{label('level')}<select value={level} onChange={e => { setLevel(e.target.value); setPage(1); }}><option value="all">{label('all')}</option>{levels.map(l => <option key={l} value={l}>{label(l)}</option>)}</select></label>
        <div className="exam-actions"><label className="exam-field">{label('pdfLanguage')}<select value={pdfLocale} onChange={e => setPdfLocale(e.target.value as 'ar' | 'en')}><option value="ar">{label('arabic')}</option><option value="en">{label('english')}</option></select></label>
          <Button variant="outline" isLoading={pdfBusy} onClick={async () => { setPdfBusy(true); setError(''); try { await downloadApiFile(`/academic-calendar/${yearId}/pdf?academic_level=${level}&locale=${pdfLocale}`, 'exam-calendar.pdf'); } catch (e) { setError(errorText(e, label('error'))); } finally { setPdfBusy(false); } }}><Download size={16} />{label('pdf')}</Button>
          {manage && <Button onClick={() => open({ kind: 'entry' })}><Plus size={17} />{label('add')}</Button>}</div>
      </div>{state(table)}
      {table.data && <section className="exam-paper" aria-label={label('calendar')}><h2>{label('calendar')} <bdi>{year.code}</bdi>{level !== 'all' && <small> · {label(level)}</small>}</h2>
        <table dir="ltr"><colgroup><col className="exam-date-col" /><col className="exam-day-col" /><col /></colgroup><thead><tr><th>{label('date')}</th><th>{label('day')}</th><th>{label('event')}</th></tr></thead><tbody>
          {table.data.data.map(row => <tr key={row.key}><td className="exam-date" dir="ltr">{row.date_label}</td>{row.show_day && <td className="exam-day" dir="auto">{row.day_label}</td>}<td colSpan={row.show_day ? 1 : 2}>{row.events.map(event => <div className="exam-entry" key={event.id} dir="auto"><span>{event.name}</span>{manage && <button className="exam-icon" title={label('edit')} aria-label={`${label('edit')}: ${event.name}`} onClick={() => open({ kind: 'entry', value: event })}><Pencil size={15} /></button>}</div>)}</td></tr>)}
          {!table.data.data.length && <tr><td colSpan={3} className="exam-state">{label('empty')}</td></tr>}
        </tbody></table></section>}
      {lastPage > 1 && <div className="exam-pagination"><Button variant="outline" disabled={page === 1 || table.isFetching} onClick={() => setPage(p => p - 1)}>{label('previous')}</Button><span>{label('page')} {page} {label('of')} {lastPage}</span><Button variant="outline" disabled={page >= lastPage || table.isFetching} onClick={() => setPage(p => p + 1)}>{label('next')}</Button></div>}
    </>}
    {year && tab === 'setup' && manage && <div className="exam-setup"><section className="exam-panel"><div className="exam-section-heading"><h2>{label('yearDetails')} <bdi>{year.code}</bdi></h2><div className="exam-actions"><Button variant="outline" onClick={() => open({ kind: 'year', value: year })}>{label('editYear')}</Button><Button onClick={() => open({ kind: 'year' })}><Plus size={16} />{label('newYear')}</Button></div></div>
      <dl className="exam-year-details"><div><dt>{label('from')}</dt><dd dir="ltr">{year.start_date}</dd></div><div><dt>{label('to')}</dt><dd dir="ltr">{year.end_date}</dd></div><div><dt>{label('status')}</dt><dd>{label(year.status)}{year.is_current ? ` · ${label('current')}` : ''}</dd></div></dl></section>
      <section className="exam-panel"><div className="exam-section-heading"><h2>{label('periods')}</h2><Button variant="outline" disabled={overview.isPending || overview.isError} onClick={() => open({ kind: 'period' })}><Plus size={16} />{label('addPeriod')}</Button></div><p className="exam-help">{label('periodHint')}</p>{state(overview)}
        {periods.map(period => <details className="exam-period" key={period.id}><summary><span>{locale === 'ar' ? period.name_ar : period.name_en || period.name_ar}</span><small>{label(period.status)}</small></summary><div className="exam-period-content"><div className="exam-period-dates">{period.level_dates.map(d => <div key={d.academic_level}><strong>{label(d.academic_level)}</strong><span dir="ltr">{d.start_date} — {d.end_date}</span><small>{d.weeks_count} {label('weeks')}</small></div>)}</div><div className="exam-section-heading"><small>{period.rotations_count} {label('linked')}</small><Button variant="outline" onClick={() => open({ kind: 'period', value: period })}>{label('editPeriod')}</Button></div></div></details>)}
      </section></div>}
    {editor && (year || editor.kind === 'year') && <CalendarDialog title={label(editor.kind === 'entry' ? editor.value ? 'edit' : 'add' : editor.kind === 'year' ? editor.value ? 'editYear' : 'newYear' : editor.value ? 'editPeriod' : 'addPeriod')} busy={busy} onClose={() => setEditor(undefined)}><CalendarEditor key={`${editor.kind}-${editor.value?.id || 'new'}`} editor={editor} year={year} periods={periods} busy={busy} error={error} save={save} remove={remove} cancel={() => setEditor(undefined)} /></CalendarDialog>}
  </div>;
}
function CalendarEditor({ editor, year, periods, busy, error, save, remove, cancel }: { editor: Editor; year?: Year; periods: Period[]; busy: boolean; error: string; save: (path: string, method: string, body: unknown) => Promise<void>; remove: (path: string, version: string) => Promise<void>; cancel: () => void }) {
  const { t } = useI18n(); const label = (key: string) => t(`academicExam.${key}`); const [confirmDelete, setConfirmDelete] = useState(false);
  const [entry, setEntry] = useState({ ...emptyEntry, ...(editor.kind === 'entry' ? editor.value : {}), notes: editor.value?.notes || '' });
  const [yearForm, setYearForm] = useState(() => ({ code: '', start_date: '', end_date: '', is_current: false, status: 'planned' as Status, notes: '', ...Object.fromEntries(semesterFields.map(f => [f, ''])), ...(editor.kind === 'year' ? editor.value : {}), ...(editor.kind === 'year' ? Object.fromEntries(semesterFields.map(f => [f, editor.value?.[f] || ''])) : {}) }));
  const [period, setPeriod] = useState(() => { const sequence = Math.max(0, ...periods.map(p => p.sequence)) + 1; let code = `P${sequence}`, suffix = sequence; while (periods.some(p => p.code === code)) code = `P${++suffix}`; return { code, name_ar: '', name_en: '', sequence, status: 'planned' as Status, notes: '', level_dates: levels.slice(1).map(l => ({ academic_level: l, start_date: '', end_date: '', weeks_count: 12 })), ...(editor.kind === 'period' ? editor.value : {}), ...(editor.kind === 'period' && editor.value ? { level_dates: levels.slice(1).map(l => editor.value!.level_dates.find(d => d.academic_level === l) || { academic_level: l, start_date: editor.value!.start_date || '', end_date: editor.value!.end_date || '', weeks_count: editor.value!.weeks_count || 12 }) } : {}) }; });
  function submit(e: FormEvent) {
    e.preventDefault();
    if (editor.kind === 'entry') void save(`/academic-calendar-events${editor.value ? `/${editor.value.id}` : ''}`, editor.value ? 'PUT' : 'POST', { ...entry, academic_year_id: year!.id });
    if (editor.kind === 'year') void save(`/academic-years${editor.value ? `/${editor.value.id}` : ''}`, editor.value ? 'PUT' : 'POST', { ...yearForm, notes: yearForm.notes || null, ...Object.fromEntries(semesterFields.map(f => [f, (yearForm as Record<string, unknown>)[f] || null])) });
    if (editor.kind === 'period') void save(`/clinical-periods${editor.value ? `/${editor.value.id}` : ''}`, editor.value ? 'PUT' : 'POST', { ...period, academic_year_id: year!.id });
  }
  const field = (key: string, input: ReactNode) => <label className="exam-field">{label(key)}{input}</label>;
  const status = (value: Status, change: (v: Status) => void) => field('status', <select value={value} onChange={e => change(e.target.value as Status)}>{(['planned', 'active', 'closed'] as const).map(s => <option key={s} value={s}>{label(s)}</option>)}</select>);
  const date = (key: string, value: string, change: (v: string) => void, required = true, min?: string, max?: string) => field(key, <input type="date" dir="ltr" required={required} value={value} min={min} max={max} onChange={e => change(e.target.value)} />);
  return <form className="exam-editor" onSubmit={submit}><fieldset disabled={busy}>
    {editor.kind === 'entry' && <>
      {field('name', <textarea required rows={2} maxLength={255} dir="auto" value={entry.name} onChange={e => setEntry({ ...entry, name: e.target.value })} />)}
      <div className="exam-form-grid">{date('from', entry.start_date, start => setEntry({ ...entry, start_date: start, end_date: !entry.end_date || entry.end_date === entry.start_date || entry.end_date < start ? start : entry.end_date }), true, year!.start_date)}{date('to', entry.end_date, end => setEntry({ ...entry, end_date: end }), true, entry.start_date)}</div>
      <fieldset className="exam-levels"><legend>{label('levels')}</legend>{levels.map(l => <label key={l}><input type="checkbox" checked={entry.affected_levels.includes(l)} onChange={e => setEntry({ ...entry, affected_levels: e.target.checked ? [...entry.affected_levels, l] : entry.affected_levels.filter(v => v !== l) })} />{label(l)}</label>)}</fieldset><p className="exam-help">{label('allHint')}</p>
      <details className="exam-advanced"><summary>{label('options')}</summary><div className="exam-options">
        {field('type', <select value={entry.event_type} onChange={e => setEntry({ ...entry, event_type: e.target.value })}>{['exam', 'holiday', 'break', 'registration', 'graduation', 'rotation', 'other'].map(type => <option key={type} value={type}>{label(type)}</option>)}</select>)}
        {(['show_day', 'is_rollover', 'suspends_clinical_training'] as const).map((key, i) => <label className="exam-check" key={key}><input type="checkbox" checked={entry[key]} onChange={e => setEntry({ ...entry, [key]: e.target.checked })} />{label(['showDay', 'rollover', 'suspends'][i])}</label>)}
        {entry.suspends_clinical_training && <p className="exam-help">{label('suspensionWarning')}</p>}{field('notes', <textarea rows={2} maxLength={3000} value={entry.notes || ''} onChange={e => setEntry({ ...entry, notes: e.target.value })} />)}
      </div></details>
    </>}
    {editor.kind === 'year' && <>
      {field('code', <input required dir="ltr" placeholder="2027/2028" pattern="[0-9]{4}/[0-9]{4}" maxLength={20} value={yearForm.code} onChange={e => setYearForm({ ...yearForm, code: e.target.value })} />)}
      <div className="exam-form-grid">{date('from', yearForm.start_date, v => setYearForm({ ...yearForm, start_date: v }))}{date('to', yearForm.end_date, v => setYearForm({ ...yearForm, end_date: v }), true, yearForm.start_date)}</div>
      {status(yearForm.status, v => setYearForm({ ...yearForm, status: v }))}<label className="exam-check"><input type="checkbox" checked={yearForm.is_current} disabled={editor.value?.is_current} onChange={e => setYearForm({ ...yearForm, is_current: e.target.checked })} />{label('setCurrent')}</label>
      <details className="exam-advanced"><summary>{label('semesters')}</summary><div className="exam-form-grid">{semesterFields.map(f => <div key={f}>{date(f, String((yearForm as Record<string, unknown>)[f] || ''), v => setYearForm({ ...yearForm, [f]: v }), false, yearForm.start_date, yearForm.end_date)}</div>)}</div></details>
      {field('notes', <textarea rows={2} maxLength={2000} value={yearForm.notes || ''} onChange={e => setYearForm({ ...yearForm, notes: e.target.value })} />)}{!editor.value && <p className="exam-help">{label('initialPeriods')}</p>}
    </>}
    {editor.kind === 'period' && <>
      <div className="exam-form-grid">{field('code', <input required dir="ltr" maxLength={20} value={period.code} onChange={e => setPeriod({ ...period, code: e.target.value })} />)}{field('sequence', <input required type="number" min={1} max={10} value={period.sequence} onChange={e => setPeriod({ ...period, sequence: Number(e.target.value) })} />)}</div>
      <div className="exam-form-grid">{field('periodAr', <input required dir="rtl" maxLength={255} value={period.name_ar} onChange={e => setPeriod({ ...period, name_ar: e.target.value })} />)}{field('periodEn', <input dir="ltr" maxLength={255} value={period.name_en || ''} onChange={e => setPeriod({ ...period, name_en: e.target.value })} />)}</div>{status(period.status, v => setPeriod({ ...period, status: v }))}
      {period.level_dates.map((d, index) => { const update = (changes: Partial<LevelDate>) => setPeriod({ ...period, level_dates: period.level_dates.map((item, i) => i === index ? { ...item, ...changes } : item) }); return <fieldset className="exam-level-date" key={d.academic_level}><legend>{label(d.academic_level)}</legend><div className="exam-form-grid">{date('from', d.start_date, v => update({ start_date: v }), true, year!.start_date, year!.end_date)}{date('to', d.end_date, v => update({ end_date: v }), true, d.start_date, year!.end_date)}{field('weeks', <input required type="number" min={1} max={52} value={d.weeks_count} onChange={e => update({ weeks_count: Number(e.target.value) })} />)}</div></fieldset>; })}<p className="exam-help">{label('periodHint')}</p>
    </>}
  </fieldset>{error && <div className="exam-error" role="alert">{error}</div>}
    {confirmDelete && <div className="exam-delete-confirm"><p>{label(editor.kind === 'entry' ? 'deleteConfirm' : 'periodDeleteConfirm')}</p><Button type="button" variant="danger" isLoading={busy} onClick={() => void remove(`/${editor.kind === 'entry' ? 'academic-calendar-events' : 'clinical-periods'}/${editor.value!.id}`, editor.value!.version)}>{label(editor.kind === 'entry' ? 'delete' : 'deletePeriod')}</Button><Button type="button" variant="ghost" disabled={busy} onClick={() => setConfirmDelete(false)}>{label('cancel')}</Button></div>}
    <footer className="exam-editor-footer">{editor.value && editor.kind !== 'year' && !confirmDelete && <Button type="button" variant="ghost" className="exam-delete" disabled={busy || (editor.kind === 'period' && editor.value.rotations_count > 0)} onClick={() => setConfirmDelete(true)}>{label(editor.kind === 'entry' ? 'delete' : 'deletePeriod')}</Button>}<div className="exam-actions"><Button type="button" variant="outline" disabled={busy} onClick={cancel}>{label('cancel')}</Button><Button type="submit" isLoading={busy} disabled={confirmDelete}>{label('save')}</Button></div></footer>
  </form>;
}
