import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { SupervisorPortalPage } from './SupervisorPortalPage';
import { SupervisorAssessmentsPage } from './SupervisorAssessmentsPage';
import { SupervisorOscePage } from './SupervisorOscePage';
import { Sidebar } from '@/components/layout/Sidebar';
import { agendaWeekStart, buildSupervisorAgenda, preferredAgendaWeek, sortAgendaByNextSession } from './SupervisorSchedulePage';
import { dateValue } from './supervisorWorkspace';

const envelope=(data:unknown,status=200)=>new Response(JSON.stringify({success:status<400,data:status<400?data:null,message:status<400?null:'Forbidden',errors:{},meta:{}}),{status,headers:{'Content-Type':'application/json'}});
const permissions=['supervisor.workspace.view','attendance.view','attendance.record','assessment.view','assessment.create'].map(code=>({code,scope:'global'}));
const workspace={supervisor:{person_id:9,user_id:1,full_name_ar:'د. أحمد المشرف',full_name_en:'Dr Ahmad Supervisor'},assignments:[{id:21,distribution_version_id:3,rotation_block_id:4,training_site_id:5,student_subgroup_id:6,session_start_date:'2026-08-24',session_end_date:'2026-09-06',scheduled_dates:['2026-08-27','2026-09-03'],evaluation_weeks:[{number:1,start_date:'2026-08-24',end_date:'2026-08-30'},{number:2,start_date:'2026-08-31',end_date:'2026-09-06'}],student:{id:7,university_number:'22010001',full_name_ar:'طالب سريري',full_name_en:'Clinical Student',batch_year:2026},student_subgroup:{id:6,name:'L1',group:{id:2,name:'L'}},rotation_block:{id:4,block_code:'W1',from_week:1,to_week:2,rotation:{name:'Surgery',start_date:'2026-08-23T21:00:00.000000Z',course:{id:10,name_ar:'الجراحة العامة',name_en:'General Surgery',assessment_components:[{code:'osce',max_score:25,entry_max_score:null,osce_entry_mode:'supervisor'}]},academic_year:{code:'2026-2027'}}},training_site:{id:5,name_ar:'المستشفى الأهلي',name_en:'Al Ahli Hospital'},department:{id:8,name_ar:'قسم الجراحة',name_en:'Surgery Department'}}],attendance_records:[],assessments:[],student_notes:[],assessment_templates:[{id:31,name_ar:'التقييم الأسبوعي',name_en:'Weekly assessment',course_id:10,batch_year:2026,version:1,total_score:10,is_active:true,criteria:[{id:1,code:'professionalism',name_ar:'المهنية',name_en:'Professionalism',max_score:10}]}],schedule_configured:true};
const user={id:1,name:'Supervisor',email:'doctor@hebron.edu',roles:['CLINICAL_SUPERVISOR'],permissions};
afterEach(()=>{vi.restoreAllMocks();document.cookie='XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'});

describe('clinical supervisor workspace',()=>{
  it('places today and upcoming sessions before faded past sessions',()=>{
    const ordered=sortAgendaByNextSession([
      {date:'2026-09-01'},
      {date:'2026-09-15'},
      {date:'2026-09-10'},
      {date:'2026-09-13'},
      {date:'2026-09-12'},
    ],'2026-09-12');
    expect(ordered.map(item=>item.date)).toEqual([
      '2026-09-12','2026-09-13','2026-09-15','2026-09-10','2026-09-01',
    ]);
  });

  it('uses Saturday-to-Friday weeks and selects the nearest upcoming week on mobile',()=>{
    expect(agendaWeekStart('2026-09-24')).toBe('2026-09-19');
    expect(agendaWeekStart('2026-09-25')).toBe('2026-09-19');
    expect(agendaWeekStart('2026-09-26')).toBe('2026-09-26');
    expect(agendaWeekStart('2026-09-27')).toBe('2026-09-26');
    expect(preferredAgendaWeek([{date:'2026-09-17'},{date:'2026-09-27'}],'2026-09-24')).toBe('2026-09-26');
    expect(preferredAgendaWeek([{date:'2026-09-17'},{date:'2026-09-24'}],'2026-09-24')).toBe('2026-09-19');
  });

  it('fills all seven days and includes a second work site without a student assignment there',()=>{
    const agenda=buildSupervisorAgenda({...workspace,work_schedules:[
      {training_site_id:5,training_site:{name_ar:'المستشفى الأهلي',name_en:'Al Ahli Hospital'},valid_from:'2026-08-23',valid_until:'2026-08-29',days:[{day:'thursday',status:'work'}]},
      {training_site_id:8,training_site:{name_ar:'مركز تدريب ثانٍ',name_en:'Second Training Centre'},valid_from:'2026-08-23',valid_until:'2026-08-29',days:[{day:'monday',status:'work'}]},
    ]},'2026-08-24');
    const firstWeek=agenda.filter(item=>agendaWeekStart(item.date)==='2026-08-22');
    expect(firstWeek).toHaveLength(7);
    expect(firstWeek[0].date).toBe('2026-08-22');
    expect(firstWeek.at(-1)?.date).toBe('2026-08-28');
    expect(firstWeek.find(item=>item.date==='2026-08-22')?.duties).toHaveLength(0);
    expect(firstWeek.find(item=>item.date==='2026-08-24')?.duties).toMatchObject([{siteId:8,siteEn:'Second Training Centre',groups:[]}]);
    expect(firstWeek.find(item=>item.date==='2026-08-27')?.duties[0].groups).toHaveLength(1);
  });

  it('shows the full main group once per university lecture in the assigned day',async()=>{
    const lectures=[
      {id:11,title:'محاضرة أولى',starts_at:'08:00:00',ends_at:'09:00:00',scheduled_dates:['2026-08-27'],group:{name:'A'}},
      {id:12,title:'محاضرة ثانية',starts_at:'10:00:00',ends_at:'11:00:00',scheduled_dates:['2026-08-27'],group:{name:'A'}},
    ];
    const agenda=buildSupervisorAgenda({...workspace,university_lectures:lectures},'2026-08-27');
    expect(agenda.find(day=>day.date==='2026-08-27')?.universityLectures.map(item=>item.id)).toEqual([11,12]);
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,university_lectures:lectures}));
    renderWithProviders(<SupervisorPortalPage/>);
    const weekSelect=await screen.findByRole('combobox',{name:'Choose week'});
    await userEvent.selectOptions(weekSelect,'2026-08-22');
    const links=screen.getAllByRole('link',{name:'Record attendance'});
    expect(links.map(link=>link.getAttribute('href'))).toContain('/supervisor/attendance?mode=university&date=2026-08-27&lecture=11');
    expect(links.map(link=>link.getAttribute('href'))).toContain('/supervisor/attendance?mode=university&date=2026-08-27&lecture=12');
    expect(screen.getAllByText('Full main group, including all subgroups')).toHaveLength(2);
  });

  it('shows every day, a no-duty label, and the second site in the portal week',async()=>{
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,work_schedules:[
      {training_site_id:5,training_site:{name_ar:'المستشفى الأهلي',name_en:'Al Ahli Hospital'},valid_from:'2026-08-23',valid_until:'2026-08-29',days:[{day:'thursday',status:'work'}]},
      {training_site_id:8,training_site:{name_ar:'مركز تدريب ثانٍ',name_en:'Second Training Centre'},valid_from:'2026-08-23',valid_until:'2026-08-29',days:[{day:'monday',status:'work'}]},
    ]}));
    renderWithProviders(<SupervisorPortalPage/>);
    const weekSelect=await screen.findByRole('combobox',{name:'Choose week'});
    await userEvent.selectOptions(weekSelect,'2026-08-22');
    const table=screen.getByRole('table');
    expect(within(table).getAllByRole('row')).toHaveLength(8);
    expect(within(table).getByText('Second Training Centre')).toBeVisible();
    expect(within(table).getAllByText('No duty')).toHaveLength(5);
  });

  it('keeps direct supervisor links for supervisor-only users',async()=>{
    vi.spyOn(window,'fetch').mockImplementation(async()=>envelope(user));
    renderWithProviders(<Sidebar/>);
    expect(await screen.findByText('Supervisor Dashboard')).toBeVisible();
    expect(screen.getByText('Attendance')).toBeVisible();
    expect(screen.getByText('Student Assessments')).toBeVisible();
    expect(screen.getByRole('link',{name:'Final OSCE'})).toHaveAttribute('href','/supervisor/osce');
  });

  it('groups supervisor tools under one workspace link for multi-role users',async()=>{
    vi.spyOn(window,'fetch').mockImplementation(async()=>envelope({...user,roles:['CLINICAL_SUPERVISOR','DEPARTMENT_HEAD']}));
    renderWithProviders(<Sidebar/>);
    expect(await screen.findByText('Clinical Supervisor Workspace')).toBeVisible();
    expect(screen.queryByRole('link',{name:'Supervisor Final OSCE'})).not.toBeInTheDocument();
    expect(screen.queryByText('My Students Attendance')).not.toBeInTheDocument();
    expect(screen.queryByText('My Student Assessments')).not.toBeInTheDocument();
  });

  it('keeps concise statistics and prominent work buttons on the supervisor dashboard',async()=>{
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope(workspace));
    renderWithProviders(<SupervisorPortalPage/>);
    expect(await screen.findByText('My clinical schedule')).toBeVisible();
    expect(screen.getAllByText('Attendance').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Assessment').length).toBeGreaterThan(0);
    expect(screen.getAllByRole('link').some(link=>link.getAttribute('href')?.startsWith('/supervisor/attendance?'))).toBe(true);
    expect(screen.getAllByRole('link').some(link=>link.getAttribute('href')?.startsWith('/supervisor/assessments?'))).toBe(true);
    const actions=screen.getByRole('navigation',{name:'Supervisor actions'});
    expect(within(actions).getByRole('link',{name:'Attendance'})).toHaveAttribute('href','/supervisor/attendance');
    expect(within(actions).getByRole('link',{name:'Student assessments'})).toHaveAttribute('href','/supervisor/assessments');
    expect(within(actions).getByRole('link',{name:'Final OSCE'})).toHaveAttribute('href','/supervisor/osce');
  });

  it('does not offer final OSCE when the assigned course has no final OSCE or delegates it to the assistant',async()=>{
    const assignment=workspace.assignments[0];
    const withOsce=(max_score:number,osce_entry_mode:string)=>({...assignment,rotation_block:{...assignment.rotation_block,rotation:{...assignment.rotation_block.rotation,course:{...assignment.rotation_block.rotation.course,assessment_components:[{code:'osce',max_score,entry_max_score:null,osce_entry_mode}]}}}});
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[withOsce(0,'supervisor')]}));
    const view=renderWithProviders(<SupervisorPortalPage/>);
    expect(await screen.findByRole('navigation',{name:'Supervisor actions'})).toBeVisible();
    expect(screen.queryByRole('link',{name:'Final OSCE'})).not.toBeInTheDocument();
    view.unmount();
    vi.restoreAllMocks();
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[withOsce(25,'assistant')]}));
    renderWithProviders(<SupervisorPortalPage/>);
    expect(await screen.findByRole('navigation',{name:'Supervisor actions'})).toBeVisible();
    expect(screen.queryByRole('link',{name:'Final OSCE'})).not.toBeInTheDocument();
  });

  it.each([
    ['CLINICAL_DIRECTOR','CLINICAL_SUPERVISOR'],
    ['CLINICAL_SUPERVISOR','CLINICAL_DIRECTOR'],
    ['DEPARTMENT_HEAD','CLINICAL_SUPERVISOR'],
  ])('shows direct attendance and assessment access for roles %s and %s',async(firstRole,secondRole)=>{
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope({...user,roles:[firstRole,secondRole]}):envelope(workspace));
    renderWithProviders(<SupervisorPortalPage/>,{route:'/supervisor/portal'});
    const actions=await screen.findByRole('navigation',{name:'Supervisor actions'});
    expect(within(actions).getAllByRole('link')).toHaveLength(3);
    expect(within(actions).getByRole('link',{name:'Attendance'})).toHaveAttribute('href','/supervisor/attendance');
    expect(within(actions).getByRole('link',{name:'Student assessments'})).toHaveAttribute('href','/supervisor/assessments');
    expect(within(actions).getByRole('link',{name:'Final OSCE'})).toHaveAttribute('href','/supervisor/osce');
    expect(actions).toHaveClass('grid-cols-2');
    expect(actions.compareDocumentPosition(screen.getByRole('heading',{name:'My clinical schedule'}))&Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('keeps three concise Arabic actions on mobile even when there are no scheduled sessions',async()=>{
    window.localStorage.setItem('cdms.locale','ar');
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope({...user,roles:['CLINICAL_DIRECTOR','CLINICAL_SUPERVISOR']}):envelope({...workspace,assignments:[]}));
    renderWithProviders(<SupervisorPortalPage/>,{route:'/supervisor/portal'});
    const actions=await screen.findByRole('navigation',{name:'إجراءات المشرف السريري'});
    expect(within(actions).getByRole('link',{name:'الحضور والغياب'})).toHaveClass('min-h-12');
    expect(within(actions).getByRole('link',{name:'تقييم الطلبة'})).toHaveAttribute('href','/supervisor/assessments');
    expect(within(actions).queryByRole('link',{name:'OSCE النهائي'})).not.toBeInTheDocument();
    expect(screen.getByText('لا توجد جلسات ظاهرة. راجع التكليف المنشور وأيام العمل المحددة لك.')).toBeVisible();
  });

  it.each([
    {operation:'attendance',permission:'attendance.record',path:'/supervisor/attendance',otherPath:'/supervisor/assessments'},
    {operation:'assessments',permission:'assessment.create',path:'/supervisor/assessments',otherPath:'/supervisor/attendance'},
  ])('only offers permitted $operation actions in the top navigation and schedule',async({permission,path,otherPath})=>{
    const limitedUser={...user,roles:['CLINICAL_DIRECTOR','CLINICAL_SUPERVISOR'],permissions:permissions.filter(item=>['supervisor.workspace.view',permission].includes(item.code))};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(limitedUser):envelope(workspace));
    renderWithProviders(<SupervisorPortalPage/>,{route:'/supervisor/portal'});
    const actions=await screen.findByRole('navigation',{name:'Supervisor actions'});
    expect(within(actions).getAllByRole('link')).toHaveLength(permission==='assessment.create'?2:1);
    expect(within(actions).getAllByRole('link')[0]).toHaveAttribute('href',path);
    expect(actions).toHaveClass(permission==='assessment.create'?'grid-cols-2':'grid-cols-1');
    expect(screen.getAllByRole('link').some(link=>link.getAttribute('href')?.startsWith(otherPath))).toBe(false);
  });

  it('shows the schedule without operational links when recording and assessment permissions are missing',async()=>{
    const limitedUser={...user,roles:['CLINICAL_DIRECTOR','CLINICAL_SUPERVISOR'],permissions:permissions.filter(item=>item.code==='supervisor.workspace.view')};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(limitedUser):envelope(workspace));
    renderWithProviders(<SupervisorPortalPage/>,{route:'/supervisor/portal'});
    expect(await screen.findByRole('heading',{name:'My clinical schedule'})).toBeVisible();
    expect(screen.queryByRole('navigation',{name:'Supervisor actions'})).not.toBeInTheDocument();
    expect(screen.queryAllByRole('link')).toHaveLength(0);
  });

  it('does not fetch the workspace or show actions without workspace permission',async()=>{
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope({...user,permissions:permissions.filter(item=>item.code!=='supervisor.workspace.view')}):envelope(workspace));
    renderWithProviders(<SupervisorPortalPage/>,{route:'/supervisor/portal'});
    expect(await screen.findByText('Permission is disabled')).toBeVisible();
    expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('/my-supervisor-workspace'))).toBe(false);
    expect(screen.queryByRole('navigation',{name:'Supervisor actions'})).not.toBeInTheDocument();
  });

  it('shows one selected week in the phone table and lets the supervisor change weeks',async()=>{
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope(workspace));
    renderWithProviders(<SupervisorPortalPage/>);
    const weekSelect=await screen.findByRole('combobox',{name:'Choose week'});
    const phoneTable=screen.getAllByRole('table')[0];
    expect(within(phoneTable).getAllByRole('row')).toHaveLength(8);
    expect(screen.getByRole('option',{name:'Week starting 22/08'})).toBeInTheDocument();
    expect(within(weekSelect).getAllByRole('option').every(option=>!option.textContent?.includes('–'))).toBe(true);
    await userEvent.selectOptions(weekSelect,'2026-08-22');
    expect(screen.getByText('22/08/2026 – 28/08/2026')).toBeVisible();
    expect(within(phoneTable).getByText('27/08/2026')).toBeVisible();
    expect(within(phoneTable).getAllByRole('link',{name:'Record attendance'})).toHaveLength(1);
  });

  it('submits one student assessment independently from its separate screen',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{const url=String(input);if(url.includes('/auth/me'))return envelope(user);if(url.includes('/my-supervisor-workspace'))return envelope(workspace);if(url.includes('/my-supervisor-assessment-batches'))return envelope({batch_uuid:'test',assessments:[{id:1,status:'submitted'}]});throw new Error(`Unmocked ${url} ${init?.method}`)});
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments'});
    const score=await screen.findByRole('spinbutton');await userEvent.type(score,'9');
    await userEvent.click(screen.getByRole('button',{name:'Submit group assessment'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input,init])=>String(input).includes('/my-supervisor-assessment-batches')&&String(init?.body).includes('"student_id":7')&&String(init?.body).includes('"score":9'))).toBe(true));
  });

  it('submits every student in one subgroup even when their cohort templates differ', async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const second={...workspace.assignments[0],id:22,student:{id:8,university_number:'22010002',full_name_ar:'طالبة سريرية',full_name_en:'Second Student',batch_year:2025}};
    const secondTemplate={...workspace.assessment_templates[0],id:32,batch_year:2025,version:2};
    const mixed={...workspace,assignments:[workspace.assignments[0],second],assessment_templates:[...workspace.assessment_templates,secondTemplate]};
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{const url=String(input);if(url.includes('/auth/me'))return envelope(user);if(url.includes('/my-supervisor-workspace'))return envelope(mixed);if(url.includes('/my-supervisor-assessment-batches'))return envelope({batch_uuid:'mixed',assessments:[{id:1,status:'submitted'},{id:2,status:'submitted'}]});throw new Error(`Unmocked ${url} ${init?.method}`)});
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments'});
    const scores=await screen.findAllByRole('spinbutton');
    expect(screen.getAllByRole('heading',{name:'General Surgery — L (L1)'})).toHaveLength(1);
    await userEvent.type(scores[0],'8');
    await userEvent.type(scores[1],'9');
    await userEvent.click(screen.getByRole('button',{name:'Submit group assessment'}));
    await waitFor(()=>{
      const call=fetchSpy.mock.calls.find(([input,init])=>String(input).includes('/my-supervisor-assessment-batches')&&init?.method==='POST');
      const body=JSON.parse(String(call?.[1]?.body??'{}'));
      expect(body.assessments).toEqual([
        expect.objectContaining({student_id:7,template_id:31,score:8}),
        expect.objectContaining({student_id:8,template_id:32,score:9}),
      ]);
    });
  });

  it('shows a submission receipt only after reading back the same saved mark',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const mark={id:44,student_id:7,student_clinical_assignment_id:21,evaluation_week:1,assessment_kind:'weekly',score:'9.00',max_score:'10.00',status:'submitted',created_at:'2026-10-12'};
    let saved=false;
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope(user);
      if(url.includes('/my-supervisor-workspace'))return envelope({...workspace,assessments:saved?[mark]:[]});
      if(url.endsWith('/my-supervisor-assessment-batches/receipt-1'))return envelope({batch_uuid:'receipt-1',assessments:[mark]});
      if(url.endsWith('/my-supervisor-assessment-batches')&&init?.method==='POST'){saved=true;return envelope({batch_uuid:'receipt-1',assessments:[mark]});}
      throw new Error(`Unmocked ${url} ${init?.method}`);
    });
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    await userEvent.type(await screen.findByRole('spinbutton'),'9');
    await userEvent.click(screen.getByRole('button',{name:'Submit group assessment'}));
    expect(await screen.findByText(/Receipt: receipt-1/)).toBeVisible();
    expect(fetchSpy.mock.calls.some(([input,init])=>String(input).endsWith('/my-supervisor-assessment-batches/receipt-1')&&init?.method!=='POST')).toBe(true);
  });

  it('warns instead of claiming success when the read-back receipt is missing',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope(user);
      if(url.includes('/my-supervisor-workspace'))return envelope(workspace);
      if(url.endsWith('/my-supervisor-assessment-batches/receipt-2'))return envelope({batch_uuid:'receipt-2',assessments:[]});
      if(url.endsWith('/my-supervisor-assessment-batches')&&init?.method==='POST')return envelope({batch_uuid:'receipt-2',assessments:[{id:45,student_id:7,score:9,status:'submitted'}]});
      throw new Error(`Unmocked ${url} ${init?.method}`);
    });
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    await userEvent.type(await screen.findByRole('spinbutton'),'9');
    await userEvent.click(screen.getByRole('button',{name:'Submit group assessment'}));
    expect(await screen.findByText(/Could not verify all submitted marks/)).toBeVisible();
    expect(screen.queryByText(/Receipt: receipt-2/)).not.toBeInTheDocument();
  });

  it('verifies mini OSCE from a fresh workspace before showing saved',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const assignment={...workspace.assignments[0],rotation_block:{...workspace.assignments[0].rotation_block,rotation:{...workspace.assignments[0].rotation_block.rotation,course:{...workspace.assignments[0].rotation_block.rotation.course,assessment_components:[{code:'clinical',max_score:20,entry_max_score:10,assessment_frequency:'period',mini_osce_max_score:5}]}}}};
    let saved=false; let exposeSaved=false;
    vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope(user);
      if(url.includes('/my-supervisor-workspace'))return envelope({...workspace,assignments:[assignment],mini_osce_scores:saved&&exposeSaved?[{student_id:7,rotation_block_id:4,distribution_version_id:3,score:4,max_score:5}]:[]});
      if(url.includes('/my-supervisor-mini-osce')&&init?.method==='POST'){saved=true;return envelope({scores:[{student_id:7,assignment_id:21,score:4,max_score:5}]});}
      throw new Error(`Unmocked ${url} ${init?.method}`);
    });
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=0'});
    await userEvent.type(await screen.findByRole('spinbutton',{name:'Mini OSCE Clinical Student'}),'4');
    await userEvent.click(screen.getByRole('button',{name:'Submit group Mini OSCE'}));
    expect(await screen.findByText(/Could not verify every Mini OSCE mark/)).toBeVisible();
    expect(screen.queryByText('Mini OSCE marks verified for the whole group.')).not.toBeInTheDocument();
    expect(screen.getByRole('spinbutton',{name:'Mini OSCE Clinical Student'})).toHaveValue(4);
    exposeSaved=true; await userEvent.click(screen.getByRole('button',{name:'Submit group Mini OSCE'}));
    expect(await screen.findByText('Mini OSCE marks verified for the whole group.')).toBeVisible();
  });

  it('places weekly submission before mini OSCE and submits all eligible mini marks together without changing submitted weekly assessments',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const base = workspace.assignments[0];
    const component = {code:'clinical',max_score:20,entry_max_score:10,assessment_frequency:'weekly',mini_osce_mode:'weekly_average',mini_osce_max_score:5};
    const assignments = [7,8].map((studentId,index)=>({...base,id:21+index,mini_osce_eligible:true,student:{...base.student,id:studentId,full_name_en:index?'Second Student':'Clinical Student'},evaluation_weeks:[{number:12,start_date:'2026-11-15',end_date:'2026-11-21'}],rotation_block:{...base.rotation_block,from_week:12,to_week:12,rotation:{...base.rotation_block.rotation,course:{...base.rotation_block.rotation.course,assessment_components:[component]}}}}));
    const assessments=assignments.map((assignment,index)=>({id:100+index,student_id:assignment.student.id,student_clinical_assignment_id:assignment.id,evaluation_week:12,assessment_kind:'weekly',score:9.5,max_score:10,status:'submitted'}));
    let fail=true; let minis:any[]=[{student_id:7,rotation_block_id:4,distribution_version_id:3,score:4,max_score:5}]; const writes:any[]=[];
    vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope(user);
      if(url.includes('/my-supervisor-workspace'))return envelope({...workspace,assignments,assessments,mini_osce_scores:minis});
      if(url.endsWith('/my-supervisor-mini-osce-batches')&&init?.method==='POST'){
        const payload=JSON.parse(String(init.body)); writes.push(payload);
        if(fail)return envelope(null,503);
        minis=payload.scores.map((row:any)=>({...row,distribution_version_id:3,rotation_block_id:4,max_score:5}));
        return envelope({scores:payload.scores.map((row:any)=>({...row,max_score:5}))});
      }
      throw new Error(`Unexpected request ${url} ${init?.method}`);
    });
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=12'});
    const weekly=await screen.findByRole('button',{name:'Group assessment submitted'});
    const mini=screen.getByRole('region',{name:'Mini OSCE'});
    expect(weekly).toBeDisabled(); expect(weekly.compareDocumentPosition(mini)&Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(within(mini).queryByRole('button',{name:'Save'})).not.toBeInTheDocument();
    const submit=within(mini).getByRole('button',{name:'Submit group Mini OSCE'});
    expect(submit).toBeDisabled(); expect(writes).toHaveLength(0);
    const second=screen.getByRole('spinbutton',{name:'Mini OSCE Second Student'});
    await userEvent.type(second,'6'); expect(submit).toBeDisabled();
    await userEvent.clear(second); await userEvent.type(second,'4.555'); expect(submit).toBeDisabled();
    await userEvent.clear(second); await userEvent.type(second,'0'); expect(submit).toBeEnabled();
    await userEvent.click(submit); expect(await screen.findByRole('alert')).toBeVisible(); expect(second).toHaveValue(0);
    fail=false; await userEvent.click(submit);
    expect(await screen.findByText('Mini OSCE marks verified for the whole group.')).toBeVisible();
    expect(writes).toHaveLength(2); expect(writes[1]).toEqual({assignment_id:22,scores:[{assignment_id:21,student_id:7,score:4},{assignment_id:22,student_id:8,score:0}]});
    expect(within(mini).getByRole('button',{name:'Group Mini OSCE submitted'})).toBeDisabled();
    expect(screen.getAllByRole('spinbutton',{name:'Score out of 10'}).every(field=>(field as HTMLInputElement).disabled)).toBe(true);
    expect(screen.getAllByRole('spinbutton',{name:'Score out of 10'}).map(field=>(field as HTMLInputElement).value)).toEqual(['9.5','9.5']);
  });

  it('uses the course-specific direct clinical scale while keeping previous scores on their saved scale',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const directAssignment={...workspace.assignments[0],rotation_block:{...workspace.assignments[0].rotation_block,rotation:{...workspace.assignments[0].rotation_block.rotation,course:{...workspace.assignments[0].rotation_block.rotation.course,assessment_components:[{code:'clinical',max_score:15,entry_max_score:15}]}}}};
    const directWorkspace={...workspace,assignments:[directAssignment]};
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{const url=String(input);if(url.includes('/auth/me'))return envelope(user);if(url.includes('/my-supervisor-workspace'))return envelope(directWorkspace);if(url.includes('/my-supervisor-assessment-batches'))return envelope({batch_uuid:'direct',assessments:[{id:1,status:'submitted'}]});throw new Error(`Unmocked ${url} ${init?.method}`)});
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    const score=await screen.findByRole('spinbutton',{name:'Score out of 15'});
    await userEvent.type(score,'12');
    await userEvent.click(screen.getByRole('button',{name:'Submit group assessment'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input,init])=>String(input).includes('/my-supervisor-assessment-batches')&&String(init?.body).includes('"score":12'))).toBe(true));
  });

  it('submits one assessment per period and saves its mini OSCE separately',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const assignment={...workspace.assignments[0],rotation_block:{...workspace.assignments[0].rotation_block,rotation:{...workspace.assignments[0].rotation_block.rotation,course:{...workspace.assignments[0].rotation_block.rotation.course,assessment_components:[{code:'clinical',max_score:20,entry_max_score:10,assessment_frequency:'period',mini_osce_max_score:5}]}}}};
    let miniSaved = false;
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{const url=String(input);if(url.includes('/auth/me'))return envelope(user);if(url.includes('/my-supervisor-workspace'))return envelope({...workspace,assignments:[assignment],mini_osce_scores:miniSaved?[{student_id:7,rotation_block_id:4,distribution_version_id:3,score:4,max_score:5}]:[]});if(url.includes('/my-supervisor-mini-osce-batches')){miniSaved=true;return envelope({scores:[{student_id:7,assignment_id:21,score:4,max_score:5}]});}if(url.includes('/my-supervisor-assessment-batches'))return envelope({batch_uuid:'period',assessments:[{id:1,status:'submitted'}]});throw new Error(`Unmocked ${url} ${init?.method}`)});
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=0'});
    expect(await screen.findByText(/Period assessment ·/)).toBeInTheDocument();
    expect(screen.getByRole('combobox',{name:'Week'})).toHaveDisplayValue('Period assessment');
    await userEvent.type(screen.getByRole('spinbutton',{name:'Score out of 10'}),'8');
    await userEvent.type(screen.getByRole('spinbutton',{name:'Mini OSCE Clinical Student'}),'4');
    await userEvent.click(screen.getByRole('button',{name:'Submit group Mini OSCE'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([url,init])=>String(url).includes('/my-supervisor-mini-osce')&&init?.method==='POST'&&String(init.body).includes('"score":4'))).toBe(true));
    await userEvent.click(screen.getByRole('button',{name:'Submit group assessment'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([url,init])=>String(url).includes('/my-supervisor-assessment-batches')&&init?.method==='POST'&&!String(init.body).includes('evaluation_week'))).toBe(true));
  });

  it('shows one supervisor group for consecutive blocks in the same training period',async()=>{
    const base=workspace.assignments[0];
    const clinical={code:'clinical',max_score:20,entry_max_score:10,assessment_frequency:'period',mini_osce_max_score:0};
    const blockFor=(id:number,week:number)=>({...base,id,rotation_block_id:id,assessment_period_block_id:41,assessment_period_start_week:1,assessment_period_end_week:2,session_start_date:week===1?'2026-08-24':'2026-08-31',session_end_date:week===1?'2026-08-30':'2026-09-06',rotation_block:{...base.rotation_block,id,block_code:`W${week}`,from_week:week,to_week:week,rotation:{...base.rotation_block.rotation,course:{...base.rotation_block.rotation.course,assessment_components:[clinical]}}}});
    const assignments=[blockFor(41,1),blockFor(42,2)];
    const old={id:70,student_id:7,student_clinical_assignment_id:42,assessment_kind:'period',evaluation_week:null,score:8,max_score:10,status:'submitted',created_at:'2026-09-06'};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments,assessments:[old]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=0'});
    await screen.findByRole('heading',{name:'General Surgery — L (L1)'});
    expect(screen.getAllByRole('heading',{name:'General Surgery — L (L1)'})).toHaveLength(1);
    await waitFor(()=>expect(screen.getByRole('spinbutton',{name:'Score out of 10'})).toHaveValue(8));
    expect(screen.getByRole('button',{name:'Group assessment submitted'})).toBeDisabled();
  });

  it('opens the active clinical period and only its group weeks when week numbers repeat', async()=>{
    const shift=(days:number)=>{const date=new Date();date.setDate(date.getDate()+days);return dateValue(date);};
    const old={...workspace.assignments[0],rotation_block:{...workspace.assignments[0].rotation_block,rotation:{...workspace.assignments[0].rotation_block.rotation,clinical_period:{id:1,code:'P1',name_ar:'الفترة السريرية الأولى',name_en:'First clinical period',sequence:1}}}};
    const current={...old,id:51,distribution_version_id:8,rotation_block_id:52,session_start_date:shift(-3),session_end_date:shift(10),evaluation_weeks:[{number:1,start_date:shift(-3),end_date:shift(3)},{number:2,start_date:shift(4),end_date:shift(10)}],student:{...old.student,id:8,full_name_en:'Current Student'},rotation_block:{...old.rotation_block,id:52,rotation:{...old.rotation_block.rotation,clinical_period:{id:2,code:'P2',name_ar:'الفترة السريرية الثانية',name_en:'Second clinical period',sequence:2}}}};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[old,current]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments'});
    const periodSelect=await screen.findByRole('combobox',{name:'Clinical period'});
    expect(periodSelect).toHaveDisplayValue('Second clinical period');
    expect(within(periodSelect).getAllByRole('option')).toHaveLength(2);
    expect(screen.getByRole('spinbutton',{name:'Score out of 10'})).toBeEnabled();
    const weekSelect=screen.getByLabelText('Week');
    expect(weekSelect).toHaveDisplayValue(/Week 1/);
    expect(within(weekSelect).getAllByRole('option')).toHaveLength(2);
    expect(within(weekSelect).getByRole('option',{name:/Week 1/})).toHaveTextContent(shift(-3).split('-').reverse().join('/').slice(0,5));
    expect(screen.getByText('Current Student')).toBeVisible();
    await userEvent.selectOptions(periodSelect,within(periodSelect).getByRole('option',{name:'First clinical period'}));
    expect(screen.getByText('Clinical Student')).toBeVisible();
    expect(screen.getByLabelText('Week')).toHaveDisplayValue(/Week 2/);
  });

  it('keeps the assigned group selector hidden when the selected week has only one group', async()=>{
    const shift=(days:number)=>{const date=new Date();date.setDate(date.getDate()+days);return dateValue(date);};
    const assignment={...workspace.assignments[0],session_start_date:shift(-3),session_end_date:shift(3),evaluation_weeks:[{number:5,start_date:shift(-3),end_date:shift(3)}],rotation_block:{...workspace.assignments[0].rotation_block,from_week:5,to_week:5}};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[assignment]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments'});
    expect(await screen.findByRole('spinbutton',{name:'Score out of 10'})).toBeEnabled();
    expect(screen.getByRole('combobox',{name:'Week'})).toHaveDisplayValue(/Week 5/);
    expect(screen.queryByRole('combobox',{name:'Group'})).not.toBeInTheDocument();
    expect(screen.getByText(/Week 5 ·/)).toBeVisible();
  });

  it('shows only the selected supervisor group for a week', async()=>{
    const first=workspace.assignments[0];
    const second={...first,id:22,student_subgroup_id:9,student_subgroup:{name:'M1',group:{name:'M'}},student:{...first.student,id:8,university_number:'22010002',full_name_en:'Second Student'}};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[first,second]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    const weekSelect=await screen.findByRole('combobox',{name:'Week'});
    expect(weekSelect).toHaveDisplayValue(/Week 1/);
    expect(screen.getByRole('heading',{name:'General Surgery — L (L1)'})).toBeVisible();
    expect(screen.queryByRole('heading',{name:'General Surgery — M (M1)'})).not.toBeInTheDocument();
    const groupSelect=screen.getByRole('combobox',{name:'Group'}) as HTMLSelectElement;
    const secondGroup=[...groupSelect.options].find(option=>option.textContent?.includes('M (M1)'))!;
    await userEvent.selectOptions(groupSelect,secondGroup.value);
    expect(await screen.findByRole('heading',{name:'General Surgery — M (M1)'})).toBeVisible();
    expect(screen.queryByRole('heading',{name:'General Surgery — L (L1)'})).not.toBeInTheDocument();
    const submission=screen.getByLabelText('Group submission');
    expect(submission).toHaveClass('fixed');
    expect(within(submission).getByRole('button',{name:'Submit group assessment'})).toBeDisabled();
    await userEvent.type(screen.getAllByRole('spinbutton',{name:'Score out of 10'})[0],'8');
    expect(within(submission).getByRole('button',{name:'Submit group assessment'})).toBeEnabled();
  });

  it('keeps a returned old assessment out of 10 after switching the course to direct /15',async()=>{
    const directAssignment={...workspace.assignments[0],rotation_block:{...workspace.assignments[0].rotation_block,rotation:{...workspace.assignments[0].rotation_block.rotation,course:{...workspace.assignments[0].rotation_block.rotation.course,assessment_components:[{code:'clinical',max_score:15,entry_max_score:15}]}}}};
    const oldAssessment={id:41,student_id:7,student_clinical_assignment_id:21,evaluation_week:1,score:9,max_score:10,status:'returned',created_at:'2026-08-30'};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[directAssignment],assessments:[oldAssessment]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    const score=await screen.findByRole('spinbutton',{name:'Score out of 10'});
    await waitFor(()=>expect(score).toHaveValue(9));
    await userEvent.clear(score);
    await userEvent.type(score,'11');
    expect(screen.getByRole('button',{name:'Submit group assessment'})).toBeDisabled();
  });

  it('shows one final OSCE group across rotation blocks and records its mark separately from weekly assessments', async () => {
    document.cookie='XSRF-TOKEN=test; path=/';
    let savedScore: string | null = null;
    const laterAssignment={...workspace.assignments[0],id:22,rotation_block_id:44,rotation_block:{...workspace.assignments[0].rotation_block,id:44,block_code:'W2'},student:{...workspace.assignments[0].student,id:8,university_number:'22010002',full_name_ar:'طالب آخر',full_name_en:'Other Student',batch_year:2025}};
    const fetchSpy = vi.spyOn(window, 'fetch').mockImplementation(async (input, init) => {
      const url = String(input);
      if (url.includes('/auth/me')) return envelope(user);
      if (url.includes('/my-supervisor-osce/groups')) return envelope({ assignments: [workspace.assignments[0],laterAssignment] });
      if (url.includes('/my-supervisor-osce') && init?.method === 'POST') { savedScore = '23.00'; return envelope({ osce_score: savedScore, grade_status: 'draft' }); }
      if (url.includes('/my-supervisor-osce')) return envelope({ course: { id: 10, code: 'MED', name_ar: 'الباطني', name_en: 'Medicine' }, academic_year_id: 3, max_score: 25, entry_mode: 'committee', students: [{ student: workspace.assignments[0].student, osce_score: savedScore, grade_status: 'draft' }, { student: laterAssignment.student, osce_score: null, grade_status: null }] });
      throw new Error(`Unmocked ${url}`);
    });
    renderWithProviders(<SupervisorOscePage />, { route: '/supervisor/osce' });
    const input = await screen.findByRole('spinbutton', { name: 'OSCE Clinical Student' });
    expect(screen.getByText(/one supervisor records it/)).toBeVisible();
    expect(within(screen.getByLabelText('Group')).getAllByRole('option')).toHaveLength(1);
    expect(screen.getByText('Other Student')).toBeInTheDocument();
    await userEvent.type(input, '26');
    expect(screen.getByRole('button', { name: 'Save OSCE for Clinical Student' })).toBeDisabled();
    await userEvent.clear(input);
    await userEvent.type(input, '23');
    await userEvent.click(screen.getByRole('button', { name: 'Save OSCE for Clinical Student' }));
    await waitFor(() => expect(fetchSpy.mock.calls.some(([url, init]) => String(url).includes('/my-supervisor-osce') && init?.method === 'POST' && String(init.body).includes('"osce_score":23'))).toBe(true));
    expect(fetchSpy.mock.calls.some(([url]) => String(url).includes('/my-supervisor-assessment-batches'))).toBe(false);
  });

  it('keeps the full student name above the OSCE controls on a narrow screen',async()=>{
    const longName='Clinical Student With A Full Family Name';
    vi.spyOn(window,'fetch').mockImplementation(async input=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope(user);
      if(url.includes('/my-supervisor-osce/groups'))return envelope({assignments:workspace.assignments});
      if(url.includes('/my-supervisor-osce'))return envelope({course:{id:10,code:'MED',name_ar:'الجراحة العامة',name_en:'General Surgery'},academic_year_id:3,max_score:25,students:[{student:{...workspace.assignments[0].student,full_name_en:longName},osce_score:null,grade_status:null}]});
      throw new Error(`Unmocked ${url}`);
    });
    renderWithProviders(<SupervisorOscePage/>,{route:'/supervisor/osce'});
    expect(await screen.findByText(longName)).toHaveClass('whitespace-normal','break-words');
    expect(screen.getByRole('spinbutton',{name:`OSCE ${longName}`})).toBeVisible();
    expect(screen.getByRole('link',{name:'Back to dashboard'})).toHaveAttribute('href','/supervisor/portal');
  });

  it('keeps the weekly group submit control fixed on mobile and shows full student names',async()=>{
    const longName='Clinical Student With A Full Family Name';
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[{...workspace.assignments[0],student:{...workspace.assignments[0].student,full_name_en:longName}}]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    expect(await screen.findByText(longName)).toHaveClass('whitespace-normal','break-words');
    expect(screen.getByLabelText('Group submission')).toHaveClass('fixed','lg:static');
    expect(screen.getByRole('button',{name:'Submit group assessment'})).toBeDisabled();
    expect(screen.queryByRole('link',{name:'Enter final course OSCE'})).not.toBeInTheDocument();
  });

  it('shows one selected subgroup at a time for the selected week',async()=>{
    const secondAssignment={...workspace.assignments[0],id:22,student_subgroup_id:7,student_subgroup:{id:7,name:'L2',group:{id:2,name:'L'}},student:{...workspace.assignments[0].student,id:8,university_number:'22010002',full_name_ar:'طالب المجموعة الثانية',full_name_en:'Second Group Student'}};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[workspace.assignments[0],secondAssignment]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    expect(await screen.findByText('Clinical Student')).toBeVisible();
    expect(screen.queryByText('Second Group Student')).not.toBeInTheDocument();
    const groupSelect=screen.getByRole('combobox',{name:'Group'}) as HTMLSelectElement;
    const secondGroupOption=[...groupSelect.options].find(option=>option.textContent?.includes('L (L2)'))!;
    await userEvent.selectOptions(groupSelect,secondGroupOption.value);
    expect(await screen.findByText('Second Group Student')).toBeVisible();
    expect(screen.queryByText('Clinical Student')).not.toBeInTheDocument();
  });

  it('allows sending one entered score while another student remains blank',async()=>{
    const secondAssignment={...workspace.assignments[0],id:22,student:{id:8,university_number:'22010002',full_name_ar:'طالب جديد',full_name_en:'New Student',batch_year:2026}};
    vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope(user):envelope({...workspace,assignments:[workspace.assignments[0],secondAssignment]}));
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    const submit=await screen.findByRole('button',{name:'Submit group assessment'});
    expect(submit).toBeDisabled();
    expect(screen.getByText('0/2 ready')).toBeVisible();
    expect(screen.getByText('Enter a score for at least one student to submit.')).toBeVisible();
    await userEvent.type(screen.getAllByRole('spinbutton')[0],'8');
    expect(screen.getByText('1/2 ready')).toBeVisible();
    expect(screen.getByRole('button',{name:'Submit 1 new assessment'})).toBeEnabled();
    expect(screen.getByText('Only entered scores will be submitted. You can submit the remaining students later.')).toBeVisible();
    await userEvent.type(screen.getAllByRole('spinbutton')[1],'9');
    expect(screen.getByRole('button',{name:'Submit group assessment'})).toBeEnabled();
  });

  it('sends only entered students in a partial assessment batch',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const secondAssignment={...workspace.assignments[0],id:22,student:{id:8,university_number:'22010002',full_name_ar:'طالب جديد',full_name_en:'New Student',batch_year:2026}};
    const saved={id:42,student_id:7,student_clinical_assignment_id:21,status:'submitted',score:8};
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{
      const url=String(input);
      if(url.includes('/auth/me'))return envelope(user);
      if(url.includes('/my-supervisor-workspace'))return envelope({...workspace,assignments:[workspace.assignments[0],secondAssignment]});
      if(url.includes('/my-supervisor-assessment-batches'))return envelope({batch_uuid:'partial-batch',assessments:[saved]});
      throw new Error(`Unmocked ${url} ${init?.method}`);
    });
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    expect(await screen.findByText('New Student')).toBeVisible();
    await userEvent.type(screen.getAllByRole('spinbutton')[0],'8');
    await userEvent.click(screen.getByRole('button',{name:'Submit 1 new assessment'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input,init])=>String(input).includes('/my-supervisor-assessment-batches')&&init?.method==='POST')).toBe(true));
    const request=fetchSpy.mock.calls.find(([input,init])=>String(input).includes('/my-supervisor-assessment-batches')&&init?.method==='POST')!;
    expect(JSON.parse(String(request[1]?.body)).assessments).toEqual([{student_id:7,template_id:31,score:8}]);
  });

  it('keeps private and optional notes out of the focused assessment entry screen',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const privateText='Needs more practice taking patient history';
    const withNote={...workspace,student_notes:[{id:5,supervisor_person_id:9,student_id:7,student_clinical_assignment_id:21,note_date:'2026-08-27',note:privateText}]};
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{const url=String(input);if(url.includes('/auth/me'))return envelope(user);if(url.includes('/my-supervisor-workspace'))return envelope(withNote);if(url.includes('/my-supervisor-assessment-batches'))return envelope({batch_uuid:'note-test',assessments:[{id:6,status:'submitted'}]});throw new Error(`Unmocked ${url} ${init?.method}`)});
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    expect(await screen.findByText('Clinical Student')).toBeVisible();
    expect(screen.queryByText(`Latest private note: ${privateText}`)).not.toBeInTheDocument();
    expect(screen.queryByRole('button',{name:'My notes'})).not.toBeInTheDocument();
    expect(screen.queryByLabelText('Assessment note')).not.toBeInTheDocument();
    await userEvent.type(screen.getByRole('spinbutton'),'8');
    await userEvent.click(screen.getByRole('button',{name:'Submit group assessment'}));
    await waitFor(()=>expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('/my-supervisor-assessment-batches'))).toBe(true));
    const body=String(fetchSpy.mock.calls.find(([input])=>String(input).includes('/my-supervisor-assessment-batches'))?.[1]?.body);
    expect(body).not.toContain(privateText);
  });

  it('submits only a student added after the rest of the group was approved',async()=>{
    document.cookie='XSRF-TOKEN=test; path=/';
    const secondAssignment={...workspace.assignments[0],id:22,student:{id:8,university_number:'22010002',full_name_ar:'طالب جديد',full_name_en:'New Student',batch_year:2026}};
    const mixedWorkspace={...workspace,assignments:[workspace.assignments[0],secondAssignment],assessments:[{id:41,student_id:7,student_clinical_assignment_id:21,evaluation_week:1,score:10,max_score:10,status:'approved',created_at:'2026-08-30'}]};
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async(input,init)=>{const url=String(input);if(url.includes('/auth/me'))return envelope(user);if(url.includes('/my-supervisor-workspace'))return envelope(mixedWorkspace);if(url.includes('/my-supervisor-assessment-batches'))return envelope({batch_uuid:'new-batch',assessments:[{id:42,status:'submitted'}]});throw new Error(`Unmocked ${url} ${init?.method}`)});
    renderWithProviders(<SupervisorAssessmentsPage/>,{route:'/supervisor/assessments?week=1'});
    expect(await screen.findByRole('button',{name:'Submit group assessment'})).toBeDisabled();
    const scoreInputs=screen.getAllByRole('spinbutton');
    expect(scoreInputs[0]).toBeDisabled();
    await userEvent.type(scoreInputs[1],'8');
    const submitButton=screen.getByRole('button',{name:'Submit 1 new assessment'});
    expect(submitButton).toBeEnabled();
    await userEvent.click(submitButton);
    await waitFor(()=>{const call=fetchSpy.mock.calls.find(([input])=>String(input).includes('/my-supervisor-assessment-batches'));const body=String(call?.[1]?.body);expect(body).toContain('"student_id":8');expect(body).not.toContain('"student_id":7');});
  });

  it('does not treat a director role alone as a clinical supervisor',async()=>{
    const fetchSpy=vi.spyOn(window,'fetch').mockImplementation(async input=>String(input).includes('/auth/me')?envelope({...user,roles:['CLINICAL_DIRECTOR']}):envelope(workspace));
    renderWithProviders(<SupervisorPortalPage/>);
    expect(await screen.findByText('Clinical supervisor dashboard')).toBeVisible();
    expect(fetchSpy.mock.calls.some(([input])=>String(input).includes('/my-supervisor-workspace'))).toBe(false);
  });
});
