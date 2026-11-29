import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Route, Routes } from 'react-router-dom';
import { renderWithProviders } from '@/test/renderWithProviders';
import { StudentProfilePage } from './StudentProfilePage';

const response = (data: unknown, meta = {}) => new Response(JSON.stringify({ success: true, data, meta }), { headers: { 'Content-Type': 'application/json' } });
const student = { id: 62, university_number: '22310502', full_name_ar: 'طالب تجريبي', full_name_en: 'Synthetic Student', gender: 'female', academic_level: 'fourth', batch_year: null, gpa: '0.00', warning_count: 0, credit_hours_passed: 0, registration_status: 'active', academic_registration_status: 'registered', university_email: 'stale@students.invalid', resolved_university_email: '22310502@students.hebron.edu', registration_main_group: 'N', current_group_name: 'Q', current_subgroup_name: 'Q2', notes: 'Existing general note', documents: [] };
const user = (permissions = ['students.view', 'students.update']) => ({ id: 1, name: 'Assistant', roles: ['ADMIN_ASSISTANT'], permissions: permissions.map(code => ({ code, scope: 'global' })) });
const show = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'showModal'); const close = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'close');
beforeEach(() => {
  localStorage.setItem('cdms.locale', 'en'); document.cookie = 'XSRF-TOKEN=test';
  Object.defineProperty(HTMLDialogElement.prototype, 'showModal', { configurable: true, value() { this.setAttribute('open', ''); } });
  Object.defineProperty(HTMLDialogElement.prototype, 'close', { configurable: true, value() { this.removeAttribute('open'); } });
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks(); document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
  if (show) Object.defineProperty(HTMLDialogElement.prototype, 'showModal', show); else Reflect.deleteProperty(HTMLDialogElement.prototype, 'showModal');
  if (close) Object.defineProperty(HTMLDialogElement.prototype, 'close', close); else Reflect.deleteProperty(HTMLDialogElement.prototype, 'close');
});
const renderProfile = () => renderWithProviders(<Routes><Route path="/students/:id" element={<StudentProfilePage />} /></Routes>, { route: '/students/62' });

describe('student profile', () => {
  it('uses resolved email, preserves recorded zeros, does not invent a batch or attendance rate, and loads only the selected section', async () => {
    const requests: string[] = [];
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input); requests.push(url);
      if (url.endsWith('/auth/me')) return response(user(['students.view']));
      if (url.endsWith('/students/62')) return response(student);
      throw new Error(url);
    });
    renderProfile();
    expect(await screen.findByRole('heading', { name: student.full_name_en })).toBeVisible();
    expect(screen.getByText(student.resolved_university_email)).toHaveAttribute('dir', 'ltr');
    expect(screen.queryByText(student.university_email)).not.toBeInTheDocument();
    expect(screen.getByText('0.00%')).toHaveAttribute('dir', 'ltr');
    expect(screen.queryByText('100%')).not.toBeInTheDocument();
    expect(screen.queryByText(/Batch 2022/)).not.toBeInTheDocument();
    expect(screen.queryByText(/N \/ Q2/)).not.toBeInTheDocument();
    expect(screen.queryByRole('tab', { name: 'Attendance' })).not.toBeInTheDocument();
    expect(requests.every(url => url.includes('/auth/me') || url.endsWith('/students/62'))).toBe(true);
  });

  it('shows complete attendance totals and paginates records without computing totals from the current page', async () => {
    const pages: string[] = [];
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.endsWith('/auth/me')) return response(user(['students.view', 'attendance.review']));
      if (url.endsWith('/students/62')) return response(student);
      if (url.includes('/attendance-records?')) { const second = new URL(url, 'http://localhost').searchParams.get('page') === '2'; pages.push(url); return response({ items: [{ id: second ? 2 : 1, status: 'present', session: { session_date: '2026-11-15', title: second ? 'Second page session' : 'First page session' } }], summary: { present: 30, absent: 50, late: 0, excused: 0 }, pagination: { total: 80, last_page: 4 } }); }
      throw new Error(url);
    });
    renderProfile(); await userEvent.click(await screen.findByRole('tab', { name: 'Attendance' }));
    expect(await screen.findByText('First page session', { exact: false })).toBeVisible();
    expect(screen.getByText('30')).toBeVisible(); expect(screen.getByText('50')).toBeVisible();
    expect(screen.getByText('Total records: 80')).toBeVisible(); expect(screen.queryByText('100%')).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByText('Second page session', { exact: false })).toBeVisible();
    expect(pages[0]).toContain('student_id=62'); expect(pages[0]).toContain('page_payload=1'); expect(pages[1]).toContain('page=2');
  });

  it('paginates courses, displays a zero mark and its workflow state, and distinguishes loading failures from an empty roster', async () => {
    let fail = false;
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.endsWith('/auth/me')) return response(user(['students.view']));
      if (url.endsWith('/students/62')) return response(student);
      if (url.includes('/student-course-enrollments?')) {
        if (fail) return new Response(JSON.stringify({ success: false, message: 'Unavailable' }), { status: 503 });
        const page = Number(new URL(url, 'http://localhost').searchParams.get('page'));
        return response([{ id: 1, course: { name_en: page === 2 ? 'Second course' : 'First course', code: 'M1' }, academic_year: { code: '2026/2027' }, status: 'enrolled', grade_entry: { score: 0, max_score: 15, status: 'draft' } }], { total: 21, current_page: page, last_page: 2 });
      }
      throw new Error(url);
    });
    renderProfile(); await userEvent.click(await screen.findByRole('tab', { name: 'Courses' }));
    expect(await screen.findByText('0.0 / 15')).toHaveAttribute('dir', 'ltr'); expect(screen.getByText('Draft')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByText('Second course')).toBeVisible();
    fail = true; await userEvent.click(screen.getByRole('tab', { name: 'Details' })); await userEvent.click(screen.getByRole('tab', { name: 'Courses' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load data.');
    expect(screen.queryByText('No records available.')).not.toBeInTheDocument();
  });

  it('reads multiple training sites and working days from the published schedule contract', async () => {
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.endsWith('/auth/me')) return response(user(['students.view', 'distribution.view']));
      if (url.endsWith('/students/62')) return response(student);
      if (url.endsWith('/students/62/current-clinical-schedule')) return response([{
        assignment_id: 4, course: { name_en: 'Clinical medicine' }, academic_year: { code: '2026/2027' },
        clinical_period: { id: 1, name_en: 'Clinical period 1' }, block: { from_week: 1, to_week: 6 },
        training_site: { name_en: 'Assignment base site' }, supervisor: { full_name_en: 'Supervisor', work_locations: [
          { training_site: { id: 1, name_en: 'First center' }, days: [{ day: 'sunday', status: 'work' }, { day: 'monday', status: 'off' }] },
          { training_site: { id: 2, name_en: 'Second center' }, days: [{ day: 'wednesday', status: 'work' }] },
        ] },
      }]);
      throw new Error(url);
    });
    renderProfile(); await userEvent.click(await screen.findByRole('tab', { name: 'Training' }));
    expect(await screen.findByText('First center')).toBeVisible(); expect(screen.getByText('Second center')).toBeVisible();
    expect(screen.getByText('Sunday')).toBeVisible(); expect(screen.getByText('Wednesday')).toBeVisible();
    expect(screen.queryByText('Monday')).not.toBeInTheDocument(); expect(screen.queryByText('Assignment base site')).not.toBeInTheDocument();
  });

  it('adds, edits and deletes separate notes while retaining the general note and preserving drafts after a failed save', async () => {
    let notes: any[] = []; let fail = true; const writes: any[] = [];
    vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input); const method = init?.method || 'GET';
      if (url.endsWith('/auth/me')) return response(user());
      if (url.endsWith('/students/62')) return response(student);
      if (url.includes('/students/62/notes?page=')) return response(notes, { total: notes.length, current_page: 1, last_page: 1 });
      if (url.endsWith('/students/62/notes') && method === 'POST') {
        writes.push(JSON.parse(String(init?.body)));
        if (fail) return new Response(JSON.stringify({ success: false, message: 'Please retry' }), { status: 503 });
        notes = [{ id: 1, body: writes.at(-1).body, author: 'Assistant', editor: null, created_at: '2026-11-29T09:00:00Z', updated_at: '2026-11-29T09:00:00Z', version: 'a'.repeat(64) }]; return response(notes[0]);
      }
      if (url.endsWith('/students/62/notes/1') && method === 'PUT') { const payload = JSON.parse(String(init?.body)); writes.push(payload); notes = [{ ...notes[0], body: payload.body, editor: 'Assistant', version: 'b'.repeat(64) }]; return response(notes[0]); }
      if (url.endsWith('/students/62/notes/1') && method === 'DELETE') { writes.push(JSON.parse(String(init?.body))); notes = []; return response(null); }
      throw new Error(url);
    });
    renderProfile(); await userEvent.click(await screen.findByRole('tab', { name: 'Notes' }));
    expect(await screen.findByText('Existing general note')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Add note' }));
    const field = screen.getByRole('textbox', { name: 'Note' }); await userEvent.type(field, 'Administrative follow-up');
    await userEvent.click(screen.getByRole('button', { name: 'Save note' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Please retry'); expect(field).toHaveValue('Administrative follow-up');
    fail = false; await userEvent.click(screen.getByRole('button', { name: 'Save note' }));
    expect(await screen.findByText('Administrative follow-up')).toBeVisible(); expect(screen.getByText('Existing general note')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Edit' }));
    const edit = screen.getByRole('textbox', { name: 'Edit note' }); await userEvent.clear(edit); await userEvent.type(edit, 'Updated follow-up');
    await userEvent.click(screen.getByRole('button', { name: 'Save note' })); expect(await screen.findByText('Updated follow-up')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Delete' }));
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Delete note' }));
    expect(await screen.findByText('No notes have been added yet.')).toBeVisible();
    expect(writes.at(-2)).toEqual({ body: 'Updated follow-up', version: 'a'.repeat(64) }); expect(writes.at(-1)).toEqual({ version: 'b'.repeat(64) });
  });

  it('keeps document upload authenticated, uses a labeled modal and preserves policy evidence from deletion', async () => {
    let uploaded = false; let upload: FormData | null = null;
    vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.endsWith('/auth/me')) return response(user());
      if (url.endsWith('/students/62')) return response({ ...student, documents: [{ id: 'policy-1', title: 'Signed policy', is_policy_evidence: true, file_name: 'scan.pdf' }, ...(uploaded ? [{ id: 'doc-1', title: 'Visit document', file_name: 'visit.pdf' }] : [])] });
      if (url.endsWith('/students/62/documents')) { upload = init?.body as FormData; uploaded = true; expect(init?.credentials).toBe('include'); return response(null); }
      throw new Error(url);
    });
    renderProfile(); await userEvent.click(await screen.findByRole('tab', { name: 'Documents' }));
    expect(screen.queryByRole('button', { name: 'Delete Signed policy' })).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Upload document' }));
    const modal = screen.getByRole('dialog', { name: 'Upload student document' });
    await userEvent.type(within(modal).getByRole('textbox', { name: 'Document title' }), 'Visit document');
    await userEvent.upload(within(modal).getByLabelText('File (up to 10MB)'), new File(['%PDF'], 'visit.pdf', { type: 'application/pdf' }));
    expect(within(modal).getByRole('textbox', { name: 'Document title' })).toHaveValue('Visit document');
    expect((within(modal).getByLabelText('File (up to 10MB)') as HTMLInputElement).files).toHaveLength(1);
    // jsdom's native required-file validity does not use userEvent's populated FileList.
    fireEvent.submit(modal.querySelector('form')!);
    expect(await screen.findByRole('heading', { name: 'Visit document' })).toBeVisible();
    expect(upload!.get('category')).toBe('other'); expect(upload!.get('title')).toBe('Visit document');
  });
});
