import { afterEach, expect, it, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { SupervisorOscePage } from './SupervisorOscePage';

const envelope=(data:unknown)=>new Response(JSON.stringify({success:true,data,errors:{},meta:{}}),{headers:{'Content-Type':'application/json'}});
afterEach(()=>{vi.unstubAllGlobals();localStorage.clear();});
it('shows only groups in the selected clinical period and loads the corresponding roster',async()=>{
  localStorage.setItem('cdms_locale','en');
  const user={id:1,name:'Doctor',roles:['CLINICAL_SUPERVISOR'],permissions:[{code:'supervisor.workspace.view',scope:'global'},{code:'assessment.create',scope:'global'}]};
  const assignments=[1,2].map(n=>({id:n,student_subgroup_id:n,student_subgroup:{name:`Q${n}`,group:{name:'Q'}},rotation_block:{rotation:{academic_year:{code:'2026/2027'},clinical_period:{id:n,name_ar:`الفترة ${n}`,name_en:`Period ${n}`,sequence:n},course:{id:1,name_ar:'الباطني',name_en:'Medicine'}}}}));
  const calls:string[]=[];
  vi.stubGlobal('fetch',vi.fn(async(input:RequestInfo|URL)=>{const url=String(input);calls.push(url);if(url.includes('/auth/me'))return envelope(user);if(url.endsWith('/groups'))return envelope({assignments});if(url.includes('/my-supervisor-osce?'))return envelope({course:{id:1,code:'MED',name_ar:'الباطني',name_en:'Medicine'},max_score:25,students:[{student:{id:url.includes('assignment_id=2')?2:1,university_number:'123',full_name_ar:'طالب',full_name_en:url.includes('assignment_id=2')?'Student Two':'Student One'},osce_score:null,grade_status:null}]});return envelope({});}));
  renderWithProviders(<SupervisorOscePage/>);
  const period=await screen.findByLabelText('Clinical period');
  expect(within(period).getAllByRole('option')).toHaveLength(2);
  const group=screen.getByLabelText('Group');
  expect(within(group).getByRole('option').textContent).toContain('Q1');
  expect(within(group).queryByText(/Q2/)).toBeNull();
  await screen.findByText('Student One');
  await userEvent.selectOptions(period,'2026/2027|2');
  await screen.findByText('Student Two');
  expect(within(group).getByRole('option').textContent).toContain('Q2');
  expect(screen.queryByText('Student One')).toBeNull();
  expect(calls.some(url=>url.includes('assignment_id=2'))).toBe(true);
});
