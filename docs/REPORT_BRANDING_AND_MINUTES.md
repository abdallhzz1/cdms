# Export identity, standalone minutes and final OSCE periods

## Change record — 2026-12-02

Requested by the system owner: record minutes for meetings held outside the system without scheduling a new meeting; use the supplied clinical department letterhead on generated documents; and filter a supervisor's final OSCE groups by clinical period.

## Standalone minutes

`POST /api/v1/meetings/minutes` requires `meetings.manage`. It records the date, title and minutes directly, without a scheduled appointment, invitation or operational task. The existing minutes repository is reused rather than introducing a second minutes entity. An additive migration adds `meetings.is_standalone`, default false for existing records. A standalone record starts as held, is labelled saved minutes, has no scheduling progress bar, and can follow the existing approval workflow if required. It is never automatically approved. Creation and workflow history are audited. Ordinary content updates cannot bypass status transitions. Existing approved minutes remain locked.

`GET /api/v1/meetings/{meeting}/export?locale=ar|en` checks the same permission and generates a PDF of all minutes sections and decisions, independently of the active screen tab. Export is also available for existing scheduled meetings. The detail screen exports in the current UI language. The direct-entry form has a persistent action footer for phones/tablets.

## Export inventory and implementation

The supplied `.doc` was inspected in Word and rendered to PDF. Its bilingual header, central university logo and borders were extracted at 300 dpi as a trusted bundled PNG, preserving the original names. The backend and frontend bundle identical copies. No network font/image fetch is needed for server reports.

| Generated output | Shared branding path |
| --- | --- |
| Report center, annual statistics, monthly training site lists | PDF partials, final workbook listener, CSV heading |
| Published clinical distribution matrices, operational distribution/capacity/unassigned reports | PDF partials, final workbook listener, CSV heading |
| Course details | PDF partials |
| All three field monitoring forms, both languages | PDF partials |
| Correspondence | PDF partials; Arabic text shaped in either language |
| Meeting minutes | PDF partials, browser print letterhead |
| Basic science attendance detail and semester summaries | Final workbook listener |
| Grade sheets and survey responses | Frontend ExcelJS helper |
| Student gender lists, registration results, event attendance | Backend/frontend CSV headings |
| Generic student/attendance/grades/assessment/advising/workload/allocation exports and audit logs | CSV headings |
| Advising forms, supervisor evaluations, department head evaluations, audit browser print | Print letterhead |
| Department head evaluation Word document | Self-contained MHTML Word document with embedded header image |

Server PDF templates share an embedded Amiri font, black/gray content and a repeating header with reserved page margins. Spreadsheet branding runs after each export's layout, inserts six reserved rows, adjusts merges/filters/frozen panes/print areas/repeated row ranges and preserves typed data. It removes colored fills/text while retaining bold, number formats and borders. Frontend ExcelJS output uses the same image and row adjustment. CSV supports a bilingual text heading only: its format has no images or fonts.

Uploaded originals (including signed scans, approved policy PDFs and private attachments) are downloaded unchanged. Import templates retain their parser-compatible column schema. Neither category is a generated report, and adding rows/pages would damage the original document or its import contract.

## Final OSCE

The supervisor's existing published assignment catalog now eagerly includes clinical periods. Two selectors show the period/year and that period's assigned groups/courses. Group identity includes the period, so an identical course/subgroup in separate periods is not collapsed. Server roster and record authorization are restricted to the selected assignment's period, while the final grade remains the existing single course/year OSCE mark. This changes navigation and roster boundaries, not course weighting, Mini OSCE or grade calculations. Annual schedules without a period remain available under an explicit annual option.

## Verification

Backend tests cover standalone validation, unauthorized reads/writes, workflow protection, generated PDFs in both languages, both Excel engines' data/header changes, all field form types and a long repeating-header report. Regression suites cover reports, basic attendance, scope, correspondence, meetings and calendars. Supervisor tests verify cross-period roster isolation and unchanged final grade ownership. Browser QA covers Arabic/English at 320, 768 and 1440 pixels. Word output was opened in Word and rendered to verify the embedded header and connected Arabic text.

Deploy the additive migration and the committed production frontend bundle together. No dependency installation or server-side npm build is introduced.
