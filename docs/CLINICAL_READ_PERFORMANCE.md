# Clinical register and assessment review performance

2026-12-02 follow-up to the owner's report of slow loading on `/attendance` and `/assessments`.

## Identified work

- Assessment review resolved the current course/cohort template inside every student/week/assignment cell, including repeating unsuccessful fallback lookups. Forty students over twelve weeks caused 480 template queries.
- The parent assessment page downloaded every subgroup matrix just to discover its period options. This made all subgroup requests compete before the user reached those tables.
- Attendance rebuilt identical scheduled-day ranges for each student and scanned the entire collection of attendance records to find a student's placement. Period reads also fetched records and built weeks beyond their selected range, and performed an obsolete intermediate university read before the period projection read that source again.

## Changes

Assessment templates are resolved once per distinct course/cohort within each request, including null results, using the original fallback rules. Published distribution breaks are loaded with assignments. The group catalog now includes small `clinical_periods` metadata so the period selector needs no detailed matrices. Subgroup details load as their section approaches the viewport, with a 400-pixel preload margin. All sections remain on the page and fetch automatically when reached. The existing query keys, save invalidation, permission checks and sixty-second client freshness rule remain. A compatibility fallback supports older catalog responses without period metadata and browsers without IntersectionObserver.

Attendance uses a request-local schedule lookup keyed by rotation block, site, supervisor, schedule row, projected placement dates and requested date range. Its placement index reuses the same source records without global rescans. A selected period limits intermediate clinical record/QR queries and generated weeks; annual rotations still use their real, break-aware dates. The independent university source is read only by the period projection when its intermediate projection is disabled. Legacy review endpoints retain their complete original date range.

These changes add no shared/server response cache, change no scores/statuses, and write no academic records. A subsequent request observes template changes and rechecks user scope normally. No schema or dependency change is needed.

## Local measurement

An isolated SQLite fixture contains 40 students, 12 weeks, 480 assessment cells and 2,400 clinical attendance records (800 absent, 1,600 present). Endpoints include authentication, scope checks, projection and JSON serialization.

| Read | Before | After |
| --- | --- | --- |
| Assessment subgroup elapsed | 2,240 ms | about 197–237 ms |
| Assessment SQL queries | 541 | 62 |
| Template queries | 480 | 1 |
| Attendance period elapsed | 5,048 ms | about 782–803 ms |
| Attendance SQL queries | 76 | 74 |

These are local diagnostic measurements, not a server latency guarantee. The main attendance gain comes from less repeated CPU work, not a large SQL-count change. Tests assert all expected students/weeks/status counts and a fresh template on the next request, rather than a timing threshold that would vary across machines.

Backend regression coverage includes assessment review scope, period grouping, university/field observations, absence notes/warnings, and multi-site distribution. Frontend tests check immediate period options without hidden subgroup requests. Chrome QA checks Arabic/English at 320, 768 and 1440 pixels, including scrolling to the last subgroup and verifying no duplicate requests.

Deploy the backend and committed production assets using the existing workflow; refresh Laravel caches. No migration is introduced by this performance update.
