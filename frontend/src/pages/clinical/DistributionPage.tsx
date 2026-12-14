import { useEffect, useMemo, useState, type FormEvent } from "react";
import { useMutation, useQueries, useQuery, useQueryClient } from "@tanstack/react-query";
import { Link, useSearchParams } from "react-router-dom";
import {
  BookOpen,
  Building2,
  CalendarX2,
  CalendarDays,
  CheckCircle2,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  CircleAlert,
  Copy,
  ExternalLink,
  Grid3X3,
  MoreHorizontal,
  Pencil,
  Plus,
  Send,
  Trash2,
  Undo2,
  UserRound,
  Users,
} from "lucide-react";
import { apiFetch, ApiError } from "@/api/client";
import { approveVersion, publishVersion } from "@/api/distribution";
import { useAuth } from "@/auth/AuthContext";
import { isDepartmentScopedHead } from "@/features/departments/courseOwnership";
import { PageHeader } from "@/components/ui/PageHeader";
import { LoadingState } from "@/components/ui/LoadingState";
import { ErrorState } from "@/components/ui/ErrorState";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useI18n } from "@/i18n/I18nContext";
import "@/features/distribution/distributionWorkspace.css";

type Level = "fourth" | "fifth" | "sixth";
type Year = {
  id: number;
  code: string;
  start_date: string;
  end_date: string;
  is_current: boolean;
};
type ClinicalPeriod = {
  id: number;
  academic_year_id: number;
  code: string;
  name_ar: string;
  name_en?: string | null;
  sequence: number;
  start_date: string;
  end_date: string;
  weeks_count: number;
  status: string;
  level_dates?: Array<{
    academic_level: Level;
    start_date: string;
    end_date: string;
    weeks_count: number;
  }>;
};
type Course = {
  id: number;
  code: string;
  name_ar: string;
  name_en?: string | null;
  academic_level: Level;
  semester?: number;
};
type DoctorWorkSchedule = {
  training_site_id: number;
  training_site?: { id: number; name_ar: string; name_en?: string | null };
  valid_from: string | null;
  valid_until: string | null;
  days: Array<{
    day: string;
    status: "work" | "leave" | "unavailable";
    note?: string | null;
  }>;
};
type Doctor = {
  id: number | null;
  user_id: number;
  full_name_ar: string;
  full_name_en?: string | null;
  email?: string;
  specialty?: string;
  primary_site_id?: number | null;
  training_site_ids?: number[];
  work_schedules?: DoctorWorkSchedule[];
};
type Hospital = {
  id: number;
  site_code: string;
  name_ar: string;
  name_en?: string | null;
  site_type?: string;
  city?: string | null;
  supervisors: Doctor[];
};
type ActivityType = "clinical" | "lectures" | "break" | "exam";
type Block = {
  id: number;
  block_code: string;
  from_week: number;
  to_week: number;
  activity_type?: ActivityType;
  activity_label?: string | null;
  activity_scope?: "all" | "main_groups";
  main_group_codes?: string[] | null;
  start_date?: string | null;
  end_date?: string | null;
};
type ScheduleBreak = {
  id: number;
  label: string;
  start_date: string;
  end_date: string;
};
type Subgroup = {
  id: number;
  name: string;
  capacity: number;
  students_count: number;
  group?: { id: number; name: string };
};
type Cell = {
  course_schedule_row_id: number;
  rotation_block_id: number;
  supervisor_id?: number | null;
  training_site_id: number;
  training_site?: {
    id: number;
    name_ar: string;
    name_en?: string | null;
  } | null;
  subgroup_id: number;
  subgroup_name: string;
  main_group_name?: string;
};
type RowSupervisor = {
  person_id: number;
  weekdays: string[];
  person: NonNullable<ScheduleRow["person"]>;
};
type ScheduleRow = {
  id: number;
  row_type: "doctor" | "vacancy";
  person_id?: number | null;
  training_site_id: number;
  label?: string | null;
  workplace_schedule?: {site_ids:number[];locations:Array<{training_site_id:number;training_site:{id:number;name_ar:string;name_en?:string|null};days:string[];valid_from:string;valid_until:string}>}|null;
  person?: {
    id: number;
    full_name_ar: string;
    full_name_en?: string | null;
    specialty?: string | null;
    work_schedules?: DoctorWorkSchedule[];
  };
  training_site?: { id: number; name_ar: string; name_en?: string | null };
  supervisors?: RowSupervisor[];
};
type Version = { id: number; status: string; updated_at: string };
type ApprovalState = {
  status: "required" | "pending" | "approved" | "revoked";
  approved_at?: string | null;
  approved_by?: number | null;
  can_current_user_approve?: boolean;
  current_step_name_ar?: string | null;
  current_step_name_en?: string | null;
};
type Rotation = {
  id: number;
  name: string;
  start_date?: string | null;
  duration_weeks: number;
  schedule_scope?: "period" | "annual";
  clinical_period?: ClinicalPeriod | null;
  effective_end_date?: string | null;
};
type Options = {
  academic_years: Year[];
  clinical_periods: ClinicalPeriod[];
  courses: Course[];
  hospitals: Hospital[];
  unassigned_doctors: Doctor[];
};
type Schedule = {
  rotation: Rotation | null;
  version: Version | null;
  current_published_version?: Version | null;
  approval_state?: ApprovalState | null;
  blocks: Block[];
  breaks: ScheduleBreak[];
  subgroups: Subgroup[];
  hospitals: Hospital[];
  unassigned_doctors: Doctor[];
  rows: ScheduleRow[];
  cells: Cell[];
};
type OverridePayload = { force?: boolean; override_reason?: string };
type UnassignedStudent = {
  id: number;
  university_number: string;
  full_name_ar: string;
};

const levelCodes: Level[] = ["fourth", "fifth", "sixth"];
const weekdayCodes = ["saturday", "sunday", "monday", "tuesday", "wednesday", "thursday", "friday"] as const;
const inputClass =
  "w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-bold text-slate-800 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100";

function normalizeAssignedLevel(value: string): Level | null {
  const level = String(value).trim().toLowerCase();
  if (["fourth", "الرابعة", "4", "year4"].includes(level)) return "fourth";
  if (["fifth", "الخامسة", "5", "year5"].includes(level)) return "fifth";
  if (["sixth", "السادسة", "6", "year6"].includes(level)) return "sixth";
  return null;
}

function message(
  error: unknown,
  fallback: { ar: string; en: string },
  locale: "ar" | "en",
): string {
  const localizedFallback = fallback[locale];
  if (!(error instanceof ApiError)) return localizedFallback;
  const validation = Object.values(error.errors)
    .flat(Infinity)
    .map((item: any) => (typeof item === "string" ? item : item?.message))
    .find((item) => typeof item === "string");
  if (typeof validation === "string") return validation;
  if (error.status === 0)
    return locale === "ar"
      ? "تعذر الاتصال بالخادم. تحقق من اتصال الإنترنت ثم حاول مجدداً."
      : "Unable to reach the server. Check your connection and try again.";
  return error.message || localizedFallback;
}

function hasValidationError(error: unknown, key: string): boolean {
  return (
    error instanceof ApiError &&
    Object.prototype.hasOwnProperty.call(error.errors, key)
  );
}

function weekDate(
  startDate: string | null | undefined,
  week: number,
  locale: "ar" | "en",
): string {
  if (!startDate) return "";
  const date = new Date(`${startDate.slice(0, 10)}T12:00:00`);
  date.setDate(date.getDate() + (week - 1) * 7);
  return new Intl.DateTimeFormat(locale === "ar" ? "ar-PS" : "en-GB", {
    day: "2-digit",
    month: "2-digit",
  }).format(date);
}

export function DistributionPage() {
  const { can, user } = useAuth();
  const { locale } = useI18n();
  const [searchParams] = useSearchParams();
  const ar = locale === "ar";
  const tr = (arabic: string, english: string) => (ar ? arabic : english);
  const levelText: Record<Level, string> = {
    fourth: tr("السنة الرابعة", "Fourth year"),
    fifth: tr("السنة الخامسة", "Fifth year"),
    sixth: tr("السنة السادسة", "Sixth year"),
  };
  const weekdayText: Record<string, string> = {
    saturday: tr("السبت", "Saturday"), sunday: tr("الأحد", "Sunday"), monday: tr("الاثنين", "Monday"),
    tuesday: tr("الثلاثاء", "Tuesday"), wednesday: tr("الأربعاء", "Wednesday"), thursday: tr("الخميس", "Thursday"), friday: tr("الجمعة", "Friday"),
  };
  const statusLabels: Record<string, string> = {
    draft: tr("مسودة", "Draft"),
    suggested: tr("مقترح", "Suggested"),
    manual: tr("قيد الإعداد", "In preparation"),
    published: tr("منشور", "Published"),
    withdrawn: tr("ملغى النشر", "Unpublished"),
  };
  const userRoles = (user?.roles ?? []).map((role) => role.toUpperCase());
  const hasGlobalCohortRole = userRoles.some((role) =>
    ["SYS_ADMIN", "DEAN", "VICE_DEAN", "CLINICAL_DIRECTOR"].includes(role),
  );
  const departmentScoped = isDepartmentScopedHead(userRoles);
  const isCohortScopedRta = userRoles.includes("RTA") && !hasGlobalCohortRole && !departmentScoped;
  const assignedRtaLevels = Array.from(
    new Set(
      (user?.assigned_levels ?? [])
        .map(normalizeAssignedLevel)
        .filter((item): item is Level => item !== null),
    ),
  );
  const cohortLevels = levelCodes.filter(
    (item) => !isCohortScopedRta || assignedRtaLevels.includes(item),
  );
  const queryClient = useQueryClient();
  const requestedLevel = normalizeAssignedLevel(searchParams.get("academic_level") ?? "");
  const [yearId, setYearId] = useState(searchParams.get("academic_year_id") ?? "");
  const [level, setLevel] = useState<Level>(
    isCohortScopedRta ? (assignedRtaLevels[0] ?? "fourth") : (requestedLevel ?? "fourth"),
  );
  const [courseId, setCourseId] = useState(searchParams.get("course_id") ?? "");
  const [periodId, setPeriodId] = useState(searchParams.get("period_id") ?? "");
  const [startDate, setStartDate] = useState("");
  const [weeksCount, setWeeksCount] = useState(12);
  const [breakModal, setBreakModal] = useState(false);
  const [editingBreak, setEditingBreak] = useState<ScheduleBreak | null>(null);
  const [breakForm, setBreakForm] = useState({ label: tr("عطلة", "Break"), start_date: "", end_date: "" });
  const [showMobileContext, setShowMobileContext] = useState(false);
  const [showScheduleTools, setShowScheduleTools] = useState(false);
  const [mobileBlockId, setMobileBlockId] = useState<number | null>(null);
  const [notice, setNotice] = useState<{
    type: "success" | "error";
    text: string;
  } | null>(null);
  const [approvalOverrideReason, setApprovalOverrideReason] = useState<
    string | null
  >(null);
  const [editingCell, setEditingCell] = useState<{
    row: ScheduleRow;
    block: Block;
    subgroupIds: number[];
    siteId: string;
  } | null>(null);
  const [editingBlock, setEditingBlock] = useState<Block | null>(null);
  const [blockForm, setBlockForm] = useState<{
    activity_type: ActivityType;
    activity_label: string;
    activity_scope: "all" | "main_groups";
    main_group_codes: string[];
  }>({
    activity_type: "clinical",
    activity_label: "",
    activity_scope: "all",
    main_group_codes: [],
  });
  const [rowModal, setRowModal] = useState(false);
  const [copyModalOpen, setCopyModalOpen] = useState(false);
  const [sourcePeriodId, setSourcePeriodId] = useState("");
  const [copyGroupDistribution, setCopyGroupDistribution] = useState(false);
  const [copySourceGroupId, setCopySourceGroupId] = useState("");
  const [copyTargetGroupId, setCopyTargetGroupId] = useState("");
  const [workDetailsRow, setWorkDetailsRow] = useState<ScheduleRow | null>(null);
  const [editingRowId, setEditingRowId] = useState<number | null>(null);
  const [rowForm, setRowForm] = useState({
    row_type: "doctor" as "doctor" | "vacancy",
    hospitalId: "",
    supervisors: [] as Array<{ personId: string; weekdays: string[] }>,
    label: tr("شاغر", "Vacancy"),
    search: "",
    followWorkplaces: false,
  });

  const optionsQuery = useQuery({
    queryKey: ["course-distribution-options"],
    queryFn: () => apiFetch<Options>("/course-distribution/options"),
    enabled: can("distribution.view"),
  });
  const years = optionsQuery.data?.academic_years ?? [];
  const courses = optionsQuery.data?.courses ?? [];
  const visibleLevels = departmentScoped ? levelCodes.filter(item=>courses.some(course=>course.academic_level===item)) : cohortLevels;
  useEffect(()=>{if(departmentScoped&&visibleLevels.length&&!visibleLevels.includes(level)){setLevel(visibleLevels[0]);setCourseId('');}},[departmentScoped,visibleLevels.join('|'),level]);
  const periods = useMemo(
    () =>
      (optionsQuery.data?.clinical_periods ?? []).filter(
        (period) => String(period.academic_year_id) === yearId,
      ),
    [optionsQuery.data?.clinical_periods, yearId],
  );
  const selectedPeriod = periods.find(
    (period) => String(period.id) === periodId,
  );
  const selectedPeriodDates = selectedPeriod?.level_dates?.find(
    (dates) => dates.academic_level === level,
  ) ?? (selectedPeriod ? {
    academic_level: level,
    start_date: selectedPeriod.start_date,
    end_date: selectedPeriod.end_date,
    weeks_count: selectedPeriod.weeks_count,
  } : null);
  const availableCourses = useMemo(
    () => courses.filter((course) => course.academic_level === level),
    [courses, level],
  );

  useEffect(() => {
    if (
      isCohortScopedRta &&
      assignedRtaLevels.length &&
      !assignedRtaLevels.includes(level)
    ) {
      setLevel(assignedRtaLevels[0]);
    }
  }, [assignedRtaLevels.join("|"), isCohortScopedRta, level]);
  useEffect(() => {
    if (!yearId && years.length)
      setYearId(
        String(years.find((year) => year.is_current)?.id ?? years[0].id),
      );
  }, [yearId, years]);
  useEffect(() => {
    if (!yearId || !optionsQuery.data || periods.some((period) => String(period.id) === periodId)) return;
    const dateParts = new Intl.DateTimeFormat("en-US", {
      timeZone: "Asia/Hebron", year: "numeric", month: "2-digit", day: "2-digit",
    }).formatToParts(new Date());
    const datePart = (type: string) => dateParts.find((part) => part.type === type)?.value ?? "";
    const today = `${datePart("year")}-${datePart("month")}-${datePart("day")}`;
    const datedPeriods = periods.map((period) => {
      const dates = period.level_dates?.find((item) => item.academic_level === level) ?? period;
      return { period, start: dates.start_date, end: dates.end_date };
    });
    const current = datedPeriods.find(({ start, end }) => start <= today && today <= end);
    const nearestStarted = datedPeriods.filter(({ start }) => start <= today).sort((a, b) => b.start.localeCompare(a.start))[0];
    const next = datedPeriods.filter(({ start }) => start > today).sort((a, b) => a.start.localeCompare(b.start))[0];
    setPeriodId(String((current ?? nearestStarted ?? next)?.period.id ?? ""));
  }, [yearId, periodId, periods, level, optionsQuery.data]);
  useEffect(() => {
    if (selectedPeriodDates) {
      setStartDate(selectedPeriodDates.start_date);
      setWeeksCount(selectedPeriodDates.weeks_count);
    }
  }, [selectedPeriodDates?.start_date, selectedPeriodDates?.weeks_count]);
  useEffect(() => {
    if (!availableCourses.some((course) => String(course.id) === courseId))
      setCourseId(availableCourses[0] ? String(availableCourses[0].id) : "");
  }, [availableCourses, courseId]);
  const scheduleQuery = useQuery({
    queryKey: [
      "course-distribution-schedule",
      yearId,
      level,
      courseId,
      periodId,
    ],
    queryFn: () =>
      apiFetch<Schedule>(
        `/course-distribution/schedule?academic_year_id=${yearId}&academic_level=${level}&course_id=${courseId}&schedule_scope=period&clinical_period_id=${periodId}`,
      ),
    enabled: Boolean(yearId && courseId && selectedPeriod),
  });
  const schedule = scheduleQuery.data;
  const scheduleBreaks = schedule?.breaks ?? [];
  const isEditable = ["draft", "suggested", "manual"].includes(
    schedule?.version?.status ?? "",
  );
  const sourcePeriods = periods.filter((period) => String(period.id) !== periodId);
  const sourceScheduleQueries = useQueries({ queries: copyModalOpen ? sourcePeriods.map((period) => ({
    queryKey: ["course-distribution-schedule", yearId, level, courseId, String(period.id)],
    queryFn: () => apiFetch<Schedule>(`/course-distribution/schedule?academic_year_id=${yearId}&academic_level=${level}&course_id=${courseId}&schedule_scope=period&clinical_period_id=${period.id}`),
    enabled: Boolean(yearId && level && courseId && schedule?.version),
    staleTime: 30_000,
  })) : [] });
  const copySourceChoices = sourcePeriods.map((period, index) => ({ period, query: sourceScheduleQueries[index] }))
    .filter((item) => item.query?.data?.version && (item.query.data.rows?.length ?? 0) > 0);
  const selectedCopySource = copySourceChoices.find((item) => String(item.period.id) === sourcePeriodId);
  const copySourceGroups = useMemo(() => {
    const data = selectedCopySource?.query?.data;
    if (!data) return [];
    const assignedGroupNames = new Set(data.cells.map((cell) => cell.main_group_name).filter(Boolean));
    return [...new Map(data.subgroups
      .filter((subgroup) => subgroup.group && assignedGroupNames.has(subgroup.group.name))
      .map((subgroup) => [subgroup.group!.id, subgroup.group!])).values()];
  }, [selectedCopySource?.query?.data]);
  const copyTargetGroups = useMemo(() => [...new Map((schedule?.subgroups ?? [])
    .filter((subgroup) => subgroup.group)
    .map((subgroup) => [subgroup.group!.id, subgroup.group!])).values()], [schedule?.subgroups]);
  const selectedCopySourceGroup = copySourceGroups.find((group) => String(group.id) === copySourceGroupId);
  const copySubgroupSuffixes = useMemo(() => {
    const data = selectedCopySource?.query?.data;
    if (!data || !selectedCopySourceGroup) return [];
    const assignedIds = new Set(data.cells.filter((cell) => cell.main_group_name === selectedCopySourceGroup.name).map((cell) => cell.subgroup_id));
    return [...new Set(data.subgroups.filter((subgroup) => assignedIds.has(subgroup.id) && subgroup.name.startsWith(selectedCopySourceGroup.name))
      .map((subgroup) => subgroup.name.slice(selectedCopySourceGroup.name.length)))];
  }, [selectedCopySource?.query?.data, selectedCopySourceGroup]);
  const availableCopyTargetGroups = useMemo(() => copyTargetGroups.filter((group) =>
    String(group.id) !== copySourceGroupId && copySubgroupSuffixes.length > 0 && copySubgroupSuffixes.every((suffix) =>
      schedule?.subgroups.some((subgroup) => subgroup.group?.id === group.id && subgroup.name === `${group.name}${suffix}`))),
  [copyTargetGroups, copySourceGroupId, copySubgroupSuffixes, schedule?.subgroups]);
  useEffect(() => {
    if (!copySourceGroups.some((group) => String(group.id) === copySourceGroupId)) {
      setCopySourceGroupId(copySourceGroups[0] ? String(copySourceGroups[0].id) : "");
    }
    if (!availableCopyTargetGroups.some((group) => String(group.id) === copyTargetGroupId)) {
      setCopyTargetGroupId(availableCopyTargetGroups[0] ? String(availableCopyTargetGroups[0].id) : "");
    }
  }, [copySourceGroups, availableCopyTargetGroups, copySourceGroupId, copyTargetGroupId]);
  const publishedVersion =
    schedule?.version?.status === "published"
      ? schedule.version
      : schedule?.current_published_version;
  const approvalState = schedule?.approval_state?.status ?? "required";
  const hasScheduleTools = can("distribution.update")
    || (isEditable && (can("distribution.schedule_rows.manage") || can("distribution.publish")
      || (approvalState !== "approved" && (can("distribution.approve") || can("approvals.decide")))))
    || (can("distribution.revise") && ["published", "withdrawn"].includes(schedule?.version?.status ?? ""))
    || (can("distribution.unpublish") && Boolean(publishedVersion))
    || (can("distribution.delete") && !publishedVersion);
  const hospitals = schedule?.hospitals ?? optionsQuery.data?.hospitals ?? [];
  const selectedRowHospital = hospitals.find(
    (hospital) => String(hospital.id) === rowForm.hospitalId,
  );
  const rowDoctors = (selectedRowHospital?.supervisors ?? []).filter((doctor) => {
      const query = rowForm.search.trim().toLowerCase();
      return (
        !query ||
        doctor.full_name_ar.toLowerCase().includes(query) ||
        doctor.full_name_en?.toLowerCase().includes(query) ||
        doctor.email?.toLowerCase().includes(query)
      );
    });
  const doctorAvailableDays = (doctor: Doctor): string[] => {
    if (!doctor.work_schedules?.length) return [...weekdayCodes];
    const rotationStart =
      schedule?.rotation?.start_date?.slice(0, 10) ?? startDate;
    const rotationEnd = new Date(`${rotationStart}T12:00:00`);
    const end = schedule?.rotation?.effective_end_date?.slice(0, 10) ?? (() => {
      rotationEnd.setDate(rotationEnd.getDate() + Math.max(1, schedule?.rotation?.duration_weeks ?? weeksCount) * 7 - 1);
      return rotationEnd.toISOString().slice(0, 10);
    })();
    return Array.from(new Set(doctor.work_schedules.flatMap((item) =>
      String(item.training_site_id) === rowForm.hospitalId &&
      (!item.valid_from || item.valid_from <= end) &&
      (!item.valid_until || item.valid_until >= rotationStart)
        ? item.days.filter((day) => day.status === "work").map((day) => day.day)
        : [],
    )));
  };
  const doctorIsAvailable = (doctor: Doctor) => doctorAvailableDays(doctor).length > 0;
  const doctorHasMultipleWorkplaces = (doctor: Doctor) => {
    const rotationStart = schedule?.rotation?.start_date?.slice(0, 10) ?? startDate;
    const rotationEnd = schedule?.rotation?.effective_end_date?.slice(0, 10) ?? rotationStart;
    const siteIds = new Set((doctor.work_schedules ?? [])
      .filter((item) => item.days.some((day) => day.status === "work")
        && (!item.valid_from || item.valid_from <= rotationEnd)
        && (!item.valid_until || item.valid_until >= rotationStart))
      .map((item) => Number(item.training_site_id)));
    return siteIds.size > 1;
  };
  const selectedFollowDoctor = rowForm.supervisors.length === 1 ? rowDoctors.find(doctor=>String(doctor.id)===rowForm.supervisors[0].personId) : undefined;
  const followLocations = selectedFollowDoctor?.work_schedules?.filter(item=>item.days.some(day=>day.status==='work')
    && (!item.valid_until||!schedule?.rotation?.start_date||item.valid_until>=schedule.rotation.start_date.slice(0,10))
    && (!item.valid_from||!schedule?.rotation?.effective_end_date||item.valid_from<=schedule.rotation.effective_end_date.slice(0,10)))??[];
  const rowLocationSummary = (row:ScheduleRow) => row.workplace_schedule?.locations.map(location=><div key={`${location.training_site_id}-${location.valid_from}`} className="text-[10px] font-bold text-teal-700">{ar?location.training_site.name_ar:location.training_site.name_en||location.training_site.name_ar}: {location.days.map(dayLabel).join('، ')}</div>);
  const doctorsCount = (schedule?.rows ?? []).filter(
    (row) => row.row_type === "doctor",
  ).length;
  const cellMap = useMemo(() => {
    const grouped = new Map<string, Cell[]>();
    for (const cell of schedule?.cells ?? []) {
      const key = `${cell.course_schedule_row_id}|${cell.rotation_block_id}`;
      grouped.set(key, [...(grouped.get(key) ?? []), cell]);
    }
    return grouped;
  }, [schedule?.cells]);
  const selectedMobileBlock = schedule?.blocks.find((block) => block.id === mobileBlockId) ?? schedule?.blocks[0];
  const selectedMobileBlockIndex = selectedMobileBlock
    ? (schedule?.blocks.findIndex((block) => block.id === selectedMobileBlock.id) ?? 0)
    : -1;
  const selectedMobileAssignedRows = selectedMobileBlock
    ? (schedule?.rows.filter((row) => (cellMap.get(`${row.id}|${selectedMobileBlock.id}`) ?? []).length > 0).length ?? 0)
    : 0;
  const rowWorkLocations = (row: ScheduleRow, block: Block) => {
    const from = block.start_date?.slice(0, 10);
    const until = block.end_date?.slice(0, 10);
    if (!from || !until) return row.person?.work_schedules ?? [];
    return (row.person?.work_schedules ?? []).filter(
      (item) =>
        (!item.valid_from || item.valid_from <= until) &&
        (!item.valid_until || item.valid_until >= from) &&
        item.days.some((day) => day.status === "work"),
    );
  };
  const dayLabel = (day: string) =>
    ({
      saturday: tr("السبت", "Sat"),
      sunday: tr("الأحد", "Sun"),
      monday: tr("الاثنين", "Mon"),
      tuesday: tr("الثلاثاء", "Tue"),
      wednesday: tr("الأربعاء", "Wed"),
      thursday: tr("الخميس", "Thu"),
      friday: tr("الجمعة", "Fri"),
    })[day] ?? day;
  const rowSupervisors = (row: ScheduleRow): RowSupervisor[] => {
    if (row.supervisors?.length) return row.supervisors;
    if (!row.person) return [];
    const weekdays = row.person.work_schedules?.length
      ? Array.from(new Set(row.person.work_schedules.filter((item) => Number(item.training_site_id) === Number(row.training_site_id)
        && (!item.valid_until || !schedule?.rotation?.start_date || item.valid_until >= schedule.rotation.start_date.slice(0,10))
        && (!item.valid_from || !schedule?.rotation?.effective_end_date || item.valid_from <= schedule.rotation.effective_end_date.slice(0,10)))
        .flatMap((item) => item.days.filter((day) => day.status === "work").map((day) => day.day))))
      : [...weekdayCodes];
    return [{ person_id: row.person.id, weekdays, person: row.person }];
  };
  const rowSupervisorName = (row: ScheduleRow) => rowSupervisors(row)
    .map((item) => ar ? item.person.full_name_ar : item.person.full_name_en || item.person.full_name_ar)
    .join("، ");
  const rowDisplayedWorkLocations = (row: ScheduleRow) =>
    schedule?.blocks
      .flatMap((block) => rowWorkLocations(row, block))
      .filter(
        (item, index, list) =>
          list.findIndex(
            (other) =>
              other.training_site_id === item.training_site_id &&
              other.valid_from === item.valid_from &&
              other.valid_until === item.valid_until,
          ) === index,
      ) ?? [];
  const workLocationInfoButton = (row: ScheduleRow) => {
    const locations = rowDisplayedWorkLocations(row);
    const hasFallback = Boolean(row.training_site);
    if (!locations.length && !hasFallback) return null;
    return (
      <button
        type="button"
        onClick={() => setWorkDetailsRow(row)}
        className="inline-flex shrink-0 items-center justify-center rounded-full text-amber-500 transition hover:bg-amber-50 hover:text-amber-600 focus:outline-none focus:ring-2 focus:ring-amber-200"
        title={tr("عرض أماكن وأيام الدوام", "View workplaces and working days")}
        aria-label={tr("عرض أماكن وأيام دوام المشرف", "View supervisor work details")}
      >
        <CircleAlert className="h-4 w-4" />
      </button>
    );
  };
  const mainGroupCodes = useMemo(
    () =>
      Array.from(
        new Set(
          (schedule?.subgroups ?? [])
            .map((subgroup) => subgroup.group?.name)
            .filter((name): name is string => Boolean(name)),
        ),
      ).sort(),
    [schedule?.subgroups],
  );
  const blockExcludesGroup = (block: Block, groupName?: string) =>
    (block.activity_type ?? "clinical") !== "clinical" &&
    ((block.activity_scope ?? "all") === "all" ||
      Boolean(groupName && block.main_group_codes?.includes(groupName)));
  const refresh = async () => {
    await Promise.all([
      queryClient.invalidateQueries({
        queryKey: ["course-distribution-schedule"],
      }),
      queryClient.invalidateQueries({
        queryKey: ["course-distribution-options"],
      }),
    ]);
  };
  const showUnassignedStudents = async (action: "approve" | "publish") => {
    try {
      const students = await apiFetch<UnassignedStudent[]>(
        `/distribution-versions/${schedule!.version!.id}/unassigned`,
      );
      const sample = students
        .slice(0, 4)
        .map(
          (student) => `${student.full_name_ar} (${student.university_number})`,
        )
        .join("، ");
      const actionText = action === "approve" ? "اعتماد" : "نشر";
      const actionTextEn = action === "approve" ? "approved" : "published";
      setNotice({
        type: "error",
        text: tr(
          `لا يمكن ${actionText} الجدول: يوجد ${students.length} طالب غير موزع${sample ? `، منهم: ${sample}` : ""}. وزّعهم أولاً أو اطلب من مدير النظام منح صلاحية «تجاوز قيود التوزيع».`,
          `The schedule cannot be ${actionTextEn}: ${students.length} students are unassigned${sample ? `, including: ${sample}` : ""}. Assign them first or ask the system administrator for “Override distribution constraints”.`,
        ),
      });
    } catch {
      setNotice({
        type: "error",
        text: tr(
          "لا يمكن إكمال العملية لوجود طلبة غير موزعين، وحسابك لا يملك صلاحية التجاوز الاستثنائي.",
          "The action cannot continue because students are unassigned and your account cannot override this constraint.",
        ),
      });
    }
  };

  const createSchedule = useMutation({
    mutationFn: () =>
      apiFetch("/course-distribution/schedules", {
        method: "POST",
        body: {
          academic_year_id: Number(yearId),
          academic_level: level,
          course_id: Number(courseId),
          clinical_period_id: Number(periodId),
          schedule_scope: "period",
          start_date: startDate,
          weeks_count: weeksCount,
        },
      }),
    onSuccess: async () => {
      await refresh();
      setNotice({
        type: "success",
        text: tr(
          "تم إنشاء شبكة أسابيع المساق. ابدأ بتوزيع المجموعات على الأطباء.",
          "The course week grid was created. You can now assign groups to physicians.",
        ),
      });
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          {
            ar: "تعذر إنشاء جدول المساق.",
            en: "Could not create the course schedule.",
          },
          locale,
        ),
      }),
  });
  const saveBreak = useMutation({
    mutationFn: () => apiFetch(
      `/course-distribution/versions/${schedule!.version!.id}/breaks${editingBreak ? `/${editingBreak.id}` : ""}`,
      { method: editingBreak ? "PUT" : "POST", body: breakForm },
    ),
    onSuccess: async () => {
      setEditingBreak(null);
      setBreakForm({ label: tr("عطلة", "Break"), start_date: "", end_date: "" });
      await refresh();
      setNotice({ type: "success", text: tr("تم حفظ العطلة وإعادة احتساب تواريخ الأسابيع.", "The break was saved and week dates were recalculated.") });
    },
    onError: (error) => setNotice({ type: "error", text: message(error, { ar: "تعذر حفظ العطلة.", en: "Could not save the break." }, locale) }),
  });
  const deleteBreak = useMutation({
    mutationFn: (id: number) => apiFetch(`/course-distribution/versions/${schedule!.version!.id}/breaks/${id}`, { method: "DELETE" }),
    onSuccess: async () => {
      setEditingBreak(null);
      await refresh();
      setNotice({ type: "success", text: tr("تم حذف العطلة وإعادة احتساب التواريخ.", "The break was removed and dates were recalculated.") });
    },
    onError: (error) => setNotice({ type: "error", text: message(error, { ar: "تعذر حذف العطلة.", en: "Could not remove the break." }, locale) }),
  });
  const saveCell = useMutation({
    mutationFn: () =>
      apiFetch(`/course-distribution/versions/${schedule!.version!.id}/cell`, {
        method: "PUT",
        body: {
          rotation_block_id: editingCell!.block.id,
          course_schedule_row_id: editingCell!.row.id,
          subgroup_ids: editingCell!.subgroupIds,
          training_site_id: Number(editingCell!.siteId),
        },
      }),
    onSuccess: async () => {
      setEditingCell(null);
      await refresh();
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          { ar: "تعذر حفظ الخلية.", en: "Could not save the schedule cell." },
          locale,
        ),
      }),
  });
  const clearCell = useMutation({
    mutationFn: () =>
      apiFetch(`/course-distribution/versions/${schedule!.version!.id}/cell`, {
        method: "DELETE",
        body: {
          rotation_block_id: editingCell!.block.id,
          course_schedule_row_id: editingCell!.row.id,
        },
      }),
    onSuccess: async () => {
      setEditingCell(null);
      await refresh();
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          {
            ar: "تعذر تفريغ الخلية.",
            en: "Could not clear the schedule cell.",
          },
          locale,
        ),
      }),
  });
  const copyPeriod = useMutation({
    mutationFn: () => apiFetch<{ created_rows: number; skipped_existing_rows: number; copied_cells: number; skipped_existing_cells: number }>(
      `/course-distribution/versions/${schedule!.version!.id}/copy-period`,
      { method: "POST", body: {
        source_version_id: Number(selectedCopySource?.query?.data?.version?.id),
        copy_group_distribution: copyGroupDistribution,
        ...(copyGroupDistribution ? {
          source_student_group_id: Number(copySourceGroupId),
          target_student_group_id: Number(copyTargetGroupId),
        } : {}),
      } },
    ),
    onSuccess: async (data) => {
      setCopyModalOpen(false);
      await refresh();
      setNotice({ type: "success", text: copyGroupDistribution ? tr(
        `أُضيف ${data.created_rows} صف مشرف، وتُرك ${data.skipped_existing_rows} صف مطابق كما هو. نُسخت ${data.copied_cells} خلية توزيع، وتُركت ${data.skipped_existing_cells} خلية مطابقة موجودة كما هي.`,
        `Added ${data.created_rows} supervisor rows and kept ${data.skipped_existing_rows} matching rows unchanged. Copied ${data.copied_cells} placement cells and kept ${data.skipped_existing_cells} matching cells unchanged.`,
      ) : tr(
        `أُضيف ${data.created_rows} صف مشرف، وتُرك ${data.skipped_existing_rows} صف مطابق كما هو. لم تُنسخ خلايا التوزيع.`,
        `Added ${data.created_rows} supervisor rows and kept ${data.skipped_existing_rows} matching rows unchanged. Placement cells were not copied.`,
      ) });
    },
    onError: (error) => setNotice({ type: "error", text: message(error, { ar: "تعذر نسخ الفترة. لم تُحفظ التغييرات.", en: "Could not copy the period. No changes were saved." }, locale) }),
  });
  const saveBlockActivity = useMutation({
    mutationFn: () =>
      apiFetch(
        `/course-distribution/versions/${schedule!.version!.id}/blocks/${editingBlock!.id}/activity`,
        { method: "PUT", body: blockForm },
      ),
    onSuccess: async () => {
      setEditingBlock(null);
      await refresh();
      setNotice({
        type: "success",
        text: tr(
          "تم تحديث الأسبوع ونطاق تطبيقه.",
          "The week activity and scope were updated.",
        ),
      });
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          { ar: "تعذر تحديث الأسبوع.", en: "Could not update the week." },
          locale,
        ),
      }),
  });
  const saveRow = useMutation({
    mutationFn: () =>
      apiFetch(
        `/course-distribution/versions/${schedule!.version!.id}/rows${editingRowId ? `/${editingRowId}` : ""}`,
        {
          method: editingRowId ? "PUT" : "POST",
          body: {
            row_type: rowForm.row_type,
            person_id:
              rowForm.row_type === "doctor" && rowForm.supervisors.length ? Number(rowForm.supervisors[0].personId) : null,
            supervisors: rowForm.row_type === "doctor" ? rowForm.supervisors.map((item) => ({
              person_id: Number(item.personId),
              weekdays: item.weekdays,
            })) : [],
            training_site_id: Number(rowForm.hospitalId),
            follow_supervisor_workplaces: rowForm.followWorkplaces,
            label: rowForm.row_type === "vacancy" ? rowForm.label : null,
          },
        },
      ),
    onSuccess: async () => {
      setRowModal(false);
      await refresh();
      setNotice({
        type: "success",
        text: editingRowId
          ? tr("تم تعديل صف الجدول.", "The schedule row was updated.")
          : tr("تمت إضافة صف جديد.", "A new row was added."),
      });
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          { ar: "تعذر حفظ صف الجدول.", en: "Could not save the schedule row." },
          locale,
        ),
      }),
  });
  const deleteRow = useMutation({
    mutationFn: ({ rowId, versionId }: { rowId: number; versionId: number }) =>
      apiFetch(`/course-distribution/versions/${versionId}/rows/${rowId}`, {
        method: "DELETE",
      }),
    onSuccess: async () => {
      await refresh();
      setNotice({
        type: "success",
        text: tr("تم حذف الصف.", "The row was deleted."),
      });
    },
    onError: async (error) => {
      if (error instanceof ApiError && error.status === 404) {
        await refresh();
        setNotice({
          type: "error",
          text: tr(
            "تم تحديث الجدول؛ الصف المحدد لم يعد موجودًا أو لا يتبع النسخة المفتوحة.",
            "The schedule was refreshed; the selected row no longer exists or does not belong to the open version.",
          ),
        });
        return;
      }
      setNotice({
        type: "error",
        text: message(
          error,
          { ar: "تعذر حذف الصف.", en: "Could not delete the schedule row." },
          locale,
        ),
      });
    },
  });
  const approve = useMutation({
    mutationFn: (payload: OverridePayload = {}) =>
      approveVersion(schedule!.version!.id, payload),
    onSuccess: async (data, payload) => {
      setApprovalOverrideReason(payload?.override_reason ?? null);
      await refresh();
      setNotice({
        type: "success",
        text: data.approval_status === "pending"
          ? tr("تم إرسال الجدول إلى مركز الاعتمادات، وهو بانتظار قرار المرحلة الحالية.", "The schedule was sent to the Approval Center and is awaiting the current stage decision.")
          : data.approval_status === "advanced"
            ? tr("تم اعتماد مرحلتك وإرسال الجدول إلى جهة الاعتماد التالية.", "Your stage was approved and the schedule was sent to the next approver.")
            : locale === "ar"
              ? payload?.force
              ? "تم اعتماد الجدول استثنائيًا مع توثيق السبب."
              : "تم اعتماد الجدول وأصبح جاهزاً للنشر."
              : payload?.force
                ? "The schedule was approved by exception and the reason was recorded."
                : "The schedule is approved and ready to publish.",
      });
    },
    onError: async (error, payload) => {
      if (
        !payload?.force &&
        hasValidationError(error, "unassigned") &&
        can("distribution.override")
      ) {
        const reason = window.prompt(
          tr(
            "يوجد طلبة غير موزعين. لاعتماد الجدول استثنائيًا، اكتب سبب الاعتماد:",
            "Some students are unassigned. Enter a reason to approve the schedule by exception:",
          ),
        );
        if (reason?.trim()) {
          approve.mutate({ force: true, override_reason: reason.trim() });
          return;
        }
      }
      if (
        hasValidationError(error, "unassigned") &&
        !can("distribution.override")
      ) {
        await showUnassignedStudents("approve");
        return;
      }
      setNotice({
        type: "error",
        text: message(
          error,
          {
            ar: "تعذر اعتماد الجدول.",
            en: "Could not approve the distribution schedule.",
          },
          locale,
        ),
      });
    },
  });
  const publish = useMutation({
    mutationFn: (payload: OverridePayload = {}) =>
      publishVersion(schedule!.version!.id, {
        last_updated_at: schedule!.version!.updated_at,
        ...payload,
      }),
    onSuccess: async () => {
      setApprovalOverrideReason(null);
      await refresh();
      setNotice({
        type: "success",
        text:
          locale === "ar"
            ? "تم نشر الجدول للطلبة والمشرفين."
            : "The schedule was published for students and supervisors.",
      });
    },
    onError: async (error, payload) => {
      if (
        !payload?.force &&
        hasValidationError(error, "unassigned") &&
        can("distribution.override")
      ) {
        const reason =
          approvalOverrideReason ??
          window.prompt(
            tr(
              "يوجد طلبة غير موزعين. لنشر الجدول استثنائيًا، اكتب سبب النشر:",
              "Some students are unassigned. Enter a reason to publish the schedule by exception:",
            ),
          );
        if (reason?.trim()) {
          publish.mutate({ force: true, override_reason: reason.trim() });
          return;
        }
      }
      if (
        hasValidationError(error, "unassigned") &&
        !can("distribution.override")
      ) {
        await showUnassignedStudents("publish");
        return;
      }
      if (hasValidationError(error, "clinical_scores") && error instanceof ApiError) {
        const findings = error.errors.clinical_scores;
        setNotice({
          type: "error",
          text: Array.isArray(findings) ? findings.map(String).join("\n") : String(findings),
        });
        return;
      }
      setNotice({
        type: "error",
        text: message(
          error,
          {
            ar: "تعذر نشر الجدول.",
            en: "Could not publish the distribution schedule.",
          },
          locale,
        ),
      });
    },
  });
  const revise = useMutation({
    mutationFn: () =>
      apiFetch(
        `/course-distribution/versions/${schedule!.version!.id}/revise`,
        { method: "POST" },
      ),
    onSuccess: async () => {
      await refresh();
      setNotice({
        type: "success",
        text: tr(
          "تم إنشاء نسخة قابلة للتعديل، والنسخة المنشورة ما زالت فعالة.",
          "An editable revision was created while the published version remains active.",
        ),
      });
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          {
            ar: "تعذر إنشاء نسخة التعديل.",
            en: "Could not create a revision.",
          },
          locale,
        ),
      }),
  });
  const unpublish = useMutation({
    mutationFn: (reason: string) =>
      apiFetch(
        `/course-distribution/versions/${publishedVersion!.id}/unpublish`,
        { method: "POST", body: { reason } },
      ),
    onSuccess: async () => {
      setApprovalOverrideReason(null);
      await refresh();
      setNotice({
        type: "success",
        text: tr(
          "تم إلغاء نشر الجدول وإخفاؤه عن الطلبة والمشرفين.",
          "The schedule was unpublished and hidden from students and supervisors.",
        ),
      });
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          {
            ar: "تعذر إلغاء نشر الجدول.",
            en: "Could not unpublish the schedule.",
          },
          locale,
        ),
      }),
  });
  const deleteSchedule = useMutation({
    mutationFn: (reason: string) =>
      apiFetch(`/course-distribution/rotations/${schedule!.rotation!.id}`, {
        method: "DELETE",
        body: { reason },
      }),
    onSuccess: async () => {
      await refresh();
      setNotice({
        type: "success",
        text: tr(
          "تم حذف الجدول ومسوداته وتوزيعاته التابعة.",
          "The schedule, drafts, and related assignments were deleted.",
        ),
      });
    },
    onError: (error) =>
      setNotice({
        type: "error",
        text: message(
          error,
          { ar: "تعذر حذف الجدول.", en: "Could not delete the schedule." },
          locale,
        ),
      }),
  });

  const openCell = (row: ScheduleRow, block: Block) => {
    if (
      !can("distribution.update") ||
      !isEditable ||
      (blockExcludesGroup(block) && (block.activity_scope ?? "all") === "all")
    )
      return;
    const current = cellMap.get(`${row.id}|${block.id}`) ?? [];
    setEditingCell({
      row,
      block,
      subgroupIds: current.map((cell) => cell.subgroup_id),
      siteId: String(row.workplace_schedule ? row.training_site_id : current[0]?.training_site_id ?? row.training_site_id),
    });
  };

  const openBlock = (block: Block) => {
    setEditingBlock(block);
    setBlockForm({
      activity_type: block.activity_type ?? "clinical",
      activity_label: block.activity_label ?? "",
      activity_scope: block.activity_scope ?? "all",
      main_group_codes: block.main_group_codes ?? [],
    });
  };

  const openRow = (row?: ScheduleRow) => {
    const supervisors = row?.supervisors?.length
      ? row.supervisors.map((item) => ({ personId: String(item.person_id), weekdays: item.weekdays }))
      : row?.person_id
        ? [{
            personId: String(row.person_id),
            weekdays: row.person?.work_schedules?.length ? row.person.work_schedules.flatMap((schedule) => schedule.days.filter((day) => day.status === "work").map((day) => day.day)) : [...weekdayCodes],
          }]
        : [];
    setEditingRowId(row?.id ?? null);
    setRowForm({
      row_type: row?.row_type ?? "doctor",
      hospitalId: row ? String(row.training_site_id) : "",
      supervisors,
      label: row?.label ?? tr("شاغر", "Vacancy"),
      search: "",
      followWorkplaces: Boolean(row?.workplace_schedule),
    });
    setRowModal(true);
  };

  if (!can("distribution.view"))
    return (
      <ErrorState
        title={tr("غير مصرح", "Access denied")}
        message={tr(
          "لا تملك صلاحية عرض التوزيع السريري.",
          "You do not have permission to view clinical distribution.",
        )}
      />
    );
  if (optionsQuery.isLoading) return <LoadingState />;
  if (optionsQuery.isError)
    return <ErrorState onRetry={() => optionsQuery.refetch()} />;

  return (
    <div className="distribution-workspace mx-auto w-full min-w-0 max-w-[1700px] space-y-4 pb-14 sm:space-y-5">
      <PageHeader
        className="distribution-page-header"
        title={tr(
          "التوزيع الأسبوعي للمساقات السريرية",
          "Weekly Clinical Course Distribution",
        )}
        description={tr(
          "اختر الدفعة والمساق، ثم وزّع مجموعات الطلبة أسبوعيًا على أطباء المستشفيات.",
          "Select the cohort and course, then assign student groups to hospital physicians by week.",
        )}
      >
        <details className="distribution-shortcuts">
          <summary aria-label={tr("روابط إدارة التوزيع", "Distribution shortcuts")} title={tr("روابط إدارة التوزيع", "Distribution shortcuts")}>
            <MoreHorizontal className="h-5 w-5" />
          </summary>
          <div className="distribution-shortcut-menu">
            <Link to="/distribution/groups" className="rounded-lg bg-teal-50 px-3 py-2 text-xs font-bold text-teal-800">{tr("مجموعات الطلبة", "Student groups")}</Link>
            <Link to="/clinical-supervisors" className="rounded-lg bg-slate-50 px-3 py-2 text-xs font-bold text-slate-700">{tr("المستشفيات والمشرفون", "Hospitals and supervisors")}</Link>
            <Link to="/courses" className="rounded-lg bg-slate-50 px-3 py-2 text-xs font-bold text-slate-700">{tr("المساقات السريرية", "Clinical courses")}</Link>
          </div>
        </details>
        <div className="distribution-desktop-shortcuts hidden flex-wrap items-center gap-2 md:flex">
        <Link
          to="/distribution/groups"
          className="inline-flex items-center gap-2 rounded-xl border border-teal-200 bg-teal-50 px-3 py-2 text-xs font-bold text-teal-800"
        >
          <Users className="h-4 w-4" />
          {tr("مجموعات الطلبة", "Student groups")}
        </Link>
        <Link
          to="/clinical-supervisors"
          className="inline-flex items-center gap-2 rounded-xl border border-teal-200 bg-white px-3 py-2 text-xs font-bold text-teal-800"
        >
          <Building2 className="h-4 w-4" />
          {tr("المستشفيات والمشرفون", "Hospitals and supervisors")}
        </Link>
        <Link
          to="/courses"
          className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700"
        >
          <ExternalLink className="h-4 w-4" />
          {tr("المساقات السريرية", "Clinical courses")}
        </Link>
        </div>
      </PageHeader>
      {notice && (
        <div
          className={`flex justify-between rounded-xl border px-4 py-3 text-xs font-bold ${notice.type === "success" ? "border-teal-200 bg-teal-50 text-teal-800" : "border-red-200 bg-red-50 text-red-800"}`}
        >
          <span className="min-w-0 whitespace-pre-line break-words">{notice.text}</span>
          <button onClick={() => setNotice(null)}>×</button>
        </div>
      )}

      <section className="distribution-context rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4">
        <div className="distribution-context-grid grid gap-3 md:grid-cols-2 xl:grid-cols-4">
          <button type="button" className="distribution-context-toggle flex min-w-0 items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-start md:hidden" onClick={() => setShowMobileContext((value) => !value)} aria-label={tr("العام والفترة", "Year and period")} aria-expanded={showMobileContext} aria-controls="distribution-mobile-context">
            <span className="min-w-0"><span className="block text-[10px] font-bold text-slate-500" dir="ltr">{years.find((year) => String(year.id) === yearId)?.code ?? "—"}</span><span className="block truncate text-xs font-black text-slate-800">{(ar ? selectedPeriod?.name_ar : selectedPeriod?.name_en || selectedPeriod?.name_ar) ?? tr("اختر الفترة", "Select period")}</span></span>
            <ChevronDown className={`h-4 w-4 shrink-0 text-slate-500 transition-transform ${showMobileContext ? "rotate-180" : ""}`} />
          </button>
          <div id="distribution-mobile-context" data-expanded={showMobileContext} className="distribution-context-fields">
          <label className="min-w-0">
            <span className="mb-1.5 block text-[11px] font-black text-slate-500">
              {tr("العام الأكاديمي", "Academic year")}
            </span>
            <select
              className={inputClass}
              value={yearId}
              onChange={(event) => {
                setYearId(event.target.value);
                setStartDate("");
              }}
            >
              <option value="">{tr("اختر العام", "Select year")}</option>
              {years.map((year) => (
                <option key={year.id} value={year.id}>
                  {year.code}
                  {year.is_current ? tr(" — الحالي", " — Current") : ""}
                </option>
              ))}
            </select>
          </label>
          <label className="min-w-0">
            <span className="mb-1.5 block text-[11px] font-black text-slate-500">
              {tr("الفترة السريرية", "Clinical period")}
            </span>
            <select
              className={inputClass}
              value={periodId}
              onChange={(event) => setPeriodId(event.target.value)}
            >
              {!periodId && <option value="">{tr("اختر الفترة السريرية", "Select clinical period")}</option>}
              {periods.map((period) => (
                <option key={period.id} value={period.id}>
                  {ar ? period.name_ar : period.name_en || period.name_ar} — {(period.level_dates?.find((dates) => dates.academic_level === level)?.weeks_count ?? period.weeks_count)} {tr("أسبوع", "weeks")}
                </option>
              ))}
            </select>
          </label>
          </div>
          <label className="distribution-cohort-field min-w-0">
            <span className="mb-1.5 block text-[11px] font-black text-slate-500">
              {tr("الدفعة / المستوى", "Cohort / level")}
            </span>
            <select
              className={inputClass}
              value={level}
              onChange={(event) => setLevel(event.target.value as Level)}
              disabled={isCohortScopedRta && visibleLevels.length <= 1}
            >
              {visibleLevels.map((value) => (
                <option key={value} value={value}>
                  {levelText[value]}
                </option>
              ))}
            </select>
            {isCohortScopedRta && visibleLevels.length === 0 && (
              <span className="mt-1 block text-[10px] font-bold text-amber-700">
                {tr(
                  "لم يتم تكليف حسابك بأي دفعة.",
                  "Your account has not been assigned to a cohort.",
                )}
              </span>
            )}
          </label>
          <label className="distribution-course-field min-w-0">
            <span className="mb-1.5 block text-[11px] font-black text-slate-500">
              {tr("المساق السريري", "Clinical course")}
            </span>
            <select
              className={inputClass}
              value={courseId}
              onChange={(event) => setCourseId(event.target.value)}
              disabled={!availableCourses.length}
            >
              <option value="">
                {availableCourses.length
                  ? tr("اختر المساق", "Select course")
                  : tr(
                      "لا توجد مساقات لهذه الدفعة",
                      "No courses for this cohort",
                    )}
              </option>
              {availableCourses.map((course) => (
                <option key={course.id} value={course.id}>
                  {course.code} —{" "}
                  {ar ? course.name_ar : course.name_en || course.name_ar}
                </option>
              ))}
            </select>
          </label>
        </div>
      </section>

      {optionsQuery.data && yearId && periods.length === 0 && (
        <section className="rounded-2xl border border-slate-200 bg-white p-4 text-sm font-bold text-slate-700">
          {tr("لا توجد فترات سريرية لهذا العام. أضف الفترات من التقويم الأكاديمي أولًا.", "No clinical periods exist for this year. Add them in the academic calendar first.")}
        </section>
      )}
      {scheduleQuery.isLoading && <LoadingState />}
      {scheduleQuery.isError && (
        <ErrorState onRetry={() => scheduleQuery.refetch()} />
      )}
      {schedule && !schedule.rotation && (
        <section className="distribution-empty rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
          <div className="flex items-center gap-2">
          <CalendarDays className="h-5 w-5 shrink-0 text-teal-700" />
          <h2 className="text-sm font-black text-slate-800">
            {tr(
              "لا يوجد جدول لهذا المساق في الفترة المحددة",
              "No schedule exists for this course in the selected period",
            )}
          </h2>
          </div>
          <p className="mt-2 text-xs leading-5 text-slate-500">
            {tr(
              `سيتم إنشاء جدول ${selectedPeriod?.name_ar ?? ""} حسب تواريخ التقويم.`,
              `The ${selectedPeriod?.name_en ?? "clinical period"} schedule will follow the calendar dates.`,
            )}
          </p>
          {can("rotations.create") ? (
            <div className="distribution-create-grid mt-3 grid max-w-2xl gap-3">
              <label className="min-w-0">
                <span className="mb-1 block text-[11px] font-bold text-slate-500">{tr("تاريخ البداية", "Start date")}</span>
              <input
                type="date"
                className={inputClass}
                value={startDate}
                min={selectedPeriodDates?.start_date}
                max={selectedPeriodDates?.end_date}
                onChange={(event) => setStartDate(event.target.value)}
              />
              </label>
              <output className="distribution-duration" aria-label={tr("مدة الجدول", "Schedule duration")}>
                <CalendarDays className="h-4 w-4" />
                {weeksCount} {tr("أسبوع", "weeks")}
              </output>
              <Button
                onClick={() => createSchedule.mutate()}
                isLoading={createSchedule.isPending}
                disabled={!startDate}
              >
                {tr("إنشاء جدول المساق", "Create course schedule")}
              </Button>
            </div>
          ) : (
            <p className="mt-4 text-xs font-bold text-slate-700">
              {tr(
                "تحتاج صلاحية «إعداد وإضافة دورة سريرية».",
                "You need the “Create clinical rotation” permission.",
              )}
            </p>
          )}
        </section>
      )}

      {schedule?.rotation && schedule.version && (
        <>
          <section className="distribution-schedule-header flex min-w-0 flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:p-4">
            <div className="min-w-0 flex-1">
              <div className="flex min-w-0 flex-wrap items-center gap-2">
                <Grid3X3 className="h-5 w-5 shrink-0 text-teal-700" />
                <h2 className="min-w-0 break-words font-black text-slate-800">
                  {schedule.rotation.name}
                </h2>
                <span className="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-bold text-slate-600">
                  {statusLabels[schedule.version.status] ??
                    schedule.version.status}
                </span>
                {isEditable && publishedVersion && (
                  <span className="rounded-full bg-teal-50 px-2 py-1 text-[10px] font-bold text-teal-700">
                    {tr(
                      "يوجد جدول منشور حاليًا",
                      "A published schedule is currently active",
                    )}
                  </span>
                )}
              </div>
              <p className="mt-1 text-xs leading-5 text-slate-500">
                {tr(
                  `${schedule.blocks.length} أسبوع · ${doctorsCount} طبيب · ${schedule.rows.filter((row) => row.row_type === "vacancy").length} شاغر · ${schedule.subgroups.length} مجموعة فرعية`,
                  `${schedule.blocks.length} weeks · ${doctorsCount} physicians · ${schedule.rows.filter((row) => row.row_type === "vacancy").length} vacancies · ${schedule.subgroups.length} subgroups`,
                )}
              </p>
            </div>
            {hasScheduleTools && (
              <button type="button" className="distribution-tools-toggle" aria-expanded={showScheduleTools} aria-controls="distribution-schedule-actions" onClick={() => setShowScheduleTools((value) => !value)}>
                <MoreHorizontal className="h-4 w-4" />
                {tr("أدوات الجدول", "Schedule tools")}
                <ChevronDown className={`h-3 w-3 ${showScheduleTools ? "rotate-180" : ""}`} />
              </button>
            )}
            <div id="distribution-schedule-actions" data-expanded={showScheduleTools} className="distribution-schedule-actions grid w-full grid-cols-1 gap-2 min-[380px]:grid-cols-2 sm:flex sm:w-auto sm:flex-wrap [&>button]:h-auto [&>button]:min-h-10 [&>button]:min-w-0 [&>button]:whitespace-normal [&>button]:px-2 [&>button]:py-2 [&>button]:text-xs">
              {can("distribution.update") && isEditable && sourcePeriods.length > 0 && (
                <Button variant="outline" onClick={() => {
                  const previous = [...sourcePeriods].filter((period) => (period.sequence ?? 0) < (selectedPeriod?.sequence ?? Infinity)).sort((a, b) => b.sequence - a.sequence)[0]
                    ?? [...sourcePeriods].sort((a, b) => a.sequence - b.sequence)[0];
                  setSourcePeriodId(previous ? String(previous.id) : "");
                  setCopyGroupDistribution(false);
                  setCopySourceGroupId("");
                  setCopyTargetGroupId("");
                  setCopyModalOpen(true);
                }}>
                  <Copy className="me-1 h-4 w-4" />
                  {tr("نسخ صفوف فترة سابقة", "Copy rows from a previous period")}
                </Button>
              )}
              {can("distribution.schedule_rows.manage") && isEditable && (
                <Button variant="outline" onClick={() => openRow()}>
                  <Plus className="me-1 h-4 w-4" />
                  {tr("إضافة صف", "Add row")}
                </Button>
              )}
              {can("distribution.update") && (
                <Button variant="outline" onClick={() => setBreakModal(true)}>
                  <CalendarX2 className="me-1 h-4 w-4" />
                  {tr("العطل", "Breaks")}
                  {scheduleBreaks.length > 0 && <span className="ms-1 rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] text-amber-800">{scheduleBreaks.length}</span>}
                </Button>
              )}
              {(can("distribution.approve") || can("approvals.decide")) &&
                isEditable &&
                approvalState !== "approved" && (
                  <Button
                    variant="outline"
                    onClick={() => approve.mutate({})}
                    disabled={approvalState === "pending" && !schedule.approval_state?.can_current_user_approve}
                    isLoading={approve.isPending}
                  >
                    <CheckCircle2 className="me-1 h-4 w-4" />
                    {approvalState === "revoked"
                      ? tr("إعادة الاعتماد", "Approve again")
                      : approvalState === "pending" && !schedule.approval_state?.can_current_user_approve
                        ? tr("بانتظار الاعتماد", "Awaiting approval")
                        : approvalState === "pending"
                          ? tr("اعتماد المرحلة", "Approve stage")
                          : can("approvals.decide")
                            ? tr("اعتماد", "Approve")
                            : tr("إرسال للاعتماد", "Submit for approval")}
                  </Button>
                )}
              {can("distribution.publish") && isEditable && (
                <Button
                  disabled={approvalState !== "approved"}
                  title={
                    approvalState !== "approved"
                      ? tr("اعتمد الجدول أولاً", "Approve the schedule first")
                      : undefined
                  }
                  onClick={() => publish.mutate({})}
                  isLoading={publish.isPending}
                >
                  <Send className="me-1 h-4 w-4" />
                  {tr("نشر", "Publish")}
                </Button>
              )}
              {can("distribution.revise") &&
                ["published", "withdrawn"].includes(
                  schedule.version.status,
                ) && (
                  <Button
                    variant="outline"
                    onClick={() => {
                      if (
                        window.confirm(
                          tr(
                            "سيتم إنشاء نسخة مستقلة قابلة للتعديل. هل تريد المتابعة؟",
                            "An independent editable revision will be created. Continue?",
                          ),
                        )
                      )
                        revise.mutate();
                    }}
                    isLoading={revise.isPending}
                  >
                    <Copy className="me-1 h-4 w-4" />
                    {tr("إنشاء نسخة للتعديل", "Create revision")}
                  </Button>
                )}
              {can("distribution.unpublish") && Boolean(publishedVersion) && (
                <Button
                  variant="outline"
                  onClick={() => {
                    const reason = window.prompt(
                      tr(
                        "اكتب سبب إلغاء نشر الجدول:",
                        "Enter the reason for unpublishing:",
                      ),
                    );
                    if (reason && reason.trim().length >= 5)
                      unpublish.mutate(reason.trim());
                  }}
                  isLoading={unpublish.isPending}
                >
                  <Undo2 className="me-1 h-4 w-4" />
                  {tr("إلغاء النشر", "Unpublish")}
                </Button>
              )}
              {can("distribution.delete") && !publishedVersion && (
                <Button
                  variant="danger"
                  onClick={() => {
                    if (
                      !window.confirm(
                        tr(
                          "سيتم حذف الجدول وكل مسوداته وتوزيعاته نهائياً. هل أنت متأكد؟",
                          "The schedule, all its drafts, and assignments will be permanently deleted. Are you sure?",
                        ),
                      )
                    )
                      return;
                    const reason =
                      window.prompt(
                        tr(
                          "سبب الحذف (اختياري):",
                          "Deletion reason (optional):",
                        ),
                      ) ?? "";
                    deleteSchedule.mutate(reason);
                  }}
                  isLoading={deleteSchedule.isPending}
                >
                  <Trash2 className="me-1 h-4 w-4" />
                  {tr("حذف الجدول", "Delete schedule")}
                </Button>
              )}
            </div>
          </section>
          {isEditable &&
            can("distribution.publish") &&
            approvalState !== "approved" && (
              <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                <strong className="block font-black">
                  {locale === "ar"
                    ? approvalState === "revoked"
                      ? "تم إلغاء الاعتماد بعد تعديل الجدول"
                      : approvalState === "pending"
                        ? "الجدول قيد الاعتماد"
                        : "الجدول بحاجة إلى اعتماد قبل النشر"
                    : approvalState === "revoked"
                      ? "Approval was revoked after the schedule changed"
                      : approvalState === "pending"
                        ? "The schedule is in approval"
                        : "Approval is required before publishing"}
                </strong>
                <span className="mt-1 block">
                  {approvalState === "pending"
                    ? tr(`المرحلة الحالية: ${schedule.approval_state?.current_step_name_ar ?? "بانتظار الجهة المخولة"}. سيظهر الطلب في مركز اعتماد الجهة المحددة.`, `Current stage: ${schedule.approval_state?.current_step_name_en ?? "awaiting the authorized role"}. The request is available in that role's Approval Center.`)
                    : locale === "ar"
                      ? "راجع التوزيع، أرسله للاعتماد، وبعد اكتمال جميع المراحل اضغط «نشر». أي تعديل لاحق سيتطلب اعتماداً جديداً."
                      : "Review and submit the distribution for approval, then publish after all stages are complete. Any later change requires a new approval."}
                </span>
              </div>
            )}
          {isEditable && approvalState === "approved" && (
            <div className="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-800">
              <CheckCircle2 className="h-4 w-4" />
              {locale === "ar"
                ? "الجدول معتمد وجاهز للنشر. لا تعدّل التوزيع بعد الاعتماد إلا إذا كنت مستعداً لإعادة اعتماده."
                : "The schedule is approved and ready to publish. Further changes will require a new approval."}
            </div>
          )}
          {schedule.subgroups.length === 0 && (
            <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs font-bold text-slate-800">
              {tr(
                "لا توجد مجموعات فرعية للدفعة والعام المحددين. أنشئ المجموعات أولًا من شاشة مجموعات الطلبة؛ ويمكن توزيعها قبل تسجيل الطلبة.",
                "No subgroups exist for the selected cohort and year. Create them from Student Groups first; empty groups can be assigned before students register.",
              )}
            </div>
          )}
          {selectedMobileBlock && (
            <section className="distribution-week-picker min-w-0 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm md:hidden" aria-label={tr("اختيار أسبوع التوزيع", "Choose distribution week")}>
              <div className="flex min-w-0 items-center gap-2">
                <button type="button" aria-label={tr("الأسبوع السابق", "Previous week")} disabled={selectedMobileBlockIndex <= 0} onClick={() => setMobileBlockId(schedule.blocks[selectedMobileBlockIndex - 1].id)} className="grid h-10 w-10 shrink-0 place-items-center rounded-xl border border-slate-200 text-teal-800 disabled:opacity-35">{ar ? <ChevronRight className="h-4 w-4" /> : <ChevronLeft className="h-4 w-4" />}</button>
                <label className="min-w-0 flex-1"><span className="sr-only">{tr("الأسبوع", "Week")}</span><select value={selectedMobileBlock.id} onChange={(event) => setMobileBlockId(Number(event.target.value))} aria-label={tr("الأسبوع", "Week")} className="h-10 w-full min-w-0 rounded-xl border border-teal-200 bg-teal-50 px-2 text-center text-sm font-black text-teal-900">{schedule.blocks.map((block) => <option key={block.id} value={block.id}>{tr("الأسبوع", "Week")} {block.from_week}</option>)}</select></label>
                <button type="button" aria-label={tr("الأسبوع التالي", "Next week")} disabled={selectedMobileBlockIndex >= schedule.blocks.length - 1} onClick={() => setMobileBlockId(schedule.blocks[selectedMobileBlockIndex + 1].id)} className="grid h-10 w-10 shrink-0 place-items-center rounded-xl border border-slate-200 text-teal-800 disabled:opacity-35">{ar ? <ChevronLeft className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}</button>
              </div>
              <div className="mt-2 flex min-w-0 items-center justify-between gap-2 text-xs text-slate-600">
                <span className="truncate">{selectedMobileBlock.start_date ? new Intl.DateTimeFormat(locale === "ar" ? "ar-PS" : "en-GB", { day: "2-digit", month: "2-digit", year: "numeric" }).format(new Date(`${selectedMobileBlock.start_date}T12:00:00`)) : weekDate(schedule.rotation.start_date, selectedMobileBlock.from_week, locale)} · {tr(`${selectedMobileAssignedRows} صفوف موزعة`, `${selectedMobileAssignedRows} assigned rows`)}</span>
                {can("distribution.update") && isEditable && <button type="button" onClick={() => openBlock(selectedMobileBlock)} className="shrink-0 font-bold text-teal-800">{tr("نوع الأسبوع", "Week type")}</button>}
              </div>
              {(selectedMobileBlock.activity_type ?? "clinical") !== "clinical" && <p className="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-bold text-amber-800">{selectedMobileBlock.activity_label} · {(selectedMobileBlock.activity_scope ?? "all") === "all" ? tr("كل الدفعة", "Entire cohort") : selectedMobileBlock.main_group_codes?.join("، ")}</p>}
            </section>
          )}
          {schedule.rows.length === 0 ? (
            <section className="rounded-2xl border-2 border-dashed border-slate-200 bg-white p-8 text-center">
              <UserRound className="mx-auto h-10 w-10 text-slate-300" />
              <h3 className="mt-3 font-black text-slate-800">
                {tr("الجدول فارغ", "The schedule is empty")}
              </h3>
              <p className="mt-1 text-xs text-slate-500">
                {tr(
                  "أضف صف طبيب أو صف شاغر، ثم ابدأ بتوزيع المجموعات على الأسابيع.",
                  "Add a physician or vacancy row, then assign groups across the weeks.",
                )}
              </p>
              {can("distribution.schedule_rows.manage") && isEditable ? (
                <Button className="mt-4" onClick={() => openRow()}>
                  <Plus className="me-1 h-4 w-4" />
                  {tr("إضافة أول صف", "Add first row")}
                </Button>
              ) : (
                <p className="mt-3 text-xs font-bold text-slate-700">
                  {tr(
                    "تحتاج صلاحية إدارة صفوف أطباء الجدول.",
                    "You need permission to manage schedule physician rows.",
                  )}
                </p>
              )}
            </section>
          ) : (
            <>
              <section className="distribution-week-cards space-y-3 md:hidden" aria-label={tr("توزيع الأسبوع على الهاتف", "Mobile weekly distribution")}>
                {selectedMobileBlock && Array.from(new Set(schedule.rows.map((row) => row.workplace_schedule ? -row.id : row.training_site_id))).map((siteId) => {
                  const siteRows = schedule.rows.filter((row) => (row.workplace_schedule ? -row.id : row.training_site_id) === siteId);
                  const site = siteRows[0]?.training_site ?? hospitals.find((hospital) => hospital.id === siteId);
                  return <div key={siteId} className="min-w-0 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header className="flex items-center justify-between gap-2 bg-slate-50 px-3 py-3">
                      <h3 className="min-w-0 text-sm font-black text-slate-800">{siteRows[0]?.workplace_schedule ? tr('المجموعة تتبع أماكن دوام المشرف','Group follows supervisor workplaces') : (ar ? site?.name_ar : site?.name_en || site?.name_ar) || tr("مركز غير محدد", "Unspecified site")}</h3>
                      <span className="shrink-0 rounded-full bg-white px-2 py-1 text-[10px] font-bold text-slate-600">{siteRows.length} {tr("صفوف", "rows")}</span>
                    </header>
                    <div className="divide-y divide-slate-100">
                      {siteRows.map((row) => {
                        const cells = cellMap.get(`${row.id}|${selectedMobileBlock.id}`) ?? [];
                        const wholeCohortActivity = blockExcludesGroup(selectedMobileBlock) && (selectedMobileBlock.activity_scope ?? "all") === "all";
                        const canEditCell = can("distribution.update") && isEditable && !wholeCohortActivity;
                        return <article key={row.id} className="min-w-0 p-3">
                          <div className="flex min-w-0 items-center justify-between gap-2">
                            <div className="flex min-w-0 items-center gap-1.5 text-sm font-black text-slate-800">
                              <span className="min-w-0 break-words">{row.row_type === "vacancy" ? row.label || tr("شاغر", "Vacancy") : rowSupervisorName(row)}</span>
                              {row.row_type === "doctor" && workLocationInfoButton(row)}
                            </div>
                            {can("distribution.schedule_rows.manage") && isEditable && <div className="flex shrink-0 gap-1">
                              <button type="button" aria-label={tr("تعديل الصف", "Edit row")} onClick={() => openRow(row)} className="grid h-9 w-9 place-items-center rounded-lg bg-slate-50 text-slate-600"><Pencil className="h-4 w-4" /></button>
                              <button type="button" aria-label={tr("حذف الصف", "Delete row")} disabled={deleteRow.isPending} onClick={() => { if (window.confirm(tr("سيتم حذف الصف وكل توزيعاته. هل أنت متأكد؟", "The row and all its assignments will be deleted. Are you sure?"))) deleteRow.mutate({ rowId: row.id, versionId: schedule.version!.id }); }} className="grid h-9 w-9 place-items-center rounded-lg bg-red-50 text-red-600 disabled:opacity-50"><Trash2 className="h-4 w-4" /></button>
                            </div>}
                          </div>
                          {row.row_type === "doctor" && <div className="mt-1.5 space-y-1">{row.workplace_schedule ? rowLocationSummary(row) : rowSupervisors(row).map((item) => <div key={item.person_id} className="text-[10px] font-bold text-slate-500">{ar ? item.person.full_name_ar : item.person.full_name_en || item.person.full_name_ar}: {item.weekdays.map(dayLabel).join("، ")}</div>)}</div>}
                          <button type="button" onClick={() => openCell(row, selectedMobileBlock)} disabled={!canEditCell} className={`mt-2 flex min-h-12 w-full min-w-0 items-center justify-between gap-2 rounded-xl border px-3 py-2 text-start text-xs font-bold ${wholeCohortActivity ? "border-amber-200 bg-amber-50 text-amber-800" : cells.length ? "border-teal-200 bg-teal-50 text-teal-800" : "border-slate-200 bg-slate-50 text-slate-500"} disabled:cursor-default`}>
                            <span className="flex min-w-0 flex-wrap gap-1.5">{wholeCohortActivity ? selectedMobileBlock.activity_label : cells.length ? cells.map((cell) => <span key={cell.subgroup_id} className="rounded-lg bg-white/80 px-2 py-1">{cell.subgroup_name}</span>) : canEditCell ? tr("اضغط لتوزيع مجموعة", "Tap to assign a group") : tr("لم يتم التوزيع", "Not assigned")}</span>
                            {canEditCell && <Pencil className="h-4 w-4 shrink-0" />}
                          </button>
                        </article>;
                      })}
                    </div>
                  </div>;
                })}
              </section>
              <section className="distribution-desktop-grid hidden overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm md:block">
                <div className="overflow-x-auto">
                  <table className="min-w-max border-collapse text-xs">
                    <thead>
                      <tr className="bg-slate-50">
                        <th className="sticky start-0 z-20 min-w-64 border border-slate-200 bg-slate-50 p-3 text-start text-slate-800">
                          {tr(
                            "المستشفى / الطبيب أو الشاغر",
                            "Hospital / physician or vacancy",
                          )}
                        </th>
                        {schedule.blocks.map((block) => (
                          <th
                            key={block.id}
                            className={`min-w-28 border border-slate-200 p-2 text-center text-slate-800 ${(block.activity_type ?? "clinical") !== "clinical" ? "bg-amber-50" : ""}`}
                          >
                            <div className="flex items-center justify-center gap-1 font-black">
                              {tr("الأسبوع", "Week")} {block.from_week}
                              {can("distribution.update") && isEditable && (
                                <button
                                  type="button"
                                  onClick={() => openBlock(block)}
                                  className="rounded p-1 text-slate-400 hover:bg-white hover:text-teal-700"
                                  title={tr(
                                    "نوع الأسبوع ونطاقه",
                                    "Week activity and scope",
                                  )}
                                >
                                  <Pencil className="h-3 w-3" />
                                </button>
                              )}
                            </div>
                            <div className="mt-1 text-[10px] font-normal text-slate-500">
                              {block.start_date
                                ? new Intl.DateTimeFormat(locale === "ar" ? "ar-PS" : "en-GB", { day: "2-digit", month: "2-digit" }).format(new Date(`${block.start_date}T12:00:00`))
                                : weekDate(schedule.rotation?.start_date, block.from_week, locale)}
                            </div>
                            {(block.activity_type ?? "clinical") !==
                              "clinical" && (
                              <div className="mt-1 rounded bg-amber-100 px-1 py-0.5 text-[9px] font-black text-amber-800">
                                {block.activity_label} ·{" "}
                                {(block.activity_scope ?? "all") === "all"
                                  ? tr("كل الدفعة", "All cohort")
                                  : block.main_group_codes?.join(", ")}
                              </div>
                            )}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {schedule.rows.map((row) => (
                        <tr
                          key={row.id}
                          className={
                            row.row_type === "vacancy"
                              ? "bg-slate-50/40"
                              : "hover:bg-slate-50"
                          }
                        >
                          <th className="sticky start-0 z-10 border border-slate-200 bg-white p-2.5 text-start">
                            <div className="flex items-start justify-between gap-2">
                              <div>
                                <div
                                  className={`flex items-center gap-1.5 font-black ${row.row_type === "vacancy" ? "text-slate-700" : "text-slate-800"}`}
                                >
                                  <span>{row.row_type === "vacancy" ? row.label || tr("شاغر", "Vacancy") : rowSupervisorName(row)}</span>
                                  {row.row_type === "doctor" && workLocationInfoButton(row)}
                                </div>
                                {row.row_type === "doctor" && <div className="mt-1 space-y-1">{row.workplace_schedule ? rowLocationSummary(row) : rowSupervisors(row).map((item) => <div key={item.person_id} className="text-[9px] font-bold text-slate-400">{ar ? item.person.full_name_ar : item.person.full_name_en || item.person.full_name_ar}: {item.weekdays.map(dayLabel).join("، ")}</div>)}</div>}
                              </div>
                              {can("distribution.schedule_rows.manage") &&
                                isEditable && (
                                  <div className="flex">
                                    <button
                                      type="button"
                                      onClick={() => openRow(row)}
                                      className="rounded p-1.5 text-slate-500 hover:bg-slate-100"
                                      title={tr("تعديل الصف", "Edit row")}
                                    >
                                      <Pencil className="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                      type="button"
                                      disabled={deleteRow.isPending}
                                      onClick={() => {
                                        if (
                                          window.confirm(
                                            tr(
                                              "سيتم حذف الصف وكل توزيعاته. هل أنت متأكد؟",
                                              "The row and all its assignments will be deleted. Are you sure?",
                                            ),
                                          )
                                        )
                                          deleteRow.mutate({
                                            rowId: row.id,
                                            versionId: schedule.version!.id,
                                          });
                                      }}
                                      className="rounded p-1.5 text-red-500 hover:bg-red-50 disabled:opacity-50"
                                      title={tr("حذف الصف", "Delete row")}
                                    >
                                      <Trash2 className="h-3.5 w-3.5" />
                                    </button>
                                  </div>
                                )}
                            </div>
                          </th>
                          {schedule.blocks.map((block) => {
                            const cells =
                              cellMap.get(`${row.id}|${block.id}`) ?? [];
                            const wholeCohortActivity =
                              blockExcludesGroup(block) &&
                              (block.activity_scope ?? "all") === "all";
                            return (
                              <td
                                key={block.id}
                                className={`border border-slate-200 p-1 text-center ${wholeCohortActivity ? "bg-amber-50" : cells.length ? "bg-teal-50" : "bg-white"}`}
                              >
                                <button
                                  type="button"
                                  onClick={() => openCell(row, block)}
                                  className="min-h-10 w-full rounded-lg px-2 font-black text-slate-800 hover:bg-teal-100 disabled:cursor-default"
                                  disabled={
                                    !can("distribution.update") ||
                                    !isEditable ||
                                    wholeCohortActivity
                                  }
                                >
                                  {wholeCohortActivity ? (
                                    <span className="text-amber-700">
                                      {block.activity_label}
                                    </span>
                                  ) : cells.length ? (
                                    <span className="block">{cells.map((cell) => cell.subgroup_name).join(" + ")}</span>
                                  ) : (
                                    <span className="text-slate-300">—</span>
                                  )}
                                </button>
                              </td>
                            );
                          })}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </section>
            </>
          )}
        </>
      )}

      <Modal
        isOpen={breakModal}
        onClose={() => { setBreakModal(false); setEditingBreak(null); }}
        title={tr("عطل الجدول السريري", "Clinical schedule breaks")}
        maxWidth="lg"
      >
        <div className="space-y-4">
          <p className="rounded-xl bg-slate-50 px-3 py-2 text-xs leading-5 text-slate-600">
            {tr(
              "أدخل مدة العطلة الفعلية. إذا وقع تاريخ بداية أسبوع سريري داخلها، ينتقل ذلك الأسبوع وما بعده تلقائياً مع بقاء ترقيم الأسابيع كما هو.",
              "Enter the actual break period. If a clinical week start falls within it, that week and all following weeks move automatically while week numbers remain unchanged.",
            )}
          </p>
          {scheduleBreaks.length ? (
            <div className="space-y-2">
              {scheduleBreaks.map((item) => (
                <div key={item.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3">
                  <div>
                    <div className="text-sm font-black text-amber-950">{item.label}</div>
                    <div className="mt-1 text-xs font-bold text-amber-800" dir="ltr">{item.start_date.slice(0, 10)} — {item.end_date.slice(0, 10)}</div>
                  </div>
                  {isEditable && can("distribution.update") && (
                    <div className="flex gap-1.5">
                      <button type="button" onClick={() => { setEditingBreak(item); setBreakForm({ label: item.label, start_date: item.start_date.slice(0, 10), end_date: item.end_date.slice(0, 10) }); }} className="grid h-9 w-9 place-items-center rounded-lg bg-white text-slate-600" aria-label={tr("تعديل العطلة", "Edit break")}><Pencil className="h-4 w-4" /></button>
                      <button type="button" disabled={deleteBreak.isPending} onClick={() => { if (window.confirm(tr("حذف هذه العطلة وإعادة التواريخ لوضعها السابق؟", "Remove this break and recalculate the dates?"))) deleteBreak.mutate(item.id); }} className="grid h-9 w-9 place-items-center rounded-lg bg-white text-red-600 disabled:opacity-50" aria-label={tr("حذف العطلة", "Delete break")}><Trash2 className="h-4 w-4" /></button>
                    </div>
                  )}
                </div>
              ))}
            </div>
          ) : <p className="py-3 text-center text-xs font-bold text-slate-400">{tr("لا توجد عطل مضافة.", "No breaks have been added.")}</p>}

          {isEditable && can("distribution.update") ? (
            <form onSubmit={(event) => { event.preventDefault(); saveBreak.mutate(); }} className="space-y-3 rounded-xl border border-slate-200 p-3">
              <div className="grid gap-3 sm:grid-cols-3">
                <label><span className="mb-1 block text-xs font-bold">{tr("اسم العطلة", "Break name")}</span><input required maxLength={100} className={inputClass} value={breakForm.label} onChange={(event) => setBreakForm({ ...breakForm, label: event.target.value })} /></label>
                <label><span className="mb-1 block text-xs font-bold">{tr("من تاريخ", "From date")}</span><input required type="date" className={inputClass} value={breakForm.start_date} onChange={(event) => setBreakForm({ ...breakForm, start_date: event.target.value })} /></label>
                <label><span className="mb-1 block text-xs font-bold">{tr("إلى تاريخ", "To date")}</span><input required type="date" min={breakForm.start_date || undefined} className={inputClass} value={breakForm.end_date} onChange={(event) => setBreakForm({ ...breakForm, end_date: event.target.value })} /></label>
              </div>
              <div className="flex justify-end gap-2">
                {editingBreak && <Button type="button" variant="outline" onClick={() => { setEditingBreak(null); setBreakForm({ label: tr("عطلة", "Break"), start_date: "", end_date: "" }); }}>{tr("إلغاء التعديل", "Cancel edit")}</Button>}
                <Button type="submit" isLoading={saveBreak.isPending} disabled={!breakForm.label.trim() || !breakForm.start_date || !breakForm.end_date}>{editingBreak ? tr("حفظ التعديل", "Save changes") : tr("إضافة عطلة", "Add break")}</Button>
              </div>
            </form>
          ) : (
            <p className="rounded-xl border border-slate-200 p-3 text-xs font-bold text-slate-600">{tr("لإضافة أو تعديل عطلة في جدول منشور، أنشئ نسخة للتعديل أولاً.", "Create an editable revision before adding or changing a break in a published schedule.")}</p>
          )}
        </div>
      </Modal>

      <Modal
        isOpen={Boolean(workDetailsRow)}
        onClose={() => setWorkDetailsRow(null)}
        title={tr("أماكن وأيام دوام المشرف", "Supervisor workplaces and working days")}
        maxWidth="md"
      >
        {workDetailsRow && (
          <div className="space-y-3">
            <div className="flex items-center gap-2 text-sm font-black text-teal-800"><Building2 className="h-4 w-4" />{ar ? workDetailsRow.training_site?.name_ar : workDetailsRow.training_site?.name_en || workDetailsRow.training_site?.name_ar}</div>
            {workDetailsRow.workplace_schedule && <div className="space-y-2">{rowLocationSummary(workDetailsRow)}</div>}
            {!workDetailsRow.workplace_schedule && rowSupervisors(workDetailsRow).map((item) => <section key={item.person_id} className="rounded-xl border border-slate-200 p-3">
              <h4 className="font-black text-slate-800">{ar ? item.person.full_name_ar : item.person.full_name_en || item.person.full_name_ar}</h4>
              <div className="mt-2 flex flex-wrap gap-1.5">{item.weekdays.map((day) => <span key={day} className="rounded-lg bg-teal-50 px-2.5 py-1 text-xs font-bold text-teal-800">{dayLabel(day)}</span>)}</div>
            </section>)}
          </div>
        )}
      </Modal>

      <Modal
        isOpen={Boolean(editingBlock)}
        onClose={() => setEditingBlock(null)}
        title={
          editingBlock
            ? `${tr("إعداد الأسبوع", "Configure week")} ${editingBlock.from_week}`
            : ""
        }
        footer={
          <>
            <Button variant="outline" onClick={() => setEditingBlock(null)}>
              {tr("إلغاء", "Cancel")}
            </Button>
            <Button
              onClick={() => saveBlockActivity.mutate()}
              isLoading={saveBlockActivity.isPending}
              disabled={
                blockForm.activity_scope === "main_groups" &&
                blockForm.main_group_codes.length === 0
              }
            >
              {tr("حفظ", "Save")}
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <label>
            <span className="mb-1 block text-xs font-black text-slate-600">
              {tr("نوع الأسبوع", "Week type")}
            </span>
            <select
              className={inputClass}
              value={blockForm.activity_type}
              onChange={(event) =>
                setBlockForm({
                  ...blockForm,
                  activity_type: event.target.value as ActivityType,
                })
              }
            >
              <option value="clinical">
                {tr("توزيع سريري", "Clinical distribution")}
              </option>
              <option value="lectures">{tr("محاضرات", "Lectures")}</option>
              <option value="break">{tr("إجازة / توقف", "Break")}</option>
              <option value="exam">{tr("امتحانات", "Exams")}</option>
            </select>
          </label>
          {blockForm.activity_type !== "clinical" && (
            <>
              <label>
                <span className="mb-1 block text-xs font-black text-slate-600">
                  {tr("عنوان يظهر في الجدول", "Label shown in schedule")}
                </span>
                <input
                  className={inputClass}
                  value={blockForm.activity_label}
                  onChange={(event) =>
                    setBlockForm({
                      ...blockForm,
                      activity_label: event.target.value,
                    })
                  }
                  placeholder={tr(
                    "مثال: محاضرات نظرية",
                    "Example: Theory lectures",
                  )}
                />
              </label>
              <div>
                <span className="mb-2 block text-xs font-black text-slate-600">
                  {tr("يطبق على", "Applies to")}
                </span>
                <div className="grid grid-cols-2 gap-2">
                  <button
                    type="button"
                    onClick={() =>
                      setBlockForm({
                        ...blockForm,
                        activity_scope: "all",
                        main_group_codes: [],
                      })
                    }
                    className={`rounded-xl border p-3 text-xs font-black ${blockForm.activity_scope === "all" ? "border-teal-500 bg-teal-50 text-teal-800" : "border-slate-200"}`}
                  >
                    {tr("كل الدفعة", "All cohort")}
                  </button>
                  <button
                    type="button"
                    onClick={() =>
                      setBlockForm({
                        ...blockForm,
                        activity_scope: "main_groups",
                      })
                    }
                    className={`rounded-xl border p-3 text-xs font-black ${blockForm.activity_scope === "main_groups" ? "border-teal-500 bg-teal-50 text-teal-800" : "border-slate-200"}`}
                  >
                    {tr("مجموعات محددة", "Selected groups")}
                  </button>
                </div>
              </div>
              {blockForm.activity_scope === "main_groups" && (
                <div className="flex flex-wrap gap-2">
                  {mainGroupCodes.map((code) => (
                    <label
                      key={code}
                      className={`cursor-pointer rounded-lg border px-3 py-2 text-xs font-black ${blockForm.main_group_codes.includes(code) ? "border-teal-500 bg-teal-50 text-teal-800" : "border-slate-200"}`}
                    >
                      <input
                        type="checkbox"
                        className="me-2"
                        checked={blockForm.main_group_codes.includes(code)}
                        onChange={() =>
                          setBlockForm({
                            ...blockForm,
                            main_group_codes:
                              blockForm.main_group_codes.includes(code)
                                ? blockForm.main_group_codes.filter(
                                    (item) => item !== code,
                                  )
                                : [...blockForm.main_group_codes, code],
                          })
                        }
                      />
                      {code}
                    </label>
                  ))}
                </div>
              )}
              <p className="rounded-xl bg-amber-50 p-3 text-[11px] font-bold leading-5 text-amber-800">
                <BookOpen className="me-1 inline h-4 w-4" />
                {tr(
                  "عند الحفظ سيحذف النظام تلقائيًا التوزيعات السريرية المتعارضة لهذا الأسبوع فقط. إذا اخترت مجموعات محددة، يبقى التوزيع متاحًا لبقية المجموعات.",
                  "Saving removes conflicting clinical assignments for this week only. With selected groups, clinical distribution remains available to the other groups.",
                )}
              </p>
            </>
          )}
        </div>
      </Modal>

      <Modal
        isOpen={Boolean(editingCell)}
        onClose={() => setEditingCell(null)}
        title={
          editingCell
            ? `${editingCell.row.row_type === "vacancy" ? editingCell.row.label || tr("شاغر", "Vacancy") : rowSupervisorName(editingCell.row)} — ${tr("الأسبوع", "Week")} ${editingCell.block.from_week}`
            : ""
        }
        footer={
          editingCell && (
            <>
              <Button variant="outline" onClick={() => setEditingCell(null)}>
                {tr("إلغاء", "Cancel")}
              </Button>
              {cellMap.has(`${editingCell.row.id}|${editingCell.block.id}`) && (
                <Button
                  variant="danger"
                  onClick={() => clearCell.mutate()}
                  isLoading={clearCell.isPending}
                >
                  <Trash2 className="me-1 h-4 w-4" />
                  {tr("تفريغ الخلية", "Clear cell")}
                </Button>
              )}
              <Button
                onClick={() => saveCell.mutate()}
                isLoading={saveCell.isPending}
                disabled={editingCell.subgroupIds.length === 0}
              >
                {tr("حفظ المجموعات", "Save groups")}
              </Button>
            </>
          )
        }
      >
        {editingCell?.row.row_type === "doctor" && (
          <div className="mb-3 rounded-xl border border-teal-100 bg-teal-50 p-3">
            <span className="block text-xs font-black text-teal-900">
              {tr("أماكن وأيام دوام المشرف", "Supervisor work locations")}
            </span>
            <div className="mt-2 space-y-1 text-[11px] font-bold text-teal-800">
              {editingCell.row.workplace_schedule ? rowLocationSummary(editingCell.row) : rowSupervisors(editingCell.row).map((item) => <div key={item.person_id}>
                {ar ? item.person.full_name_ar : item.person.full_name_en || item.person.full_name_ar}: {item.weekdays.map(dayLabel).join("، ")}
              </div>)}
            </div>
          </div>
        )}
        <div>
          <span className="mb-2 block text-xs font-black text-slate-600">
            {tr("مجموعات الطلبة", "Student groups")}
          </span>
          <div className="grid max-h-64 grid-cols-2 gap-2 overflow-y-auto rounded-xl border border-slate-200 p-2">
            {schedule?.subgroups
              .filter(
                (subgroup) =>
                  !editingCell ||
                  !blockExcludesGroup(editingCell.block, subgroup.group?.name),
              )
              .map((subgroup) => {
                const selected =
                  editingCell?.subgroupIds.includes(subgroup.id) ?? false;
                return (
                  <label
                    key={subgroup.id}
                    className={`flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-xs font-bold ${selected ? "border-teal-500 bg-teal-50 text-teal-800" : "border-slate-200 bg-white text-slate-700"}`}
                  >
                    <input
                      type="checkbox"
                      checked={selected}
                      onChange={() =>
                        setEditingCell((current) =>
                          current
                            ? {
                                ...current,
                                subgroupIds: current.subgroupIds.includes(
                                  subgroup.id,
                                )
                                  ? current.subgroupIds.filter(
                                      (id) => id !== subgroup.id,
                                    )
                                  : [...current.subgroupIds, subgroup.id],
                              }
                            : null,
                        )
                      }
                    />
                    <span>{subgroup.name}</span>
                    <span className="ms-auto text-[10px] text-slate-400">
                      {subgroup.students_count > 0
                        ? tr(
                            `${subgroup.students_count} طالب`,
                            `${subgroup.students_count} students`,
                          )
                        : tr("فارغة", "Empty")}
                    </span>
                  </label>
                );
              })}
          </div>
        </div>
        {editingCell && editingCell.subgroupIds.length > 0 && (
          <p className="mt-3 rounded-xl bg-teal-50 p-3 text-xs font-black text-teal-800">
            {tr("المحدد:", "Selected:")}{" "}
            {schedule?.subgroups
              .filter((subgroup) =>
                editingCell.subgroupIds.includes(subgroup.id),
              )
              .map((subgroup) => subgroup.name)
              .join(" + ")}
          </p>
        )}
        <p className="mt-2 rounded-xl bg-teal-50 p-3 text-[11px] font-bold text-teal-800">
          {tr(
            "يمكن اختيار مجموعة واحدة أو عدة مجموعات. أي طالب يسجل فيها لاحقًا سيُربط بهذا التوزيع تلقائيًا.",
            "Select one or several groups. Students who register later will be linked to this assignment automatically.",
          )}
        </p>
      </Modal>

      <Modal
        isOpen={copyModalOpen}
        onClose={() => setCopyModalOpen(false)}
        title={tr("نسخ صفوف المشرفين من فترة سابقة", "Copy supervisor rows from a previous period")}
        footer={<>
          <Button variant="outline" onClick={() => setCopyModalOpen(false)}>{tr("إلغاء", "Cancel")}</Button>
          <Button onClick={() => copyPeriod.mutate()} isLoading={copyPeriod.isPending} disabled={!selectedCopySource || !selectedCopySource.query?.data?.version || (copyGroupDistribution && (!copySourceGroupId || !availableCopyTargetGroups.some((group) => String(group.id) === copyTargetGroupId)))}>
            {copyGroupDistribution ? tr("نسخ الصفوف والتوزيع", "Copy rows and placements") : tr("نسخ الصفوف دون توزيع", "Copy rows without placements")}
          </Button>
        </>}
      >
        <div className="space-y-4">
          <label className="block">
            <span className="mb-1.5 block text-xs font-black text-slate-700">{tr("الفترة المصدر", "Source period")}</span>
            <select className={inputClass} value={sourcePeriodId} onChange={(event) => setSourcePeriodId(event.target.value)}>
              <option value="">{tr("اختر الفترة", "Select a period")}</option>
              {sourcePeriods.map((period, index) => {
                const source = sourceScheduleQueries[index]?.data;
                return <option key={period.id} value={period.id} disabled={!source?.version || !source.rows?.length}>{ar ? period.name_ar : period.name_en || period.name_ar}{source?.version ? ` · ${source.rows.length} ${tr("صف", "rows")}` : ` · ${tr("لا يوجد جدول", "No schedule")}`}</option>;
              })}
            </select>
          </label>
          <label className={`flex cursor-pointer items-start gap-3 rounded-xl border p-3 ${copyGroupDistribution ? "border-teal-300 bg-teal-50" : "border-slate-200 bg-white"}`}>
            <input type="checkbox" className="mt-0.5 h-4 w-4 accent-teal-700" checked={copyGroupDistribution} disabled={!copySourceGroups.length} onChange={(event) => setCopyGroupDistribution(event.target.checked)} />
            <span>
              <span className="block text-xs font-black text-slate-800">{tr("نسخ نمط التوزيع لمجموعة رئيسية أخرى (اختياري)", "Copy the placement pattern to another main group (optional)")}</span>
              <span className="mt-1 block text-[11px] leading-5 text-slate-500">{tr("تُطابق المجموعات الفرعية حسب رقمها، مثل A1 إلى B1، وتُنشأ تكليفات الطلبة المسجلين في المجموعة الهدف.", "Subgroups are matched by their suffix, such as A1 to B1, and assignments are created for students enrolled in the target group.")}</span>
            </span>
          </label>
          {copyGroupDistribution && <div className="grid gap-3 sm:grid-cols-2">
            <label className="block">
              <span className="mb-1.5 block text-xs font-black text-slate-700">{tr("المجموعة الرئيسية في المصدر", "Source main group")}</span>
              <select className={inputClass} value={copySourceGroupId} onChange={(event) => setCopySourceGroupId(event.target.value)}>
                <option value="">{tr("اختر المجموعة", "Select a group")}</option>
                {copySourceGroups.map((group) => <option key={group.id} value={group.id}>{group.name}</option>)}
              </select>
            </label>
            <label className="block">
              <span className="mb-1.5 block text-xs font-black text-slate-700">{tr("المجموعة الرئيسية الهدف", "Target main group")}</span>
              <select className={inputClass} value={copyTargetGroupId} onChange={(event) => setCopyTargetGroupId(event.target.value)}>
                <option value="">{tr("اختر المجموعة", "Select a group")}</option>
                {availableCopyTargetGroups.map((group) => <option key={group.id} value={group.id}>{group.name}</option>)}
              </select>
            </label>
          </div>}
          {copyGroupDistribution && copySourceGroupId && !availableCopyTargetGroups.length && <p className="rounded-xl bg-amber-50 p-3 text-xs leading-5 text-amber-800">{tr("لا توجد مجموعة رئيسية أخرى تحتوي على المجموعات الفرعية المطابقة. لن يتم تغيير أي شيء.", "No other main group has the matching subgroups. Nothing will be changed.")}</p>}
          {sourceScheduleQueries.some((query) => query.isLoading) && <p className="text-xs text-slate-500">{tr("جارٍ تحميل جداول الفترات المتاحة…", "Loading available period schedules…")}</p>}
          {!sourceScheduleQueries.some((query) => query.isLoading) && !copySourceChoices.length && <p className="rounded-xl bg-slate-50 p-3 text-xs text-slate-600">{tr("لا توجد فترة أخرى تحتوي على صفوف مشرفين قابلة للنسخ.", "No other period contains supervisor rows to copy.")}</p>}
          {selectedCopySource?.query?.data && <div className="space-y-2 rounded-xl border border-teal-100 bg-teal-50 p-3 text-xs leading-5 text-teal-900">
            <p>{tr("معاينة:", "Preview:")} {selectedCopySource.query.data.rows.length} {tr("صفوف في المصدر، و", "source rows; ")}{schedule?.rows.length ?? 0} {tr("صفوف حاليًا في الفترة المستهدفة.", "rows currently in the target period.")}</p>
            <p className="font-bold">{copyGroupDistribution
              ? tr("سيضيف الصفوف الناقصة وينسخ الخلايا المطابقة للمجموعة الهدف فقط. لن يُستبدل أي توزيع موجود، وستُلغى العملية كاملة إذا تعذر تطابق مجموعة فرعية أو أسبوع.", "Missing rows will be added and only matching cells for the target group will be copied. Existing placements will not be replaced; the entire operation is canceled if a subgroup or week cannot be matched.")
              : tr("سيضيف النظام صفوف المشرفين الناقصة فقط، ولن ينسخ أو يفرّغ أي خلية أو تكليف موجود.", "Only missing supervisor rows will be added. No existing cells or placements will be copied or cleared.")}</p>
          </div>}
        </div>
      </Modal>

      <Modal
        isOpen={rowModal}
        onClose={() => setRowModal(false)}
        title={
          editingRowId
            ? tr("تعديل صف الجدول", "Edit schedule row")
            : tr("إضافة صف للجدول", "Add schedule row")
        }
        maxWidth="lg"
      >
        <form
          onSubmit={(event: FormEvent) => {
            event.preventDefault();
            saveRow.mutate();
          }}
          className="space-y-4"
        >
          <div className="grid grid-cols-2 gap-2 rounded-xl bg-slate-100 p-1">
            <button
              type="button"
              onClick={() => setRowForm({ ...rowForm, row_type: "doctor" })}
              className={`rounded-lg px-3 py-2 text-xs font-black ${rowForm.row_type === "doctor" ? "bg-white text-teal-800 shadow-sm" : "text-slate-500"}`}
            >
              {tr("طبيب", "Physician")}
            </button>
            <button
              type="button"
              onClick={() =>
                setRowForm({ ...rowForm, row_type: "vacancy", supervisors: [] })
              }
              className={`rounded-lg px-3 py-2 text-xs font-black ${rowForm.row_type === "vacancy" ? "bg-white text-slate-700 shadow-sm" : "text-slate-500"}`}
            >
              {tr("شاغر", "Vacancy")}
            </button>
          </div>
          {rowForm.row_type === "doctor" ? (
            <div className="space-y-3">
              <label>
                <span className="mb-1 block text-xs font-bold">
                  {tr("المستشفى", "Hospital")}
                </span>
                <select
                  required
                  className={inputClass}
                  value={rowForm.hospitalId}
                  onChange={(event) =>
                    setRowForm({
                      ...rowForm,
                      hospitalId: event.target.value,
                      followWorkplaces: false,
                      supervisors: [],
                      search: "",
                    })
                  }
                >
                  <option value="">
                    {tr("اختر المستشفى أولاً", "Select a hospital first")}
                  </option>
                  {hospitals.map((hospital) => (
                    <option key={hospital.id} value={hospital.id}>
                      {ar
                        ? hospital.name_ar
                        : hospital.name_en || hospital.name_ar}{" "}
                      — {hospital.supervisors.length} {tr("طبيب", "physicians")}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                <span className="mb-1 block text-xs font-bold">
                  {tr(
                    "بحث ضمن أطباء المستشفى المحدد",
                    "Search the selected hospital physicians",
                  )}
                </span>
                <input
                  className={inputClass}
                  value={rowForm.search}
                  onChange={(event) =>
                    setRowForm({ ...rowForm, search: event.target.value })
                  }
                  disabled={!rowForm.hospitalId}
                  placeholder={tr(
                    "اكتب اسم الطبيب...",
                    "Enter physician name...",
                  )}
                />
              </label>
              <div>
                <span className="mb-1 block text-xs font-bold">
                  {tr("المشرفون السريريون", "Clinical supervisors")}
                </span>
                <div className="max-h-56 space-y-1.5 overflow-y-auto rounded-xl border border-slate-200 bg-white p-2">{rowDoctors.map((doctor) => {
                  if (doctor.id === null) return null;
                  const personId = String(doctor.id);
                  const selected = rowForm.supervisors.some((item) => item.personId === personId);
                  const available = doctorIsAvailable(doctor);
                  return <button key={doctor.id} type="button" disabled={(!available && !selected) || (rowForm.followWorkplaces && !selected)} onClick={() => {
                    if (selected) return setRowForm({ ...rowForm, followWorkplaces:false, supervisors: rowForm.supervisors.filter((item) => item.personId !== personId) });
                    const claimedDays = rowForm.supervisors.flatMap((item) => item.weekdays);
                    const weekdays = doctorAvailableDays(doctor).filter((day) => !claimedDays.includes(day));
                    const followWorkplaces = rowForm.supervisors.length === 0 && doctorHasMultipleWorkplaces(doctor);
                    setRowForm({ ...rowForm, followWorkplaces, supervisors: [...rowForm.supervisors, { personId, weekdays }] });
                  }} className={`flex w-full items-center gap-2 rounded-lg border px-3 py-2 text-start text-xs font-bold ${selected ? "border-teal-500 bg-teal-50 text-teal-900" : available ? "border-slate-200 text-slate-700 hover:border-teal-200" : "cursor-not-allowed border-slate-100 bg-slate-50 text-slate-300"}`}>
                    <span className={`grid h-4 w-4 shrink-0 place-items-center rounded border ${selected ? "border-teal-600 bg-teal-600 text-white" : "border-slate-300"}`}>{selected ? "✓" : ""}</span>
                    <span>{ar ? doctor.full_name_ar : doctor.full_name_en || doctor.full_name_ar}{doctor.specialty ? ` — ${doctor.specialty}` : ""}</span>
                  </button>;
                })}</div>
                <p className="mt-1 text-[11px] text-slate-500">{tr("اختر مشرفاً أو أكثر، ثم وزّع أيام الدوام بينهم أدناه.", "Select one or more supervisors, then distribute the working days below.")}</p>
              </div>
              {rowForm.hospitalId && rowDoctors.length === 0 && (
                <p className="rounded-lg bg-amber-50 p-3 text-xs font-bold text-amber-800">
                  {tr(
                    "لا يوجد أطباء مطابقون في هذا المستشفى.",
                    "No matching physicians are available at this hospital.",
                  )}
                </p>
              )}
              {rowForm.hospitalId && rowDoctors.length > 0 && rowDoctors.every((doctor) => !doctorIsAvailable(doctor)) && (
                <p className="rounded-lg bg-amber-50 p-3 text-xs font-bold leading-6 text-amber-800">
                  {tr(
                    "المشرفون المرتبطون ظاهرون أعلاه، لكن لا يمكن اختيارهم لأن جدول أيام عملهم لا يحتوي يوم دوام فعلي ضمن مدة هذا الجدول. عدّل أماكن وأيام العمل ثم أعد المحاولة.",
                    "Linked supervisors are shown above, but none can be selected because their work schedules contain no active working day during this schedule. Update workplaces and working days, then try again.",
                  )}
                </p>
              )}
              {selectedFollowDoctor && (followLocations.length>0||rowForm.followWorkplaces) && <div className="rounded-xl border border-teal-200 bg-teal-50 p-3"><label className="flex items-start gap-2 text-xs font-bold text-teal-900"><input type="checkbox" checked={rowForm.followWorkplaces} onChange={event=>setRowForm({...rowForm,followWorkplaces:event.target.checked,supervisors:rowForm.supervisors.map(item=>({...item,weekdays:selectedFollowDoctor?doctorAvailableDays(selectedFollowDoctor):item.weekdays}))})}/>{tr('المجموعة تتبع المشرف في جميع مستشفياته حسب أيام الدوام','Group follows the supervisor across all scheduled hospitals')}</label>{rowForm.followWorkplaces&&<div className="mt-2 space-y-1">{followLocations.map((location,index)=><div className="text-[11px] text-teal-800" key={index}>{ar?location.training_site?.name_ar:location.training_site?.name_en||location.training_site?.name_ar}: {location.days.filter(day=>day.status==='work').map(day=>dayLabel(day.day)).join('، ')}</div>)}</div>}</div>}
              {!rowForm.followWorkplaces && rowForm.supervisors.map((selected) => {
                const doctor = rowDoctors.find((item) => String(item.id) === selected.personId);
                const availableDays = doctor ? doctorAvailableDays(doctor) : [];
                return <div key={selected.personId} className="rounded-xl border border-emerald-200 bg-emerald-50 p-3">
                  <div className="text-xs font-black text-emerald-900">{ar ? doctor?.full_name_ar : doctor?.full_name_en || doctor?.full_name_ar}</div>
                  <div className="mt-2 flex flex-wrap gap-1.5">{weekdayCodes.map((day) => {
                    const available = availableDays.includes(day);
                    const active = selected.weekdays.includes(day);
                    const claimedByOther = rowForm.supervisors.some((item) => item.personId !== selected.personId && item.weekdays.includes(day));
                    const disabled = !available || (!active && claimedByOther);
                    return <button key={day} type="button" disabled={disabled} onClick={() => setRowForm({ ...rowForm, supervisors: rowForm.supervisors.map((item) => item.personId !== selected.personId ? item : { ...item, weekdays: active ? item.weekdays.filter((value) => value !== day) : [...item.weekdays, day] }) })} className={`rounded-lg border px-2.5 py-1 text-[11px] font-bold ${active ? "border-teal-600 bg-teal-600 text-white" : !disabled ? "border-slate-200 bg-white text-slate-600" : "cursor-not-allowed border-slate-100 bg-slate-100 text-slate-300"}`}>{weekdayText[day]}</button>;
                  })}</div>
                  {!selected.weekdays.length && <p className="mt-2 text-[11px] font-bold text-red-600">{tr("حدد يوم دوام واحداً على الأقل.", "Select at least one working day.")}</p>}
                </div>;
              })}
            </div>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2">
              <label>
                <span className="mb-1 block text-xs font-bold">
                  {tr("المستشفى", "Hospital")}
                </span>
                <select
                  required
                  className={inputClass}
                  value={rowForm.hospitalId}
                  onChange={(event) =>
                    setRowForm({ ...rowForm, hospitalId: event.target.value })
                  }
                >
                  <option value="">
                    {tr("اختر المستشفى", "Select hospital")}
                  </option>
                  {hospitals.map((hospital) => (
                    <option key={hospital.id} value={hospital.id}>
                      {ar
                        ? hospital.name_ar
                        : hospital.name_en || hospital.name_ar}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                <span className="mb-1 block text-xs font-bold">
                  {tr("اسم الشاغر", "Vacancy label")}
                </span>
                <input
                  required
                  className={inputClass}
                  value={rowForm.label}
                  onChange={(event) =>
                    setRowForm({ ...rowForm, label: event.target.value })
                  }
                  placeholder={tr("شاغر", "Vacancy")}
                />
              </label>
            </div>
          )}
          <div className="rounded-xl border border-teal-100 bg-teal-50 p-3 text-[11px] leading-5 text-teal-800">
            {tr(
              "اختر المستشفى أولاً، ثم اختر مشرفاً أو أكثر وحدد أيام دوام كل مشرف. لا يمكن إسناد اليوم نفسه لمشرفين داخل الصف الواحد.",
              "Select the hospital first, then choose one or more supervisors and set each supervisor's working days. The same day cannot be assigned to two supervisors in one row.",
            )}
          </div>
          <div className="flex justify-end gap-2 border-t pt-3">
            <Button
              type="button"
              variant="outline"
              onClick={() => setRowModal(false)}
            >
              {tr("إلغاء", "Cancel")}
            </Button>
            <Button
              type="submit"
              isLoading={saveRow.isPending}
              disabled={
                !rowForm.hospitalId ||
                (rowForm.row_type === "doctor" && (!rowForm.supervisors.length || rowForm.supervisors.some((item) => !item.weekdays.length)))
              }
            >
              {tr("حفظ الصف", "Save row")}
            </Button>
          </div>
        </form>
      </Modal>
    </div>
  );
}
