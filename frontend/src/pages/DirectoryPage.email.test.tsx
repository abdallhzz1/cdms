import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { DirectoryPage } from './DirectoryPage';

const envelope = (data: unknown, meta: Record<string, unknown> = {}) => new Response(JSON.stringify({ success: true, data, message: null, meta }), { status: 200, headers: { 'Content-Type': 'application/json' } });

const initialClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard');

afterEach(() => {
  vi.restoreAllMocks();
  localStorage.removeItem('cdms.locale');
  if (initialClipboard) Object.defineProperty(navigator, 'clipboard', initialClipboard);
  else Reflect.deleteProperty(navigator, 'clipboard');
});

describe('student directory email action', () => {
  it('filters tracked survey participation in the student directory', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['QUALITY'], assigned_levels: [], permissions: [{ code: 'students.view', scope: 'global' }, { code: 'quality.view', scope: 'global' }] });
      if (url.includes('/quality-surveys/participation-options')) return envelope([{ id: 7, title: 'Training survey', target_levels: ['fourth', 'fifth'] }]);
      if (url.includes('/students/main-groups')) return envelope([]);
      if (url.includes('/students?')) return envelope([{ id: 11, university_number: '22310455', full_name_ar: 'طالب سريري', full_name_en: 'Clinical Student', academic_level: 'fifth', registration_status: 'active', quality_survey_status: new URL(url, 'http://localhost').searchParams.has('quality_survey_id') ? 'completed' : undefined }]);
      throw new Error(`Unmocked request: ${url}`);
    });
    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    await userEvent.selectOptions(await screen.findByLabelText('Survey participation'), '7');
    expect((await screen.findAllByText('Survey completed')).length).toBeGreaterThan(0);
    await userEvent.selectOptions(screen.getByLabelText('Participation'), 'pending');
    expect(screen.getByLabelText('Participation')).toHaveValue('pending');
  });

  it('opens the resolved student address from the visible compact list without requiring edit access', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['RTA'], assigned_levels: ['fifth'], permissions: [{ code: 'students.view', scope: 'global' }] });
      if (url.includes('/students/main-groups')) return envelope([]);
      if (url.includes('/students?')) return envelope([{ id: 11, university_number: '22310455', full_name_ar: 'طالب سريري', full_name_en: 'Clinical Student', academic_level: 'fifth', university_email: '22310000@students.hebron.edu', resolved_university_email: '22310455@students.hebron.edu', registration_status: 'active' }]);
      throw new Error(`Unmocked request: ${url}`);
    });

    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    const links = await screen.findAllByRole('link', { name: 'Email student Clinical Student' });
    expect(links).toHaveLength(1);
    links.forEach(link => {
      const url = new URL(link.getAttribute('href') || '');
      expect(url.origin).toBe('https://mail.google.com');
      expect(url.searchParams.get('to')).toBe('22310455@students.hebron.edu');
      expect(link).toHaveAttribute('target', '_blank');
    });
    expect(screen.queryByRole('button', { name: 'Edit student' })).not.toBeInTheDocument();
  });

  it('prepares a whole cohort or selected main group in Gmail Bcc', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['RTA'], assigned_levels: ['fifth'], permissions: [{ code: 'students.view', scope: 'global' }] });
      if (url.includes('/students/main-groups')) return envelope(['L']);
      if (url.includes('/students/email-subgroups?')) return envelope([]);
      if (url.includes('/students/email-recipients?')) {
        const selectedGroup = new URL(url, 'http://localhost').searchParams.get('main_group_code');
        const emails = selectedGroup ? ['l@students.hebron.edu'] : ['l@students.hebron.edu', 'm@students.hebron.edu'];
        return envelope({ total_students: emails.length, recipient_count: emails.length, missing_email_count: 0, duplicate_email_count: 0, emails });
      }
      if (url.includes('/students?')) return envelope([{ id: 11, university_number: '22310455', full_name_ar: 'طالب سريري', full_name_en: 'Clinical Student', academic_level: 'fifth', resolved_university_email: 'l@students.hebron.edu', registration_status: 'active' }]);
      throw new Error(`Unmocked request: ${url}`);
    });

    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    await userEvent.click(await screen.findByRole('button', { name: 'Directory actions' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Email students' }));
    const dialog = screen.getByRole('dialog', { name: 'Email students' });
    expect(await within(dialog).findByText('2 email recipients')).toBeVisible();
    let gmail = new URL(within(dialog).getByRole('link', { name: 'Open Gmail' }).getAttribute('href') || '');
    expect(gmail.searchParams.get('to')).toBeNull();
    expect(gmail.searchParams.get('bcc')).toBe('l@students.hebron.edu,m@students.hebron.edu');
    await userEvent.selectOptions(within(dialog).getByLabelText('Recipient group'), 'L');
    expect(await within(dialog).findByText('1 email recipients')).toBeVisible();
    gmail = new URL(within(dialog).getByRole('link', { name: 'Open Gmail' }).getAttribute('href') || '');
    expect(gmail.searchParams.get('bcc')).toBe('l@students.hebron.edu');
  });

  it('limits a Gmail draft to a subgroup and clears it when the main group changes', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const fetchSpy = vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['RTA'], assigned_levels: ['fifth'], permissions: [{ code: 'students.view', scope: 'global' }] });
      if (url.includes('/students/main-groups')) return envelope(['L', 'M']);
      if (url.includes('/students/email-subgroups?')) return envelope(new URL(url, 'http://localhost').searchParams.get('main_group_code') === 'L' ? [{ id: 21, name: 'L1' }, { id: 22, name: 'L2' }] : [{ id: 23, name: 'M1' }]);
      if (url.includes('/students/email-recipients?')) {
        const params = new URL(url, 'http://localhost').searchParams;
        const emails = params.get('student_subgroup_id') === '21'
          ? ['l1@students.hebron.edu']
          : params.get('main_group_code') === 'L'
            ? ['l1@students.hebron.edu', 'l2@students.hebron.edu']
            : ['m1@students.hebron.edu'];
        return envelope({ total_students: emails.length, recipient_count: emails.length, missing_email_count: 0, duplicate_email_count: 0, emails });
      }
      if (url.includes('/students?')) return envelope([]);
      throw new Error(`Unmocked request: ${url}`);
    });

    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    await userEvent.click(await screen.findByRole('button', { name: 'Directory actions' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Email students' }));
    const dialog = screen.getByRole('dialog', { name: 'Email students' });
    const subgroup = within(dialog).getByLabelText('Recipient subgroup');
    expect(subgroup).toBeDisabled();
    await userEvent.selectOptions(within(dialog).getByLabelText('Recipient group'), 'L');
    await waitFor(() => expect(subgroup).toBeEnabled());
    await userEvent.selectOptions(subgroup, '21');
    expect(await within(dialog).findByText('1 email recipients')).toBeVisible();
    let gmail = new URL(within(dialog).getByRole('link', { name: 'Open Gmail' }).getAttribute('href') || '');
    expect(gmail.searchParams.get('bcc')).toBe('l1@students.hebron.edu');
    expect(fetchSpy.mock.calls.some(([input]) => String(input).includes('student_subgroup_id=21'))).toBe(true);

    await userEvent.selectOptions(within(dialog).getByLabelText('Recipient group'), 'M');
    expect(subgroup).toHaveValue('');
    await waitFor(() => expect(within(dialog).getByText('1 email recipients')).toBeVisible());
    gmail = new URL(within(dialog).getByRole('link', { name: 'Open Gmail' }).getAttribute('href') || '');
    expect(gmail.searchParams.get('bcc')).toBe('m1@students.hebron.edu');
    expect(fetchSpy.mock.calls.some(([input]) => String(input).includes('main_group_code=M') && !String(input).includes('student_subgroup_id='))).toBe(true);
  });

  it('prepares every accessible cohort in one Gmail draft', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const fetchSpy = vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['SYS_ADMIN'], assigned_levels: [], permissions: [{ code: 'students.view', scope: 'global' }] });
      if (url.includes('/students/main-groups')) return envelope([]);
      if (url.includes('/students/email-recipients?')) return envelope({ total_students: 3, recipient_count: 3, missing_email_count: 0, duplicate_email_count: 0, emails: ['fourth@students.hebron.edu', 'fifth@students.hebron.edu', 'sixth@students.hebron.edu'] });
      if (url.includes('/students?')) return envelope([]);
      throw new Error('Unmocked request: ' + url);
    });

    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    await userEvent.click(await screen.findByRole('button', { name: 'Directory actions' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Email students' }));
    const dialog = screen.getByRole('dialog', { name: 'Email students' });
    await userEvent.selectOptions(within(dialog).getByLabelText('Recipient cohort'), 'all');
    expect(await within(dialog).findByText('3 email recipients')).toBeVisible();
    const gmail = new URL(within(dialog).getByRole('link', { name: 'Open Gmail' }).getAttribute('href') || '');
    expect(gmail.searchParams.get('bcc')).toBe('fourth@students.hebron.edu,fifth@students.hebron.edu,sixth@students.hebron.edu');
    expect(fetchSpy.mock.calls.some(([input]) => String(input).includes('academic_level=all'))).toBe(true);
  });

  it('copies a large cohort and opens a short Gmail link instead of a link Gmail rejects', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const emails = Array.from({ length: 350 }, (_, index) => 'student' + String(index + 1).padStart(4, '0') + '@students.hebron.edu');
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['SYS_ADMIN'], assigned_levels: [], permissions: [{ code: 'students.view', scope: 'global' }] });
      if (url.includes('/students/main-groups')) return envelope([]);
      if (url.includes('/students/email-recipients?')) return envelope({ total_students: emails.length, recipient_count: emails.length, missing_email_count: 0, duplicate_email_count: 0, emails });
      if (url.includes('/students?')) return envelope([]);
      throw new Error('Unmocked request: ' + url);
    });

    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    await userEvent.click(await screen.findByRole('button', { name: 'Directory actions' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Email students' }));
    const dialog = screen.getByRole('dialog', { name: 'Email students' });
    await userEvent.selectOptions(within(dialog).getByLabelText('Recipient cohort'), 'all');
    expect(await within(dialog).findByText('350 email recipients')).toBeVisible();
    const link = within(dialog).getByRole('link', { name: 'Copy & open Gmail' });
    const url = new URL(link.getAttribute('href') || '');
    expect(url.origin).toBe('https://mail.google.com');
    expect(url.searchParams.get('bcc')).toBeNull();
    expect(url.href.length).toBeLessThan(100);
    await userEvent.click(link);
    await waitFor(() => expect(writeText).toHaveBeenCalledWith(emails.join(', ')));
    expect(await within(dialog).findByRole('status')).toHaveTextContent('Addresses copied');

    writeText.mockRejectedValueOnce(new Error('Clipboard permission denied'));
    await userEvent.click(link);
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Automatic copying failed');
    expect(within(dialog).getByRole('textbox', { name: 'Student addresses for manual copy' })).toHaveValue(emails.join(', '));
  });

  it('keeps individually selected students across cohorts and excludes missing addresses', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['SYS_ADMIN'], assigned_levels: [], permissions: [{ code: 'students.view', scope: 'global' }] });
      if (url.includes('/students/main-groups')) return envelope([]);
      if (url.includes('/students?')) {
        const params = new URL(url, 'http://localhost').searchParams;
        if (params.get('per_page') === '20') {
          const fifth = params.get('academic_level') === 'fifth';
          return envelope(fifth
            ? [{ id: 22, university_number: '22220022', full_name_ar: 'طالبة ثانية', full_name_en: 'Second Student', academic_level: 'fifth', resolved_university_email: 'second@students.hebron.edu' }]
            : [
              { id: 11, university_number: '22110011', full_name_ar: 'طالبة أولى', full_name_en: 'First Student', academic_level: 'fourth', resolved_university_email: 'first@students.hebron.edu' },
              { id: 33, university_number: '22330033', full_name_ar: 'بدون بريد', full_name_en: 'No Address', academic_level: 'sixth', resolved_university_email: null },
            ], { last_page: 1 });
        }
        return envelope([]);
      }
      throw new Error('Unmocked request: ' + url);
    });

    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    await userEvent.click(await screen.findByRole('button', { name: 'Directory actions' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Email students' }));
    const dialog = screen.getByRole('dialog', { name: 'Email students' });
    await userEvent.click(within(dialog).getByRole('tab', { name: 'Specific students' }));
    await userEvent.click(await within(dialog).findByRole('checkbox', { name: 'Select student First Student' }));
    expect(within(dialog).getByRole('checkbox', { name: 'Select student No Address' })).toBeDisabled();
    await userEvent.selectOptions(within(dialog).getByLabelText('Filter student cohort'), 'fifth');
    await userEvent.click(await within(dialog).findByRole('checkbox', { name: 'Select student Second Student' }));
    expect(within(dialog).getByText('2 unique addresses in the draft')).toBeVisible();
    const gmail = new URL(within(dialog).getByRole('link', { name: 'Open Gmail' }).getAttribute('href') || '');
    expect(gmail.searchParams.get('bcc')).toBe('first@students.hebron.edu,second@students.hebron.edu');
  });

  it('does not create a mail link when the record has no usable address', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 4, roles: ['RTA'], assigned_levels: ['fifth'], permissions: [{ code: 'students.view', scope: 'global' }] });
      if (url.includes('/students/main-groups')) return envelope([]);
      if (url.includes('/students?')) return envelope([{ id: 11, university_number: '22310455', full_name_ar: 'طالب سريري', full_name_en: 'Clinical Student', academic_level: 'fifth', university_email: null, resolved_university_email: null, registration_status: 'active' }]);
      throw new Error(`Unmocked request: ${url}`);
    });

    renderWithProviders(<DirectoryPage kind="students" />, { route: '/directory' });
    expect((await screen.findAllByText('No email')).length).toBe(2);
    expect(screen.queryByRole('link', { name: /Email student/ })).not.toBeInTheDocument();
  });
});
