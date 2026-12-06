<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\{AuditLog, StudentEvent, StudentEventAttendance};
use App\Services\SimpleEventDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PublicSimpleEventAttendanceController extends Controller
{
    public function show(Request $request, string $publicId, SimpleEventDevice $devices)
    {
        $event = $this->event($publicId);
        $device = $devices->read($request) ?? Str::random(64);
        $claim = DB::table('simple_event_device_claims as claims')
            ->join('student_event_attendances as attendance', 'attendance.id', '=', 'claims.attendance_id')
            ->where('claims.student_event_id', $event->id)->where('claims.device_hash', $devices->hash($device))->first(['attendance.voided_at']);
        return ApiResponse::success($event->only(['title_ar', 'title_en', 'location_ar', 'location_en', 'starts_at', 'ends_at', 'check_in_enabled'])
            + ['device_status' => $claim ? ($claim->voided_at ? 'voided' : 'registered') : 'available'])
            ->cookie($devices->cookie($request, $device));
    }

    public static function digits(string $value): string
    {
        return strtr($value, array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')));
    }

    public static function phone(string $value): string
    {
        $phone = preg_replace('/[\s().-]+/u', '', self::digits(trim($value)));
        if (str_starts_with($phone, '00')) $phone = '+'.substr($phone, 2);
        // Equivalent local Palestinian mobile and international formats share one attendance record.
        if (preg_match('/^0(5[69][0-9]{7})$/', $phone, $match)) $phone = '+970'.$match[1];
        if (preg_match('/^9705[69][0-9]{7}$/', $phone)) $phone = '+'.$phone;
        return $phone;
    }

    public function store(Request $request, string $publicId, SimpleEventDevice $devices)
    {
        $event = $this->event($publicId);
        $request->merge([
            'name' => is_string($request->input('name')) ? Str::squish($request->input('name')) : $request->input('name'),
            'university_number' => is_string($request->input('university_number')) ? self::digits(trim($request->input('university_number'))) : $request->input('university_number'),
            'phone' => is_string($request->input('phone')) ? self::phone($request->input('phone')) : $request->input('phone'),
        ]);
        $data = $request->validate([
            'attendee_type' => ['required', Rule::in(['student', 'guest', 'staff'])],
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'university_number' => ['required_if:attendee_type,student', 'prohibited_if:attendee_type,guest,staff', 'nullable', 'string', 'regex:/^[0-9]{4,20}$/'],
            'academic_level' => ['required_if:attendee_type,student', 'prohibited_if:attendee_type,guest,staff', 'nullable', Rule::in(['first', 'second', 'third', 'fourth', 'fifth', 'sixth'])],
            'phone' => ['required_if:attendee_type,guest,staff', 'prohibited_if:attendee_type,student', 'nullable', 'string', 'regex:/^\+?[0-9]{7,15}$/'],
            'workplace' => ['prohibited_if:attendee_type,student', 'nullable', 'string', 'max:255'],
        ]);
        $device = $devices->read($request);
        if (! $device) throw ValidationException::withMessages(['device' => [__('student_events.device_required')]]);
        $deviceHash = $devices->hash($device);
        $already = DB::transaction(function () use ($event, $data, $deviceHash) {
            // The same lock as close/archive/delete serializes duplicate scans and the event's state changes.
            $locked = StudentEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->attendance_mode !== 'simple' || $locked->status !== 'published' || ! $locked->check_in_enabled)
                throw ValidationException::withMessages(['event' => [__('student_events.window_closed')]]);
            $student = $data['attendee_type'] === 'student';
            $claim = DB::table('simple_event_device_claims')->where('student_event_id', $locked->id)->where('device_hash', $deviceHash)->lockForUpdate()->first();
            if ($claim) {
                $registered = StudentEventAttendance::whereKey($claim->attendance_id)->lockForUpdate()->firstOrFail();
                if ($registered->voided_at) throw ValidationException::withMessages(['event' => [__('student_events.registration_voided')]]);
                $samePerson = $student
                    ? $registered->attendee_type === 'student' && $registered->university_number === $data['university_number']
                    : $registered->attendee_type !== 'student' && $registered->phone === $data['phone'];
                if (! $samePerson) throw ValidationException::withMessages(['device' => [__('student_events.device_used')]]);
                return true;
            }
            $row = StudentEventAttendance::where('student_event_id', $locked->id)
                ->where($student ? 'university_number' : 'phone', $student ? $data['university_number'] : $data['phone'])->lockForUpdate()->first();
            // A retry must not replace somebody's previously submitted name or workplace.
            if ($row && $row->voided_at) throw ValidationException::withMessages(['event' => [__('student_events.registration_voided')]]);
            $claimAttendance = function (StudentEventAttendance $attendance) use ($locked, $deviceHash) {
                DB::table('simple_event_device_claims')->insert(['student_event_id' => $locked->id,
                    'attendance_id' => $attendance->id, 'device_hash' => $deviceHash, 'created_at' => now(), 'updated_at' => now()]);
            };
            // A second browser confirming the same person also becomes bound to that attendance.
            if ($row) { $claimAttendance($row); return true; }
            $row = StudentEventAttendance::create([
                'student_event_id' => $locked->id, 'attendee_type' => $data['attendee_type'], 'attendee_name' => $data['name'],
                'university_number' => $student ? $data['university_number'] : null,
                'phone' => $student ? null : $data['phone'], 'workplace' => $student ? null : (trim($data['workplace'] ?? '') ?: null),
                // Self-declared details are never linked to an authenticated student or their academic registers.
                'student_id' => null, 'basic_student_id' => null, 'academic_level' => $student ? $data['academic_level'] : null,
                'checked_in_at' => now(), 'source' => 'static_qr',
            ]);
            $claimAttendance($row);
            AuditLog::create(['action' => 'student_event.simple_check_in', 'entity_type' => 'student_event', 'entity_id' => $locked->id,
                'changes' => ['attendance_id' => $row->id, 'attendee_type' => $data['attendee_type']]]);
            return false;
        });
        // No public lookup of recorded names, phone numbers, student profiles or the attendance register.
        return ApiResponse::success(['recorded' => true, 'already_recorded' => $already]);
    }

    private function event(string $publicId): StudentEvent
    {
        return StudentEvent::where('public_id', $publicId)->where('attendance_mode', 'simple')->where('status', 'published')->firstOrFail();
    }
}
