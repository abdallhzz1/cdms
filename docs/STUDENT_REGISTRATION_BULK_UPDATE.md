# Cohort registration status update — 2026-12-03

Requested by the owner: preview a cohort's students and change their general academic registration status together, starting with the sixth-year cohort.

The directory action “Change cohort registration status” is available with `students.update`. It opens a compact bilingual dialog, uses the selected directory cohort when available and otherwise requires one explicit cohort. The target defaults to Registered; Unregistered is also available. The preview shows total/registered/unregistered counts and the number that would actually change. Search, group, gender, survey and pagination filters on the underlying directory do not narrow this cohort operation.

`GET /students/registration-status/preview` and `PUT /students/registration-status` require both `students.view` and `students.update`. Both apply the same existing student access scope as individual profile updates: assigned RTA cohorts, department-owned students, personal advisor/supervisor assignments or existing global access. This is not a new permission grant and does not expose another cohort's students.

Preview returns an HMAC of the authenticated user, selected academic level, target status and currently scoped student IDs/statuses. Confirmation locks and reloads that scope in one transaction, then checks the HMAC. A changed roster/status requires a fresh preview, including changes involving users or cohorts. No wildcard/all-cohort update is accepted.

Only `academic_registration_status` and normal modification timestamps change. Course enrollments, groups, grades, attendance, academic standing, names and contact data remain as recorded. Every changed student receives an audit entry with previous/new values, actor and common operation UUID in the same transaction. Already matching students are not written or audited again. No database migration is introduced.

Tests cover more than one directory page of students, unchanged unrelated data, audit contents, reverse/no-op changes, stale and cross-user previews, RTA boundaries, read-only access and frontend confirmation. UI and backend operate only on the selected cohort within the current user's access; no production student status is changed during development.
