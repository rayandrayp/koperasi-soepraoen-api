<?php

namespace App\Http\Middleware\Bridging;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Batas panggilan yang ditolak (401, 403, 503) per IP. Throttle `bridging` baru berlaku setelah token dan IP lolos,
 * jadi tanpa ini siapa pun bisa memenuhi log akses. Dipasang sebelum LogBridgingAccess: 429 dari sini tidak dicatat.
 */
class LimitRejectedCalls
{
    private const REJECTED = [401, 403, 503];

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'bridging-rejected|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, (int) config('koperasi.bridging.rate_per_minute'))) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        $response = $next($request);

        if (in_array($response->getStatusCode(), self::REJECTED, true)) {
            RateLimiter::hit($key);
        }

        return $response;
    }
}
