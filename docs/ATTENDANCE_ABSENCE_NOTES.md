# Absence follow-up notes

Updated: 2026-11-29.

The staff `/attendance` register supports internal follow-up notes on recorded absences. Open a student's week, then expand **Add absence note** on an absent day. Notes are loaded only when expanded, ten per page, with author and creation date. The same interaction supports training-site records and university-lecture records. Present, late, excused and unrecorded days do not offer a composer. Existing notes remain readable if an authorized attendance correction later changes the status.

On narrow phones the total column scrolls with the table instead of covering the week button. It remains pinned on larger screens. This preserves access to the day-details action on 320px devices.

## Permission and scope

`attendance.review` is required to read notes; adding also requires the separate configurable `attendance.note` permission. The new permission appears under Attendance in the administrator's matrix. Migration and fresh-install seeders grant it to RTA and ADMIN_ASSISTANT, without granting attendance recording, correction, QR reopening or approval access. Other authorized staff may receive it through the existing permission matrix. Existing assigned cohort and department-head course scope remain enforced. The record must belong to the student's accessible current published clinical assignment; university records must also match its group and training date range.

## Storage and API

Migration `2026_11_29_160000_add_attendance_absence_notes` adds `attendance_absence_notes`. Each row references exactly one clinical or university record through the controlled service, with text (up to 2,000 characters), authenticated creator and timestamps. Notes are append-only, retained separately from the supervisor's `excuse_note`; there is no edit/delete or attendance correction action in this feature. No copies are added to student-profile notes or student feedback.

- `GET /api/v1/attendance-records/{clinical|university}/{record}/absence-notes?page=1`: paginated notes.
- `POST` to the same URL: accepts only `{ "body": "…" }`.
- The group review payload adds `record_id`, `record_type` and `absence_notes_count` to each day. Unrecorded days have no record ID.

The service checks record access for every read and write. Creation locks the attendance row and rechecks `status === absent` in a transaction. Other request fields are rejected. It inserts only a note and an audit entry; it never saves an attendance record, changes its original recorder, touches check-in/out, or changes QR/lecture approval state. Finalized records accept annotations while retaining their existing correction restrictions. Audits identify actor/student/note/source record without duplicating free-text note content. Note responses are private and not cacheable. React renders text without HTML interpretation. Failed writes keep the draft for retry.

## Verification and deployment

Feature tests verify frozen QR register/session/roster values, approved university records, unchanged supervisor notes, note-only and review-only permissions, revocation, cohort and published-assignment scope, blank/oversized/injected requests, independent source IDs, pagination, counters and migration/default grants. UI tests verify absent-only controls, read-only notes, failed-save draft retention, source URLs and note-only payloads. Browser checks use synthetic records, in both languages, at phone/tablet/desktop widths. Production records are not used in automated checks.

Pull the commit, run `php artisan optimize:clear` and `php artisan migrate --force`, rebuild Laravel caches, then deploy the committed frontend assets through cPanel. Refresh the staff session/page to reload permission grants.
