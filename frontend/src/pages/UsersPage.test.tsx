import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { UsersPage } from './UsersPage';
import * as apiClient from '@/api/client';

const envelope=(data:unknown)=>new Response(JSON.stringify({success:true,data,message:null,meta:{}}),{status:200,headers:{'Content-Type':'application/json'}});

afterEach(()=>{vi.restoreAllMocks();localStorage.removeItem('cdms.locale');document.cookie='XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'});

describe('UsersPage multi-role assignment',()=>{
  it('creates a basic lecturer without implicitly selecting a clinical role',async()=>{
    localStorage.setItem('cdms.locale','en');document.cookie='XSRF-TOKEN=test; path=/';
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope({id:1,name:'System Admin',email:'admin@example.edu',roles:['SYS_ADMIN'],permissions:[{code:'users.manage',scope:'global'}]});
      if(url.includes('/users/departments-for-assignment'))return envelope([]);
      if(url.includes('/users/roles'))return envelope([]);
      if(url.includes('/users?'))return envelope({items:[],total:0,last_page:1});
      if(url.endsWith('/api/v1/users')&&init?.method==='POST')return envelope({id:9});
      throw Error(url);
    });
    renderWithProviders(<UsersPage/>);
    await userEvent.click(await screen.findByRole('button',{name:'Add account'}));
    expect(screen.getByLabelText('Clinical Supervisor')).not.toBeChecked();
    await userEvent.type(screen.getByLabelText('Full name'),'Basic Lecturer');
    await userEvent.type(screen.getByLabelText('University email'),'basic@example.edu');
    await userEvent.type(screen.getByLabelText(/Initial password/),'Strong!Password123');
    await userEvent.click(screen.getByLabelText('Basic Sciences Lecturer'));
    await userEvent.click(screen.getByRole('button',{name:'Save account & roles'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input,init])=>String(input).endsWith('/api/v1/users')&&JSON.parse(String(init?.body)).roles.join(',')==='BASIC_LECTURER')).toBe(true));
  });
  it('submits department head and clinical supervisor roles together',async()=>{
    localStorage.setItem('cdms.locale','en');document.cookie='XSRF-TOKEN=test; path=/';
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope({id:1,name:'System Admin',email:'admin@hebron.edu',roles:['SYS_ADMIN'],permissions:[{code:'users.manage',scope:'global'}]});
      if(url.includes('/users/departments-for-assignment'))return envelope([{id:4,name_ar:'الجراحة',name_en:'Surgery',code:'SURG'}]);
      if(url.includes('/users/roles'))return envelope([]);
      if(url.includes('/users?'))return envelope({items:[],total:0,last_page:1});
      if(url.endsWith('/api/v1/users')&&init?.method==='POST')return envelope({id:9});
      throw new Error(`Unmocked request ${url}`);
    });
    renderWithProviders(<UsersPage/>);
    await userEvent.click(await screen.findByRole('button',{name:'Add account'}));
    await userEvent.type(screen.getByLabelText('Full name'),'Dr Multi Role');
    await userEvent.type(screen.getByLabelText('University email'),'multi@hebron.edu');
    await userEvent.type(screen.getByLabelText(/Initial password/),'Strong!Password123');
    await userEvent.click(screen.getByLabelText('Clinical Supervisor'));
    await userEvent.click(screen.getByLabelText('Department Head'));
    await userEvent.selectOptions(screen.getByLabelText(/Department for scoped role/),'4');
    await userEvent.click(screen.getByRole('button',{name:'Save account & roles'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input,init])=>String(input).endsWith('/api/v1/users')&&String(init?.body).includes('"roles":["CLINICAL_SUPERVISOR","DEPARTMENT_HEAD"]')&&String(init?.body).includes('"department_id":4'))).toBe(true));
  });

  it('exports all matching server accounts for the selected role and search rather than only loaded rows',async()=>{
    localStorage.setItem('cdms.locale','en');
    const download=vi.spyOn(apiClient,'downloadApiFile').mockResolvedValue();
    vi.spyOn(window,'fetch').mockImplementation(async input=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope({id:1,roles:['SYS_ADMIN'],permissions:[{code:'users.manage',scope:'global'}]});
      if(url.includes('/users/roles'))return envelope([{id:1,code:'CLINICAL_SUPERVISOR',name_key:'roles.clinical_supervisor.name'},{id:2,code:'CUSTOM_REVIEWER',name_key:'roles.custom.name'}]);
      if(url.includes('/users/departments-for-assignment'))return envelope([]);
      if(url.includes('/users?'))return envelope({items:[],total:700,last_page:2});
      throw Error(url);
    });
    renderWithProviders(<UsersPage/>);
    await userEvent.click(await screen.findByRole('button',{name:'Clinical Supervisor'}));
    await userEvent.type(screen.getByPlaceholderText('Search by name or university email...'),'  Doctor Ahmed  ');
    const exportButton=screen.getByRole('button',{name:'Export Excel'});
    expect(exportButton).toBeEnabled();
    await userEvent.click(exportButton);
    await waitFor(()=>expect(download).toHaveBeenCalledTimes(1));
    expect(download).toHaveBeenLastCalledWith('/users/export?role=CLINICAL_SUPERVISOR&search=Doctor+Ahmed','user-accounts.xlsx');
    await userEvent.clear(screen.getByPlaceholderText('Search by name or university email...'));
    await userEvent.click(screen.getByRole('button',{name:'CUSTOM_REVIEWER'}));
    await userEvent.click(exportButton);
    await waitFor(()=>expect(download).toHaveBeenLastCalledWith('/users/export?role=CUSTOM_REVIEWER','user-accounts.xlsx'));
    await userEvent.click(screen.getByRole('button',{name:'All accounts'}));
    await userEvent.click(exportButton);
    await waitFor(()=>expect(download).toHaveBeenLastCalledWith('/users/export','user-accounts.xlsx'));
  });

  it('shows export failures and lets the user retry',async()=>{
    localStorage.setItem('cdms.locale','en');
    const download=vi.spyOn(apiClient,'downloadApiFile').mockRejectedValueOnce(new apiClient.ApiError('Export unavailable',500)).mockResolvedValue();
    vi.spyOn(window,'fetch').mockImplementation(async input=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope({id:1,roles:['SYS_ADMIN'],permissions:[{code:'users.manage',scope:'global'}]});
      if(url.includes('/users/roles')||url.includes('/users/departments-for-assignment'))return envelope([]);
      if(url.includes('/users?'))return envelope({items:[],total:0,last_page:1});
      throw Error(url);
    });
    renderWithProviders(<UsersPage/>);
    await userEvent.click(await screen.findByRole('button',{name:'Export Excel'}));
    expect(await screen.findByRole('alert')).toHaveTextContent('Export unavailable');
    await userEvent.click(screen.getByRole('button',{name:'Export Excel'}));
    await waitFor(()=>expect(download).toHaveBeenCalledTimes(2));
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });
});
