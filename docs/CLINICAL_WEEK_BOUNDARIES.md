# Clinical week boundaries

Physical duty uses `ClinicalScheduleDateCalculator::calculateClinicalBlockStartDate`
and `calculateClinicalBlockEndDate`. A period configured on Sunday maps to the
preceding Saturday, ending Friday. Periods already configured on Saturday retain
their dates. Other explicit start weekdays retain their existing boundaries.

For a period configured on 29 November 2026:

| Week | Physical duty envelope | Persisted assessment envelope |
| --- | --- | --- |
| 1 | 28 November–4 December | 29 November–5 December |
| 2 | 5–11 December | 6–12 December |

Availability still determines actual work dates. Thus a Saturday–Wednesday
supervisor changes subgroup on Saturday, a Sunday–Thursday supervisor first sees
the new subgroup on Sunday, and nonconsecutive or multi-hospital work days stay
on their configured days. Break dates are excluded from actual duty. Existing
break-week markers are evaluated before aligning the physical envelope.

The original `calculateBlockStartDate` / `calculateBlockEndDate` methods retain
their academic dates. Assessment identities, period feedback keys, participation
records and saved grades must not be rewritten when changing physical duty.
Supervisor assessment entry can start at the physical week boundary while
persisting the same academic identity.

Published calendars, field-visit group lookup, attendance validation (manual and
QR), attendance review and schedule reports share the physical calculator.
Previously recorded Saturdays remain visible in the original attendance week
as actual history with `scheduled: false` and `outside_current_schedule: true`;
they do not become new planned sessions or get transferred to another subgroup.

Regression coverage: `ClinicalWeekBoundaryTest`, `ClinicalScheduleDateCalculatorTest`,
`PeriodAttendanceRegisterTest`, `Phase5CTest`, `ClinicalStudentFeedbackTest` and
`CourseDistributionWorkflowTest`. This correction requires no migration or
republishing of existing distributions.
