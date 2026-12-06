import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { ClinicalStudentFeedbackPage } from './ClinicalStudentFeedbackPage';

const response = (data: unknown, meta = {}) => new Response(JSON.stringify({ success: true, data, message: null, meta }), { status: 200, headers: { 'Content-Type': 'application/json' } });
const rotation = { id: 1, course_ar: 'الجراحة', course_en: 'Surgery', year: '2026/2027', period_ar: 'الأولى', period_en: 'Period one', academic_level: 'fourth', window_id: 9, is_enabled: true, from_week: 1, ends_on: '2026-10-24', weeks: 12 };
afterEach(() => { vi.restoreAllMocks(); localStorage.removeItem('cdms.locale'); document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'; });

describe('clinical feedback review permissions', () => {
  it('shows one supervisor summary with new question counts and collapsed weekly details', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const metrics = { experience: 4, supervision: 4, attendance: 3, respect: 4, responses: 4, rating_counts: { experience: 4, supervision: 4, attendance: 2, respect: 2 } };
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 3, name: 'Reader', roles: ['QUALITY'], permissions: [{ code: 'clinical_feedback.view', scope: 'global' }, { code: 'clinical_feedback.test', scope: 'global' }] });
      if (url.includes('/options')) return response({ rotations: [rotation], minimum_responses: 1 });
      if (url.includes('/reports?')) return response([{ id: 'supervisor', supervisor_en: 'Dr Clinical', from_week: 1, to_week: 2, ...metrics, weeks: [
        { id: 'w1', from_week: 1, to_week: 1, ...metrics, responses: 1 },
        { id: 'w2', from_week: 2, to_week: 2, ...metrics, responses: 3, attendance: null, rating_counts: { ...metrics.rating_counts, attendance: 0 } },
      ] }]);
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    expect(await screen.findByRole('heading', { name: 'Dr Clinical' })).toBeVisible();
    expect(screen.getAllByRole('article')).toHaveLength(1);
    expect(screen.getAllByText('Attendance commitment')[0]).toBeVisible();
    expect(screen.getByText('Week 1')).not.toBeVisible();
    expect(screen.queryByRole('tab', { name: 'Test student portal' })).not.toBeInTheDocument();
    await userEvent.click(screen.getByText('Weekly details'));
    expect(screen.getByText('Week 1')).toBeVisible();
    const week2 = screen.getByRole('region', { name: 'Week 2' });
    expect(within(week2).getByText('Ratings: 0')).toBeVisible();
    expect(within(week2).getByText('—')).toBeVisible();
    expect(screen.getAllByRole('heading', { name: 'Dr Clinical' })).toHaveLength(1);
  });

  it('does not grant feedback access through obsolete test-only permissions', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      if (String(input).includes('/auth/me')) return response({ id: 3, name: 'Old tester', roles: ['ADMIN_ASSISTANT'], permissions: [{ code: 'clinical_feedback.test', scope: 'global' }] });
      throw new Error('Obsolete testing permission must not request feedback data');
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    expect(await screen.findByText('You do not have access to this workspace.')).toBeVisible();
    expect(screen.queryByRole('tab')).not.toBeInTheDocument();
  });

  it('keeps Arabic rating averages ordered as value / maximum', async () => {
    localStorage.setItem('cdms.locale', 'ar');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 3, name: 'Reader', roles: ['QUALITY'], permissions: [{ code: 'clinical_feedback.view', scope: 'global' }] });
      if (url.includes('/options')) return response({ rotations: [rotation], student_url: '/portal/clinical-assessments', minimum_responses: 1 });
      if (url.includes('/reports?')) return response([{ id: 'batch-1', from_week: 1, to_week: 1, responses: 5, supervisor_ar: 'مشرف', experience: 4.2, supervision: 4.5 }]);
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    expect(await screen.findByText('4.2 / 5')).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText('4.5 / 5')).toHaveAttribute('dir', 'ltr');
  });

  it('shows original comments grouped by supervisor without editing or publication controls', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 1, name: 'Reader', roles: ['ADMIN_ASSISTANT'], permissions: [{ code: 'clinical_feedback.comments', scope: 'global' }, { code: 'clinical_feedback.moderate', scope: 'global' }] });
      if (url.includes('/options')) return response({ rotations: [rotation], minimum_responses: 1 });
      if (url.includes('/comments?')) return response([
        { id: 'comment-1', supervisor_key: 'doctor-1', window_id: 9, from_week: 1, to_week: 1, text: 'Original student note', reviewed_text: 'MUST NOT REPLACE THE ORIGINAL', supervisor_en: 'Dr Clinical' },
        { id: 'comment-2', supervisor_key: 'doctor-1', window_id: 9, from_week: 2, to_week: 2, text: 'Another original note', supervisor_en: 'Dr Clinical' },
      ], { current_page: 1, last_page: 1 });
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    expect(await screen.findByText('Original student note')).toBeVisible();
    expect(screen.getByText('Another original note')).toBeVisible();
    expect(screen.queryByText('MUST NOT REPLACE THE ORIGINAL')).not.toBeInTheDocument();
    expect(screen.getAllByRole('heading', { name: 'Dr Clinical' })).toHaveLength(1);
    expect(screen.getAllByRole('article')).toHaveLength(1);
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Save|Edit/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('tab', { name: 'Access and publication' })).not.toBeInTheDocument();
    expect(screen.getByText('Comments are shown as submitted and cannot be edited.')).toBeVisible();
    expect(screen.queryByRole('navigation', { name: 'Comment pages' })).not.toBeInTheDocument();
  });

  it('finds supervisors within the current results without mixing response summaries', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 1, name: 'Reader', roles: ['QUALITY'], permissions: [{ code: 'clinical_feedback.view', scope: 'global' }] });
      if (url.includes('/options')) return response({ rotations: [rotation], minimum_responses: 1 });
      if (url.includes('/reports?')) return response([
        { id: 'a', supervisor_en: 'Dr Alpha', supervisor_ar: 'أحمد', from_week: 1, to_week: 1, responses: 2, experience: 4, supervision: 4 },
        { id: 'b', supervisor_en: 'Dr Beta', supervisor_ar: 'خالد', from_week: 1, to_week: 1, responses: 1, experience: 3, supervision: 3 },
      ]);
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    const search = await screen.findByRole('searchbox', { name: 'Find a supervisor' });
    await userEvent.type(search, 'beta');
    expect(screen.getByRole('heading', { name: 'Dr Beta' })).toBeVisible();
    expect(screen.queryByRole('heading', { name: 'Dr Alpha' })).not.toBeInTheDocument();
    await userEvent.clear(search); await userEvent.type(search, 'أحمد');
    expect(screen.getByRole('heading', { name: 'Dr Alpha' })).toBeVisible();
    await userEvent.type(search, ' missing');
    expect(screen.getByText('No supervisor matches your search.')).toBeVisible();
  });

  it('filters separate period, cohort and course selectors and resets dependent selections', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const rotations = [
      { ...rotation, period_key: 'year1|p1' },
      { ...rotation, id: 2, window_id: 10, period_key: 'year1|p1', academic_level: 'fifth', course_en: 'Medicine' },
      { ...rotation, id: 3, window_id: 11, period_key: 'year1|p1', academic_level: 'fifth', course_en: 'Pediatrics' },
      { ...rotation, id: 4, window_id: 12, period_key: 'year1|p2', period_en: 'Period two', academic_level: 'sixth', course_en: 'Obstetrics' },
    ];
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 3, name: 'Reader', roles: ['QUALITY'], permissions: [{ code: 'clinical_feedback.view', scope: 'global' }] });
      if (url.includes('/options')) return response({ rotations, minimum_responses: 1 });
      if (url.includes('/reports?')) return response([]);
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    const period = await screen.findByRole('combobox', { name: 'Clinical period' });
    const cohort = screen.getByRole('combobox', { name: 'Cohort' });
    const course = screen.getByRole('combobox', { name: 'Course' });
    expect(within(period).getAllByRole('option')).toHaveLength(2);
    expect(within(cohort).getAllByRole('option')).toHaveLength(2);
    expect(within(course).getAllByRole('option').map(o => o.textContent)).toEqual(['Surgery']);
    await userEvent.selectOptions(cohort, 'fifth');
    expect(within(course).getAllByRole('option').map(o => o.textContent)).toEqual(['Medicine', 'Pediatrics']);
    await userEvent.selectOptions(course, '3');
    await userEvent.selectOptions(period, 'year1|p2');
    expect(cohort).toHaveValue('sixth'); expect(course).toHaveValue('4');
    expect(within(course).queryByRole('option', { name: 'Surgery' })).not.toBeInTheDocument();
    await userEvent.selectOptions(period, 'year1|p1');
    expect(cohort).toHaveValue('fourth'); expect(course).toHaveValue('1');
  });

  it('defaults to publishing the full week range and confirms standing publication even when no grades exist', async () => {
    localStorage.setItem('cdms.locale', 'en'); document.cookie = 'XSRF-TOKEN=test';
    const bodies: unknown[] = [];
    vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 3, name: 'Publisher', roles: ['QUALITY'], permissions: [{ code: 'clinical_feedback.publish_marks', scope: 'global' }] });
      if (url.includes('/options')) return response({ rotations: [{ ...rotation, from_week: 3 }], minimum_responses: 1 });
      if (url.endsWith('/windows/9/marks')) { bodies.push(JSON.parse(String(init?.body))); return response({ published: 0 }); }
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    const publish = await screen.findByRole('button', { name: 'Publish selected weeks' });
    expect(within(screen.getByRole('combobox', { name: 'From week' })).queryByRole('option', { name: '1' })).not.toBeInTheDocument();
    await userEvent.click(publish);
    expect(await screen.findByText(/Weeks 3–12 are published/)).toBeVisible();
    expect(bodies).toEqual([{ from_week: 3, to_week: 12 }]);
  });

  it('shows a single response immediately, refreshes the same summary automatically and has no batch release controls', async () => {
    localStorage.setItem('cdms.locale', 'en');
    let reads = 0;
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 3, name: 'Director', roles: ['CLINICAL_DIRECTOR'], permissions: ['view', 'manage'].map(action => ({ code: `clinical_feedback.${action}`, scope: 'global' })) });
      if (url.includes('/options')) return response({ rotations: [rotation], minimum_responses: 1 });
      if (url.includes('/reports?')) { reads++; return response([{ id: 'stable-group', from_week: 1, to_week: 1, responses: reads === 1 ? 1 : 2, supervisor_en: 'Supervisor', experience: reads === 1 ? 4 : 3, supervision: null }]); }
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    expect(await screen.findByText('Responses: 1')).toBeVisible();
    expect(screen.getByText('4 / 5')).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText(/Replies appear immediately/)).toBeVisible();
    expect(await screen.findByText('Responses: 2', {}, { timeout: 6500 })).toBeVisible();
    expect(screen.getByText('3 / 5')).toBeVisible();
    expect(screen.getAllByRole('article')).toHaveLength(1);
    await userEvent.click(screen.getByRole('tab', { name: 'Access and publication' }));
    expect(screen.getByRole('button', { name: 'Save settings' })).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Release eligible batches' })).not.toBeInTheDocument();
    expect(screen.queryByText(/at least five/)).not.toBeInTheDocument();
  }, 10_000);

  it('shows an empty state for an unconfigured course instead of waiting indefinitely for a disabled report query', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return response({ id: 3, name: 'Reader', roles: ['QUALITY'], permissions: [{ code: 'clinical_feedback.view', scope: 'global' }] });
      if (url.includes('/options')) return response({ rotations: [{ ...rotation, window_id: null, is_enabled: false }], minimum_responses: 1 });
      throw new Error(url);
    });
    renderWithProviders(<ClinicalStudentFeedbackPage />);
    expect(await screen.findByText('No responses are available for this selection yet.')).toBeVisible();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });
});
