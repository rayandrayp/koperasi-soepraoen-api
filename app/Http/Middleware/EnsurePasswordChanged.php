<?php

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengguna dengan password sementara hanya boleh membuka /me, keluar, dan ganti password.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->must_change_password) {
            throw new BusinessException(
                ErrorCode::PasswordChangeRequired,
                'Ganti password sementara Anda terlebih dahulu.',
                403,
            );
        }

        return $next($request);
    }
}
