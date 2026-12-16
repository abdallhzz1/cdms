import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ReportsDashboard } from './ReportsDashboard';
import { renderWithProviders } from '@/test/renderWithProviders';

const envelope = (data:unknown) => new Response(JSON.stringify({success:true,data,message:null,meta:{}}), {status:200,headers:{'Content-Type':'application/json'}});
const summary = {
  academic_years:[{id:1,code:'2026-2027',is_current:true,status:'active'}],
  groups:[{id:10,academic_year_id:1,academic_level:'fourth',name:'A',subgroups:[{id:101,name:'A1'},{id:102,name:'A2'}]}],
  metrics:{students:12,academically_registered:10,students_in_groups:8,students_in_published_schedule:7,active_supervisors:4,vacant_schedule_rows:1,course_reports_pending_approval:2},
  reports:[
    {key:'student_directory',category:'academic',title:'دليل الطلبة الأكاديمي',description:'بيانات الطلبة'},
    {key:'group_rosters',category:'clinical',title:'قوائم مجموعات الطلبة',description:'قوائم الطلبة'},
    {key:'data_gaps',category:'monitoring',title:'نواقص البيانات والتشغيل',description:'الحالات التي تحتاج متابعة'},
  ],
  generated_at:'2026-08-25T10:00:00+03:00',
};
const preview = {definition:summary.reports[2],columns:['نوع النقص','الاسم'],rows:[['طالب دون مجموعة','طالب تجريبي']],total:1,preview_limit:20};

function mockApi(exportResponse?:Response) {
  return vi.spyOn(window,'fetch').mockImplementation(async(input)=>{
    const url=typeof input==='string'?input:input.toString();
    if(url.includes('/auth/me'))return envelope({id:1,name:'Admin',email:'admin@hebron.edu',roles:['SYS_ADMIN'],department_ids:[],permissions:[{code:'reports.view',scope:'global'},{code:'reports.export',scope:'global'}]});
    if(url.includes('/report-center/summary'))return envelope(summary);
    if(url.includes('/preview'))return envelope(preview);
    if(url.includes('/export'))return exportResponse||new Response(new Blob(['report']),{status:200,headers:{'Content-Type':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Content-Disposition':'attachment; filename="report.xlsx"'}});
    return new Response(JSON.stringify({success:false,message:'Not found'}),{status:404});
  });
}

afterEach(()=>vi.restoreAllMocks());

describe('ReportsDashboard',()=>{
  it('shows gender counts only after choosing that report and applies the cohort filters',async()=>{
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async input=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope({id:2,roles:['RTA'],permissions:[{code:'reports.view',scope:'global'},{code:'reports.export',scope:'global'}]});
      if(url.includes('/report-center/summary'))return envelope(summary);
      if(url.includes('/student-gender-summary'))return envelope({female:2,male:1,unspecified:0,total:3,batches:[{academic_level:'fourth',batch_year:2023,female:2,male:1,unspecified:0,total:3}]});
      if(url.includes('/preview'))return envelope(preview);
      throw new Error(`Unexpected request: ${url}`);
    });
    renderWithProviders(<ReportsDashboard/>);
    await waitFor(()=>expect(screen.getByText('طالب تجريبي')).toBeVisible());
    expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('/student-gender-summary'))).toBe(false);
    await userEvent.selectOptions(screen.getByLabelText('Report'),'student_gender');
    expect(await screen.findByRole('heading',{name:'Student counts by gender and cohort'})).toBeVisible();
    expect(screen.queryByText('طالب تجريبي')).not.toBeInTheDocument();
    expect(screen.queryByLabelText('Clinical period')).not.toBeInTheDocument();
    expect(screen.getByRole('button',{name:'Female list'})).toBeVisible();
    await userEvent.selectOptions(screen.getByLabelText('Clinical year'),'fourth');
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('/student-gender-summary?')&&String(input).includes('academic_level=fourth'))).toBe(true));
    expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('/student_gender/preview'))).toBe(false);
  });
  it('filters directory by main group and rosters by main group and subgroup for preview and export',async()=>{
    const fetchSpy=mockApi();
    Object.defineProperty(URL,'createObjectURL',{configurable:true,value:vi.fn(()=> 'blob:groups')});
    Object.defineProperty(URL,'revokeObjectURL',{configurable:true,value:vi.fn()});
    vi.spyOn(HTMLAnchorElement.prototype,'click').mockImplementation(()=>undefined);
    renderWithProviders(<ReportsDashboard/>);
    await userEvent.selectOptions(await screen.findByLabelText('Report'),'student_directory');
    expect(screen.queryByLabelText('Clinical period')).not.toBeInTheDocument();
    await userEvent.selectOptions(screen.getByLabelText('Main group'),'10');
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([url])=>String(url).includes('/student_directory/preview?')&&String(url).includes('student_group_id=10'))).toBe(true));
    await userEvent.selectOptions(screen.getByLabelText('Report'),'group_rosters');
    await userEvent.selectOptions(screen.getByLabelText('Main group'),'10');
    await userEvent.selectOptions(screen.getByLabelText('Subgroup'),'101');
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([url])=>String(url).includes('/group_rosters/preview?')&&String(url).includes('student_group_id=10')&&String(url).includes('student_subgroup_id=101'))).toBe(true));
    await userEvent.click(screen.getByRole('button',{name:'Excel'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([url])=>String(url).includes('/group_rosters/export?')&&String(url).includes('student_group_id=10')&&String(url).includes('student_subgroup_id=101'))).toBe(true));
  });
  it('shows the twelve-week matrix report and passes course and version selection to export',async()=>{
    const report={key:'clinical_distribution_matrix',category:'clinical',title:'جدول التوزيع السريري',description:'جدول الأسابيع'};
    const weeks=Array.from({length:12},(_,i)=>({number:i+1,start:'2026-09-01',end:'2026-09-07',activity:''}));
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async input=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope({id:1,roles:['SYS_ADMIN'],permissions:[{code:'reports.view',scope:'global'},{code:'reports.export',scope:'global'}]});
      if(url.includes('/summary'))return envelope({...summary,courses:[{id:9,code:'MED401',name_ar:'باطني',name_en:'Medicine',academic_level:'fourth'}],reports:[...summary.reports,report]});
      if(url.includes('/clinical_distribution_matrix/preview'))return envelope({definition:report,columns:[],rows:[['Hospital','Dr Supervisor']],total:1,preview_limit:20,matrix_total:1,matrices:[{title:'MED401 · Period 1',version_id:1,status:'manual',weeks,rows:[['Hospital','Dr Supervisor','Monday',...Array(12).fill('Q1 + Q2')]],total_rows:1,breaks:[]}]});
      if(url.includes('/export'))return new Response(new Blob(['pdf']),{headers:{'Content-Type':'application/pdf'}});
      if(url.includes('/preview'))return envelope(preview);
      return envelope({female:0,male:0,unspecified:0,total:0,batches:[]});
    });
    Object.defineProperty(URL,'createObjectURL',{configurable:true,value:vi.fn(()=> 'blob:matrix')});
    Object.defineProperty(URL,'revokeObjectURL',{configurable:true,value:vi.fn()});
    vi.spyOn(HTMLAnchorElement.prototype,'click').mockImplementation(()=>undefined);
    renderWithProviders(<ReportsDashboard/>);
    await screen.findByText('طالب تجريبي');
    await userEvent.selectOptions(await screen.findByLabelText('Report'),'clinical_distribution_matrix');
    expect(await screen.findByText('MED401 · Period 1')).toBeVisible();
    expect(screen.getByRole('columnheader',{name:/^Week 12/})).toBeVisible();
    expect(screen.getAllByText('Q1 + Q2')).toHaveLength(12);
    await userEvent.selectOptions(screen.getByLabelText('Course'),'9');
    await userEvent.selectOptions(screen.getByLabelText('Schedule version'),'published');
    await waitFor(()=>expect(screen.getByRole('button',{name:'PDF'})).toBeEnabled());
    await userEvent.click(screen.getByRole('button',{name:'PDF'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([url])=>String(url).includes('/clinical_distribution_matrix/export?')&&String(url).includes('course_id=9')&&String(url).includes('schedule_version=published'))).toBe(true));
  });
  it('renders the compact report controls and preview',async()=>{
    const fetchSpy=mockApi();
    renderWithProviders(<ReportsDashboard/>);
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('summary?academic_year_id=1'))).toBe(true));
    await waitFor(()=>expect(screen.getByText('Annual reports and statistics')).toBeVisible());
    expect(screen.getByText('Report')).toBeVisible();
    expect(screen.getAllByText('Data and operational gaps').length).toBeGreaterThanOrEqual(1);
    await waitFor(()=>expect(screen.getByText('طالب تجريبي')).toBeVisible());
    expect(screen.getByRole('button',{name:/Excel/i})).toBeInTheDocument();
    expect(screen.getByRole('button',{name:/PDF/i})).toBeInTheDocument();
  });

  it('downloads through the authenticated cookie session',async()=>{
    const fetchSpy=mockApi();
    const createObjectURL=vi.fn(()=> 'blob:test');const revokeObjectURL=vi.fn();
    Object.defineProperty(URL,'createObjectURL',{configurable:true,value:createObjectURL});
    Object.defineProperty(URL,'revokeObjectURL',{configurable:true,value:revokeObjectURL});
    const clickSpy=vi.spyOn(HTMLAnchorElement.prototype,'click').mockImplementation(()=>undefined);
    const user=userEvent.setup();
    renderWithProviders(<ReportsDashboard/>);
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('preview?academic_year_id=1'))).toBe(true));
    const excel=await screen.findByRole('button',{name:/Excel/i});
    await waitFor(()=>expect(excel).toBeEnabled());
    await user.click(excel);
    await waitFor(()=>expect(fetchSpy).toHaveBeenCalledWith(expect.stringContaining('/api/v1/report-center/data_gaps/export?'),expect.objectContaining({credentials:'include'})));
    expect(clickSpy).toHaveBeenCalled();
    expect(createObjectURL).toHaveBeenCalled();
    expect(revokeObjectURL).toHaveBeenCalledWith('blob:test');
  });

  it('opens the counted student list from a monthly training-site number',async()=>{
    const user=userEvent.setup();
    const report={key:'clinical_training_sites_sep_nov_2026',category:'clinical',title:'إحصائية طلبة التدريب السريري في المراكز التدريبية',description:'إحصائية شهرية'};
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input)=>{
      const url=typeof input==='string'?input:input.toString();
      if(url.includes('/auth/me'))return envelope({id:1,name:'Admin',email:'admin@hebron.edu',roles:['SYS_ADMIN'],department_ids:[],permissions:[{code:'reports.view',scope:'global'}]});
      if(url.includes('/report-center/summary'))return envelope({...summary,reports:[...summary.reports,report]});
      if(url.includes('/clinical-training-sites-2026/details'))return envelope({site:{id:5,name_ar:'مستشفى الخليل'},month:'2026-09',month_label:'سبتمبر 2026',academic_level:null,academic_level_label:'جميع السنوات',total:2,students:[{student_id:1,university_number:'22001',student_name:'طالب أول',courses:'الجراحة',subgroups:'A1',training_start:'2026-09-01',training_end:'2026-09-30'},{student_id:2,university_number:'22002',student_name:'طالب ثان',courses:'الباطني',subgroups:'A2',training_start:'2026-09-08',training_end:'2026-10-05'}]});
      if(url.includes('/clinical_training_sites_sep_nov_2026/preview'))return envelope({definition:report,columns:['المركز','سبتمبر — الإجمالي','سبتمبر — رابعة','سبتمبر — خامسة','سبتمبر — سادسة','إجمالي الأشهر'],rows:[['مستشفى الخليل',2,1,1,0,2]],total:1,preview_limit:20,audit_site_ids:[5],audit_columns:[{month:'2026-09',academic_level:null},{month:'2026-09',academic_level:'fourth'},{month:'2026-09',academic_level:'fifth'},{month:'2026-09',academic_level:'sixth'}]});
      if(url.includes('/preview'))return envelope(preview);
      return new Response(JSON.stringify({success:false,message:'Not found'}),{status:404});
    });
    renderWithProviders(<ReportsDashboard/>);
    await screen.findByText('طالب تجريبي');
    const reportSelect=await screen.findByLabelText('Report');
    await user.selectOptions(reportSelect,'clinical_training_sites_sep_nov_2026');
    expect(reportSelect).toHaveValue('clinical_training_sites_sep_nov_2026');
    expect(await screen.findByLabelText('From month')).toHaveValue('2026-09');
    expect(screen.getByLabelText('To month')).toHaveValue('2026-11');
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('/clinical_training_sites_sep_nov_2026/preview'))).toBe(true));
    expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('month_from=2026-09')&&String(input).includes('month_to=2026-11'))).toBe(true);
    await screen.findByText('مستشفى الخليل');
    await user.click(await screen.findByRole('button',{name:'2'}));
    expect(await screen.findByText('طالب أول')).toBeVisible();
    expect(screen.getByText('طالب ثان')).toBeVisible();
    expect(screen.getByText('22001')).toBeVisible();
  });
});
