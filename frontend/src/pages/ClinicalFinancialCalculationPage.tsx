import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { CalendarDays, ChevronDown, ChevronLeft, ChevronRight, Download } from 'lucide-react';
import { apiFetch, downloadApiFile } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';
import { EmptyState } from '@/components/ui/EmptyState';
import { ErrorState } from '@/components/ui/ErrorState';
import { LoadingState } from '@/components/ui/LoadingState';
import { PageHeader } from '@/components/ui/PageHeader';
import { Button } from '@/components/ui/Button';

type LocalName = { name_ar: string; name_en?: string | null };
type Course = LocalName & { id: number; code: string };
type Site = LocalName & { id: number };
type DutyDay = { date: string; sites: Site[]; courses: Course[] };
type DutyWeek = { start_date: string; end_date: string; week_numbers: number[]; periods: (LocalName & { id: number })[]; sites: Site[]; days_count: number; days: DutyDay[] };
type Supervisor = LocalName & { id: number; weeks_count: number; days_count: number; weeks: DutyWeek[] };
type Data = {
  years: { id: number; code: string }[];
  periods: (LocalName & { id: number; sequence: number })[];
  selection: { academic_year_id: number | null; clinical_period_id: number | 'all' | null };
  supervisors: Supervisor[];
};

const selectClass = 'h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm text-slate-800 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100';

export function ClinicalFinancialCalculationPage() {
  const { can } = useAuth();
  const { locale, t } = useI18n();
  const ar = locale === 'ar';
  const [yearId, setYearId] = useState<number | null>(null);
  const [periodId, setPeriodId] = useState<number | 'all' | null>(null);
  const [supervisorId, setSupervisorId] = useState<number | null>(null);
  const [search, setSearch] = useState('');
  const [exportBusy, setExportBusy] = useState('');
  const [exportError, setExportError] = useState('');
  const query = useQuery({
    queryKey: ['clinical-financial-calculation', yearId, periodId],
    queryFn: () => apiFetch<Data>(`/finance/clinical-calculation?${new URLSearchParams({
      ...(yearId ? { academic_year_id: String(yearId) } : {}),
      ...(periodId ? { clinical_period_id: String(periodId) } : {}),
    })}`),
    enabled: can('finance.clinical_calculation.view'),
  });
  const data = query.data;

  useEffect(() => {
    if (!data) return;
    if (yearId === null && data.selection.academic_year_id) setYearId(data.selection.academic_year_id);
    if (periodId === null && data.selection.clinical_period_id) setPeriodId(data.selection.clinical_period_id);
  }, [data, yearId, periodId]);
  useEffect(() => {
    if (!data) return;
    if (!data.supervisors.some((person) => person.id === supervisorId)) setSupervisorId(data.supervisors[0]?.id ?? null);
  }, [data, supervisorId]);

  if (!can('finance.clinical_calculation.view')) return <ErrorState title={t('state.forbidden.title')} message={t('state.forbidden.message')} />;

  const name = (value: LocalName) => (ar ? value.name_ar : value.name_en || value.name_ar);
  const count = (value: number) => new Intl.NumberFormat(ar ? 'ar-PS' : 'en-GB').format(value);
  const date = (value: string) => new Intl.DateTimeFormat(ar ? 'ar-PS' : 'en-GB', { day: '2-digit', month: '2-digit', year: 'numeric' }).format(new Date(`${value}T12:00:00`));
  const weekday = (value: string) => new Intl.DateTimeFormat(ar ? 'ar-PS' : 'en-GB', { weekday: 'long' }).format(new Date(`${value}T12:00:00`));
  const filtered = data?.supervisors.filter((person) => `${person.name_ar} ${person.name_en ?? ''}`.toLowerCase().includes(search.trim().toLowerCase())) ?? [];
  const selected = filtered.find((person) => person.id === supervisorId) ?? filtered[0];
  const exportFile = async (format: 'pdf' | 'xlsx', person?: Supervisor) => {
    if (!data?.selection.academic_year_id || !data.selection.clinical_period_id) return;
    const key = `${format}-${person?.id ?? 'all'}`;
    const params = new URLSearchParams({
      academic_year_id: String(data.selection.academic_year_id),
      clinical_period_id: String(data.selection.clinical_period_id),
      format, locale,
      ...(person ? { supervisor_id: String(person.id) } : {}),
    });
    setExportBusy(key); setExportError('');
    try { await downloadApiFile(`/finance/clinical-calculation/export?${params}`, `clinical-finance.${format}`); }
    catch { setExportError(ar ? 'تعذر تنزيل التقرير. حاول مرة أخرى.' : 'Could not download the report. Please try again.'); }
    finally { setExportBusy(''); }
  };

  return <div className="space-y-5 pb-10">
    <PageHeader
      title={ar ? 'الاحتساب المالي' : 'Clinical financial calculation'}
      description={ar ? 'أسابيع وأيام عمل المشرفين حسب التوزيع السريري المنشور.' : 'Supervisors’ scheduled weeks and days from the published clinical distribution.'}
    >
      <Button size="sm" variant="outline" disabled={!data?.supervisors.length || query.isFetching || Boolean(exportBusy)} isLoading={exportBusy === 'pdf-all'} onClick={() => exportFile('pdf')}><Download className="me-1.5 h-4 w-4" />{ar ? 'PDF للكل' : 'All PDF'}</Button>
      <Button size="sm" variant="outline" disabled={!data?.supervisors.length || query.isFetching || Boolean(exportBusy)} isLoading={exportBusy === 'xlsx-all'} onClick={() => exportFile('xlsx')}><Download className="me-1.5 h-4 w-4" />{ar ? 'Excel للكل' : 'All Excel'}</Button>
    </PageHeader>
    {exportError && <p role="alert" className="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">{exportError}</p>}

    <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="block">
          <span className="mb-1.5 block text-xs font-bold text-slate-600">{ar ? 'العام الأكاديمي' : 'Academic year'}</span>
          <select className={selectClass} value={yearId ?? data?.selection.academic_year_id ?? ''} onChange={(event) => {
            setYearId(Number(event.target.value)); setPeriodId(null); setSupervisorId(null);
          }}>
            {(data?.years ?? []).map((year) => <option key={year.id} value={year.id}>{year.code}</option>)}
          </select>
        </label>
        <label className="block">
          <span className="mb-1.5 block text-xs font-bold text-slate-600">{ar ? 'الفترة السريرية' : 'Clinical period'}</span>
          <select className={selectClass} value={periodId ?? data?.selection.clinical_period_id ?? ''} onChange={(event) => {
            setPeriodId(event.target.value === 'all' ? 'all' : Number(event.target.value)); setSupervisorId(null);
          }}>
            <option value="all">{ar ? 'جميع الفترات السريرية' : 'All clinical periods'}</option>
            {(data?.periods ?? []).map((period) => <option key={period.id} value={period.id}>{name(period)}</option>)}
          </select>
        </label>
      </div>
      <p className="mt-3 text-xs leading-5 text-slate-500">
        {ar ? 'الأرقام من النسخة المنشورة الحالية، ولا تُعد إثبات حضور أو اعتماد صرف. يُحسب اليوم والأسبوع مرة واحدة للمشرف ولو تكررت المجموعات أو المساقات.' : 'Figures come from the current published distribution; they do not confirm attendance or approve payment. Each supervisor’s day and week is counted once.'}
      </p>
    </section>

    {query.isLoading ? <LoadingState /> : query.isError ? <ErrorState onRetry={() => query.refetch()} /> : !data?.supervisors.length
      ? <EmptyState title={ar ? 'لا توجد تكليفات منشورة' : 'No published assignments'} message={ar ? 'لا توجد أسابيع عمل لمشرفين في الفترة المختارة.' : 'No supervisor duty weeks in the selected period.'} />
      : <>
        <div className="grid min-w-0 gap-4 lg:grid-cols-[minmax(220px,300px)_minmax(0,1fr)]">
          <section className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <h2 className="border-b border-slate-100 px-4 py-3 text-sm font-bold text-slate-800">{ar ? 'المشرفون' : 'Supervisors'}</h2>
            <div className="border-b border-slate-100 p-3"><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder={ar ? 'ابحث عن مشرف' : 'Search supervisors'} aria-label={ar ? 'ابحث عن مشرف' : 'Search supervisors'} className={selectClass} /></div>
            <div className="max-h-[35rem] divide-y divide-slate-100 overflow-y-auto">
              {filtered.length === 0 && <p className="px-4 py-6 text-center text-xs text-slate-500">{ar ? 'لا يوجد مشرف بهذا الاسم.' : 'No matching supervisor.'}</p>}
              {filtered.map((person) => <button
                type="button" key={person.id} onClick={() => setSupervisorId(person.id)}
                className={`flex w-full items-center justify-between gap-3 px-4 py-3 text-start transition-colors hover:bg-slate-50 ${person.id === selected?.id ? 'bg-teal-50' : ''}`}
              >
                <span className="min-w-0"><span className="block truncate text-sm font-bold text-slate-900">{name(person)}</span><span className="mt-0.5 block text-xs text-slate-500">{count(person.days_count)} {ar ? 'يوم عمل' : 'days'}</span></span>
                <span className="flex shrink-0 items-center gap-1 text-xs font-bold text-teal-800">{count(person.weeks_count)} {ar ? 'أسبوع' : 'weeks'}{ar ? <ChevronLeft className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}</span>
              </button>)}
            </div>
          </section>
          {selected && <section className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div className="border-b border-slate-100 px-4 py-4 sm:px-5">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div><h2 className="text-base font-bold text-slate-900">{name(selected)}</h2><p className="mt-1 text-xs text-slate-500">{count(selected.weeks_count)} {ar ? 'أسابيع مجدولة' : 'scheduled weeks'} · {count(selected.days_count)} {ar ? 'يوم عمل' : 'duty days'}</p></div>
                <div className="flex gap-2"><Button size="sm" variant="outline" disabled={query.isFetching || Boolean(exportBusy)} isLoading={exportBusy === `pdf-${selected.id}`} onClick={() => exportFile('pdf', selected)}>PDF</Button><Button size="sm" variant="outline" disabled={query.isFetching || Boolean(exportBusy)} isLoading={exportBusy === `xlsx-${selected.id}`} onClick={() => exportFile('xlsx', selected)}>Excel</Button></div>
              </div>
            </div>
            <div className="divide-y divide-slate-100">
              {selected.weeks.map((week) => <details key={`${week.start_date}-${week.end_date}`} className="group px-4 py-3 sm:px-5">
                <summary className="flex cursor-pointer list-none flex-wrap items-center justify-between gap-2 marker:hidden">
                  <span className="flex min-w-0 items-center gap-2"><CalendarDays className="h-4 w-4 shrink-0 text-teal-700" /><span><strong className="block text-sm text-slate-900">{ar ? 'الأسبوع' : 'Week'} {week.week_numbers.map(count).join('، ')}</strong>{periodId === 'all' && <span className="block text-xs text-slate-600">{week.periods.map(name).join('، ')}</span>}<span className="block text-xs text-slate-600">{week.sites.map(name).join('، ')}</span><span className="text-xs text-slate-500" dir="ltr">{date(week.start_date)} – {date(week.end_date)}</span></span></span>
                  <span className="flex items-center gap-2"><span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">{count(week.days_count)} {ar ? 'أيام' : 'days'}</span><ChevronDown className="h-4 w-4 text-slate-500 transition-transform group-open:rotate-180" /></span>
                </summary>
                <div className="mt-3 space-y-1.5">
                  {week.days.length === 0 && <p className="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-900">{ar ? 'أيام الدوام غير محددة لهذا التكليف؛ راجع جدول المشرف.' : 'Duty days are not defined; review the supervisor schedule.'}</p>}
                  {week.days.map((day) => <div key={day.date} className="flex flex-col gap-1 rounded-xl bg-slate-50 px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                    <div className="flex shrink-0 items-center gap-2 text-xs font-bold text-slate-800"><span>{weekday(day.date)}</span><span dir="ltr" className="font-medium text-slate-500">{date(day.date)}</span></div>
                    <div className="min-w-0 text-xs leading-5 text-slate-600 sm:text-end"><span>{day.sites.map(name).join('، ')}</span>{day.courses.length > 0 && <span className="block text-slate-500">{day.courses.map(name).join('، ')}</span>}</div>
                  </div>)}
                </div>
              </details>)}
            </div>
          </section>}
        </div>
      </>}
  </div>;
}
