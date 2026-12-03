import { afterEach, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { DirectoryPage } from '@/pages/DirectoryPage';
import { StudentRegistrationDialog } from './StudentRegistrationDialog';
const envelope=(data:unknown)=>new Response(JSON.stringify({success:true,data,errors:{},meta:{}}),{headers:{'Content-Type':'application/json'}});
const cohorts=[{value:'sixth',label_ar:'السادسة',label_en:'Sixth'}];
afterEach(()=>{vi.restoreAllMocks();localStorage.clear();});
it('previews a complete selected cohort and sends only the registration change after explicit confirmation',async()=>{
  let saved:unknown;let writes=0;
  vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
    const url=String(input);if(url.includes('/registration-status/preview'))return envelope({total_count:90,registered_count:5,unregistered_count:85,change_count:85,version:'a'.repeat(64)});
    if(url.endsWith('/registration-status')){saved=JSON.parse(String(init?.body));writes++;return envelope({updated_count:85});}
    return envelope(null);
  });
  renderWithProviders(<StudentRegistrationDialog cohorts={cohorts} initialLevel="" onClose={()=>{}}/>);
  const confirm=screen.getByRole('button',{name:'Confirm change'});expect(confirm).toBeDisabled();
  await userEvent.selectOptions(screen.getByLabelText('Registration cohort'),'sixth');
  await screen.findByText('85 students will be changed to “Registered”.');expect(writes).toBe(0);
  await userEvent.click(confirm);await screen.findByRole('status');
  expect(saved).toEqual({academic_level:'sixth',status:'registered',version:'a'.repeat(64)});expect(writes).toBe(1);
});
it('refreshes the preview and requires another confirmation when the cohort changes on the server',async()=>{
  let reads=0;
  vi.spyOn(window,'fetch').mockImplementation(async(input)=>{const url=String(input);
    if(url.includes('/registration-status/preview'))return envelope({total_count:reads++?11:10,registered_count:0,unregistered_count:11,change_count:reads>1?11:10,version:(reads>1?'b':'a').repeat(64)});
    if(url.endsWith('/registration-status'))return new Response(JSON.stringify({success:false,message:'Review the refreshed counts.',errors:{version:['Changed']},meta:{}}),{status:422,headers:{'Content-Type':'application/json'}});
    return envelope(null);
  });
  renderWithProviders(<StudentRegistrationDialog cohorts={cohorts} initialLevel="sixth" onClose={()=>{}}/>);
  await screen.findByText('10 students will be changed to “Registered”.');await userEvent.click(screen.getByRole('button',{name:'Confirm change'}));
  await screen.findByText('11 students will be changed to “Registered”.');expect(await screen.findByRole('alert')).toHaveTextContent('Review the refreshed counts.');
});
for(const edit of [false,true]) it(edit?'shows the action for a student editor':'hides the action for a read-only user',async()=>{
  vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope({id:2,name:'Assistant',roles:['ADMIN_ASSISTANT'],permissions:(edit?['students.view','students.update']:['students.view']).map(code=>({code,scope:'global'}))}):envelope([]));
  renderWithProviders(<DirectoryPage kind="students"/>);
  await screen.findByRole('heading',{name:'Student Directory'});
  await userEvent.click(screen.getByRole('button',{name:'Directory actions'}));
  await waitFor(()=>expect(Boolean(screen.queryByRole('button',{name:'Change cohort registration status'}))).toBe(edit));
});
