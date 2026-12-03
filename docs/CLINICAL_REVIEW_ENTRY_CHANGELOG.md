# Clinical review entry corrections — 2026-12-03

The assessment review permission continues to allow scoped entry for the assigned supervisor. Reviewers may correct only scores they personally entered through that screen; supervisor entries, other reviewers' entries, and marks with unknown provenance remain protected. The same rule now applies to Mini OSCE entry in both course-plan modes.

- Store the actual user and entry source separately from the assigned evaluator. Recover earlier clinical review ownership from submission workflow logs, leaving marks without reliable submission evidence protected. Existing Mini OSCE marks remain protected.
- Correct an existing record in place without changing its evaluator, scale, submission status, or slot. Record the previous and corrected values in the audit log. Reject stale corrections with a server-issued revision token.
- Keep current distribution, cohort, department, assessment dates, course-plan scale and checkpoint restrictions. Block review entry/correction once the student's course grade sheet is submitted or finalized. Serialize writes by version, student and grade sheet.
- Weekly-average Mini OSCE remains one entry at week 12, displayed after the weekly columns as week 13. Direct Mini OSCE remains in the separate Mini OSCE tab with week 6 and week 12 checkpoints. Final OSCE behavior is unchanged.
- Order all review columns across courses by week, with contiguous course header spans; period assessments use their starting week. Preserve responsive pagination and roster visibility.
- Final OSCE review now uses one student-by-course matrix per subgroup. Preserve each course/year pair and its original score scale, distinguish pending marks from unassigned students, retain recorded zero, and show recorder/grade-sheet details in a read-only dialog. Narrow layouts page course columns while keeping one student roster and one photo per student. Finalized grade-sheet status labels are displayed explicitly instead of falling back to Draft.

Deployment requires `php artisan migrate --force`, refreshed Laravel route/config caches, and the committed frontend production assets. No new permission grants are required.
