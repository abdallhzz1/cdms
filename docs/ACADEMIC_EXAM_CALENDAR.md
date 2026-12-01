# Academic examination calendar

Implemented at the owner's request on 2026-12-01. The calendar replaces the Word examination/end-of-year table. Year and clinical-period configuration remains authoritative for other modules; the calendar no longer loads distribution rotations or displays their timeline.

## Screen and permissions

`/academic/calendar` requires `academic_years.view`. Readers can select the academic year, select all/fourth/fifth/sixth years (and third-year introductory dates), browse the paginated date/day/event table, and download its complete PDF in Arabic or English. Shared dates appear under every year-level filter.

`academic_years.manage` exposes entry creation/edit/deletion and a separate **Year and clinical periods** tab. Date ranges, target levels and the merged day/event presentation can be edited. The weekday is derived from the date, never typed manually. Internal notes are excluded from the PDF. Native dialogs contain keyboard focus and restore it on close; phone controls remain touch-sized.

Year editing preserves the six semester/summer fields. New years retain the existing initial three-period behavior, now including dates for all three clinical levels. Each period retains independent level dates, overlap checking, and week-count validation. Existing distribution dates and marks are never rewritten by period editing. Duplicate period codes/orders return validation errors; changing an existing period's academic year is rejected. Linked periods cannot be deleted. Existing legacy period envelopes receive only missing level-date rows, with no changes to overrides.

Calendar modifications, year changes, current-year changes and period changes are audited. Calendar entries use soft deletion. Entry updates/deletes require a content version; the new UI also supplies year/period versions to reject stale saves. Previous API clients may omit year/period versions for compatibility. A current year must be replaced before it can be closed. Year dates cannot exclude linked schedules, periods or ordinary calendar entries.

## Approved 2026/2027 import

Source: `Exam_Schedule.docx`, SHA-256 `7667e330393dc82e2193afc2be37f823ff323be7eabfa85c57b3f7ec7109be9e`.

The bundled normalized source is `backend/database/data/exam_schedule_2026_2027.json`. Original date, weekday, text, source row and checksum accompany each imported record in `source_original`. The Word table contains **42 data rows**, represented by **44 editable entries**: June 21 and June 22 each contain two distinct events. The table groups entries sharing dates and presentation back into one row.

Owner-confirmed corrections:

| Source | Imported value |
| --- | --- |
| Sixth-year OSCE Surgery: 14/05/2026 | 14/05/2027 |
| Radiology + Forensics: 18/07/–31/07/2028 | 18–31/07/2027 |
| Fourth-year resit: Wednesday 08/07/2027 | Thursday 08/07/2027 |
| Introductory: 25/07/–21/082027 | 25/07–21/08/2027, third year |
| Family Medicine 5yj | Family Medicine 5th, fifth year |
| Graduation project discussions | Sixth year only |

Radiology + Forensics and the elective application deadline have no specific year level in the source; they remain shared and editable. The other years come from the explicit source labels. Remaining spelling, including `القسم الطبي`, is retained rather than guessed. Entries are displayed chronologically, so July 25 precedes August 1.

Forward migration `2026_12_01_150000_import_approved_exam_calendar` invokes the transactional importer for the existing `2026/2027` year. It does not change year bounds/current flags or create new training breaks. Entries after an installation's year-end use explicit next-year planning, without training suspension. The source contains dates for the end of this academic year and the start of the next.

Stable source keys prevent repeat imports from overwriting edits or resurrecting deleted entries. An exact existing name/date/level equivalent is linked to its source instead of duplicated. All imported entries are audited. The schema migration precedes this import; tests skip automatic production data and exercise the same importer explicitly.

## PDF and APIs

The A4 portrait black-and-white PDF follows the Word grid: date on the left, weekday in the middle, examination/event on the right; milestone rows merge the last two cells. Local Amiri regular/bold fonts are embedded using trusted data URLs, avoiding network/font URI dependencies. Arabic text is shaped in both language editions. The current complete calendar fits one page; longer future calendars paginate with repeated headers. Export includes all matching entries independently of the screen page.

- `GET /academic-calendar/{year}/table`: `academic_level`, `locale`, `page`, `per_page` (10–50).
- `GET /academic-calendar/{year}/pdf`: `academic_level`, `locale`; authenticated, permission checked and export throttled.
- `GET /academic-calendar-overview/{year}`: year/period setup only.
- Existing academic-year, clinical-period and calendar-entry routes remain.

## Verification and deployment

Feature tests cover source reconciliation, target levels, dates and weekdays, grouping, idempotence, deleted-source handling, auditing, stale writes, permissions, linked-data protections, year creation and PDF output. Existing distribution publication/workflow and assessment-period tests are included in regression checks. Frontend tests cover filtering/pagination, read-only access, failed-save drafts and semester preservation. Chrome QA covers Arabic/English at 320, 390, 768, 1024 and 1440 pixels. Both actual PDF editions were rendered and visually inspected.

Deploy the backend migrations before the built frontend. Run `php artisan migrate --force`, rebuild Laravel caches, then publish the committed root assets using the existing cPanel deployment. Production needs no npm build and no new Composer dependency. Official server records are inserted when its migration runs; local tests do not connect to production.
