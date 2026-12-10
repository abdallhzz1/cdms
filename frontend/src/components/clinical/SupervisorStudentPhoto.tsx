import { ProfilePhotoLightbox } from '@/components/ui/ProfilePhotoLightbox';
import { studentName, type Student } from '@/pages/clinical/supervisorWorkspace';

export function SupervisorStudentPhoto({ student, ar }: { student: Student; ar: boolean }) {
  const name = studentName(student, ar);
  return <ProfilePhotoLightbox photoUrl={student.photo_url} name={name} subtitle={student.university_number} enlargeLabel={ar ? 'عرض صورة الطالب وخياراته' : 'View student photo and actions'} profileHref={`/students/${student.id}`} profileLabel={ar ? 'فتح ملف الطالب' : 'Open student profile'} noPhotoLabel={ar ? 'لا توجد صورة محفوظة لهذا الطالب.' : 'No photo is saved for this student.'} />;
}
