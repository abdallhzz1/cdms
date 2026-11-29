<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AttendanceAbsenceNote;
use App\Services\AttendanceAbsenceNotes;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AttendanceAbsenceNoteController extends Controller
{
    public function index(Request $request, string $kind, int $record, AttendanceAbsenceNotes $service)
    {
        $service->record($kind, $record);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $notes = AttendanceAbsenceNote::where($service->field($kind), $record)->with('author:id,name')->latest('id')->paginate(10);

        return ApiResponse::success($notes->getCollection()->map(fn ($note) => $service->output($note)), null,
            ['current_page' => $notes->currentPage(), 'last_page' => $notes->lastPage(), 'total' => $notes->total()])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, string $kind, int $record, AttendanceAbsenceNotes $service)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        if (trim($data['body']) === '') {
            throw ValidationException::withMessages(['body' => [__('attendance_notes.required')]]);
        }
        if (array_diff(array_keys($request->all()), ['body'])) {
            throw ValidationException::withMessages(['body' => [__('attendance_notes.note_only')]]);
        }

        return ApiResponse::success($service->output($service->add($kind, $record, $data['body'], $request->user())), null, [], 201)->header('Cache-Control', 'no-store, private');
    }
}
