import { afterEach, expect, it, vi } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Routes, Route } from 'react-router-dom';
import { renderWithProviders } from '@/test/renderWithProviders';
import { PublicSimpleEventCheckInPage } from './PublicSimpleEventCheckInPage';

const id = '123e4567-e89b-42d3-a456-426614174000';
const event = { title_ar: 'لقاء الكلية', title_en: 'Faculty event', location_ar: 'الكلية', location_en: 'Faculty', starts_at: '2026-12-06T10:00:00Z', check_in_enabled: true };
const envelope = (data: unknown, status = 200) => new Response(JSON.stringify({ success: status < 400, data, message: status < 400 ? null : 'Please retry', errors: {} }), { status, headers: { 'Content-Type': 'application/json' } });
const renderPage = () => renderWithProviders(<Routes><Route path="/event-check-in/:publicId" element={<PublicSimpleEventCheckInPage />} /></Routes>, { route: '/event-check-in/' + id });
afterEach(() => { vi.restoreAllMocks(); localStorage.removeItem('cdms.locale'); });

it('records a student name, number and year without asking for an account or verification code', async () => {
  localStorage.setItem('cdms.locale', 'en'); document.cookie = 'XSRF-TOKEN=test';
  let body: unknown; const calls: string[] = [];
  vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
    const path = String(input); calls.push(path);
    if (path.includes('/auth/me')) return envelope(null, 401);
    if (init?.method === 'POST') { body = JSON.parse(String(init.body)); expect(new Headers(init.headers).get('X-Requested-With')).toBe('XMLHttpRequest'); return envelope({ recorded: true, already_recorded: false }); }
    return envelope(event);
  });
  renderPage();
  await userEvent.type(await screen.findByRole('textbox', { name: 'Full name' }), 'Student Name');
  await userEvent.type(screen.getByRole('textbox', { name: 'University number' }), '002210001');
  await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Academic year' }), 'fourth');
  expect(screen.queryByRole('textbox', { name: 'Phone number' })).not.toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Check in' }));
  expect(await screen.findByText('Your attendance is recorded')).toBeVisible();
  expect(body).toEqual({ attendee_type: 'student', name: 'Student Name', university_number: '002210001', academic_level: 'fourth' });
  expect(calls.some(path => /otp|identity/.test(path))).toBe(false);
});

it.each(['guest', 'staff'] as const)('lets %s omit their workplace, preserves inputs after failure, and does not send the hidden student number', async type => {
  localStorage.setItem('cdms.locale', 'en'); document.cookie = 'XSRF-TOKEN=test';
  let fail = true; const bodies: unknown[] = [];
  vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
    if (String(input).includes('/auth/me')) return envelope(null, 401);
    if (init?.method === 'POST') { bodies.push(JSON.parse(String(init.body))); return envelope(fail ? null : { recorded: true, already_recorded: true }, fail ? 503 : 200); }
    return envelope(event);
  });
  renderPage(); await screen.findByRole('textbox', { name: 'Full name' });
  await userEvent.type(screen.getByRole('textbox', { name: 'University number' }), '22000001');
  await userEvent.click(screen.getByRole('button', { name: type === 'staff' ? 'University staff' : 'Guest' }));
  await userEvent.type(screen.getByRole('textbox', { name: 'Full name' }), 'Guest Name');
  await userEvent.type(screen.getByRole('textbox', { name: 'Phone number' }), '0599123456');
  await userEvent.click(screen.getByRole('button', { name: 'Check in' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Please retry');
  expect(screen.getByRole('textbox', { name: 'Full name' })).toHaveValue('Guest Name');
  expect(screen.getByRole('textbox', { name: 'Phone number' })).toHaveValue('0599123456');
  expect(screen.getByRole('textbox', { name: type === 'staff' ? 'Faculty or department (optional)' : 'Workplace (optional)' })).not.toBeRequired();
  expect(screen.queryByRole('combobox', { name: 'Academic year' })).not.toBeInTheDocument();
  fail = false; await userEvent.click(screen.getByRole('button', { name: 'Check in' }));
  expect(await screen.findByText('You are already checked in')).toBeVisible();
  expect(bodies).toEqual(Array(2).fill({ attendee_type: type, name: 'Guest Name', phone: '0599123456', workplace: null }));
});

it('does not expose a form while check-in is closed', async () => {
  localStorage.setItem('cdms.locale', 'ar');
  vi.spyOn(window, 'fetch').mockImplementation(async input => String(input).includes('/auth/me') ? envelope(null, 401) : envelope({ ...event, check_in_enabled: false }));
  renderPage(); expect(await screen.findByText('تسجيل الحضور مغلق حاليًا.')).toBeVisible();
  expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
});

it.each(['registered', 'voided'])('does not offer another registration when this browser is %s', async device_status => {
  localStorage.setItem('cdms.locale', 'en');
  vi.spyOn(window, 'fetch').mockImplementation(async input => String(input).includes('/auth/me') ? envelope(null, 401) : envelope({ ...event, device_status }));
  renderPage();
  expect(await screen.findByText(device_status === 'registered' ? 'This browser has already checked in to this event' : 'The check-in from this browser was voided. Please contact the event organizer.')).toBeVisible();
  expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Check in' })).not.toBeInTheDocument();
});

it('requires the student year before posting and handles a browser registered in another tab', async () => {
  localStorage.setItem('cdms.locale', 'en'); document.cookie = 'XSRF-TOKEN=test';
  let posts = 0;
  vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
    if (String(input).includes('/auth/me')) return envelope(null, 401);
    if (init?.method === 'POST') { posts++; return envelope(null, 422); }
    return envelope({ ...event, device_status: posts ? 'registered' : 'available' });
  });
  renderPage();
  await userEvent.type(await screen.findByRole('textbox', { name: 'Full name' }), 'Test student');
  await userEvent.type(screen.getByRole('textbox', { name: 'University number' }), '002210001');
  await userEvent.click(screen.getByRole('button', { name: 'Check in' }));
  expect(posts).toBe(0);
  await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Academic year' }), 'sixth');
  await userEvent.click(screen.getByRole('button', { name: 'Check in' }));
  expect(await screen.findByText('This browser has already checked in to this event')).toBeVisible();
  expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
  expect(posts).toBe(1);
});
