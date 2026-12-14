import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { DistributionPage } from './DistributionPage';

const envelope = (data: unknown) => new Response(JSON.stringify({ success: true, data, message: null, meta: {} }), {
  status: 200,
  headers: { 'Content-Type': 'application/json' },
});

afterEach(() => { vi.restoreAllMocks(); localStorage.removeItem('cdms.locale'); });

describe('clinical distribution phone workspace', () => {
  it('opens the clinical period covering today for the selected level', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const fetchSpy = vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({id:1,roles:['SYS_ADMIN'],permissions:[{code:'distribution.view',scope:'global'}]});
      if (url.includes('/course-distribution/options')) return envelope({
        academic_years:[{id:1,code:'2026/2027',is_current:true}],
        clinical_periods:[
          {id:1,academic_year_id:1,name_ar:'الفترة الأولى',name_en:'First period',sequence:1,start_date:'2000-01-01',end_date:'2020-12-31',weeks_count:12,status:'active'},
          {id:2,academic_year_id:1,name_ar:'الفترة الثانية',name_en:'Second period',sequence:2,start_date:'2021-01-01',end_date:'2099-12-31',weeks_count:12,status:'active'},
        ],
        courses:[{id:3,code:'M1460',name_ar:'باطني',name_en:'Medicine',academic_level:'fourth'}],hospitals:[],unassigned_doctors:[],
      });
      if (url.includes('/course-distribution/schedule?')) return envelope({rotation:null,version:null,blocks:[],rows:[],cells:[],subgroups:[],hospitals:[],unassigned_doctors:[]});
      throw new Error(`Unmocked request: ${url}`);
    });
    renderWithProviders(<DistributionPage/>,{route:'/distribution'});
    await userEvent.click(await screen.findByRole('button',{name:'Year and period'}));
    await waitFor(() => expect(screen.getByRole('combobox',{name:'Clinical period'})).toHaveValue('2'));
    expect(screen.queryByRole('option',{name:/Full year/})).not.toBeInTheDocument();
    await waitFor(() => expect(fetchSpy.mock.calls.some(([url]) => String(url).includes('clinical_period_id=2'))).toBe(true));
    expect(fetchSpy.mock.calls.some(([url]) => String(url).includes('schedule_scope=annual'))).toBe(false);
  });

  it('shows one selected week at a time and groups physician rows under their site', async () => {
    localStorage.setItem('cdms.locale', 'en');
    vi.spyOn(window, 'fetch').mockImplementation(async input => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope({ id: 1, roles: ['SYS_ADMIN'], permissions: [{ code: 'distribution.view', scope: 'global' }] });
      if (url.includes('/course-distribution/options')) return envelope({
        academic_years: [{ id: 1, code: '2026/2027', start_date: '2026-09-01', end_date: '2027-06-30', is_current: true }],
        clinical_periods: [{ id: 2, academic_year_id: 1, code: 'P1', name_ar: 'الفترة الأولى', name_en: 'First period', sequence: 1, start_date: '2026-09-01', end_date: '2026-09-14', weeks_count: 2, status: 'active' }],
        courses: [{ id: 3, code: 'M1460', name_ar: 'الطب الباطني', name_en: 'Internal Medicine', academic_level: 'fourth' }],
        hospitals: [{ id: 4, site_code: 'A', name_ar: 'الأهلي', name_en: 'Ahli Hospital', supervisors: [] }],
        unassigned_doctors: [],
      });
      if (url.includes('/course-distribution/schedule?')) return envelope({
        rotation: { id: 5, name: 'Internal Medicine', start_date: '2026-09-01', duration_weeks: 2 },
        version: { id: 6, status: 'published', updated_at: '2026-09-01' },
        blocks: [{ id: 7, block_code: 'W1', from_week: 1, to_week: 1 }, { id: 8, block_code: 'W2', from_week: 2, to_week: 2 }],
        subgroups: [], hospitals: [], unassigned_doctors: [],
        rows: [{ id: 9, row_type: 'doctor', training_site_id: 4, training_site: { id: 4, name_ar: 'الأهلي', name_en: 'Ahli Hospital' }, person: { id: 10, full_name_ar: 'د. أحمد', full_name_en: 'Dr Ahmad', work_schedules: [
          {training_site_id:4,days:[{day:'saturday',status:'work'}]},
          {training_site_id:5,days:[{day:'monday',status:'work'}]},
        ] } }],
        cells: [{ course_schedule_row_id: 9, rotation_block_id: 7, training_site_id: 4, subgroup_id: 11, subgroup_name: 'L1' }, { course_schedule_row_id: 9, rotation_block_id: 8, training_site_id: 4, subgroup_id: 12, subgroup_name: 'L2' }],
      });
      throw new Error(`Unmocked request: ${url}`);
    });

    renderWithProviders(<DistributionPage />, { route: '/distribution' });
    const mobile = await screen.findByRole('region', { name: 'Mobile weekly distribution' });
    expect(screen.queryByRole('button', {name:'Schedule tools'})).not.toBeInTheDocument();
    expect(within(mobile).getByText('Ahli Hospital')).toBeVisible();
    expect(within(mobile).getByText('Dr Ahmad')).toBeVisible();
    expect(within(mobile).getByText('Dr Ahmad: Sat')).toBeVisible();
    expect(within(mobile).queryByText('Dr Ahmad: Sat، Mon')).not.toBeInTheDocument();
    expect(within(mobile).getByText('L1')).toBeVisible();
    expect(within(mobile).queryByText('L2')).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Next week' }));
    expect(within(mobile).getByText('L2')).toBeVisible();
    expect(within(mobile).queryByText('L1')).not.toBeInTheDocument();

    const context = screen.getByRole('button', { name: /Year and period/ });
    expect(context).toHaveAttribute('aria-expanded', 'false');
    await userEvent.click(context);
    expect(context).toHaveAttribute('aria-expanded', 'true');
  });

  it('lets one group follow a supervisor across both hospitals from one schedule row', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const doctor = {id:10,user_id:20,full_name_ar:'د. أحمد',full_name_en:'Dr Ahmad',primary_site_id:4,training_site_ids:[4,5],work_schedules:[
      {training_site_id:4,training_site:{id:4,name_ar:'الأهلي',name_en:'Ahli Hospital'},valid_from:'2026-09-01',valid_until:'2027-09-30',days:[{day:'tuesday',status:'work'}]},
      {training_site_id:5,training_site:{id:5,name_ar:'الخليل',name_en:'Hebron Hospital'},valid_from:'2026-09-01',valid_until:'2027-09-30',days:[{day:'wednesday',status:'work'}]},
    ]};
    const hospitals = [
      {id:4,name_ar:'الأهلي',name_en:'Ahli Hospital',supervisors:[doctor]},
      {id:5,name_ar:'الخليل',name_en:'Hebron Hospital',supervisors:[doctor]},
    ];
    const fetchSpy = vi.spyOn(window,'fetch').mockImplementation(async (input,init) => {
      const url=String(input);
      if(url.includes('/sanctum/csrf-cookie'))return new Response(null,{status:204});
      if(url.includes('/auth/me'))return envelope({id:1,roles:['SYS_ADMIN'],permissions:['distribution.view','distribution.update','distribution.schedule_rows.manage'].map(code=>({code,scope:'global'}))});
      if(url.includes('/course-distribution/options'))return envelope({academic_years:[{id:1,code:'2026/2027',is_current:true}],clinical_periods:[{id:2,academic_year_id:1,name_ar:'الفترة الأولى',name_en:'First period',sequence:1,start_date:'2026-09-01',end_date:'2027-01-31',weeks_count:12,status:'active'}],courses:[{id:3,code:'M1460',name_ar:'باطني',name_en:'Medicine',academic_level:'fourth'}],hospitals,unassigned_doctors:[]});
      if(url.includes('/course-distribution/schedule?'))return envelope({rotation:{id:5,name:'Medicine',start_date:'2026-09-01',effective_end_date:'2027-09-14',duration_weeks:2},version:{id:6,status:'manual',updated_at:'2026-09-01'},blocks:[{id:7,from_week:1,to_week:1}],rows:[{id:9,row_type:'doctor',training_site_id:4,training_site:hospitals[0],person:doctor}],cells:[],subgroups:[],hospitals,unassigned_doctors:[]});
      if(url.endsWith('/versions/6/rows')&&init?.method==='POST')return envelope({id:11});
      throw new Error(`Unmocked request: ${url}`);
    });
    renderWithProviders(<DistributionPage/>,{route:'/distribution'});
    await screen.findByRole('region',{name:'Mobile weekly distribution'});
    const tools = screen.getByRole('button', {name:'Schedule tools'});
    expect(tools).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('button', {name:'Add row'})).not.toBeInTheDocument();
    await userEvent.click(tools);
    expect(tools).toHaveAttribute('aria-expanded', 'true');
    await userEvent.click(screen.getByRole('button',{name:'Add row'}));
    const dialog=screen.getByRole('dialog',{name:'Add schedule row'});
    const hospitalSelect=within(dialog).getByLabelText('Hospital');
    await userEvent.selectOptions(hospitalSelect,'4');
    expect(within(dialog).getByRole('button',{name:'Dr Ahmad'})).toBeEnabled();
    await userEvent.selectOptions(hospitalSelect,'5');
    await userEvent.click(within(dialog).getByRole('button',{name:'Dr Ahmad'}));
    const followCheckbox = within(dialog).getByRole('checkbox',{name:'Group follows the supervisor across all scheduled hospitals'});
    if (!(followCheckbox as HTMLInputElement).checked) await userEvent.click(followCheckbox);
    expect(followCheckbox).toBeChecked();
    await userEvent.click(within(dialog).getByRole('button',{name:'Save row'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([url,init])=>String(url).endsWith('/versions/6/rows')&&init?.method==='POST'&&String(init.body).includes('"training_site_id":5'))).toBe(true));
    const saved=fetchSpy.mock.calls.find(([url,init])=>String(url).endsWith('/versions/6/rows')&&init?.method==='POST');
    expect(JSON.parse(String(saved?.[1]?.body))).toMatchObject({training_site_id:5,follow_supervisor_workplaces:true,supervisors:[{person_id:10,weekdays:['wednesday']}]});
  });

  it('keeps the selected period dates and duration when creating from the compact empty state', async () => {
    localStorage.setItem('cdms.locale', 'en');
    const fetchSpy = vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.includes('/sanctum/csrf-cookie')) return new Response(null, {status:204});
      if (url.includes('/auth/me')) return envelope({id:1, roles:['SYS_ADMIN'], permissions:['distribution.view','rotations.create'].map(code => ({code,scope:'global'}))});
      if (url.includes('/course-distribution/options')) return envelope({
        academic_years:[{id:1,code:'2026/2027',start_date:'2026-09-01',end_date:'2027-06-30',is_current:true}],
        clinical_periods:[{id:2,academic_year_id:1,name_ar:'الفترة الثانية',name_en:'Second period',sequence:2,start_date:'2026-11-01',end_date:'2027-01-23',weeks_count:12,status:'active'}],
        courses:[{id:3,code:'M1460',name_ar:'باطني',name_en:'Medicine',academic_level:'fourth'}], hospitals:[],unassigned_doctors:[],
      });
      if (url.includes('/course-distribution/schedule?')) return envelope({rotation:null,version:null,blocks:[],rows:[],cells:[],subgroups:[],hospitals:[],unassigned_doctors:[]});
      if (url.endsWith('/course-distribution/schedules') && init?.method === 'POST') return envelope({id:5});
      throw new Error(`Unmocked request: ${url}`);
    });
    renderWithProviders(<DistributionPage/>, {route:'/distribution'});
    await screen.findByLabelText('Start date');
    const startDate = () => screen.getByLabelText('Start date');
    expect(screen.queryByRole('combobox',{name:'Academic year'})).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole('button',{name:'Year and period'}));
    expect(screen.getByRole('combobox',{name:'Clinical period'})).toHaveValue('2');
    expect(screen.queryByRole('option', {name:/Full year/})).not.toBeInTheDocument();
    await waitFor(() => expect(startDate()).toHaveValue('2026-11-01'));
    expect(startDate()).toHaveAttribute('min','2026-11-01');
    expect(startDate()).toHaveAttribute('max','2027-01-23');
    expect(screen.getByLabelText('Schedule duration')).toHaveTextContent('12 weeks');
    await userEvent.click(screen.getByRole('button',{name:'Year and period'}));
    fireEvent.change(startDate(), {target:{value:'2026-11-02'}});
    await userEvent.click(screen.getByRole('button',{name:'Create course schedule'}));
    await waitFor(() => expect(fetchSpy.mock.calls.some(([url,init]) => String(url).endsWith('/course-distribution/schedules') && init?.method === 'POST')).toBe(true));
    const saved = fetchSpy.mock.calls.find(([url,init]) => String(url).endsWith('/course-distribution/schedules') && init?.method === 'POST');
    expect(JSON.parse(String(saved?.[1]?.body))).toEqual({academic_year_id:1,academic_level:'fourth',course_id:3,clinical_period_id:2,schedule_scope:'period',start_date:'2026-11-02',weeks_count:12});
  });

  it.each([
    {permission:'distribution.revise',status:'published',action:'Create revision'},
    {permission:'approvals.decide',status:'manual',action:'Approve'},
    {permission:'distribution.update',status:'published',action:'Breaks'},
  ])('keeps $action accessible when it is the only permitted schedule tool', async ({permission,status,action}) => {
    localStorage.setItem('cdms.locale','en');
    vi.spyOn(window,'fetch').mockImplementation(async input => {
      const url=String(input);
      if(url.includes('/auth/me'))return envelope({id:1,roles:['ADMIN_ASSISTANT'],permissions:['distribution.view',permission].map(code=>({code,scope:'global'}))});
      if(url.includes('/course-distribution/options'))return envelope({academic_years:[{id:1,code:'2026/2027',is_current:true}],clinical_periods:[{id:2,academic_year_id:1,name_ar:'الفترة الأولى',name_en:'First period',sequence:1,start_date:'2026-09-01',end_date:'2027-01-31',weeks_count:12,status:'active'}],courses:[{id:3,code:'M1460',name_ar:'باطني',name_en:'Medicine',academic_level:'fourth'}],hospitals:[],unassigned_doctors:[]});
      if(url.includes('/course-distribution/schedule?'))return envelope({rotation:{id:5,name:'Medicine',start_date:'2026-09-01',duration_weeks:12},version:{id:6,status},blocks:[],rows:[],cells:[],subgroups:[],hospitals:[],unassigned_doctors:[]});
      throw new Error(`Unmocked request: ${url}`);
    });
    renderWithProviders(<DistributionPage/>,{route:'/distribution'});
    const tools=await screen.findByRole('button',{name:'Schedule tools'});
    expect(screen.queryByRole('button',{name:action})).not.toBeInTheDocument();
    await userEvent.click(tools);
    expect(screen.getByRole('button',{name:action})).toBeVisible();
  });
});
