import { useState } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderWithProviders } from '@/test/renderWithProviders';
import { ClinicalFieldMonitoringForm } from './ClinicalFieldMonitoringForm';
import { emptyDraft } from './definitions';
import type { FieldFormDraft } from './types';

afterEach(() => vi.restoreAllMocks());
it('records only explicit visit marks, supports mark-all then individual absence, and clears deselected students', async () => {
  localStorage.setItem('cdms.locale','en');
  const students = [{id:1,name_ar:'طالب أول',name_en:'First Student',university_number:'22310001'},{id:2,name_ar:'طالب ثان',name_en:'Second Student',university_number:'22310002'}];
  const group = {key:'3:8:12',rotation_id:3,group:{id:8,name:'A'},subgroup:{id:12,name:'A1'},course:{id:3,code:'MED401',name_ar:'جراحة',name_en:'Surgery'},department:null,supervisors:[{id:1,name_ar:'مشرف'}],student_count:2,students};
  vi.spyOn(window,'fetch').mockImplementation(async input => new Response(JSON.stringify({success:true,data:String(input).includes('/auth/me')?{id:1,roles:[],permissions:[]}:{groups:[group]},meta:{}}),{headers:{'content-type':'application/json'}}));
  let latest:FieldFormDraft;
  function Form() {
    const [draft,setDraft] = useState<FieldFormDraft>(()=>({...emptyDraft('assistant_follow_up','en','RTA'),training_site_id:1,activity_date:'2026-11-30'}));
    latest=draft;
    return <ClinicalFieldMonitoringForm draft={draft} options={{allowed_types:['assistant_follow_up'],recipients:{assistant_follow_up:{id:2,name:'Director'}},departments:[],training_sites:[{id:1,name_en:'Hospital'}],courses:[],creator:{id:1,name:'RTA'}}} locale="en" onChange={setDraft}/>;
  }
  renderWithProviders(<Form/>);
  await userEvent.click(await screen.findByRole('button',{name:'A1 — MED401'}));
  expect(latest!.payload.attendance).toEqual([]);
  await userEvent.click(screen.getByRole('checkbox',{name:'Record field visit attendance'}));
  await userEvent.click(screen.getByRole('button',{name:'Mark all present'}));
  expect(latest!.payload.attendance.map((r:any)=>r.status)).toEqual(['present','present']);
  await userEvent.click(screen.getAllByRole('button',{name:'Absent'})[1]);
  expect(latest!.payload.attendance).toContainEqual({group_key:group.key,student_id:2,status:'absent'});
  expect(latest!.payload.context.students_present).toBe(1); expect(latest!.payload.context.students_absent).toBe(1);
  await userEvent.click(screen.getByRole('button',{name:'A1 — MED401'}));
  expect(latest!.payload.attendance).toEqual([]);
});
