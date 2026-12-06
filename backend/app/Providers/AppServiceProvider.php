<?php

namespace App\Providers;

use App\Models\Course;
use App\Models\User;
use App\Observers\BusinessRecordAuditObserver;
use App\Services\AuthorizationService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AuthorizationService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Maatwebsite\Excel\Writer::listen(\Maatwebsite\Excel\Events\BeforeWriting::class, function ($event): void {
            foreach ($event->writer->getDelegate()->getAllSheets() as $sheet) {
                \App\Support\ReportBranding::spreadsheet($sheet);
            }
        });
        Course::observe(BusinessRecordAuditObserver::class);
        // The single Gate every permission check ultimately goes through —
        // EnsurePermission middleware and any future controller/policy code
        // call Gate::allows('permission', [$code]) rather than
        // re-implementing the role/permission/scope lookup themselves.
        Gate::define('permission', function (User $user, string $code, mixed $scopeContext = null) {
            return app(AuthorizationService::class)->can($user, $code, $scopeContext);
        });

        // Login rate limiting (Prompt 02 §16) — keyed by IP + attempted
        // email so a single attacker can't lock out a real user by hammering
        // their address from elsewhere, while still throttling any one
        // (ip, email) pair.
        $portalKey = fn (Request $r, string $value) => hash_hmac('sha256', $value, (string) config('app.key'));
        RateLimiter::for('clinical-portal-otp', fn (Request $r) => [
            Limit::perMinutes(10, 3)->by('clinical-otp:'.$portalKey($r, (string) $r->input('university_number'))),
            Limit::perMinute(1000)->by('clinical-otp-network:'.$r->ip()),
        ]);
        RateLimiter::for('clinical-portal-verify', fn (Request $r) => [
            Limit::perMinute(10)->by('clinical-verify:'.$portalKey($r, (string) $r->input('challenge'))),
            Limit::perMinute(3000)->by('clinical-verify-network:'.$r->ip()),
        ]);
        RateLimiter::for('clinical-portal-read', fn (Request $r) => [
            Limit::perMinute($r->cookie(\App\Services\ClinicalStudentPortalIdentity::COOKIE) ? 120 : 6000)->by('clinical-portal:'.$portalKey($r, (string) ($r->cookie(\App\Services\ClinicalStudentPortalIdentity::COOKIE) ?: $r->ip()))),
            Limit::perMinute(6000)->by('clinical-portal-network:'.$r->ip()),
        ]);

        RateLimiter::for('login', function (Request $request) {
            $key = strtolower((string) $request->input('email')).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        RateLimiter::for('operational-read', function (Request $request) {
            $key = $request->user()?->id
                ? 'user:'.$request->user()->id
                : 'ip:'.$request->ip();

            return Limit::perMinute(60)->by($key);
        });

        RateLimiter::for('export', function (Request $request) {
            $key = $request->user()?->id
                ? 'user:'.$request->user()->id
                : 'ip:'.$request->ip();

            return Limit::perMinute(15)->by($key);
        });

        RateLimiter::for('attendance-notification', function (Request $request) {
            $key = $request->user()?->id
                ? 'attendance-mail:user:'.$request->user()->id
                : 'attendance-mail:ip:'.$request->ip();

            return Limit::perMinute(10)->by($key);
        });

        RateLimiter::for('basic-attendance-bulk-notification', fn (Request $request) => [
            Limit::perMinute(60)->by('basic-attendance-bulk-minute:'.$request->user()->id),
            Limit::perHour(60)->by('basic-attendance-bulk-hour:'.$request->user()->id),
        ]);

        RateLimiter::for('student-otp-request', fn (Request $request) => [
            // University and mobile networks commonly place many students
            // behind one public IP, so keep the network-wide ceiling high
            // enough not to block legitimate students sharing that network.
            Limit::perMinute(30)->by('otp-ip:'.$request->ip()),
            // The student-specific ceiling remains the primary anti-abuse
            // control and prevents repeatedly mailing one university account.
            Limit::perHour(10)->by('otp-student:'.hash('sha256', (string) $request->input('university_number'))),
        ]);
        // Hundreds of lecture attendees may share a campus NAT. Identity-level
        // limits remain strict without imposing the clinical module's IP cap.
        RateLimiter::for('basic-otp-request', fn (Request $r) => [
            Limit::perMinute(1000)->by('basic-otp-ip:'.$r->ip()),
            Limit::perHour(10)->by('basic-otp-number:'.hash('sha256', (string) $r->input('university_number'))),
        ]);
        RateLimiter::for('basic-otp-verify', fn (Request $r) => [
            Limit::perMinute(1000)->by('basic-verify-ip:'.$r->ip()),
            Limit::perMinute(10)->by('basic-verify-challenge:'.hash('sha256', (string) $r->input('challenge_token'))),
        ]);
        RateLimiter::for('basic-student-read', function (Request $r) {
            $limits = [Limit::perMinute(3000)->by('basic-scan-ip:'.$r->ip())];
            $device = (string) $r->cookie(\App\Services\BasicAttendanceService::COOKIE);
            // Anonymous students on one campus IP are not one device.
            if (strlen($device) === 80) $limits[] = Limit::perMinute(30)->by('basic-device:'.hash('sha256', $device));
            return $limits;
        });
        RateLimiter::for('student-otp-verify', fn (Request $request) => Limit::perMinute(10)->by('otp-verify:'.$request->ip()));
        // Event halls often have hundreds of students behind the same campus NAT.
        // Rate-limit the identity/challenge, not the shared network address.
        RateLimiter::for('student-event-otp-request', fn (Request $request) => [
            Limit::perMinute(1000)->by('event-otp-ip:'.$request->ip()),
            Limit::perHour(10)->by('event-otp-student:'.hash('sha256', (string) $request->input('university_number'))),
        ]);
        RateLimiter::for('student-event-otp-verify', fn (Request $request) => [
            Limit::perMinute(1000)->by('event-verify-ip:'.$request->ip()),
            Limit::perMinute(10)->by('event-verify-challenge:'.hash('sha256', (string) $request->input('challenge_token'))),
        ]);
        RateLimiter::for('student-event-scan', function (Request $request) {
            $limits = [Limit::perMinute(3000)->by('event-scan-ip:'.$request->ip())];
            $identity = (string) ($request->input('access_token') ?: $request->cookie(\App\Services\StudentPublicIdentityService::COOKIE));
            if ($identity !== '') $limits[] = Limit::perMinute(20)->by('event-scan-device:'.hash('sha256', $identity));
            return $limits;
        });
        RateLimiter::for('student-event-simple', function (Request $request) {
            $type = is_string($request->input('attendee_type')) ? $request->input('attendee_type') : '';
            $value = $type === 'student' ? $request->input('university_number') : $request->input('phone');
            $value = is_string($value) ? ($type === 'student'
                ? \App\Http\Controllers\Api\V1\PublicSimpleEventAttendanceController::digits(trim($value))
                : \App\Http\Controllers\Api\V1\PublicSimpleEventAttendanceController::phone($value)) : '';
            return [Limit::perMinute(3000)->by('simple-event-ip:'.$request->ip()),
                Limit::perMinute(20)->by('simple-event-entry:'.hash('sha256', $request->route('publicId').'|'.$type.'|'.$value))];
        });
        RateLimiter::for('clinical-attendance-read', \App\Services\ClinicalAttendance\PublicAttendanceRateLimits::reads(...));
        RateLimiter::for('clinical-attendance-scan', \App\Services\ClinicalAttendance\PublicAttendanceRateLimits::scans(...));
        RateLimiter::for('clinical-attendance-otp-request', \App\Services\ClinicalAttendance\PublicAttendanceRateLimits::requestOtp(...));
        RateLimiter::for('clinical-attendance-otp-verify', \App\Services\ClinicalAttendance\PublicAttendanceRateLimits::verifyOtp(...));

        RateLimiter::for('confidential-finance-unlock', fn (Request $request) => [
            Limit::perMinute(5)->by('confidential-finance:ip:'.$request->ip()),
            Limit::perMinute(5)->by('confidential-finance:vault:'.hash('sha256', (string) $request->route('token')).':'.$request->ip()),
        ]);
        RateLimiter::for('confidential-finance-read', fn (Request $request) => Limit::perMinute(30)->by('confidential-finance-read:'.$request->ip()));
    }
}
