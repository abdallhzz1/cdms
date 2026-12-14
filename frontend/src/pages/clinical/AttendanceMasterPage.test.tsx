import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { AttendanceMasterPage, organizeAttendanceGroups } from './AttendanceMasterPage';

const envelope = (data: unknown) => new Response(JSON.stringify({ success: true, data, message: null, meta: {} }), { status: 200, headers: { 'Content-Type': 'application/json' } });
afterEach(() => { vi.restoreAllMocks(); document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'; });
const periods = [{key:'period:1',id:1,name_en:'Clinical period 1',name_ar:'الفترة السريرية 1',start_date:'2026-09-01',end_date:'2026-11-23',weeks_count:12,rotation_ids:[3,4]}];
const project = (data:any) => ({...data,period:periods[0],subgroups:data.subgroups.map((s:any)=>({...s,weeks:s.rotations.flatMap((r:any)=>r.weeks.map((w:any)=>({...w,courses:[r.course]})))}))});
const catalog = [{ assignment_id: 9, student_group_id: 8, student_subgroup_id: 12, rotation_id: 3, group_name: 'N', subgroup_name: 'N1', academic_year: { id: 1, code: '2026-2027' }, course: { id: 2, name_en: 'Surgery' }, student_count: 1 }];
const student = { id: 4, university_number: '22310001', full_name_ar: 'طالب سريري', full_name_en: 'Clinical Student', photo_url: '/storage/students/4.jpg' };
const week = (number: number, status: string | null) => ({ number, start_date: `2026-09-${String(number).padStart(2, '0')}`, end_date: `2026-09-${String(number + 6).padStart(2, '0')}`, students: [{ student_id: 4, assigned: true, days: [{ date: `2026-09-${String(number).padStart(2, '0')}`, scheduled: true, status, note: number === 1 ? 'Reported illness' : null, recorded_by: 'Dr Ahmad', supervisor: { full_name_en: 'Dr Ahmad' }, training_site: { name_en: 'Ahli Hospital' }, recording_source: status ? 'manual' : null }] }] });
const review = { student_group_id: 8, subgroups: [
  { id: 12, name: 'N1', students: [student], rotations: [{ id: 3, course: { id: 2, name_en: 'Surgery' }, weeks: [week(1, 'absent'), week(2, null)] }] },
  { id: 13, name: 'N2', students: [{ id: 5, university_number: '22310002', full_name_ar: 'طالب آخر', full_name_en: 'Other Student' }], rotations: [{ id: 4, course: { id: 3, name_en: 'Neurology' }, weeks: [{ number: 1, start_date: '2026-09-01', end_date: '2026-09-07', students: [{ student_id: 5, assigned: true, schedule_issue: 'supervisor_missing', days: [] }] }] }] },
] };

describe('AttendanceMasterPage', () => {
  it.each([10, 20])('opens the dashboard link directly at %s percent warnings across all groups', async threshold => {
    localStorage.setItem('cdms.locale', 'en');
    const requests: string[] = [];
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input); requests.push(url);
      if (url.includes('/auth/me')) return envelope({ id: 1, roles: ['RTA'], permissions: [{ code: 'attendance.review', scope: 'global' }] });
      if (url.includes('/attendance-records/groups')) return envelope([]);
      if (url.includes('/attendance-warnings')) return envelope([10, 20].map(level => ({
        student: { ...student, id: level, full_name_en: `Threshold ${level} student` }, rotation_id: 3, course: { name_en: 'Surgery' },
        absent_days: level === 20 ? 5 : 3, total_required_days: 20, absence_percentage: level === 20 ? 25 : 15,
        current_threshold: level, last_sent: { '10': null, '20': null },
      })));
      throw new Error(`Unmocked ${url}`);
    });
    renderWithProviders(<AttendanceMasterPage />, { route: `/attendance?tab=alerts&scope=all&academic_year_id=7&threshold=${threshold}` });
    expect(await screen.findByText(`Threshold ${threshold} student`)).toBeVisible();
    expect(screen.getByRole('tab', { name: /Absence alerts/ })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByLabelText('Warning level')).toHaveValue(String(threshold));
    expect(screen.queryByText(`Threshold ${threshold === 10 ? 20 : 10} student`)).not.toBeInTheDocument();
    const request = new URL(requests.find(url => url.includes('/attendance-warnings'))!, 'http://localhost');
    expect([...request.searchParams]).toEqual([['academic_year_id', '7']]);
    await userEvent.selectOptions(screen.getByLabelText('Warning level'), 'all');
    expect(screen.getByText('Threshold 10 student')).toBeVisible();
    expect(screen.getByText('Threshold 20 student')).toBeVisible();
  });

  it('deduplicates repeated rows of one rotation under the same subgroup', () => {
    const organized = organizeAttendanceGroups([...catalog, { ...catalog[0], assignment_id: 10 }, { ...catalog[0], assignment_id: 11, student_subgroup_id: 13, subgroup_name: 'N2' }]);
    expect(organized).toHaveLength(1);
    expect(organized[0].subgroups.map(row => row.name)).toEqual(['N1', 'N2']);
    expect(organized[0].subgroups[0].entries).toHaveLength(1);
  });

  it('shows all subgroups and weeks, with day details and alerts', async () => {
    document.cookie = 'XSRF-TOKEN=test; path=/';
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    let sent: Record<string, unknown> | null = null;
    vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 1, roles: ['RTA'], permissions: [{ code: 'attendance.review', scope: 'global' }, { code: 'attendance.notify', scope: 'global' }] });
      if (url.includes('/attendance-records/groups')) return envelope(catalog);
      if (url.includes('/attendance-records/periods')) return envelope(periods);
      if (url.includes('/attendance-records/period-register')) return envelope(project(review));
      if (url.includes('/attendance-warnings/send') && init?.method === 'POST') { sent = JSON.parse(String(init.body)); return envelope({ recipient_email: 'student@hebron.edu' }); }
      if (url.includes('/attendance-warnings')) return envelope([{ student: { ...student, email: 'student@hebron.edu' }, rotation_id: 3, course: { name_en: 'Surgery' }, absent_days: 3, total_required_days: 10, absence_percentage: 30, current_threshold: 20, last_sent: { '10': null, '20': null } }]);
      throw new Error(`Unmocked ${url}`);
    });
    renderWithProviders(<AttendanceMasterPage />, { route: '/attendance' });
    await screen.findByLabelText('Subgroup');
    await userEvent.selectOptions(screen.getByLabelText('Subgroup'), 'all');
    expect(await screen.findByText('Other Student')).toBeVisible();
    expect(screen.getByText('Clinical Student')).toBeVisible();
    expect(screen.getAllByText('Week 1').length).toBeGreaterThan(0);
    expect(screen.getAllByRole('columnheader', { name: 'Total absent' })).toHaveLength(2);
    expect(within(screen.getByRole('row', { name: /Clinical Student/ })).getByText('1')).toBeVisible();
    expect(screen.getAllByText('Not recorded')[0]).toBeVisible();
    expect(screen.queryByText('Formal warning')).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Clinical Student · Week 1' }));
    const dialog = screen.getByRole('dialog');
    expect(within(dialog).getByText(/Reported illness/)).toBeVisible();
    expect(within(dialog).getAllByText(/Dr Ahmad/).length).toBeGreaterThan(0);
    await userEvent.click(within(dialog).getByRole('button', { name: /Close|إغلاق/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Clinical Student · Week 2' }));
    expect(within(screen.getByRole('dialog')).getAllByText('Not recorded')[0]).toBeVisible();
    expect(within(screen.getByRole('dialog')).queryByRole('button', { name: 'Add absence note' })).not.toBeInTheDocument();
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: /Close|إغلاق/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Other Student · Week 1' }));
    expect(within(screen.getByRole('dialog')).getByText(/No supervisor is assigned/)).toBeVisible();
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: /Close|إغلاق/ }));
    await userEvent.click(screen.getByRole('tab', { name: 'Absence alerts' }));
    expect(await screen.findByText('Formal warning')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Send warning' }));
    expect(await screen.findByText('Warning sent to student@hebron.edu.')).toBeVisible();
    expect(sent).toMatchObject({ student_id: 4, rotation_id: 3, threshold_percent: 20 });
  });

  it('adds notes only to absent days without sending attendance changes, and keeps drafts after errors', async () => {
    document.cookie = 'XSRF-TOKEN=test; path=/';
    const data = structuredClone(review) as any;
    const days = data.subgroups[0].rotations[0].weeks[0].students[0].days;
    Object.assign(days[0], { record_type: 'clinical', record_id: 41, absence_notes_count: 0 });
    days.push({ ...days[0], date: '2026-09-02', status: 'present', record_id: 42, note: null });
    days.push({ ...days[0], date: '2026-09-03', status: null, record_id: null, note: null });
    days.push({ ...days[0], date: '2026-09-04', record_type: 'university', record_id: 41, lecture_id: 7, lecture_title: 'University lecture', note: null });
    let fail = true;
    const clinical: any[] = []; const university: any[] = []; const writes: { url: string; body: any }[] = [];
    vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 1, roles: ['RTA'], permissions: ['attendance.review', 'attendance.note'].map(code => ({ code, scope: 'global' })) });
      if (url.includes('/absence-notes')) {
        const notes = url.includes('/university/') ? university : clinical;
        if (init?.method === 'POST') {
          writes.push({ url, body: JSON.parse(String(init.body)) });
          if (fail) return new Response(JSON.stringify({ success: false, message: 'Please retry' }), { status: 503 });
          notes.push({ id: notes.length + 1, body: writes.at(-1)!.body.body, author: 'RTA author', created_at: '2026-11-29T10:00:00Z' });
          return envelope(notes.at(-1));
        }
        return new Response(JSON.stringify({ success: true, data: notes, meta: { total: notes.length, current_page: 1, last_page: 1 } }), { headers: { 'Content-Type': 'application/json' } });
      }
      if (url.includes('/attendance-records/groups')) return envelope(catalog);
      if (url.includes('/attendance-records/periods')) return envelope(periods);
      if (url.includes('/attendance-records/period-register')) return envelope(project(data));
      if (url.includes('/attendance-warnings')) return envelope([]);
      throw new Error(url);
    });
    renderWithProviders(<AttendanceMasterPage />, { route: '/attendance' });
    await userEvent.click(await screen.findByRole('button', { name: 'Clinical Student · Week 1' }));
    const dialog = within(screen.getByRole('dialog'));
    expect(dialog.getAllByRole('button', { name: 'Add absence note' })).toHaveLength(2);
    expect(dialog.queryByRole('combobox')).not.toBeInTheDocument();
    await userEvent.click(dialog.getAllByRole('button', { name: 'Add absence note' })[0]);
    const input = await dialog.findByRole('textbox', { name: 'Note' }); await userEvent.type(input, 'Contacted the student');
    await userEvent.click(dialog.getByRole('button', { name: 'Save note' }));
    expect(await dialog.findByRole('alert')).toHaveTextContent('Please retry'); expect(input).toHaveValue('Contacted the student');
    fail = false; await userEvent.click(dialog.getByRole('button', { name: 'Save note' }));
    expect(await dialog.findByText('Contacted the student')).toBeVisible(); expect(dialog.getByText('RTA author')).toBeVisible();
    expect(dialog.getByText(/Reported illness/)).toBeVisible(); expect(input).toHaveValue('');
    expect(writes[1].body).toEqual({ body: 'Contacted the student' }); expect(writes[1].url).toContain('/clinical/41/absence-notes');
    dialog.getAllByText('Absent', { exact: true }).forEach(element => expect(element).toBeVisible());
    expect(dialog.getAllByText('Present', { exact: true }).length).toBeGreaterThan(0);
    await userEvent.click(dialog.getByRole('button', { name: 'Add absence note' }));
    const fields = dialog.getAllByRole('textbox', { name: 'Note' }); await userEvent.type(fields[1], 'Lecture follow-up');
    const buttons = dialog.getAllByRole('button', { name: 'Save note' }); await userEvent.click(buttons[1]);
    expect(await dialog.findByText('Lecture follow-up')).toBeVisible(); expect(writes[2].url).toContain('/university/41/absence-notes');
  });

  it('lets a reviewer read saved notes without granting a composer', async () => {
    const data = structuredClone(review) as any;
    Object.assign(data.subgroups[0].rotations[0].weeks[0].students[0].days[0], { record_type: 'clinical', record_id: 41, absence_notes_count: 1 });
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 1, roles: ['RTA'], permissions: [{ code: 'attendance.review', scope: 'global' }] });
      if (url.includes('/absence-notes')) return new Response(JSON.stringify({ success: true, data: [{ id: 1, body: 'Saved follow-up', author: 'RTA author', created_at: '2026-11-29T10:00:00Z' }], meta: { total: 1 } }), { headers: { 'Content-Type': 'application/json' } });
      if (url.includes('/attendance-records/groups')) return envelope(catalog);
      if (url.includes('/attendance-records/periods')) return envelope(periods);
      if (url.includes('/attendance-records/period-register')) return envelope(project(data));
      if (url.includes('/attendance-warnings')) return envelope([]);
      throw new Error(url);
    });
    renderWithProviders(<AttendanceMasterPage />, { route: '/attendance' });
    await userEvent.click(await screen.findByRole('button', { name: 'Clinical Student · Week 1' }));
    await userEvent.click(screen.getByRole('button', { name: 'Absence notes (1)' }));
    expect(await screen.findByText('Saved follow-up')).toBeVisible(); expect(screen.queryByRole('textbox', { name: 'Note' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Save note' })).not.toBeInTheDocument();
  });

  it('does not request records without review permission', async () => {
    vi.spyOn(window, 'fetch').mockImplementation(async input => String(input).includes('/auth/me') ? envelope({ id: 2, roles: ['CLINICAL_SUPERVISOR'], permissions: [{ code: 'attendance.record', scope: 'global' }] }) : Promise.reject(new Error('Administrative API must not be requested')));
    renderWithProviders(<AttendanceMasterPage />, { route: '/attendance' });
    expect(await screen.findByText('Access denied')).toBeVisible();
  });
});
