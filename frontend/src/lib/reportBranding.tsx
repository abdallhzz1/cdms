import type ExcelJS from 'exceljs';
import letterhead from '@/assets/branding/clinical-letterhead.png';

export const reportCsvHeading = 'جامعة الخليل,كلية الطب البشري,الدائرة الطبية السريرية\nHebron University,College of Medicine,Clinical Science Department\n\n';
export const reportLetterheadHtml = `<div style="text-align:center;margin:0 0 20px;break-inside:avoid"><img src="${new URL(letterhead, window.location.origin).href}" alt="Hebron University - College of Medicine - Clinical Science Department" style="width:100%;max-width:680px;height:auto" /></div>`;

export function ReportLetterhead({ printOnly = false }: { printOnly?: boolean }) {
  return <div className={`${printOnly ? 'hidden print:block ' : ''}mb-5 text-center`}><style>{`@media print { body { font-family:Arial,sans-serif !important; color:#000 !important; } #root aside,#root nav,#root button,#root header.sticky { display:none !important; } #root main { padding:0 !important; } th,td,h1,h2,h3 { color:#000 !important; background:#fff !important; box-shadow:none !important; } }`}</style><img src={letterhead} alt="Hebron University - College of Medicine - Clinical Science Department" className="mx-auto h-auto w-full max-w-[680px]" /></div>;
}

/** A self-contained Word-compatible document: its letterhead needs no website connection. */
export async function wordReportBlob(html: string) {
  const response = await fetch(letterhead);
  if (!response.ok) throw new Error('Unable to load report letterhead.');
  const bytes = new Uint8Array(await response.arrayBuffer());
  let binary=''; for(const byte of bytes) binary+=String.fromCharCode(byte);
  const boundary='CDMS_REPORT_DOCUMENT';
  const content=html.replace(/<img[^>]+alt="Hebron University - College of Medicine - Clinical Science Department"[^>]*>/, '<img src="cid:clinical-letterhead" width="640" alt="Clinical department letterhead">').replace('</head>','<style>body{font-family:Arial,sans-serif;color:#000}h1,h2,h3,th,td,p{color:#000!important;background:#fff!important}</style></head>');
  const encodedHtml = btoa(unescape(encodeURIComponent(content))).match(/.{1,76}/g)!.join('\r\n');
  const encodedImage = btoa(binary).match(/.{1,76}/g)!.join('\r\n');
  return new Blob([`MIME-Version: 1.0\r\nContent-Type: multipart/related; boundary="${boundary}"\r\n\r\n--${boundary}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n${encodedHtml}\r\n--${boundary}\r\nContent-Type: image/png\r\nContent-ID: <clinical-letterhead>\r\nContent-Transfer-Encoding: base64\r\n\r\n${encodedImage}\r\n--${boundary}--\r\n`],{type:'application/msword'});
}

/** Prepend identity after the worksheet is complete; keep the existing column schema and values. */
export async function brandWorkbook(workbook: ExcelJS.Workbook) {
  const response = await fetch(letterhead);
  if (!response.ok) throw new Error('Unable to load report letterhead.');
  const bytes = new Uint8Array(await response.arrayBuffer());
  let binary = ''; for (const byte of bytes) binary += String.fromCharCode(byte);
  const image = workbook.addImage({ base64: `data:image/png;base64,${btoa(binary)}`, extension: 'png' });
  for (const sheet of workbook.worksheets) {
    // ExcelJS does not safely relocate merged ranges when inserting rows.
    const model = sheet.model as { merges?: string[] };
    const merges = [...(model.merges ?? [])];
    for (const range of merges) sheet.unMergeCells(range);
    const filter = sheet.autoFilter;
    const views = sheet.views;
    sheet.spliceRows(1, 0, [], [], [], [], [], []);
    const shift = (address: string) => address.replace(/(\d+)/g, row => String(Number(row) + 6));
    for (const range of merges) sheet.mergeCells(shift(range));
    const lastColumn = Math.max(3, sheet.columnCount);
    sheet.mergeCells(1, 1, 5, lastColumn);
    for (let row = 1; row <= 5; row++) sheet.getRow(row).height = 22;
    sheet.getRow(6).height = 8;
    const width = Math.min(630, sheet.columns.reduce((total, col) => total + (col.width ?? 10) * 7, 0) - 10);
    sheet.addImage(image, { tl: { col: 0.05, row: 0.1 }, ext: { width, height: width * 413 / 1971 }, editAs: 'oneCell' });
    sheet.eachRow(row => row.eachCell(cell => { cell.font = { ...cell.font, name: 'Arial', color: { argb: 'FF000000' } }; cell.fill = { type:'pattern', pattern:'solid', fgColor:{ argb:'FFFFFFFF' } }; }));
    if (filter && typeof filter !== 'string' && typeof filter.from !== 'string' && typeof filter.to !== 'string') {
      sheet.autoFilter = { from: { ...filter.from, row: filter.from.row + 6 }, to: { ...filter.to, row: filter.to.row + 6 } };
    } else if (typeof filter === 'string') sheet.autoFilter = shift(filter);
    sheet.views = views.map(view => view.state === 'frozen' ? { ...view, ySplit: (view.ySplit ?? 0) + 6 } : view);
    const headerRows = Math.max(1, Number(sheet.pageSetup.printTitlesRow?.split(':').at(-1)) || 0, ...views.map(view => view.state === 'frozen' ? view.ySplit ?? 0 : 0));
    sheet.pageSetup = { ...sheet.pageSetup, fitToPage: true, fitToWidth:1, fitToHeight:0, printTitlesRow:`1:${headerRows + 6}` };
  }
}
