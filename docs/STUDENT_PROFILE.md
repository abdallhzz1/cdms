# Student profile

Updated: 2026-11-29.

`/students/:id` is a staff workspace. Its compact header and six sections adapt to the available content width. Secondary requests load when their section is opened; failed requests show an error and retry action instead of an empty record. Native edit/upload dialogs contain keyboard focus, support Escape, and scroll within the viewport. Input text remains at least 16px on phones.

## Sources and meaning

| Section | Source | Interpretation |
| --- | --- | --- |
| Identity, academic details, documents | `GET /students/:id` (`StudentResource`) | Stored student values; university email uses the server's resolved address. GPA, credit hours and warnings are recorded fields, not recalculated by the profile. Missing values remain missing, and zero is a value. |
| Header group | Registration roster and active student group assignments | Registration main group takes precedence. Do not combine it with an unrelated assignment subgroup. Assignment selection respects the student's academic year (current year only as fallback), inclusive start/end dates, and newest assignment. |
| Courses and marks | `GET /student-course-enrollments?student_id=…&include_grades=1` | Actual enrollment grade entry, denominator and workflow state. Twenty per page, with server pagination; a draft is labeled as a draft. Academic year selection uses real `id,code` columns. |
| Training | `GET /students/:id/current-clinical-schedule` | Current published distribution versions, including prior clinical periods. Period filter and ten assignment rows per page. Assignment identity is `assignment_id`; multiple sites and working days come from `supervisor.work_locations`, falling back to assignment site when absent. |
| Attendance | `GET /attendance-records?student_id=…&page_payload=1` | Training-site clinical records only. Server totals span all matching, authorized records, independent of the twenty displayed per page. Present/absent/legacy late/excused remain separate; no invented 100% for an empty history. University/basic lecture registers are not included in these totals. |
| Recent advising | `GET /advising-records?student_id=…&per_page=3` | Three most recent accessible advising records, with the recorded advisor and meeting date. |
| Documents | Student document metadata and policy evidence from the student resource | Downloads use the authenticated API helper. Signed policy evidence retains its separate immutable workflow. Ordinary files retain their upload/delete actions. |
| Notes | `GET /students/:id/notes?page=…` | Separate internal note history; ten per page. Legacy `students.notes` is still shown separately without inventing its author or date. |

## Notes and authorization

Reading requires `students.view`; creating, editing and deleting requires `students.update`, matching profile/files. Every request rechecks student access scope. Training, attendance and advising sections also require their existing view permissions. Notes are internal staff records, not student feedback and not public student-portal content.

Migration `2026_11_29_140000_create_student_profile_notes` adds a dedicated table. Author/editor are derived from the authenticated user. Text is limited to 5,000 characters and rendered as text. Updates/deletes lock the row and require its latest content version; stale writes are rejected. Note IDs are restricted to the student in the URL. Deletion is soft; student deletion cascades its note rows. Audits record action/actor/IDs without copying note text. Responses containing notes are private and not cacheable. Existing general notes and file metadata are preserved.

## Verification and deployment

Backend tests exercise note lifecycle, scope, permissions, pagination, stale writes, cross-student IDs, preserved legacy data, group dates, actual enrollment/grade response and attendance totals across pages. Frontend tests exercise lazy loading, missing/zero values, failure states, pagination, multi-site training, document uploads/downloads and note CRUD. Local Chrome checks use synthetic data in Arabic/English at 320, 390, 768, 1024 and 1440px, including native dialogs and uploads. These checks do not certify the factual correctness of values entered in the production database.

Run migrations before serving the new frontend. Root production assets are built and committed because cPanel does not provide npm. Pull the commit, run `php artisan optimize:clear`, `php artisan migrate --force`, rebuild Laravel caches, then use cPanel **Deploy HEAD Commit** to publish the built assets.
