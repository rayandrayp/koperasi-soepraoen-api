<?php

namespace App\Http\Middleware\Bridging;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saklar `BRIDGING_ENABLED`: mematikan seluruh API bridging tanpa deploy (mis. saat insiden).
 */
class EnsureBridgingEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('koperasi.bridging.enabled') !== true) {
            throw new BusinessException(ErrorCode::IntegrationDisabled, 'API integrasi sedang dinonaktifkan.', 503);
        }

        return $next($request);
    }
}
