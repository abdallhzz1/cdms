<?php

namespace App\Services\Reports;

use App\Models\AcademicYear;
use App\Models\AttendanceRecord;
use App\Models\ClinicalAssessment;
use App\Models\ClinicalPeriod;
use App\Models\CourseReport;
use App\Models\CourseScheduleRow;
use App\Models\GradeEntry;
use App\Models\Person;
use App\Models\QualityImprovementPlan;
use App\Models\Student;
use App\Models\StudentClinicalAssignment;
use App\Models\StudentGroup;
use App\Models\StudentGroupRoster;
use App\Models\StudentSubgroup;
use App\Services\DepartmentHeadCourseScope;
use App\Services\Distribution\ClinicalScheduleDateCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class ReportCenterService
{
    public function __construct(private ClinicalScheduleDateCalculator $dateCalculator) {}

    public function catalog(): array
    {
        $catalog = [
            ['key' => 'clinical_distribution_matrix', 'category' => 'clinical', 'title' => __('distribution_report.title'), 'description' => 'المشرفون والمواقع والمجموعات موزعة على 12 أسبوعًا كما في شاشة التوزيع السريري.'],
            ['key' => 'student_directory', 'category' => 'academic', 'title' => 'دليل الطلبة الأكاديمي', 'description' => 'قائمة الطلبة حسب السنة والحالة الأكاديمية والمجموعة الرئيسية.'],
            ['key' => 'group_rosters', 'category' => 'clinical', 'title' => 'قوائم مجموعات الطلبة', 'description' => 'كشف الطلبة المسجلين في المجموعات الرئيسية لكل عام وسنة سريرية.'],
            ['key' => 'clinical_schedule', 'category' => 'clinical', 'title' => 'الجدول السريري المنشور', 'description' => 'أماكن دوام الطلبة والمجموعات والمستشفيات والأطباء في الجداول المنشورة.'],
            ['key' => 'clinical_training_sites_sep_nov_2026', 'category' => 'clinical', 'title' => 'إحصائية طلبة التدريب السريري في المراكز التدريبية', 'description' => 'ملخص شهري للأعداد، مع كشف تصدير تفصيلي بأسماء الطلبة وأرقامهم ومراكز تدريبهم حسب الشهر.'],
            ['key' => 'supervisors_hospitals', 'category' => 'clinical', 'title' => 'المستشفيات والمشرفون', 'description' => 'دليل المشرفين السريريين والمستشفيات المرتبطين بها وحالة الحساب.'],
            ['key' => 'grades', 'category' => 'academic', 'title' => 'علامات المساقات السريرية', 'description' => 'العلامة السريرية والأوسكي والامتحان الكتابي وحالة الاعتماد.'],
            ['key' => 'attendance', 'category' => 'clinical', 'title' => 'الحضور والغياب', 'description' => 'سجل حضور الطلبة للجلسات السريرية مع الملاحظات والأعذار.'],
            ['key' => 'clinical_assessments', 'category' => 'clinical', 'title' => 'التقييمات السريرية', 'description' => 'تقييمات الطلبة ودرجاتها والمشرف الذي قام بالتقييم وحالة الاعتماد.'],
            ['key' => 'course_reports', 'category' => 'quality', 'title' => 'متابعة تقارير المساقات', 'description' => 'حالة التقارير السنوية للمساقات: مسودة أو مرسلة أو معتمدة أو معادة.'],
            ['key' => 'quality_plans', 'category' => 'quality', 'title' => 'خطط التحسين والجودة', 'description' => 'متابعة ملاحظات الجودة وإجراءات التحسين والمسؤوليات والمواعيد.'],
            ['key' => 'data_gaps', 'category' => 'monitoring', 'title' => 'نواقص البيانات والتشغيل', 'description' => 'تقرير رقابي يجمع الطلبة دون مجموعات أو توزيع، والمشرفين دون مستشفيات، والتكليفات دون طبيب.'],
        ];

        // College-wide quality plans have no department owner to scope safely.
        return app(DepartmentHeadCourseScope::class)->departmentIds() === null
            ? $catalog : array_values(array_filter($catalog, fn ($report) => $report['key'] !== 'quality_plans'));
    }

    public function hasReport(string $key): bool
    {
        return collect($this->catalog())->contains('key', $key);
    }

    public function definition(string $key): array
    {
        return collect($this->catalog())->firstWhere('key', $key) ?? abort(404);
    }

    public function summary(array $filters): array
    {
        $students = Student::query();
        $this->filterStudents($students, $filters);

        $rosters = StudentGroupRoster::query();
        $this->filterRosters($rosters, $filters);

        $assignments = StudentClinicalAssignment::query()
            ->whereHas('distributionVersion', fn ($query) => $query->where('status', 'published')->where('is_current', true));
        $this->filterAssignments($assignments, $filters);

        $courseReports = CourseReport::query();
        $this->filterCourseReports($courseReports, $filters);

        $vacantRows = CourseScheduleRow::query()
            ->where('row_type', 'vacancy')
            ->whereHas('version', fn ($query) => $query->where('status', 'published')->where('is_current', true));
        app(DepartmentHeadCourseScope::class)->throughRotation($vacantRows, 'version.rotation');
        $vacantRows->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query->whereHas('version.rotation', fn ($rotation) => $rotation->where('academic_year_id', $year)));
        $vacantRows->when($filters['academic_level'] ?? null, fn ($query, $level) => $query->whereHas('version.rotation', fn ($rotation) => $rotation->where('academic_level', $level)));
        $vacantRows->when($filters['clinical_period_id'] ?? null, fn ($query, $period) => $query->whereHas('version.rotation', fn ($rotation) => $rotation->where('clinical_period_id', $period)));

        return [
            'students' => (clone $students)->count(),
            'academically_registered' => (clone $students)->where('academic_registration_status', 'registered')->count(),
            'students_in_groups' => (clone $rosters)->distinct('student_id')->count('student_id'),
            'students_in_published_schedule' => (clone $assignments)->distinct('student_id')->count('student_id'),
            'active_supervisors' => $this->supervisorsQuery()->where('is_active', true)->count(),
            'vacant_schedule_rows' => $vacantRows->count(),
            'course_reports_pending_approval' => (clone $courseReports)->where('status', 'submitted')->count(),
        ];
    }

    public function report(string $key, array $filters): array
    {
        abort_unless($this->hasReport($key), 404);

        $payload = match ($key) {
            'clinical_distribution_matrix' => app(ClinicalDistributionMatrixReport::class)->build($filters),
            'student_directory' => $this->studentDirectory($filters),
            'group_rosters' => $this->groupRosters($filters),
            'clinical_schedule' => $this->clinicalSchedule($filters),
            'clinical_training_sites_sep_nov_2026' => $this->clinicalTrainingSitesSepNov2026($filters),
            'supervisors_hospitals' => $this->supervisorsHospitals($filters),
            'grades' => $this->grades($filters),
            'attendance' => $this->attendance($filters),
            'clinical_assessments' => $this->clinicalAssessments($filters),
            'course_reports' => $this->courseReports($filters),
            'quality_plans' => $this->qualityPlans($filters),
            'data_gaps' => $this->dataGaps($filters),
        };

        $rows = $this->search(collect($payload['rows']), $filters['search'] ?? null);
        if (isset($payload['audit_site_ids'])) {
            $payload['audit_site_ids'] = $rows->keys()
                ->map(fn ($index) => $payload['audit_site_ids'][$index])
                ->values()
                ->all();
        }
        $payload['rows'] = $rows->values()->all();
        $payload['definition'] = $this->definition($key);

        return $payload;
    }

    public function exportReport(string $key, array $filters): array
    {
        if ($key !== 'clinical_training_sites_sep_nov_2026') {
            return $this->report($key, $filters);
        }

        abort_unless($this->hasReport($key), 404);
        $payload = $this->clinicalTrainingSiteStudentsByMonth($filters);
        $payload['rows'] = $this->search(collect($payload['rows']), $filters['search'] ?? null)->values()->all();
        $payload['definition'] = array_merge($this->definition($key), [
            'title' => 'كشف طلبة التدريب السريري في المراكز التدريبية حسب الأشهر',
        ]);

        return $payload;
    }

    public function filterLabel(array $filters): string
    {
        $parts = [];
        if (! empty($filters['academic_year_id'])) {
            $parts[] = 'العام: '.(AcademicYear::find($filters['academic_year_id'])?->code ?? $filters['academic_year_id']);
        }
        if (! empty($filters['academic_level'])) {
            $parts[] = 'السنة: '.$this->level($filters['academic_level']);
        }
        if (! empty($filters['clinical_period_id'])) {
            $period = ClinicalPeriod::find($filters['clinical_period_id']);
            $parts[] = 'الفترة: '.($period?->name_ar ?? $filters['clinical_period_id']);
        }
        if (! empty($filters['student_group_id'])) {
            $parts[] = 'المجموعة الرئيسية: '.(StudentGroup::find($filters['student_group_id'])?->name ?? $filters['student_group_id']);
        }
        if (! empty($filters['student_subgroup_id'])) {
            $parts[] = 'المجموعة الفرعية: '.(StudentSubgroup::find($filters['student_subgroup_id'])?->name ?? $filters['student_subgroup_id']);
        }
        if (! empty($filters['month_from']) && ! empty($filters['month_to'])) {
            $parts[] = 'الأشهر: '.$filters['month_from'].' — '.$filters['month_to'];
        }
        if (! empty($filters['search'])) {
            $parts[] = 'بحث: '.$filters['search'];
        }

        return $parts ? implode(' | ', $parts) : 'جميع البيانات المتاحة';
    }

    private function studentDirectory(array $filters): array
    {
        $query = Student::query()->with(['academicYear', 'groupRegistrationRosters.group']);
        $this->filterStudents($query, $filters);
        $query->when($filters['student_group_id'] ?? null, fn ($students, $groupId) => $students->whereHas('groupRegistrationRosters', fn ($roster) => $roster
            ->where('student_group_id', $groupId)
            ->whereRaw('student_group_rosters.group_registration_cycle_id = (SELECT MAX(latest_roster.group_registration_cycle_id) FROM student_group_rosters AS latest_roster WHERE latest_roster.student_id = student_group_rosters.student_id)')));
        $rows = $query->orderBy('academic_level')->orderBy('full_name_ar')->get()->map(function (Student $student) {
            $roster = $student->groupRegistrationRosters->first();

            return [
                $student->university_number,
                $student->full_name_ar,
                $student->full_name_en,
                $student->academicYear?->code,
                $this->level($student->academic_level),
                $this->academicStatus($student->academic_registration_status),
                $roster?->group?->name,
                $student->gpa,
            ];
        });

        return ['columns' => ['الرقم الجامعي', 'اسم الطالب', 'الاسم بالإنجليزية', 'العام الأكاديمي', 'السنة السريرية', 'الحالة الأكاديمية', 'المجموعة الرئيسية', 'المعدل'], 'rows' => $rows->all()];
    }

    private function groupRosters(array $filters): array
    {
        $query = StudentGroupRoster::query()->with(['cycle.academicYear', 'student.currentGroupAssignments.subgroup', 'group']);
        $this->filterRosters($query, $filters);
        $query->when($filters['student_group_id'] ?? null, fn ($rosters, $groupId) => $rosters->where('student_group_id', $groupId));
        $query->when($filters['student_subgroup_id'] ?? null, fn ($rosters, $subgroupId) => $rosters->whereHas('student.currentGroupAssignments', fn ($assignment) => $assignment
            ->where('student_subgroup_id', $subgroupId)
            ->whereColumn('student_group_assignments.student_group_id', 'student_group_rosters.student_group_id')
            ->whereRaw('student_group_assignments.academic_year_id = (SELECT academic_year_id FROM group_registration_cycles WHERE id = student_group_rosters.group_registration_cycle_id)')));
        $rows = $query->get()->sortBy(fn ($item) => ($item->cycle?->academicYear?->code ?? '').($item->group?->name ?? '').($item->student?->full_name_ar ?? ''))->map(function ($item) {
            $assignment = $item->student?->currentGroupAssignments?->first(fn ($candidate) =>
                (int) $candidate->student_group_id === (int) $item->student_group_id
                && (int) $candidate->academic_year_id === (int) $item->cycle?->academic_year_id);
            return [
            $item->cycle?->academicYear?->code,
            $this->level($item->cycle?->academic_level),
            $item->group?->name,
            $assignment?->subgroup?->name,
            $item->student?->university_number,
            $item->student?->full_name_ar,
            $this->academicStatus($item->student?->academic_registration_status),
            ];
        });

        return ['columns' => ['العام الأكاديمي', 'السنة السريرية', 'المجموعة الرئيسية', 'المجموعة الفرعية', 'الرقم الجامعي', 'اسم الطالب', 'الحالة الأكاديمية'], 'rows' => $rows->values()->all()];
    }

    private function clinicalSchedule(array $filters): array
    {
        $query = StudentClinicalAssignment::query()
            ->whereHas('distributionVersion', fn ($q) => $q->where('status', 'published')->where('is_current', true))
            ->with(['distributionVersion.rotation.academicYear', 'distributionVersion.rotation.course', 'distributionVersion.rotation.clinicalPeriod', 'rotationBlock', 'student', 'studentSubgroup', 'trainingSite', 'supervisor', 'courseScheduleRow.person']);
        $this->filterAssignments($query, $filters);
        $rows = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->expand($query->get())->map(function ($assignment) {
            $rotation = $assignment->distributionVersion?->rotation;
            $doctor = $assignment->supervisor ?? $assignment->courseScheduleRow?->person;

            return [
                $rotation?->academicYear?->code,
                $this->level($rotation?->academic_level),
                $rotation?->clinicalPeriod?->name_ar ?? 'جدول سنوي',
                $rotation?->course?->name_ar ?? $rotation?->name,
                $assignment->rotationBlock?->block_code,
                $assignment->studentSubgroup?->name,
                $assignment->student?->university_number,
                $assignment->student?->full_name_ar,
                $assignment->trainingSite?->name_ar,
                $doctor?->full_name_ar ?? 'شاغر',
            ];
        });

        return ['columns' => ['العام الأكاديمي', 'السنة السريرية', 'الفترة السريرية', 'المساق', 'الأسبوع', 'المجموعة الفرعية', 'الرقم الجامعي', 'اسم الطالب', 'المستشفى', 'الطبيب'], 'rows' => $rows->all()];
    }

    private function supervisorsHospitals(array $filters): array
    {
        $rows = $this->supervisorsQuery()->with(['trainingSites', 'user'])->orderBy('full_name_ar')->get()->map(fn (Person $person) => [
            $person->full_name_ar,
            $person->full_name_en,
            $person->email ?? $person->user?->email,
            $person->specialty,
            $person->trainingSites->pluck('name_ar')->implode('، '),
            $person->is_active ? 'نشط' : 'غير نشط',
            $person->user_id ? 'يوجد حساب' : 'دون حساب',
        ]);

        return ['columns' => ['اسم المشرف', 'الاسم بالإنجليزية', 'البريد الإلكتروني', 'التخصص', 'المستشفيات', 'حالة الملف', 'حالة الحساب'], 'rows' => $rows->all()];
    }

    private function clinicalTrainingSitesSepNov2026(array $filters): array
    {
        $months = $this->reportMonths($filters);
        $sites = [];
        foreach (app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->expand($this->clinicalTrainingSiteAssignments($filters)->get()) as $assignment) {
            $site = $assignment->trainingSite;
            $academicLevel = $assignment->rotationBlock?->rotation?->academic_level;
            $period = $this->assignmentPeriod($assignment);
            if (! $site || ! $assignment->student_id || ! $period) {
                continue;
            }
            [$blockStart, $blockEnd] = $period;

            foreach ($months as $month => $period) {
                [$monthStart, $monthEnd] = $period;
                if ($assignment->placement_dates !== null && ! array_filter($assignment->placement_dates, fn ($date) => $date >= $monthStart->toDateString() && $date <= $monthEnd->toDateString())) continue;
                if ($blockStart->lessThanOrEqualTo($monthEnd) && $blockEnd->greaterThanOrEqualTo($monthStart)) {
                    $sites[$site->id] ??= [
                        'name' => $site->name_ar,
                        'months' => collect(array_keys($months))->mapWithKeys(fn (string $key) => [$key => [
                            'total' => [],
                            'fourth' => [],
                            'fifth' => [],
                            'sixth' => [],
                        ]])->all(),
                    ];
                    $sites[$site->id]['months'][$month]['total'][$assignment->student_id] = true;
                    if (in_array($academicLevel, ['fourth', 'fifth', 'sixth'], true)) {
                        $sites[$site->id]['months'][$month][$academicLevel][$assignment->student_id] = true;
                    }
                }
            }
        }

        $orderedSites = collect($sites)->sortBy('name');
        $rows = $orderedSites->map(function (array $site) use ($months): array {
            $counts = collect(array_keys($months))->flatMap(fn (string $month) => [
                count($site['months'][$month]['total']),
                count($site['months'][$month]['fourth']),
                count($site['months'][$month]['fifth']),
                count($site['months'][$month]['sixth']),
            ])->all();
            $monthlyTotals = collect(array_keys($months))->map(fn (string $month) => count($site['months'][$month]['total']));

            return [$site['name'], ...$counts, $monthlyTotals->sum()];
        })->values()->all();

        $columns = ['اسم المستشفى أو المركز الصحي'];
        $auditColumns = [];
        foreach ($months as $month => $period) {
            foreach ([null => 'الإجمالي', 'fourth' => 'رابعة', 'fifth' => 'خامسة', 'sixth' => 'سادسة'] as $level => $levelLabel) {
                $columns[] = $period['label'].' — '.$levelLabel;
                $auditColumns[] = ['month' => $month, 'academic_level' => $level ?: null];
            }
        }
        $columns[] = 'إجمالي الأشهر';

        return [
            'columns' => $columns,
            'rows' => $rows,
            'audit_site_ids' => $orderedSites->keys()->map(fn ($id) => (int) $id)->values()->all(),
            'audit_columns' => $auditColumns,
        ];
    }

    private function clinicalTrainingSiteStudentsByMonth(array $filters): array
    {
        $months = $this->reportMonths($filters);
        $entries = [];
        $assignments = $this->clinicalTrainingSiteAssignments($filters)
            ->with([
                'student:id,university_number,full_name_ar',
                'studentSubgroup:id,name',
                'rotationBlock.rotation.academicYear:id,code',
                'rotationBlock.rotation.course:id,name_ar',
                'rotationBlock.rotation.clinicalPeriod:id,name_ar',
            ])
            ->get();

        foreach (app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->expand($assignments) as $assignment) {
            $student = $assignment->student;
            $site = $assignment->trainingSite;
            $rotation = $assignment->rotationBlock?->rotation;
            $assignmentPeriod = $this->assignmentPeriod($assignment);
            if (! $student || ! $site || ! $rotation || ! $assignmentPeriod) {
                continue;
            }
            [$trainingStart, $trainingEnd] = $assignmentPeriod;

            foreach ($months as $month => $monthPeriod) {
                [$monthStart, $monthEnd] = $monthPeriod;
                if ($assignment->placement_dates !== null && ! array_filter($assignment->placement_dates, fn ($date) => $date >= $monthStart->toDateString() && $date <= $monthEnd->toDateString())) continue;
                if (! $trainingStart->lessThanOrEqualTo($monthEnd) || ! $trainingEnd->greaterThanOrEqualTo($monthStart)) {
                    continue;
                }

                $key = $month.'|'.$site->id.'|'.$student->id;
                $entries[$key] ??= [
                    'month' => $month,
                    'month_label' => $monthPeriod['label'],
                    'site' => $site->name_ar,
                    'university_number' => $student->university_number,
                    'student_name' => $student->full_name_ar,
                    'academic_levels' => [],
                    'academic_years' => [],
                    'clinical_periods' => [],
                    'courses' => [],
                    'subgroups' => [],
                    'training_starts' => [],
                    'training_ends' => [],
                ];

                $entry = &$entries[$key];
                if ($rotation->academic_level) {
                    $entry['academic_levels'][$rotation->academic_level] = $this->level($rotation->academic_level);
                }
                if ($rotation->academicYear?->code) {
                    $entry['academic_years'][$rotation->academicYear->code] = true;
                }
                if ($rotation->clinicalPeriod?->name_ar) {
                    $entry['clinical_periods'][$rotation->clinicalPeriod->name_ar] = true;
                }
                if ($rotation->course?->name_ar) {
                    $entry['courses'][$rotation->course->name_ar] = true;
                }
                if ($assignment->studentSubgroup?->name) {
                    $entry['subgroups'][$assignment->studentSubgroup->name] = true;
                }
                $entry['training_starts'][] = $trainingStart->format('Y-m-d');
                $entry['training_ends'][] = $trainingEnd->format('Y-m-d');
                unset($entry);
            }
        }

        $rows = collect($entries)
            ->sortBy(fn (array $entry) => $entry['month'].'|'.$entry['site'].'|'.$entry['student_name'].'|'.$entry['university_number'])
            ->map(fn (array $entry) => [
                $entry['month_label'],
                $entry['site'],
                $entry['university_number'],
                $entry['student_name'],
                implode('، ', $entry['academic_levels']),
                implode('، ', array_keys($entry['academic_years'])),
                implode('، ', array_keys($entry['clinical_periods'])),
                implode('، ', array_keys($entry['courses'])),
                implode('، ', array_keys($entry['subgroups'])),
                min($entry['training_starts']),
                max($entry['training_ends']),
            ])
            ->values()
            ->all();

        return [
            'columns' => [
                'الشهر',
                'المستشفى أو المركز الصحي',
                'الرقم الجامعي',
                'اسم الطالب',
                'السنة السريرية',
                'العام الأكاديمي',
                'الفترة السريرية',
                'المساق',
                'المجموعة الفرعية',
                'بداية التدريب',
                'نهاية التدريب',
            ],
            'rows' => $rows,
        ];
    }

    public function clinicalTrainingSiteMonthlyDetails(int $siteId, string $month, array $filters): array
    {
        $filters['month_from'] = $month;
        $filters['month_to'] = $month;
        $period = $this->reportMonths($filters)[$month];
        [$monthStart, $monthEnd] = $period;
        $siteAssignments = $this->clinicalTrainingSiteAssignments($filters)
            ->with([
                'student:id,university_number,full_name_ar',
                'studentSubgroup:id,name',
                'rotationBlock.rotation:id,start_date,course_id,academic_level',
                'rotationBlock.rotation.course:id,name_ar',
            ])
            ->get();

        $siteAssignments = app(\App\Services\Distribution\ClinicalWorkplaceSchedule::class)->expand($siteAssignments)->where('training_site_id', $siteId)->values();

        abort_if($siteAssignments->isEmpty(), 404);

        $assignments = $siteAssignments->filter(function ($assignment) use ($monthStart, $monthEnd): bool {
                if ($assignment->placement_dates !== null && ! array_filter($assignment->placement_dates, fn ($date) => $date >= $monthStart->toDateString() && $date <= $monthEnd->toDateString())) return false;
                $period = $this->assignmentPeriod($assignment);

                return $period
                    && $period[0]->lessThanOrEqualTo($monthEnd)
                    && $period[1]->greaterThanOrEqualTo($monthStart);
            });

        $rows = $assignments->groupBy('student_id')->map(function (Collection $studentAssignments): array {
            $student = $studentAssignments->first()->student;
            $periods = $studentAssignments->map(fn ($assignment) => $this->assignmentPeriod($assignment))->filter();

            return [
                'student_id' => (int) $student->id,
                'university_number' => $student->university_number,
                'student_name' => $student->full_name_ar,
                'courses' => $studentAssignments->pluck('rotationBlock.rotation.course.name_ar')->filter()->unique()->values()->implode('، '),
                'subgroups' => $studentAssignments->pluck('studentSubgroup.name')->filter()->unique()->values()->implode('، '),
                'training_start' => $periods->min(fn (array $period) => $period[0]->format('Y-m-d')),
                'training_end' => $periods->max(fn (array $period) => $period[1]->format('Y-m-d')),
            ];
        })->sortBy('student_name')->values()->all();

        return [
            'site' => $siteAssignments->first()->trainingSite->only(['id', 'name_ar']),
            'month' => $month,
            'month_label' => $period['label'],
            'academic_level' => $filters['academic_level'] ?? null,
            'academic_level_label' => isset($filters['academic_level']) ? $this->level($filters['academic_level']) : 'جميع السنوات',
            'total' => count($rows),
            'students' => $rows,
        ];
    }

    private function clinicalTrainingSiteAssignments(array $filters)
    {
        $months = $this->reportMonths($filters);
        $rangeStart = collect($months)->first()[0]->toDateString();
        $rangeEnd = collect($months)->last()[1]->toDateString();
        $queryEnd = CarbonImmutable::parse($rangeEnd);
        $query = StudentClinicalAssignment::query()
            ->whereHas('distributionVersion', fn ($version) => $version->where('status', 'published')->where('is_current', true))
            ->whereHas('rotationBlock.rotation', fn ($rotation) => $rotation
                ->whereDate('start_date', '<=', $queryEnd->isSaturday() ? $queryEnd->addDay()->toDateString() : $rangeEnd))
            ->with([
                'rotationBlock.rotation:id,start_date,academic_level,academic_year_id,course_id,clinical_period_id',
                'distributionVersion.breaks',
                'trainingSite:id,name_ar',
                'courseScheduleRow',
            ]);
        $this->filterAssignments($query, $filters);

        return $query;
    }

    private function assignmentPeriod($assignment): ?array
    {
        if ($assignment->placement_dates) return [CarbonImmutable::parse(min($assignment->placement_dates))->startOfDay(), CarbonImmutable::parse(max($assignment->placement_dates))->endOfDay()];
        $rotation = $assignment->rotationBlock?->rotation;
        if (! $rotation?->start_date) {
            return null;
        }

        $assignment->loadMissing('distributionVersion.breaks');
        $breaks = $assignment->distributionVersion?->breaks ?? [];

        return [
            CarbonImmutable::parse($this->dateCalculator->calculateClinicalBlockStartDate($rotation->start_date, (int) $assignment->rotationBlock->from_week, $breaks))->startOfDay(),
            CarbonImmutable::parse($this->dateCalculator->calculateClinicalBlockEndDate($rotation->start_date, (int) $assignment->rotationBlock->to_week, $breaks))->endOfDay(),
        ];
    }

    private function reportMonths(array $filters = []): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m-d', ($filters['month_from'] ?? '2026-09') . '-01')->startOfMonth();
        $end = CarbonImmutable::createFromFormat('Y-m-d', ($filters['month_to'] ?? '2026-11') . '-01')->endOfMonth();
        abort_if($start->greaterThan($end), 422, 'شهر النهاية يجب أن يكون بعد شهر البداية.');
        abort_if($start->diffInMonths($end) > 11, 422, 'يمكن عرض 12 شهراً كحد أقصى في التقرير الواحد.');

        $monthNames = [1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل', 5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس', 9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر'];
        $months = [];
        for ($cursor = $start; $cursor->lessThanOrEqualTo($end); $cursor = $cursor->addMonth()) {
            $months[$cursor->format('Y-m')] = [
                $cursor->startOfMonth()->startOfDay(),
                $cursor->endOfMonth()->endOfDay(),
                'label' => $monthNames[$cursor->month] . ' ' . $cursor->year,
            ];
        }

        return $months;
    }

    private function grades(array $filters): array
    {
        $query = GradeEntry::query()->with(['enrollment.student', 'enrollment.course.assessmentComponents', 'enrollment.academicYear']);
        app(DepartmentHeadCourseScope::class)->grades($query);
        $query->when($filters['academic_year_id'] ?? null, fn ($q, $year) => $q->whereHas('enrollment', fn ($e) => $e->where('academic_year_id', $year)));
        $query->when($filters['academic_level'] ?? null, fn ($q, $level) => $q->whereHas('enrollment.student', fn ($s) => $s->where('academic_level', $level)));
        $rows = $query->get()->map(function (GradeEntry $grade) {
            $components = $grade->enrollment?->course?->assessmentComponents?->keyBy('code');

            return [
                $grade->enrollment?->student?->university_number,
                $grade->enrollment?->student?->full_name_ar,
                $grade->enrollment?->course?->name_ar,
                $grade->enrollment?->academicYear?->code,
                $grade->clinical_score,
                $components?->get('clinical')?->max_score,
                $grade->osce_score,
                $components?->get('osce')?->max_score,
                $grade->written_score,
                $components?->get('written')?->max_score,
                $grade->score,
                $grade->max_score,
                $this->workflowStatus($grade->status),
            ];
        });

        return ['columns' => ['الرقم الجامعي', 'اسم الطالب', 'المساق', 'العام الأكاديمي', 'السريري', 'السريري من', 'OSCE', 'OSCE من', 'الكتابي', 'الكتابي من', 'العلامة', 'من', 'الحالة'], 'rows' => $rows->all()];
    }

    private function attendance(array $filters): array
    {
        $query = AttendanceRecord::query()->with(['student', 'session.trainingSite', 'session.rotationBlock.rotation.clinicalPeriod']);
        app(DepartmentHeadCourseScope::class)->throughRotation($query, 'session.rotationBlock.rotation');
        $query->when($filters['academic_year_id'] ?? null, fn ($q, $year) => $q->whereHas('student', fn ($s) => $s->where('academic_year_id', $year)));
        $query->when($filters['academic_level'] ?? null, fn ($q, $level) => $q->whereHas('student', fn ($s) => $s->where('academic_level', $level)));
        $query->when($filters['clinical_period_id'] ?? null, fn ($q, $period) => $q->whereHas('session.rotationBlock.rotation', fn ($r) => $r->where('clinical_period_id', $period)));
        $rows = $query->orderByDesc('id')->get()->map(fn (AttendanceRecord $record) => [
            $record->student?->university_number,
            $record->student?->full_name_ar,
            $record->session?->session_date?->format('Y-m-d'),
            $record->session?->title,
            $record->session?->trainingSite?->name_ar,
            $record->session?->rotationBlock?->rotation?->clinicalPeriod?->name_ar ?? 'جدول سنوي',
            $this->attendanceStatus($record->status),
            $record->excuse_note,
        ]);

        return ['columns' => ['الرقم الجامعي', 'اسم الطالب', 'التاريخ', 'الجلسة', 'المستشفى', 'الفترة السريرية', 'الحالة', 'ملاحظة العذر'], 'rows' => $rows->all()];
    }

    private function clinicalAssessments(array $filters): array
    {
        $query = ClinicalAssessment::query()->with(['student', 'evaluator', 'session.rotationBlock.rotation.clinicalPeriod']);
        app(DepartmentHeadCourseScope::class)->assessments($query);
        $query->when($filters['academic_year_id'] ?? null, fn ($q, $year) => $q->whereHas('student', fn ($s) => $s->where('academic_year_id', $year)));
        $query->when($filters['academic_level'] ?? null, fn ($q, $level) => $q->whereHas('student', fn ($s) => $s->where('academic_level', $level)));
        $query->when($filters['clinical_period_id'] ?? null, fn ($q, $period) => $q->whereHas('session.rotationBlock.rotation', fn ($r) => $r->where('clinical_period_id', $period)));
        $rows = $query->orderByDesc('id')->get()->map(fn (ClinicalAssessment $assessment) => [
            $assessment->student?->university_number,
            $assessment->student?->full_name_ar,
            $assessment->evaluator?->full_name_ar,
            $assessment->session?->session_date?->format('Y-m-d'),
            $assessment->session?->title,
            $assessment->session?->rotationBlock?->rotation?->clinicalPeriod?->name_ar ?? 'جدول سنوي',
            $assessment->score,
            $assessment->max_score,
            $assessment->max_score > 0 ? round(($assessment->score / $assessment->max_score) * 100, 1).'%' : null,
            $this->workflowStatus($assessment->status),
        ]);

        return ['columns' => ['الرقم الجامعي', 'اسم الطالب', 'المقيّم', 'التاريخ', 'الجلسة', 'الفترة السريرية', 'العلامة', 'من', 'النسبة', 'الحالة'], 'rows' => $rows->all()];
    }

    private function courseReports(array $filters): array
    {
        $query = CourseReport::query()->with(['course', 'academicYear', 'preparer', 'approver']);
        $this->filterCourseReports($query, $filters);
        $rows = $query->orderByDesc('academic_year_id')->get()->map(fn (CourseReport $report) => [
            $report->academicYear?->code,
            $report->course?->code,
            $report->course?->name_ar,
            $this->level($report->course?->academic_level),
            $this->workflowStatus($report->status),
            $report->preparer?->name,
            $report->approver?->name,
            $report->submitted_at?->format('Y-m-d H:i'),
            $report->approved_at?->format('Y-m-d H:i'),
        ]);

        return ['columns' => ['العام الأكاديمي', 'رمز المساق', 'اسم المساق', 'السنة السريرية', 'حالة التقرير', 'أعدّه', 'اعتمده', 'تاريخ الإرسال', 'تاريخ الاعتماد'], 'rows' => $rows->all()];
    }

    private function qualityPlans(array $filters): array
    {
        $yearCode = ! empty($filters['academic_year_id']) ? AcademicYear::find($filters['academic_year_id'])?->code : null;
        $query = QualityImprovementPlan::query()->when($yearCode, fn ($q) => $q->where('academic_year', $yearCode));
        $rows = $query->orderByDesc('id')->get()->map(fn (QualityImprovementPlan $plan) => [
            $plan->academic_year,
            $plan->source,
            $plan->observation,
            $plan->improvement_action,
            $plan->responsible,
            $plan->priority,
            $this->workflowStatus($plan->status),
            $plan->due_date?->format('Y-m-d'),
        ]);

        return ['columns' => ['العام الأكاديمي', 'المصدر', 'الملاحظة', 'إجراء التحسين', 'المسؤول', 'الأولوية', 'الحالة', 'موعد الإنجاز'], 'rows' => $rows->all()];
    }

    private function dataGaps(array $filters): array
    {
        $studentQuery = Student::query()->where('academic_registration_status', 'registered');
        $this->filterStudents($studentQuery, $filters);
        $withoutGroups = (clone $studentQuery)->whereDoesntHave('groupRegistrationRosters')->get()->map(fn (Student $student) => [
            'طالب دون مجموعة', $student->university_number, $student->full_name_ar, $this->level($student->academic_level), 'إضافته إلى قائمة دورة تسجيل المجموعات المناسبة',
        ]);

        $scheduledStudents = StudentClinicalAssignment::query()
            ->whereHas('distributionVersion', fn ($q) => $q->where('status', 'published')->where('is_current', true));
        $this->filterAssignments($scheduledStudents, $filters);
        $scheduledStudentIds = $scheduledStudents->distinct()->pluck('student_id');
        $withoutSchedule = (clone $studentQuery)->whereNotIn('id', $scheduledStudentIds)->get()->map(fn (Student $student) => [
            'طالب دون توزيع سريري', $student->university_number, $student->full_name_ar, $this->level($student->academic_level), 'استكمال المجموعة ثم تضمينه في الجدول المنشور',
        ]);

        $supervisors = $this->supervisorsQuery()->with('trainingSites')->get()->filter(fn (Person $person) => $person->trainingSites->isEmpty())->map(fn (Person $person) => [
            'مشرف دون مستشفى', $person->staff_code ?? $person->id, $person->full_name_ar, $person->specialty, 'ربط المشرف بمستشفى من شاشة المستشفيات والمشرفين',
        ]);

        $assignments = StudentClinicalAssignment::query()
            ->whereHas('distributionVersion', fn ($q) => $q->where('status', 'published')->where('is_current', true))
            ->whereNull('supervisor_id')->with(['student', 'trainingSite']);
        $this->filterAssignments($assignments, $filters);
        $unsupervised = $assignments->get()->map(fn ($assignment) => [
            'تكليف دون طبيب', $assignment->id, $assignment->student?->full_name_ar, $assignment->trainingSite?->name_ar, 'تعيين طبيب أو إبقاء الصف موضحاً كشاغر رسمي',
        ]);

        return [
            'columns' => ['نوع النقص', 'الرقم أو المرجع', 'الاسم', 'التفاصيل', 'الإجراء المقترح'],
            'rows' => $withoutGroups->concat($withoutSchedule)->concat($supervisors)->concat($unsupervised)->values()->all(),
        ];
    }

    private function supervisorsQuery()
    {
        $query = Person::query()->whereHas('user.roles', fn ($query) => $query->where('code', 'CLINICAL_SUPERVISOR'));
        $scope = app(DepartmentHeadCourseScope::class);

        return $scope->departmentIds() === null ? $query : $query->whereIn('id', $scope->publishedAssignments()->select('supervisor_id'));
    }

    private function filterStudents($query, array $filters): void
    {
        app(DepartmentHeadCourseScope::class)->students($query);
        $query->when($filters['academic_year_id'] ?? null, fn ($q, $year) => $q->where('academic_year_id', $year));
        $query->when($filters['academic_level'] ?? null, fn ($q, $level) => $q->where('academic_level', $level));
    }

    private function filterRosters($query, array $filters): void
    {
        app(DepartmentHeadCourseScope::class)->rosters($query);
        $query->when($filters['academic_year_id'] ?? null, fn ($q, $year) => $q->whereHas('cycle', fn ($c) => $c->where('academic_year_id', $year)));
        $query->when($filters['academic_level'] ?? null, fn ($q, $level) => $q->whereHas('cycle', fn ($c) => $c->where('academic_level', $level)));
    }

    private function filterAssignments($query, array $filters): void
    {
        app(DepartmentHeadCourseScope::class)->assignments($query);
        $query->when($filters['academic_year_id'] ?? null, fn ($q, $year) => $q->whereHas('distributionVersion.rotation', fn ($r) => $r->where('academic_year_id', $year)));
        $query->when($filters['academic_level'] ?? null, fn ($q, $level) => $q->whereHas('distributionVersion.rotation', fn ($r) => $r->where('academic_level', $level)));
        $query->when($filters['clinical_period_id'] ?? null, fn ($q, $period) => $q->whereHas('distributionVersion.rotation', fn ($r) => $r->where('clinical_period_id', $period)));
    }

    private function filterCourseReports($query, array $filters): void
    {
        app(DepartmentHeadCourseScope::class)->courseRecords($query);
        $query->when($filters['academic_year_id'] ?? null, fn ($q, $year) => $q->where('academic_year_id', $year));
        $query->when($filters['academic_level'] ?? null, fn ($q, $level) => $q->whereHas('course', fn ($c) => $c->where('academic_level', $level)));
    }

    private function search(Collection $rows, ?string $search): Collection
    {
        if (! $search) {
            return $rows;
        }
        $needle = mb_strtolower(trim($search));

        return $rows->filter(fn (array $row) => collect($row)->contains(fn ($value) => str_contains(mb_strtolower((string) $value), $needle)));
    }

    private function level(?string $level): string
    {
        return match ($level) {
            'fourth' => 'السنة الرابعة', 'fifth' => 'السنة الخامسة', 'sixth' => 'السنة السادسة', default => (string) $level
        };
    }

    private function academicStatus(?string $status): string
    {
        return match ($status) {
            'registered' => 'مسجل', 'unregistered' => 'غير مسجل', default => (string) $status
        };
    }

    private function attendanceStatus(?string $status): string
    {
        return match ($status) {
            'present' => 'حاضر', 'absent' => 'غائب', 'late' => 'متأخر', 'excused' => 'غياب بعذر', default => (string) $status
        };
    }

    private function workflowStatus(?string $status): string
    {
        return match ($status) {
            'draft' => 'مسودة', 'submitted' => 'مرسل للاعتماد', 'approved' => 'معتمد', 'returned' => 'معاد للتعديل',
            'open' => 'مفتوح', 'closed' => 'مغلق', 'in_progress' => 'قيد التنفيذ', 'completed' => 'مكتمل',
            default => (string) $status,
        };
    }
}
