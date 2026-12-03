import { afterEach, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { DirectoryPage } from './DirectoryPage';
const envelope=(data:unknown)=>new Response(JSON.stringify({success:true,data,errors:{},meta:{}}),{headers:{'Content-Type':'application/json'}});
afterEach(()=>{vi.restoreAllMocks();localStorage.clear();});
function mockDirectory(edit=true) {
  const calls:URL[]=[];
  vi.spyOn(window,'fetch').mockImplementation(async input=>{const url=new URL(String(input),'http://localhost');
    if(url.pathname.endsWith('/auth/me'))return envelope({id:9,name:'Test assistant',roles:['ADMIN_ASSISTANT'],permissions:(edit?['students.view','students.update','students.delete']:['students.view']).map(code=>({code,scope:'global'}))});
    if(url.pathname.endsWith('/main-groups'))return envelope(['R']);
    if(url.pathname.endsWith('/students')){calls.push(url);return envelope([{id:62,university_number:'22110001',full_name_ar:'طالب تجريبي',full_name_en:'Synthetic student',academic_level:'sixth',academic_registration_status:'registered',registration_status:'active',registration_main_group:'R',resolved_university_email:'student@example.edu'}]);}
    return envelope([]);
  });return calls;
}
it('keeps directory actions behind the menu and closes it with Escape',async()=>{
  mockDirectory();renderWithProviders(<DirectoryPage kind="students"/>);
  await screen.findByRole('link',{name:'Open student profile Synthetic student'});
  const tools=screen.getByRole('button',{name:'Directory actions'});
  expect(tools).toHaveAttribute('aria-expanded','false');
  expect(screen.queryByRole('button',{name:'Change cohort registration status'})).toBeNull();
  await userEvent.click(tools);expect(screen.getByRole('button',{name:'Change cohort registration status'})).toBeVisible();
  await userEvent.keyboard('{Escape}');expect(tools).toHaveAttribute('aria-expanded','false');expect(tools).toHaveFocus();
});
it('opens filters on demand, preserves search focus after results refresh, and clears selected filters',async()=>{
  const calls=mockDirectory();renderWithProviders(<DirectoryPage kind="students"/>);
  const search=await screen.findByRole('textbox',{name:'Search student directory'});
  const toggle=screen.getByRole('button',{name:'Filters'});expect(toggle).toHaveAttribute('aria-expanded','false');
  await userEvent.click(toggle);await userEvent.selectOptions(screen.getByLabelText('Filter by main group'),'R');
  await userEvent.selectOptions(screen.getByLabelText('Filter by gender'),'female');
  await userEvent.click(toggle);expect(toggle).toHaveAttribute('aria-expanded','false');
  await userEvent.type(search,'first');await waitFor(()=>expect(calls.at(-1)?.searchParams.get('search')).toBe('first'));expect(search).toHaveFocus();
  await userEvent.type(search,' last');expect(search).toHaveValue('first last');expect(search).toHaveFocus();
  await userEvent.click(toggle);await userEvent.click(screen.getByRole('button',{name:'Clear filters'}));
  expect(screen.getByLabelText('Filter by main group')).toHaveValue('');expect(screen.getByLabelText('Filter by gender')).toHaveValue('');expect(search).toHaveValue('first last');
});
it('keeps student profile and mail actions separate and respects read-only access',async()=>{
  mockDirectory(false);renderWithProviders(<DirectoryPage kind="students"/>);
  const profile=await screen.findByRole('link',{name:'Open student profile Synthetic student'});
  expect(profile).toHaveAttribute('href','/students/62');
  const row=profile.closest('article')!;const mail=within(row).getByRole('link',{name:'Email student Synthetic student'});
  expect(new URL(mail.getAttribute('href')!).searchParams.get('to')).toBe('student@example.edu');
  expect(mail).toHaveAttribute('target','_blank');expect(within(row).queryByRole('button',{name:'Edit student'})).toBeNull();expect(within(row).queryByRole('button',{name:'Delete student'})).toBeNull();
  expect(within(row).getByText('22110001')).toBeVisible();expect(within(row).getByText('R')).toBeVisible();
});
