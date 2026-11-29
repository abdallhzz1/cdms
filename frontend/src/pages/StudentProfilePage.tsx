import { useEffect, useState, useRef } from 'react';
import { useParams, Link, useSearchParams } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { apiFetch, downloadApiFile, ApiError } from '@/api/client';
import { useI18n } from '@/i18n/I18nContext';
import { useAuth } from '@/auth/AuthContext';
import { LoadingState } from '@/components/ui/LoadingState';
import { ErrorState } from '@/components/ui/ErrorState';
import { Button } from '@/components/ui/Button';
import { buildStudentEditForm, buildStudentUpdatePayload, emptyStudentEditForm } from '@/features/students/studentEditModel';
import { StudentProfileNotes } from '@/features/students/StudentProfileNotes';
import '@/features/students/studentProfile.css';
import { StudentAcademicPanel, StudentClinicalPanel, StudentAttendancePanel, StudentAdvisingSummary, named, dateLabel, profileCard } from '@/features/students/StudentProfilePanels';
import { ChevronRight, Camera, GraduationCap, Building2, Clock, User, FolderOpen, FileText, Trash2, Plus, Download, Pencil, MessageSquare } from 'lucide-react';

type ProfileTab = 'overview' | 'academic' | 'clinical' | 'attendance' | 'documents' | 'notes';
interface StudentDoc { id: string; title: string; category: string; file_name: string; size_bytes: number; uploaded_at: string; uploaded_by?: string; download_url: string; is_policy_evidence?: boolean; policy_version?: string }
type RegistrationCycle = { id: number; academic_level: string; status: string; academic_year?: { code: string }; groups?: Array<{ name: string }> };
const action = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-700 disabled:opacity-40';
function Info({ label, children }: { label: string; children: React.ReactNode }) { return <div className="min-w-0 border-b border-slate-100 py-3 last:border-0"><dt className="text-xs text-slate-500">{label}</dt><dd className="mt-1 break-words text-sm font-semibold leading-7 text-slate-800">{children ?? '—'}</dd></div>; }
function generalStatusLabel(status: string, locale: string) { const labels: Record<string, [string, string]> = { active: ['منتظم','Active'], suspended: ['موقوف','Suspended'], on_leave: ['إجازة','On leave'], transferred: ['منتقل','Transferred'], graduated: ['متخرج','Graduated'], repeating: ['معيد للسنة','Repeating'], deferred: ['مؤجل','Deferred'] }; return labels[status]?.[locale === 'ar' ? 0 : 1] || status || '—'; }

export function StudentProfilePage() {
  const { id: studentId } = useParams<{ id: string }>();
  const [searchParams, setSearchParams] = useSearchParams();
  const { locale } = useI18n(); const ar = locale === 'ar';
  const { can } = useAuth(); const queryClient = useQueryClient(); const photoInputRef = useRef<HTMLInputElement>(null);
  const editDialogRef = useRef<HTMLDialogElement>(null); const documentDialogRef = useRef<HTMLDialogElement>(null);
  const [activeTab, setActiveTab] = useState<ProfileTab>('overview');
  const [isDocModalOpen, setIsDocModalOpen] = useState(false); const [newDocTitle, setNewDocTitle] = useState(''); const [newDocCategory, setNewDocCategory] = useState('other'); const [selectedDocFile, setSelectedDocFile] = useState<File | null>(null);
  const [documentDownloadError, setDocumentDownloadError] = useState(''); const [actionError, setActionError] = useState(''); const [success, setSuccess] = useState('');
  const [isEditModalOpen, setIsEditModalOpen] = useState(false); const [studentForm, setStudentForm] = useState(emptyStudentEditForm);
  const { data: student_data, isLoading, isError, refetch } = useQuery({ queryKey: ['student', studentId], queryFn: () => apiFetch<any>(`/students/${studentId}`), enabled: Boolean(studentId) && can('students.view') });
  const { data: registrationCycles = [] } = useQuery({ queryKey: ['group-registration-cycles', 'student-profile'], queryFn: () => apiFetch<RegistrationCycle[]>('/group-registration-cycles'), enabled: isEditModalOpen && can('students.update') && can('group_registration.view') });
  useEffect(() => { setActiveTab('overview'); setIsEditModalOpen(false); setIsDocModalOpen(false); setActionError(''); setSuccess(''); setDocumentDownloadError(''); setNewDocTitle(''); setSelectedDocFile(null); }, [studentId]);
  useEffect(() => {
    if (searchParams.get('edit') !== '1' || !student_data || !can('students.update')) return;
    setStudentForm(buildStudentEditForm(student_data.data || student_data)); setIsEditModalOpen(true);
    const nextParams = new URLSearchParams(searchParams); nextParams.delete('edit'); setSearchParams(nextParams, { replace: true });
  }, [can, searchParams, setSearchParams, student_data]);
  const errorText = (err: unknown) => err instanceof ApiError ? err.message : ar ? 'تعذر إكمال الطلب. حاول مجددًا.' : 'Could not complete the request. Please retry.';
  const refreshStudent = () => { void queryClient.invalidateQueries({ queryKey: ['student', studentId] }); void queryClient.invalidateQueries({ queryKey: ['directory', 'students'] }); };
  const updatePhotoMutation = useMutation({ mutationFn: (file: File) => { const body = new FormData(); body.append('photo', file); return apiFetch(`/students/${studentId}/photo`, { method: 'POST', body }); }, onMutate: () => { setActionError(''); setSuccess(''); }, onSuccess: refreshStudent, onError: err => setActionError(errorText(err)) });
  const uploadDocumentMutation = useMutation({ mutationFn: (body: FormData) => apiFetch(`/students/${studentId}/documents`, { method: 'POST', body }), onMutate: () => setActionError(''), onSuccess: () => { refreshStudent(); setIsDocModalOpen(false); setNewDocTitle(''); setNewDocCategory('other'); setSelectedDocFile(null); }, onError: err => setActionError(errorText(err)) });
  const deleteDocumentMutation = useMutation({ mutationFn: (documentId: string) => apiFetch(`/students/${studentId}/documents/${documentId}`, { method: 'DELETE' }), onMutate: () => setActionError(''), onSuccess: refreshStudent, onError: err => setActionError(errorText(err)) });
  const downloadDocumentMutation = useMutation({ mutationFn: (doc: StudentDoc) => downloadApiFile(doc.download_url, doc.file_name || doc.title), onMutate: () => setDocumentDownloadError(''), onError: err => setDocumentDownloadError(errorText(err)) });
  const updateStudentMutation = useMutation({ mutationFn: (body: any) => apiFetch(`/students/${studentId}`, { method: 'PUT', body }), onMutate: () => { setActionError(''); setSuccess(''); }, onSuccess: () => { refreshStudent(); void queryClient.invalidateQueries({ queryKey: ['early-warning-students-list'] }); void queryClient.invalidateQueries({ queryKey: ['students-for-assignment'] }); setIsEditModalOpen(false); setSuccess(ar ? 'تم حفظ بيانات الطالب.' : 'Student details saved.'); }, onError: err => setActionError(errorText(err)) });
  useEffect(() => {
    const dialog = isEditModalOpen ? editDialogRef.current : isDocModalOpen ? documentDialogRef.current : null;
    if (!dialog) return;
    const previousOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden'; dialog.showModal();
    return () => { dialog.close(); document.body.style.overflow = previousOverflow; };
  }, [isEditModalOpen, isDocModalOpen]);
  const handlePhotoUpload = (e: React.ChangeEvent<HTMLInputElement>) => { const file = e.target.files?.[0]; if (!file) return; if (file.size > 2 * 1024 * 1024) { setActionError(ar ? 'حجم الصورة يجب ألا يتجاوز 2MB.' : 'Photo must not exceed 2MB.'); return; } updatePhotoMutation.mutate(file); e.target.value = ''; };
  const handleOpenEditModal = () => { setActionError(''); setStudentForm(buildStudentEditForm(student)); setIsEditModalOpen(true); };
  const handleEditFormSubmit = (e: React.FormEvent) => { e.preventDefault(); updateStudentMutation.mutate(buildStudentUpdatePayload(studentForm)); };
  const handleUploadDocument = (e: React.FormEvent) => {
    e.preventDefault(); if (!newDocTitle.trim() || !selectedDocFile) return;
    if (selectedDocFile.size > 10 * 1024 * 1024) { setActionError(ar ? 'حجم الملف يجب ألا يتجاوز 10MB.' : 'File must not exceed 10MB.'); return; }
    const body = new FormData(); body.append('title', newDocTitle.trim()); body.append('category', newDocCategory); body.append('file', selectedDocFile); uploadDocumentMutation.mutate(body);
  };
  const handleDeleteDoc = (docId: string) => { if (window.confirm(ar ? 'هل تريد حذف هذا الملف؟' : 'Delete this file?')) deleteDocumentMutation.mutate(docId); };
  if (isLoading) return <LoadingState />;
  if (isError || !student_data) return <ErrorState onRetry={() => refetch()} />;
  const student = student_data.data || student_data;
  const documents: StudentDoc[] = Array.isArray(student.documents) ? student.documents : [];
  const name = ar ? student.full_name_ar : student.full_name_en || student.full_name_ar;
  const email = student.resolved_university_email || student.university_email;
  const mainGroup = student.registration_main_group || student.current_group_name;
  const subgroup = !student.registration_main_group || student.registration_main_group === student.current_group_name ? student.current_subgroup_name : null;
  const editableRegistrationCycles = registrationCycles.filter(cycle => cycle.status !== 'archived' && cycle.academic_level === studentForm.academic_level);
  const selectedRegistrationCycle = editableRegistrationCycles.find(cycle => String(cycle.id) === studentForm.group_registration_cycle_id);
  const level = ({ first: ar ? 'السنة الأولى' : 'Year 1', second: ar ? 'السنة الثانية' : 'Year 2', third: ar ? 'السنة الثالثة' : 'Year 3', fourth: ar ? 'السنة الرابعة' : 'Year 4', fifth: ar ? 'السنة الخامسة' : 'Year 5', sixth: ar ? 'السنة السادسة' : 'Year 6' } as Record<string,string>)[student.academic_level] || student.academic_level || '—';
  const tabs = [
    { key: 'overview', label: ar ? 'البيانات' : 'Details', icon: User },
    { key: 'academic', label: ar ? 'المساقات' : 'Courses', icon: GraduationCap },
    ...(can('distribution.view') ? [{ key: 'clinical', label: ar ? 'التدريب' : 'Training', icon: Building2 }] : []),
    ...(can('attendance.review') ? [{ key: 'attendance', label: ar ? 'الحضور' : 'Attendance', icon: Clock }] : []),
    { key: 'documents', label: ar ? 'الملفات' : 'Documents', icon: FolderOpen },
    { key: 'notes', label: ar ? 'الملاحظات' : 'Notes', icon: MessageSquare },
  ];
  const currentTab = tabs.find(tab => tab.key === activeTab)?.key || 'overview';
  return (<div dir={ar ? 'rtl' : 'ltr'} className="student-profile @container mx-auto min-w-0 max-w-6xl space-y-4 pb-8 text-slate-900 [&_input]:text-base [&_select]:text-base [&_textarea]:text-base [&_button]:min-h-11">
    <Link to="/directory" className="inline-flex min-h-11 items-center gap-1 text-sm font-semibold text-slate-500 hover:text-teal-800"><ChevronRight className="h-4 w-4 ltr:rotate-180" />{ar ? 'دليل الطلبة' : 'Student directory'}</Link>
    <header className={`${profileCard} flex flex-wrap items-start gap-3 sm:gap-4`}>
      <div className="relative shrink-0"><input type="file" ref={photoInputRef} accept="image/jpeg,image/png,image/webp" onChange={handlePhotoUpload} className="hidden" aria-label={ar ? 'صورة الطالب' : 'Student photo'} /><div className="flex h-16 w-16 items-center justify-center overflow-hidden rounded-2xl bg-teal-50 text-2xl font-bold text-teal-800 sm:h-24 sm:w-24">{student.photo_url ? <img src={student.photo_url} alt={name} className="h-full w-full object-cover" /> : String(name || '').slice(0,1)}</div>{can('students.update') && <button type="button" aria-label={ar ? 'تغيير صورة الطالب' : 'Change student photo'} disabled={updatePhotoMutation.isPending} onClick={() => photoInputRef.current?.click()} className="absolute -bottom-2 -end-2 flex h-11 w-11 items-center justify-center rounded-full border-2 border-white bg-teal-800 text-white disabled:opacity-50"><Camera className="h-4 w-4" /></button>}</div>
      <div className="min-w-0 flex-1 basis-32"><h1 className="break-words text-xl font-bold leading-8 sm:text-2xl">{name}</h1>{ar && student.full_name_en && <p dir="ltr" className="mt-1 break-words text-end text-sm text-slate-500">{student.full_name_en}</p>}<p className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-slate-600"><bdi dir="ltr" className="font-bold text-teal-800">{student.university_number}</bdi><span>{level}</span>{student.batch_year != null && <span>{ar ? 'دفعة ' : 'Batch '}{student.batch_year}</span>}{mainGroup && <bdi className="rounded-lg bg-slate-100 px-2 py-1 text-xs font-bold">{[mainGroup,subgroup].filter(Boolean).join(' / ')}</bdi>}</p><div className="mt-2 flex flex-wrap gap-2 text-xs"><span className="rounded-lg bg-slate-100 px-2 py-1.5 text-slate-700">{generalStatusLabel(student.registration_status,locale)}</span>{student.academic_registration_status && <span className="rounded-lg bg-teal-50 px-2 py-1.5 text-teal-800">{student.academic_registration_status === 'registered' ? (ar ? 'مسجل أكاديميًا' : 'Academically registered') : (ar ? 'غير مسجل أكاديميًا' : 'Not academically registered')}</span>}</div></div>
      {can('students.update') && <button type="button" onClick={handleOpenEditModal} aria-label={ar ? 'تعديل بيانات الطالب' : 'Edit profile'} title={ar ? 'تعديل بيانات الطالب' : 'Edit profile'} className={`${action} ms-auto min-w-11`}><Pencil className="h-4 w-4" /><span className="hidden @xl:inline">{ar ? 'تعديل بيانات الطالب' : 'Edit profile'}</span></button>}
    </header>
    {actionError && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm leading-6 text-red-700">{actionError}</p>}{success && <p role="status" className="rounded-xl bg-teal-50 p-3 text-sm text-teal-800">{success}</p>}
    <div role="tablist" aria-label={ar ? 'أقسام بروفايل الطالب' : 'Student profile sections'} className="grid grid-cols-3 gap-1 rounded-2xl border border-slate-200 bg-white p-1.5 @3xl:flex">{tabs.map(tab => { const Icon=tab.icon; return <button key={tab.key} type="button" id={`profile-tab-${tab.key}`} aria-controls={`profile-panel-${tab.key}`} role="tab" aria-selected={currentTab === tab.key} onClick={() => { setActiveTab(tab.key as ProfileTab); setSuccess(''); }} className={`flex min-h-12 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-xl px-2 text-xs font-bold sm:text-sm ${currentTab === tab.key ? 'bg-teal-800 text-white' : 'text-slate-600 hover:bg-slate-50'}`}><Icon className="h-4 w-4 shrink-0" /><span>{tab.label}</span></button>; })}</div>
    <div role="tabpanel" id={`profile-panel-${currentTab}`} aria-labelledby={`profile-tab-${currentTab}`} className="min-w-0">
      {currentTab === 'overview' && <div className="space-y-4"><div className="grid gap-4 @3xl:grid-cols-2">
        <section className={profileCard}><h2 className="text-base font-bold">{ar ? 'البيانات الشخصية والتواصل' : 'Personal and contact details'}</h2><dl className="mt-2 grid gap-x-5 sm:grid-cols-2"><Info label={ar ? 'البريد الجامعي' : 'University email'}><bdi dir="ltr" className="break-all">{email || '—'}</bdi></Info><Info label={ar ? 'الهاتف' : 'Phone'}><bdi dir="ltr">{student.phone || '—'}</bdi></Info><Info label={ar ? 'الجنس' : 'Gender'}>{student.gender === 'male' ? (ar ? 'ذكر' : 'Male') : student.gender === 'female' ? (ar ? 'أنثى' : 'Female') : '—'}</Info><Info label={ar ? 'المدينة' : 'City'}>{student.city || '—'}</Info></dl><details className="mt-3 rounded-xl bg-slate-50 px-3"><summary className="cursor-pointer py-3 text-sm font-semibold text-slate-600">{ar ? 'بيانات إضافية' : 'Additional details'}</summary><dl className="grid gap-x-4 sm:grid-cols-2"><Info label={ar ? 'تاريخ الميلاد' : 'Date of birth'}>{dateLabel(student.date_of_birth,ar)}</Info><Info label={ar ? 'رقم الهوية' : 'National ID'}><bdi>{student.national_id || '—'}</bdi></Info><Info label={ar ? 'هاتف ولي الأمر' : 'Guardian phone'}><bdi dir="ltr">{student.guardian_phone || '—'}</bdi></Info><Info label={ar ? 'الخطة الدراسية' : 'Study plan'}>{student.study_plan_code || '—'}</Info></dl></details></section>
        <section className={profileCard}><h2 className="text-base font-bold">{ar ? 'البيانات الأكاديمية المسجلة' : 'Recorded academic details'}</h2><dl className="mt-2 grid grid-cols-2 gap-x-5"><Info label={ar ? 'العام الأكاديمي' : 'Academic year'}><bdi>{student.academic_year?.code || '—'}</bdi></Info><Info label={ar ? 'المرشد الأكاديمي' : 'Academic advisor'}>{student.academic_advisor ? named(student.academic_advisor,ar) : (ar ? 'لم يُعيّن' : 'Not assigned')}</Info><Info label={ar ? 'المعدل التراكمي المسجل' : 'Recorded GPA'}><bdi dir="ltr">{student.gpa != null ? `${student.gpa}%` : '—'}</bdi></Info><Info label={ar ? 'الساعات المجتازة' : 'Passed credit hours'}>{student.credit_hours_passed ?? '—'}</Info><Info label={ar ? 'الإنذارات الأكاديمية المسجلة' : 'Recorded academic warnings'}>{student.warning_count ?? '—'}</Info><Info label={ar ? 'تاريخ آخر إنذار' : 'Last warning date'}>{dateLabel(student.last_warning_date,ar)}</Info></dl></section>
      </div>{can('advising.view') && <StudentAdvisingSummary key={studentId} studentId={studentId!} />}</div>}
      {currentTab === 'academic' && <StudentAcademicPanel key={studentId} studentId={studentId!} />}
      {currentTab === 'clinical' && can('distribution.view') && <StudentClinicalPanel key={studentId} studentId={studentId!} />}
      {currentTab === 'attendance' && can('attendance.review') && <StudentAttendancePanel key={studentId} studentId={studentId!} />}
      {currentTab === 'notes' && <StudentProfileNotes key={studentId} studentId={studentId!} legacyNote={student.notes} />}
      {currentTab === 'documents' && <section className={`${profileCard} space-y-4`}><header className="flex flex-wrap items-center justify-between gap-3"><h2 className="text-base font-bold">{ar ? 'ملفات الطالب' : 'Student documents'}</h2>{can('students.update') && <Button onClick={() => { setActionError(''); setIsDocModalOpen(true); }} className="min-h-11 gap-2"><Plus className="h-4 w-4" />{ar ? 'إضافة ملف' : 'Upload document'}</Button>}</header>{documentDownloadError && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-700">{documentDownloadError}</p>}{!documents.length ? <p className="py-6 text-center text-sm text-slate-500">{ar ? 'لا توجد ملفات مرفوعة لهذا الطالب.' : 'No documents uploaded for this student.'}</p> : <div className="grid gap-3 @3xl:grid-cols-2">{documents.map(doc => <article key={doc.id} className="flex min-w-0 flex-wrap items-start gap-3 rounded-xl border border-slate-200 p-4"><FileText className="mt-1 h-5 w-5 shrink-0 text-teal-800" /><div className="min-w-0 flex-1 basis-40"><h3 className="break-words text-sm font-bold">{doc.title}</h3><p dir="auto" className="mt-1 break-all text-xs text-slate-500">{doc.file_name}</p><p className="mt-1 text-xs leading-6 text-slate-500"><time dateTime={doc.uploaded_at}>{dateLabel(doc.uploaded_at,ar,false)}</time>{doc.size_bytes > 0 ? ` · ${(doc.size_bytes / (doc.size_bytes < 1048576 ? 1024 : 1048576)).toFixed(1)} ${doc.size_bytes < 1048576 ? 'KB' : 'MB'}` : ''}{doc.uploaded_by ? ` · ${doc.uploaded_by}` : ''}</p>{doc.is_policy_evidence && <p className="mt-1 text-xs text-teal-800">{ar ? 'نسخة موقعة محفوظة' : 'Retained signed copy'}{doc.policy_version ? ` · ${doc.policy_version}` : ''}</p>}</div><div className="flex gap-1">{doc.download_url && <button type="button" onClick={() => downloadDocumentMutation.mutate(doc)} disabled={downloadDocumentMutation.isPending} aria-label={ar ? `تنزيل ${doc.title}` : `Download ${doc.title}`} className="flex h-11 w-11 items-center justify-center rounded-xl border border-slate-200 text-teal-800 disabled:opacity-50"><Download className="h-4 w-4" /></button>}{can('students.update') && !doc.is_policy_evidence && <button type="button" onClick={() => handleDeleteDoc(doc.id)} disabled={deleteDocumentMutation.isPending} aria-label={ar ? `حذف ${doc.title}` : `Delete ${doc.title}`} className="flex h-11 w-11 items-center justify-center rounded-xl border border-slate-200 text-red-700 disabled:opacity-50"><Trash2 className="h-4 w-4" /></button>}</div></article>)}</div>}</section>}
    </div>
      {/* Edit Student Modal for Admin Assistant / Admins */}
      {isEditModalOpen && (
        <dialog ref={editDialogRef} aria-label={ar ? 'تعديل بيانات الطالب' : 'Edit Student'} onCancel={e => { e.preventDefault(); setIsEditModalOpen(false); }} className="fixed inset-0 m-0 h-dvh max-h-none w-screen max-w-none items-center justify-center border-0 bg-transparent p-3 backdrop:bg-slate-900/30 open:flex sm:p-5">
          <div className="flex max-h-[92vh] w-full max-w-2xl flex-col overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-2xl">
            <div className="flex items-center justify-between border-b border-slate-100 bg-slate-50/70 px-5 py-4 sm:px-6">
              <div>
                <h3 className="flex items-center gap-2 text-base font-black text-slate-800">
                  <Pencil className="h-4 w-4 text-teal-600" />
                  <span>{locale === 'ar' ? 'تعديل بيانات الطالب' : 'Edit Student'}</span>
                </h3>
                <p className="mt-1 text-xs text-slate-500">{name} · {student.university_number}</p>
              </div>
              <button type="button" aria-label={locale === 'ar' ? 'إغلاق' : 'Close'} onClick={() => setIsEditModalOpen(false)} className="min-h-11 min-w-11 rounded-xl p-2 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
            </div>

            <form onSubmit={handleEditFormSubmit} className="overflow-y-auto">
              {actionError && <p role="alert" className="m-4 rounded-xl bg-red-50 p-3 text-sm text-red-700">{actionError}</p>}
              <div className="space-y-5 p-5 sm:p-6">
                <section className="space-y-3">
                  <h4 className="text-xs font-black text-slate-500">{locale === 'ar' ? 'البيانات الأساسية' : 'Basic information'}</h4>
                  <div className="grid gap-3 sm:grid-cols-2">
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'الاسم بالعربية *' : 'Arabic name *'}<input required value={studentForm.full_name_ar} onChange={e => setStudentForm({...studentForm, full_name_ar:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-medium focus:border-teal-500 focus:ring-2 focus:ring-teal-500/20" /></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'الاسم بالإنجليزية' : 'English name'}<input value={studentForm.full_name_en} onChange={e => setStudentForm({...studentForm, full_name_en:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-medium focus:border-teal-500 focus:ring-2 focus:ring-teal-500/20" /></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'الرقم الجامعي *' : 'University ID *'}<input required value={studentForm.university_number} onChange={e => setStudentForm({...studentForm, university_number:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 font-mono text-sm font-bold focus:border-teal-500 focus:ring-2 focus:ring-teal-500/20" /></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'الجنس' : 'Gender'}<select value={studentForm.gender} onChange={e => setStudentForm({...studentForm, gender:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm"><option value="">{locale === 'ar' ? 'غير محدد' : 'Unspecified'}</option><option value="male">{locale === 'ar' ? 'ذكر' : 'Male'}</option><option value="female">{locale === 'ar' ? 'أنثى' : 'Female'}</option></select></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'البريد الجامعي' : 'University email'}<input type="email" placeholder={`${studentForm.university_number || '22011001'}@students.hebron.edu`} value={studentForm.university_email} onChange={e => setStudentForm({...studentForm, university_email:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:border-teal-500 focus:ring-2 focus:ring-teal-500/20" /></label>
                  </div>
                </section>

                <section className="space-y-3 border-t border-slate-100 pt-5">
                  <h4 className="text-xs font-black text-slate-500">{locale === 'ar' ? 'الوضع الأكاديمي' : 'Academic status'}</h4>
                  <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <label className="space-y-1 text-xs font-bold text-slate-700">{ar ? 'السنة الدراسية' : 'Academic level'}<select value={studentForm.academic_level} onChange={e => setStudentForm({...studentForm, academic_level:e.target.value, group_registration_cycle_id:'', main_group_code:''})} className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm"><option value="first">{ar ? 'الأولى' : '1st Year'}</option><option value="second">{ar ? 'الثانية' : '2nd Year'}</option><option value="third">{ar ? 'الثالثة' : '3rd Year'}</option><option value="fourth">{locale==='ar'?'الرابعة':'4th Year'}</option><option value="fifth">{locale==='ar'?'الخامسة':'5th Year'}</option><option value="sixth">{locale==='ar'?'السادسة':'6th Year'}</option></select></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'سنة الدفعة' : 'Batch year'}<input type="number" value={studentForm.batch_year} onChange={e => setStudentForm({...studentForm, batch_year:e.target.value === '' ? '' : Number(e.target.value)})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm" /></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'حالة الطالب' : 'Student status'}<select value={studentForm.registration_status} onChange={e => setStudentForm({...studentForm, registration_status:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm"><option value="active">{locale==='ar'?'منتظم':'Active'}</option><option value="deferred">{locale==='ar'?'مؤجل':'Deferred'}</option><option value="suspended">{locale==='ar'?'موقوف':'Suspended'}</option><option value="on_leave">{locale==='ar'?'إجازة':'On leave'}</option><option value="transferred">{locale==='ar'?'منتقل':'Transferred'}</option><option value="repeating">{locale==='ar'?'معيد للسنة':'Repeating'}</option><option value="graduated">{locale==='ar'?'متخرج':'Graduated'}</option></select></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'التسجيل الأكاديمي' : 'Academic registration'}<select value={studentForm.academic_registration_status} onChange={e => setStudentForm({...studentForm, academic_registration_status:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm"><option value="registered">{locale==='ar'?'مسجل':'Registered'}</option><option value="unregistered">{locale==='ar'?'غير مسجل':'Unregistered'}</option></select></label>
                  </div>

                  {can('group_registration.view') && (
                    <div className="grid gap-3 rounded-2xl border border-teal-100 bg-teal-50/50 p-3 sm:grid-cols-2">
                      <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'دورة التسجيل' : 'Registration cycle'}<select value={studentForm.group_registration_cycle_id} onChange={e => setStudentForm({...studentForm, group_registration_cycle_id:e.target.value, main_group_code:''})} className="mt-1 w-full rounded-xl border border-teal-200 bg-white px-3 py-2.5 text-sm"><option value="">{locale==='ar'?'بدون دورة':'No cycle'}</option>{editableRegistrationCycles.map(cycle=><option key={cycle.id} value={cycle.id}>{cycle.academic_year?.code || `#${cycle.id}`}</option>)}</select></label>
                      <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'المجموعة الرئيسية' : 'Main group'}<select disabled={!studentForm.group_registration_cycle_id} value={studentForm.main_group_code} onChange={e => setStudentForm({...studentForm, main_group_code:e.target.value})} className="mt-1 w-full rounded-xl border border-teal-200 bg-white px-3 py-2.5 text-sm disabled:bg-slate-100"><option value="">{locale==='ar'?'اختر المجموعة':'Select group'}</option>{selectedRegistrationCycle?.groups?.map(group=><option key={group.name} value={group.name}>{group.name}</option>)}</select></label>
                    </div>
                  )}
                </section>

                <section className="space-y-3 border-t border-slate-100 pt-5">
                  <h4 className="text-xs font-black text-slate-500">{locale === 'ar' ? 'التواصل والمتابعة' : 'Contact & follow-up'}</h4>
                  <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'رقم الهاتف' : 'Phone'}<input type="tel" value={studentForm.phone} onChange={e => setStudentForm({...studentForm, phone:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 font-mono text-sm" /></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'المعدل %' : 'GPA %'}<input type="number" min="0" max="100" step="0.01" value={studentForm.gpa} onChange={e => setStudentForm({...studentForm, gpa:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm" /></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'الإنذارات' : 'Warnings'}<input type="number" min="0" max="10" value={studentForm.warning_count} onChange={e => setStudentForm({...studentForm, warning_count:Number(e.target.value)})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm" /></label>
                    <label className="space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'الساعات المجتازة' : 'Passed hours'}<input type="number" min="0" max="500" value={studentForm.credit_hours_passed} onChange={e => setStudentForm({...studentForm, credit_hours_passed:e.target.value})} className="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm" /></label>
                  </div>
                  <label className="block space-y-1 text-xs font-bold text-slate-700">{locale === 'ar' ? 'الملاحظة العامة في بيانات الطالب' : 'General note from the student record'}<textarea rows={3} maxLength={2000} value={studentForm.notes} onChange={e => setStudentForm({...studentForm, notes:e.target.value})} className="mt-1 w-full resize-none rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-medium" /></label>
                </section>
              </div>

              <div className="flex justify-end gap-2 border-t border-slate-100 bg-white px-5 py-4 sm:px-6">
                <button
                  type="button"
                  onClick={() => setIsEditModalOpen(false)}
                  className="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
                >
                  {locale === 'ar' ? 'إلغاء' : 'Cancel'}
                </button>
                <button
                  type="submit"
                  disabled={updateStudentMutation.isPending}
                  className="rounded-xl bg-teal-600 px-5 py-2 text-xs font-bold text-white shadow-sm hover:bg-teal-700 disabled:opacity-60"
                >
                  {updateStudentMutation.isPending ? (locale === 'ar' ? 'جاري الحفظ...' : 'Saving...') : (locale === 'ar' ? 'حفظ التغييرات' : 'Save Changes')}
                </button>
              </div>
            </form>
          </div>
        </dialog>
      )}

      {/* Upload Document Modal */}
      {isDocModalOpen && (
        <dialog ref={documentDialogRef} aria-label={ar ? 'إضافة ملف للطالب' : 'Upload student document'} onCancel={e => { e.preventDefault(); setIsDocModalOpen(false); }} className="fixed inset-0 m-0 h-dvh max-h-none w-screen max-w-none items-center justify-center border-0 bg-transparent p-3 backdrop:bg-slate-900/30 open:flex sm:p-5">
          <div className="max-h-[calc(100dvh-2rem)] w-full max-w-md space-y-4 overflow-y-auto rounded-2xl border border-slate-200 bg-white p-4 shadow-xl sm:p-5">
            <div className="flex items-center justify-between border-b border-slate-100 pb-3">
              <h3 className="font-bold text-sm text-slate-800">
                {locale === 'ar' ? 'إرفاق وثيقة جديدة للطالب' : 'Upload Student Document'}
              </h3>
              <button type="button" aria-label={ar ? 'إغلاق' : 'Close'} onClick={() => setIsDocModalOpen(false)} className="min-w-11 rounded-xl text-slate-400 hover:text-slate-600 text-xs font-bold cursor-pointer">
                ✕
              </button>
            </div>

            <form onSubmit={handleUploadDocument} className="space-y-3 text-xs">
              {actionError && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-700">{actionError}</p>}
              <div>
                <label htmlFor="profile-document-title" className="block font-semibold text-slate-700 mb-1">{ar ? 'عنوان الملف' : 'Document title'}</label>
                <input
                  id="profile-document-title"
                  required
                  type="text"
                  placeholder={locale === 'ar' ? 'مثال: التعهد السريري / وثيقة التأمين الصحي' : 'Doc Title'}
                  value={newDocTitle}
                  onChange={(e) => setNewDocTitle(e.target.value)}
                  className="w-full rounded-xl border border-slate-200 p-2.5 font-medium"
                />
              </div>

              <div>
                <label htmlFor="profile-document-category" className="block font-semibold text-slate-700 mb-1">{ar ? 'تصنيف الملف' : 'Category'}</label>
                <select id="profile-document-category"
                  value={newDocCategory}
                  onChange={(e) => setNewDocCategory(e.target.value)}
                  className="w-full rounded-xl border border-slate-200 p-2.5 font-medium bg-white cursor-pointer"
                >
                  <option value="clinical_pledge">{locale === 'ar' ? 'تعهد تدريب سريري' : 'Clinical Pledge'}</option>
                  <option value="insurance">{locale === 'ar' ? 'تأمين صحي بالمستشفى' : 'Health Insurance'}</option>
                  <option value="medical_report">{locale === 'ar' ? 'تقرير طبي' : 'Medical Report'}</option>
                  <option value="other">{locale === 'ar' ? 'وثيقة أخرى' : 'Other'}</option>
                </select>
              </div>

              <div>
                <label htmlFor="profile-document-file" className="block font-semibold text-slate-700 mb-1">{ar ? 'الملف (حتى 10MB)' : 'File (up to 10MB)'}</label>
                <input id="profile-document-file"
                  type="file"
                  required
                  accept="image/jpeg,image/png,image/webp,application/pdf,.doc,.docx,.xls,.xlsx"
                  onChange={(e) => setSelectedDocFile(e.target.files?.[0] || null)}
                  className="w-full rounded-xl border border-slate-200 p-2 font-medium"
                />
              </div>

              <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
                <button
                  type="button"
                  onClick={() => setIsDocModalOpen(false)}
                  className="px-3.5 py-1.5 rounded-xl border border-slate-200 font-semibold text-slate-600"
                >
                  {locale === 'ar' ? 'إلغاء' : 'Cancel'}
                </button>
                <button
                  type="submit"
                  disabled={uploadDocumentMutation.isPending}
                  className="px-4 py-1.5 rounded-xl bg-teal-600 text-white font-bold"
                >
                  {uploadDocumentMutation.isPending ? (locale === 'ar' ? 'جاري الرفع...' : 'Uploading...') : (locale === 'ar' ? 'حفظ وإرفاق' : 'Save Document')}
                </button>
              </div>
            </form>
          </div>
        </dialog>
      )}

    </div>
  );
}
