<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Student;
use App\Traits\ScopesByDepartmentAndLevel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StudentRegistrationStatusController extends Controller
{
    use ScopesByDepartmentAndLevel;

    public function preview(Request $request)
    {
        $data = $request->validate($this->rules());
        $students = $this->students($data['academic_level'])->get();

        return ApiResponse::success([
            'total_count' => $students->count(),
            'registered_count' => $students->where('academic_registration_status', 'registered')->count(),
            'unregistered_count' => $students->where('academic_registration_status', 'unregistered')->count(),
            'change_count' => $students->where('academic_registration_status', '!=', $data['status'])->count(),
            'version' => $this->version($request, $data, $students),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request)
    {
        $data = $request->validate([...$this->rules(), 'version' => ['required', 'string', 'size:64']]);
        $result = DB::transaction(function () use ($request, $data) {
            $students = $this->students($data['academic_level'])->lockForUpdate()->get();
            if (! hash_equals($this->version($request, $data, $students), $data['version'])) {
                throw ValidationException::withMessages(['version' => [__('student_registration.changed')]]);
            }
            $changed = $students->where('academic_registration_status', '!=', $data['status']);
            $operation = (string) Str::uuid();
            if ($changed->isNotEmpty()) {
                Student::whereIn('id', $changed->pluck('id'))->update(['academic_registration_status' => $data['status']]);
                $timestamp = now();
                $audit = $changed->map(fn (Student $student) => [
                    'user_id' => $request->user()->id,
                    'student_id' => $student->id,
                    'entity_type' => Student::class,
                    'entity_id' => $student->id,
                    'action' => 'student.academic_registration.changed',
                    'changes' => json_encode([
                        'old' => ['academic_registration_status' => $student->academic_registration_status],
                        'new' => ['academic_registration_status' => $data['status']],
                        'academic_level' => $data['academic_level'], 'operation_id' => $operation,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $timestamp, 'updated_at' => $timestamp,
                ]);
                foreach ($audit->chunk(200) as $chunk) {
                    AuditLog::insert($chunk->all());
                }
            }

            return ['updated_count' => $changed->count(), 'operation_id' => $operation];
        });

        return ApiResponse::success($result)->header('Cache-Control', 'no-store, private');
    }

    private function students(string $level)
    {
        return $this->applyStudentAccessScope(Student::query())->where('academic_level', $level)
            ->orderBy('id')->select('students.id', 'students.academic_registration_status');
    }

    private function rules(): array
    {
        return ['academic_level' => ['required', 'in:fourth,fifth,sixth'], 'status' => ['required', 'in:registered,unregistered']];
    }

    private function version(Request $request, array $data, Collection $students): string
    {
        return hash_hmac('sha256', json_encode([
            $request->user()->id, $data['academic_level'], $data['status'],
            $students->map(fn ($student) => [$student->id, $student->academic_registration_status])->all(),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
