<?php

namespace App\Http\Middleware\Bridging;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Support\BridgingApi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * IP pemanggil harus ada di `allowed_ips` klien (IP atau CIDR). Daftar kosong = semua ditolak.
 * Di belakang proxy, IP klien bergantung pada pengaturan trustProxies (docs/DEPLOYMENT.md §5).
 */
class RestrictIntegrationIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $client = BridgingApi::client($request);
        $ip = (string) $request->ip();

        if ($client === null || $client->allowed_ips === [] || ! IpUtils::checkIp($ip, $client->allowed_ips)) {
            throw new BusinessException(ErrorCode::IntegrationForbiddenIp, "Alamat IP {$ip} tidak diizinkan untuk klien integrasi ini.", 403);
        }

        return $next($request);
    }
}
