import ExcelJS from 'exceljs';
import { afterEach, expect, it, vi } from 'vitest';
import { brandWorkbook, reportLetterheadHtml, wordReportBlob } from './reportBranding';

afterEach(()=>vi.unstubAllGlobals());
it('keeps values, merges, grade filters and frozen rows after adding the letterhead',async()=>{
  vi.stubGlobal('fetch',vi.fn(async()=>new Response(new Uint8Array([1,2,3]))));
  const book=new ExcelJS.Workbook(); const sheet=book.addWorksheet('Marks');
  sheet.mergeCells('A1:C1');sheet.getCell('A1').value='Course';
  sheet.addRow(['ID','Name','Mark']);sheet.addRow(['00123','طالبة اختبار',9.5]);
  sheet.autoFilter={from:{row:2,column:1},to:{row:2,column:3}};
  sheet.views=[{state:'frozen',ySplit:2}];
  await brandWorkbook(book);
  expect(sheet.getCell('A7').value).toBe('Course');
  expect(sheet.getCell('A9').value).toBe('00123');
  expect(sheet.getCell('B9').value).toBe('طالبة اختبار');
  expect(sheet.getCell('C9').value).toBe(9.5);
  expect(sheet.getCell('C7').isMerged).toBe(true);
  expect(sheet.autoFilter).toEqual({from:{row:8,column:1},to:{row:8,column:3}});
  expect(sheet.views[0]).toMatchObject({state:'frozen',ySplit:8});
  expect(sheet.getImages()).toHaveLength(1);
  expect((await book.xlsx.writeBuffer()).byteLength).toBeGreaterThan(1000);
});
it('embeds the Word letterhead instead of requiring a remote image',async()=>{
  vi.stubGlobal('fetch',vi.fn(async()=>new Response(new Uint8Array([1,2,3]))));
  const blob=await wordReportBlob(`<html><body>${reportLetterheadHtml}<p>اختبار</p></body></html>`);
  const text=await new Promise<string>((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(String(reader.result));reader.onerror=reject;reader.readAsText(blob);});
  expect(text).toContain('Content-ID: <clinical-letterhead>');
  expect(text).toContain('Content-Type: text/html; charset=utf-8');
});
