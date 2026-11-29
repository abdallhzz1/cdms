<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\StudentProfileNote;
use App\Traits\ScopesByDepartmentAndLevel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentProfileNoteController extends Controller
{
    use ScopesByDepartmentAndLevel;

    private function version(StudentProfileNote $note): string
    {
        return hash('sha256', $note->id.'|'.$note->body.'|'.$note->updated_at?->toISOString());
    }

    private function output(StudentProfileNote $note): array
    {
        $note->loadMissing('author:id,name', 'editor:id,name');

        return ['id' => $note->id, 'body' => $note->body, 'author' => $note->author?->name, 'editor' => $note->editor?->name,
            'created_at' => $note->created_at?->toISOString(), 'updated_at' => $note->updated_at?->toISOString(), 'version' => $this->version($note)];
    }

    private function audit(Request $request, StudentProfileNote $note, string $action): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'student_id' => $note->student_id, 'entity_type' => 'student_profile_note', 'entity_id' => $note->id, 'action' => 'student_profile_note.'.$action, 'changes' => ['student_id' => $note->student_id]]);
    }

    public function index(Request $request, Student $student)
    {
        $this->authorizeStudentAccess($student);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $notes = StudentProfileNote::where('student_id', $student->id)->with('author:id,name', 'editor:id,name')->latest('id')->paginate(10);

        return ApiResponse::success($notes->getCollection()->map(fn ($n) => $this->output($n)), null, ['current_page' => $notes->currentPage(), 'last_page' => $notes->lastPage(), 'total' => $notes->total()])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, Student $student)
    {
        $this->authorizeStudentAccess($student);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $body = trim($data['body']);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => [__('student_profile.note_required')]]);
        }
        $note = DB::transaction(function () use ($request, $student, $body) {
            $note = StudentProfileNote::create(['student_id' => $student->id, 'body' => $body, 'created_by' => $request->user()->id]);
            $this->audit($request, $note, 'created');

            return $note->refresh();
        });

        return ApiResponse::success($this->output($note), null, [], 201)->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, Student $student, int $note)
    {
        $this->authorizeStudentAccess($student);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'version' => ['required', 'string', 'size:64']]);
        if (trim($data['body']) === '') {
            throw ValidationException::withMessages(['body' => [__('student_profile.note_required')]]);
        }
        $record = DB::transaction(function () use ($request, $student, $note, $data) {
            $record = StudentProfileNote::where('student_id', $student->id)->lockForUpdate()->findOrFail($note);
            if (! hash_equals($this->version($record), $data['version'])) {
                throw ValidationException::withMessages(['version' => [__('student_profile.note_changed')]]);
            }
            $record->update(['body' => trim($data['body']), 'updated_by' => $request->user()->id]);
            $this->audit($request, $record, 'updated');

            return $record->refresh();
        });

        return ApiResponse::success($this->output($record))->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, Student $student, int $note)
    {
        $this->authorizeStudentAccess($student);
        $data = $request->validate(['version' => ['required', 'string', 'size:64']]);
        DB::transaction(function () use ($request, $student, $note, $data) {
            $record = StudentProfileNote::where('student_id', $student->id)->lockForUpdate()->findOrFail($note);
            if (! hash_equals($this->version($record), $data['version'])) {
                throw ValidationException::withMessages(['version' => [__('student_profile.note_changed')]]);
            }
            $record->delete();
            $this->audit($request, $record, 'deleted');
        });

        return ApiResponse::success(null);
    }
}
