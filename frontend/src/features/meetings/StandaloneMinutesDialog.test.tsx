import { afterEach, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { StandaloneMinutesDialog } from './StandaloneMinutesDialog';

afterEach(()=>{vi.unstubAllGlobals();localStorage.clear();});
it('saves minutes directly through the standalone endpoint',async()=>{
  localStorage.setItem('cdms_locale','en');let saved:Record<string,unknown>|null=null;
  vi.stubGlobal('fetch',vi.fn(async(input:RequestInfo|URL,init?:RequestInit)=>{if(String(input).includes('/meetings/minutes'))saved=JSON.parse(String(init?.body));return new Response(JSON.stringify({success:true,data:{id:10},errors:{},meta:{}}),{headers:{'Content-Type':'application/json'}});}));
  const close=vi.fn();renderWithProviders(<StandaloneMinutesDialog onClose={close}/>);
  await userEvent.type(screen.getByLabelText('Minutes title'),'External meeting');
  await userEvent.type(screen.getByLabelText('Minutes and discussion'),'Discussed the clinical training plan.');
  expect(screen.queryByLabelText('Status')).toBeNull();
  await userEvent.click(screen.getByRole('button',{name:'Save minutes'}));
  await waitFor(()=>expect(close).toHaveBeenCalled());
  expect(saved).toMatchObject({meeting_type:'External meeting',discussion_summary:'Discussed the clinical training plan.'});
});
