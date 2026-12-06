import {afterEach, describe, expect, it, vi} from 'vitest';
import {screen, waitFor, within} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {renderWithProviders} from '@/test/renderWithProviders';
import {AssessmentsMasterPage} from './AssessmentsMasterPage';

const envelope = (data: unknown) => new Response(JSON.stringify({success:true,data,meta:{}}), {status:200,headers:{'Content-Type':'application/json'}});
const student={id:1,university_number:'22310001',full_name_ar:'طالب تجريبي',full_name_en:'Test student'};
const person={id:3,full_name_ar:'مشرف تجريبي',full_name_en:'Test supervisor'};
const course={id:4,code:'MED',name_ar:'باطني',name_en:'Medicine'};
const period={id:1,name_ar:'الفترة الأولى',name_en:'First period'};
const assignment={id:20,supervisor:person,training_site:null,max_score:10,template_id:1};
const assessment={id:7,status:'submitted',score:8 as number|null,max_score:10,notes:null,evaluator:person,can_edit:true,can_clear:true,requires_correction_reason:false,revision:'a'.repeat(64)};
const mini={student,rotation_id:10,assignment_id:20,mini_score_id:8 as number|undefined,can_edit:true,can_clear:true,requires_correction_reason:false,revision:'b'.repeat(64),checkpoint_week:6,supervisor:person,score:4 as number|null,max_score:5};
const week=(number: number) => ({number,start_date:'2026-09-01',end_date:'2026-09-07',student_count:1,ready_count:1,students:[{student,supervisors:[person],assessment_assignments:[assignment],assessments:[assessment],ready:true}]});
const detail=()=>({subgroup_id:1,rotations:[{id:10,course,clinical_period:period,weeks:[week(12)]}],final_osce:[],mini_osce:[] as {course:typeof course;academic_year:null;mode:string;max_score:number;students:typeof mini[]}[]});
function mock(response: ReturnType<typeof detail>, role = 'RTA') {
  const saves: {url:string;body:Record<string,unknown>}[]=[];
  vi.spyOn(window,'fetch').mockImplementation(async (input,init) => {
    const url=String(input);
    if(url.includes('/sanctum/csrf-cookie'))return new Response(null,{status:204});
    if(url.includes('/auth/me'))return envelope({id:1,roles:[role],permissions:[{code:'assessment.review',scope:'global'}, ...(role==='ADMIN_ASSISTANT'?[{code:'assessment.correct_supervisor',scope:'global'}]:[])]});
    if(init?.method==='POST'){saves.push({url,body:JSON.parse(String(init.body))});return envelope({});}
    if(url.includes('/review-groups'))return envelope({groups:[{key:'Q',group_name:'Q',academic_level:'fourth',academic_year:{id:1,code:'2026/2027'},clinical_periods:[{key:'period:1',period,startDate:'2026-09-01'}],student_count:1,subgroups:[{id:1,name:'Q1',student_count:1,week_count:12,students:[student]}]}]});
    if(url.includes('/review-subgroup'))return envelope(response);
    throw new Error(url);
  });
  renderWithProviders(<AssessmentsMasterPage/>,{route:'/assessments'});
  return saves;
}
afterEach(()=>{vi.restoreAllMocks();localStorage.removeItem('cdms.locale');});

describe('review score entry and ownership',()=>{
  it('allows a permitted supervisor correction only with a reason, without offering to clear the score',async()=>{
    const response=detail();response.rotations[0].weeks[0].students[0].assessments[0]={...assessment,can_clear:false,requires_correction_reason:true};
    const saves=mock(response,'ADMIN_ASSISTANT');const table=await screen.findByRole('table',{name:'Q1'});
    await userEvent.click(within(table).getByRole('button',{name:'Test student · Week 12 · Q1 · Medicine'}));
    expect(screen.getByRole('spinbutton')).toHaveValue(8);
    expect(screen.queryByRole('button',{name:'Clear score'})).not.toBeInTheDocument();
    expect(screen.getByRole('button',{name:'Save correction'})).toBeDisabled();
    await userEvent.clear(screen.getByRole('spinbutton'));await userEvent.type(screen.getByRole('spinbutton'),'0');
    await userEvent.type(screen.getByRole('textbox',{name:/Reason for correcting/}),'Correct supervisor entry mistake');
    await userEvent.click(screen.getByRole('button',{name:'Save correction'}));
    await waitFor(()=>expect(saves).toHaveLength(1));
    expect(saves[0].body).toEqual({assignment_id:20,student_id:1,evaluation_week:12,score:0,assessment_id:7,revision:'a'.repeat(64),correction_reason:'Correct supervisor entry mistake'});
  });

  it.each(['weekly_average','direct'])('corrects a supervisor %s Mini OSCE with a required reason',async mode=>{
    const response=detail();response.mini_osce=[{course,academic_year:null,mode,max_score:5,students:[{...mini,can_clear:false,requires_correction_reason:true}]}];
    const saves=mock(response,'ADMIN_ASSISTANT');const table=await screen.findByRole('table',{name:'Q1'});
    if(mode==='direct'){
      await userEvent.click(screen.getByRole('button',{name:'Mini OSCE'}));
      await userEvent.click(screen.getByRole('button',{name:'Test student · Week 6 Mini OSCE — Medicine'}));
    }else await userEvent.click(within(table).getByRole('button',{name:'Test student · Mini OSCE — Week 13 · Q1 · Medicine'}));
    expect(screen.getByRole('button',{name:'Save correction'})).toBeDisabled();
    expect(screen.queryByRole('button',{name:'Clear score'})).not.toBeInTheDocument();
    await userEvent.type(screen.getByRole('textbox',{name:/Reason for correcting/}),'Correct Mini OSCE entry mistake');
    await userEvent.click(screen.getByRole('button',{name:'Save correction'}));
    await waitFor(()=>expect(saves).toHaveLength(1));
    expect(saves[0].body).toEqual({assignment_id:20,student_id:1,score:4,mini_score_id:8,revision:'b'.repeat(64),correction_reason:'Correct Mini OSCE entry mistake'});
  });

  it('prefills and corrects an own weekly score including zero with the server revision',async()=>{
    const saves=mock(detail());
    const table=await screen.findByRole('table',{name:'Q1'});
    await userEvent.click(within(table).getByRole('button',{name:'Test student · Week 12 · Q1 · Medicine'}));
    const input=screen.getByRole('spinbutton');
    expect(input).toHaveValue(8);
    await userEvent.clear(input);await userEvent.type(input,'0');
    await userEvent.click(screen.getByRole('button',{name:'Save changes'}));
    await waitFor(()=>expect(saves).toHaveLength(1));
    expect(saves[0].body).toEqual({assignment_id:20,student_id:1,evaluation_week:12,score:0,assessment_id:7,revision:'a'.repeat(64)});
  });

  it('shows a supervisor assessment as read only',async()=>{
    const response=detail();response.rotations[0].weeks[0].students[0].assessments[0]={...assessment,can_edit:false};mock(response);
    const table=await screen.findByRole('table',{name:'Q1'});
    await userEvent.click(within(table).getByRole('button',{name:'Test student · Week 12 · Q1 · Medicine'}));
    expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
    expect(screen.getByText('8.0 / 10')).toBeVisible();
    expect(screen.queryByRole('button',{name:'Clear score'})).not.toBeInTheDocument();
  });

  it('clears an owned score only after confirmation and never sends an empty value as zero',async()=>{
    const saves=mock(detail());const table=await screen.findByRole('table',{name:'Q1'});
    await userEvent.click(within(table).getByRole('button',{name:'Test student · Week 12 · Q1 · Medicine'}));
    await userEvent.clear(screen.getByRole('spinbutton'));
    expect(screen.getByRole('button',{name:'Save changes'})).toBeDisabled();
    await userEvent.click(screen.getByRole('button',{name:'Clear score'}));
    expect(saves).toHaveLength(0);
    await userEvent.click(screen.getByRole('button',{name:'Cancel'}));
    expect(saves).toHaveLength(0);
    await userEvent.click(screen.getByRole('button',{name:'Clear score'}));
    await userEvent.click(screen.getByRole('button',{name:'Confirm clearing'}));
    await waitFor(()=>expect(saves).toHaveLength(1));
    expect(saves[0].body).toEqual({assignment_id:20,student_id:1,evaluation_week:12,assessment_id:7,revision:'a'.repeat(64),clear:true});
  });

  it('resubmits an empty owned record and does not offer to clear it again',async()=>{
    const response=detail();response.rotations[0].weeks[0].students[0].assessments[0]={...assessment,score:null,status:'returned'};
    const saves=mock(response);const table=await screen.findByRole('table',{name:'Q1'});
    await userEvent.click(within(table).getByRole('button',{name:'Test student · Week 12 · Q1 · Medicine'}));
    expect(screen.getByRole('spinbutton')).toHaveValue(null);
    expect(screen.queryByRole('button',{name:'Clear score'})).not.toBeInTheDocument();
    await userEvent.type(screen.getByRole('spinbutton'),'0');
    await userEvent.click(screen.getByRole('button',{name:'Save changes'}));
    await waitFor(()=>expect(saves).toHaveLength(1));expect(saves[0].body.score).toBe(0);
  });

  it.each(['weekly_average','direct'])('clears an owned %s Mini OSCE using its ID and revision',async mode=>{
    const response=detail();response.mini_osce=[{course,academic_year:null,mode,max_score:5,students:[mini]}];
    const saves=mock(response);const table=await screen.findByRole('table',{name:'Q1'});
    if(mode==='direct'){
      await userEvent.click(screen.getByRole('button',{name:'Mini OSCE'}));
      await userEvent.click(screen.getByRole('button',{name:'Test student · Week 6 Mini OSCE — Medicine'}));
    }else await userEvent.click(within(table).getByRole('button',{name:'Test student · Mini OSCE — Week 13 · Q1 · Medicine'}));
    await userEvent.click(screen.getByRole('button',{name:'Clear score'}));
    await userEvent.click(screen.getByRole('button',{name:'Confirm clearing'}));
    await waitFor(()=>expect(saves).toHaveLength(1));
    expect(saves[0].url).toContain('/review-mini-osce');
    expect(saves[0].body).toEqual({assignment_id:20,student_id:1,mini_score_id:8,revision:'b'.repeat(64),clear:true});
  });

  it.each(['weekly_average','direct'])('enters the %s Mini OSCE in its designated section',async mode=>{
    const response=detail();response.mini_osce=[{course,academic_year:null,mode,max_score:5,students:[{...mini,score:null,mini_score_id:undefined}]}];
    const saves=mock(response);
    const table=await screen.findByRole('table',{name:'Q1'});
    if(mode==='direct'){
      await userEvent.click(screen.getByRole('button',{name:'Mini OSCE'}));
      await userEvent.click(screen.getByRole('button',{name:'Test student · Week 6 Mini OSCE — Medicine'}));
    }else await userEvent.click(within(table).getByRole('button',{name:'Test student · Mini OSCE — Week 13 · Q1 · Medicine'}));
    await userEvent.type(screen.getByRole('spinbutton'),'0');
    await userEvent.click(screen.getByRole('button',{name:'Save and submit assessment'}));
    await waitFor(()=>expect(saves).toHaveLength(1));
    expect(saves[0].url).toContain('/review-mini-osce');
    expect(saves[0].body).toEqual({assignment_id:20,student_id:1,score:0});
  });

  it('edits an owned Mini OSCE with its original record and revision',async()=>{
    const response=detail();response.mini_osce=[{course,academic_year:null,mode:'direct',max_score:5,students:[mini]}];
    const saves=mock(response);await screen.findByRole('table',{name:'Q1'});
    await userEvent.click(screen.getByRole('button',{name:'Mini OSCE'}));
    await userEvent.click(screen.getByRole('button',{name:'Test student · Week 6 Mini OSCE — Medicine'}));
    expect(screen.getByRole('spinbutton')).toHaveValue(4);
    await userEvent.clear(screen.getByRole('spinbutton'));await userEvent.type(screen.getByRole('spinbutton'),'3');
    await userEvent.click(screen.getByRole('button',{name:'Save changes'}));
    await waitFor(()=>expect(saves).toHaveLength(1));
    expect(saves[0].body).toEqual({assignment_id:20,student_id:1,score:3,mini_score_id:8,revision:'b'.repeat(64)});
    await waitFor(()=>expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  });

  it('keeps a supervisor Mini OSCE read only',async()=>{
    const response=detail();response.mini_osce=[{course,academic_year:null,mode:'direct',max_score:5,students:[{...mini,can_edit:false}]}];
    mock(response);await screen.findByRole('table',{name:'Q1'});
    await userEvent.click(screen.getByRole('button',{name:'Mini OSCE'}));
    expect(screen.getByText('4 / 5')).toBeVisible();
    expect(screen.queryByRole('button',{name:'Test student · Week 6 Mini OSCE — Medicine'})).not.toBeInTheDocument();
  });

  it('sorts weeks across courses and keeps each course header above its own contiguous columns',async()=>{
    const response=detail();response.rotations=[{id:10,course,clinical_period:period,weeks:[week(5),week(3)]},{id:11,course:{...course,id:5,name_en:'Surgery'},clinical_period:period,weeks:[week(4),week(1),week(2)]}];
    mock(response);const table=await screen.findByRole('table',{name:'Q1'});
    const rows=within(table).getAllByRole('row');
    expect(within(rows[1]).getAllByRole('columnheader').map(cell=>cell.textContent?.match(/Week \d+/)?.[0])).toEqual(['Week 1','Week 2','Week 3','Week 4','Week 5']);
    const headers=within(rows[0]).getAllByRole('columnheader').slice(1);
    expect(headers.map(cell=>[cell.textContent,cell.getAttribute('colspan')])).toEqual([['Course: Surgery · First period','2'],['Course: Medicine · First period','1'],['Course: Surgery · First period','1'],['Course: Medicine · First period','1']]);
  });
});
