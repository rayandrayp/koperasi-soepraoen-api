<?php

namespace App\Http\Middleware\Bridging;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\IntegrationClient;
use App\Support\BridgingApi;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer token Sanctum milik klien integrasi yang aktif dan belum kedaluwarsa. Token milik user ditolak.
 * Tidak memakai guard sesi, sehingga cookie login frontend tidak berlaku di API bridging.
 */
class AuthenticateIntegrationClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        $token = is_string($plain) && $plain !== '' ? PersonalAccessToken::findToken($plain) : null;
        $client = $token?->tokenable;

        if (
            $token === null
            || ! $client instanceof IntegrationClient
            || ! $client->isActive()
            || ($token->expires_at !== null && $token->expires_at->isPast())
        ) {
            throw new BusinessException(ErrorCode::IntegrationUnauthenticated, 'Token integrasi tidak sah, dicabut, atau kedaluwarsa.', 401);
        }

        BridgingApi::authenticate($request, $client, $token);

        $now = now();
        $token->forceFill(['last_used_at' => $now])->save();
        $client->forceFill(['last_used_at' => $now])->saveQuietly();

        return $next($request);
    }
}
