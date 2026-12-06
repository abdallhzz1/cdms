<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;

/** An anonymous browser identifier, scoped to one attendance per event; never an IP or fingerprint. */
class SimpleEventDevice
{
    public const COOKIE = 'cdms_simple_event_device';

    public function read(Request $request): ?string
    {
        $value = $request->cookie(self::COOKIE);
        if (! is_string($value) || strlen($value) > 1024) return null;
        try {
            $token = Crypt::decryptString($value);
            return preg_match('/^[A-Za-z0-9]{64}$/D', $token) ? $token : null;
        } catch (DecryptException) {
            return null;
        }
    }

    public function cookie(Request $request, string $token): Cookie
    {
        return cookie(self::COOKIE, Crypt::encryptString($token), 365 * 24 * 60, '/', null, app()->isProduction() || $request->isSecure(), true, false, 'lax');
    }

    public function hash(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }
}
