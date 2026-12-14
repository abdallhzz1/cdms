import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderWithProviders } from '@/test/renderWithProviders';
import { FoundationHome } from './FoundationHome';

const envelope = (data: unknown) => new Response(JSON.stringify({ success: true, data, meta: {} }), { status: 200, headers: { 'Content-Type': 'application/json' } });
const permissions = ['students.view', 'attendance.review', 'assessment.review', 'clinical_field_monitoring.view', 'clinical_schedule.view', 'distribution.view', 'grades.view', 'reports.view', 'approvals.view', 'correspondence.view', 'tasks.view', 'meetings.manage', 'advising.view', 'quality.view', 'users.manage', 'roles.manage', 'settings.manage'];
const overview = (focus = 'cohort') => ({
  profile: { name: 'Test User', focus, roles: ['RTA'], assigned_levels: ['fourth'], academic_year: { id: 1, code: '2026/2027' } },
  attention: [], activity: [{ key: 'old', title: 'Old audit update' }],
  charts: [{ key: 'attendance_status', title_en: 'Attendance status', items: [{ value: 10 }] }],
});
function mockDashboard(focus = 'cohort', codes = permissions, extra = {}) {
  return vi.spyOn(window, 'fetch').mockImplementation(async input => {
    const url = String(input);
    if (url.includes('/auth/me')) return envelope({ id: 4, name: 'Test User', roles: ['RTA'], permissions: codes.map(code => ({ code, scope: 'global' })) });
    if (url.includes('/dashboard/overview')) return envelope({ ...overview(focus), ...extra });
    throw new Error(`Unmocked request: ${url}`);
  });
}
afterEach(() => { vi.restoreAllMocks(); localStorage.removeItem('cdms.locale'); });

describe('simplified daily dashboard', () => {
  it.each(['ar', 'en'])('keeps the home compact and bilingual in %s', async locale => {
    localStorage.setItem('cdms.locale', locale);
    mockDashboard();
    const ar = locale === 'ar';
    renderWithProviders(<FoundationHome />);
    const main = await screen.findByRole('main', { name: ar ? 'مساحة العمل اليومية' : 'Daily workspace' });
    expect(main).toHaveAttribute('dir', ar ? 'rtl' : 'ltr');
    expect(await screen.findByText('2026/2027')).toBeVisible();
    expect(screen.getByText(ar ? 'الدفعات: الرابعة' : 'Cohorts: Fourth year')).toBeVisible();
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(ar ? 'لوحة التحكم' : 'Dashboard');
    expect(screen.queryByRole('tablist')).not.toBeInTheDocument();
    expect(screen.queryByRole('img')).not.toBeInTheDocument();
    expect(screen.queryByText('Old audit update')).not.toBeInTheDocument();
    expect(within(main).getAllByRole('region')).toHaveLength(1);
    expect(screen.getByText(ar ? 'لا توجد أعمال تحتاج متابعة حالياً.' : 'Nothing needs follow-up right now.')).toBeVisible();
  });

  it.each([
    ['cohort', ['/attendance', '/assessments', '/clinical-field-monitoring', '/directory', '/clinical/schedule', '/inbox']],
    ['system', ['/users', '/admin/permissions', '/admin/settings', '/approvals', '/operational/reports', '/tasks']],
    ['faculty_leadership', ['/approvals', '/operational/reports', '/clinical-field-monitoring', '/grades', '/meetings', '/inbox']],
    ['department', ['/assessments', '/clinical/schedule', '/grades', '/clinical-field-monitoring', '/attendance', '/approvals']],
    ['operations', ['/directory', '/distribution', '/grades', '/attendance', '/meetings', '/inbox']],
  ])('limits %s shortcuts to the six most relevant permitted screens', async (focus, routes) => {
    localStorage.setItem('cdms.locale', 'en');
    mockDashboard(focus);
    renderWithProviders(<FoundationHome />);
    await screen.findByText('2026/2027');
    expect(within(screen.getByRole('navigation', { name: 'Quick access' })).getAllByRole('link').map(link => link.getAttribute('href'))).toEqual(routes);
  });

  it('hides shortcuts without permission and works with an empty permission list', async () => {
    localStorage.setItem('cdms.locale', 'en');
    mockDashboard('cohort', ['tasks.view']);
    renderWithProviders(<FoundationHome />);
    const nav = await screen.findByRole('navigation', { name: 'Quick access' });
    expect(within(nav).getAllByRole('link')).toHaveLength(1);
    expect(within(nav).getByRole('link', { name: 'My tasks' })).toHaveAttribute('href', '/tasks');
    expect(screen.queryByRole('link', { name: 'Students' })).not.toBeInTheDocument();
  });

  it('prioritizes urgent follow-ups, hides zero counts, and expands the rest', async () => {
    localStorage.setItem('cdms.locale', 'en');
    mockDashboard('cohort', [], { attention: [
      ...[1, 2, 3, 4].map(key => ({ key: `notice-${key}`, label_en: `Notice ${key}`, count: 1, route: '/tasks', severity: 'notice' })),
      { key: 'empty', label_en: 'Zero follow-up', count: 0, route: '/tasks', severity: 'urgent' },
      { key: 'urgent', label_en: 'Urgent action', count: 2, route: '/tasks', severity: 'urgent' },
    ] });
    renderWithProviders(<FoundationHome />);
    const section = await screen.findByRole('region', { name: 'Needs your attention' });
    await within(section).findByText('Urgent action');
    expect(screen.queryByRole('navigation')).not.toBeInTheDocument();
    expect(within(section).getAllByRole('link')[0]).toHaveTextContent('Urgent action');
    expect(within(section).getAllByRole('link')).toHaveLength(4);
    expect(screen.queryByText('Zero follow-up')).not.toBeInTheDocument();
    const toggle = within(section).getByRole('button', { name: 'Show remaining follow-ups (1)' });
    await userEvent.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'true');
    expect(within(section).getByText('Notice 4')).toBeVisible();
    await userEvent.click(toggle);
    expect(within(section).queryByText('Notice 4')).not.toBeInTheDocument();
  });

  it('keeps permitted shortcuts usable when overview loading fails', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      if (String(input).includes('/auth/me')) return envelope({ id: 4, name: 'Test User', roles: ['RTA'], permissions: [{ code: 'students.view', scope: 'global' }] });
      throw new Error('Network unavailable');
    });
    renderWithProviders(<FoundationHome />);
    expect(await screen.findByText('Could not load follow-ups')).toBeVisible();
    expect(screen.getByRole('link', { name: 'Students' })).toHaveAttribute('href', '/directory');
  });
});
