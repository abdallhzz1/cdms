import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { AcademicCalendarPage } from './AcademicCalendarPage';

const year = { id: 1, code: '2026/2027', start_date: '2026-09-01', end_date: '2027-08-31', is_current: true, status: 'active', version: 'a'.repeat(64), semester1_start: '2026-09-01', semester1_end: '2027-01-15', semester2_start: '2027-02-01', semester2_end: '2027-06-15', summer_start: null, summer_end: null, notes: null };
const entry = { id: 3, academic_year_id: 1, name: 'Surgery examination', event_type: 'exam', start_date: '2027-05-14', end_date: '2027-05-14', affected_levels: ['sixth'], show_day: true, is_rollover: false, suspends_clinical_training: false, notes: null, version: 'b'.repeat(64) };
const envelope = (data: unknown, meta = {}) => new Response(JSON.stringify({ success: true, data, meta }), { headers: { 'Content-Type': 'application/json' } });
let calls: string[], writes: Record<string, unknown>[], manager: boolean, fail: boolean;
beforeEach(() => {
  calls = []; writes = []; manager = true; fail = false;
  localStorage.setItem('cdms.locale', 'en'); document.cookie = 'XSRF-TOKEN=test; path=/';
  Object.defineProperty(HTMLDialogElement.prototype, 'showModal', { configurable: true, value: function (this: HTMLDialogElement) { this.setAttribute('open', ''); } });
  Object.defineProperty(HTMLDialogElement.prototype, 'close', { configurable: true, value: function (this: HTMLDialogElement) { this.removeAttribute('open'); } });
  vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
    const url = String(input); calls.push(url);
    if (url.includes('/auth/me')) return envelope({ id: 1, roles: [], permissions: ['academic_years.view', ...(manager ? ['academic_years.manage'] : [])].map(code => ({ code, scope: 'global' })) });
    if (init?.method === 'POST' || init?.method === 'PUT') {
      writes.push(JSON.parse(String(init.body)));
      if (fail) return new Response(JSON.stringify({ success: false, message: 'Review dates', errors: { start_date: ['Date conflict'] } }), { status: 422 });
      return envelope({ id: 1 });
    }
    if (url.includes('/academic-years?')) return envelope([year], { last_page: 1 });
    if (url.includes('/academic-calendar-overview/')) return envelope({ academic_year: year, periods: [] });
    if (url.includes('/table?')) return envelope([{ key: '3', date_label: '14/05/2027', day_label: 'Friday', show_day: true, events: [entry] }], { last_page: 2, current_page: Number(new URL(url, 'http://localhost').searchParams.get('page')), total: 25 });
    throw new Error('Unexpected request: ' + url);
  });
});
afterEach(() => { vi.restoreAllMocks(); document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'; });

describe('Academic exam calendar', () => {
  it('loads a simple table and applies year-level filtering and server pagination without distribution queries', async () => {
    renderWithProviders(<AcademicCalendarPage />);
    expect(await screen.findByText(entry.name)).toBeVisible();
    expect(calls.some(url => url.includes('overview'))).toBe(false);
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Year level' }), 'fourth');
    await waitFor(() => expect(calls.some(url => url.includes('academic_level=fourth'))).toBe(true));
    await userEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(calls.some(url => url.includes('page=2'))).toBe(true));
    expect(calls.some(url => /distribution|rotation/.test(url))).toBe(false);
  });
  it('allows readers to view the calendar without exposing management controls', async () => {
    manager = false; renderWithProviders(<AcademicCalendarPage />);
    await screen.findByText(entry.name);
    expect(screen.queryByRole('button', { name: 'Add date' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Year and clinical periods' })).not.toBeInTheDocument();
  });
  it('keeps the entered date and name when validation fails', async () => {
    renderWithProviders(<AcademicCalendarPage />); await screen.findByText(entry.name);
    await userEvent.click(screen.getByRole('button', { name: 'Add date' }));
    const dialog = within(screen.getByRole('dialog'));
    await userEvent.type(dialog.getByRole('textbox', { name: 'Examination or event name' }), 'New examination');
    const dates = document.querySelectorAll<HTMLInputElement>('dialog input[type=date]');
    // Native date input typing differs across engines; dispatch an ISO value.
    const { fireEvent } = await import('@testing-library/react'); fireEvent.change(dates[0], { target: { value: '2027-05-15' } });
    expect(dates[1].value).toBe('2027-05-15');
    fail = true; await userEvent.click(dialog.getByRole('button', { name: 'Save' }));
    expect(await dialog.findByRole('alert')).toHaveTextContent('Date conflict');
    expect(dialog.getByRole('textbox', { name: 'Examination or event name' })).toHaveValue('New examination');
    expect(writes[0]).toMatchObject({ academic_year_id: 1, start_date: '2027-05-15', end_date: '2027-05-15' });
  });
  it('preserves stored semester dates when editing academic year details', async () => {
    renderWithProviders(<AcademicCalendarPage />); await screen.findByText(entry.name);
    await userEvent.click(screen.getByRole('button', { name: 'Year and clinical periods' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Edit academic year' }));
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(writes).toHaveLength(1));
    expect(writes[0]).toMatchObject({ semester1_start: year.semester1_start, semester2_end: year.semester2_end, version: year.version });
  });
});
