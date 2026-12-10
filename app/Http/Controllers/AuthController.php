<?php

namespace App\Http\Controllers;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * Masuk
     *
     * Membuat sesi cookie (Sanctum SPA). Panggil `GET /sanctum/csrf-cookie` lebih dulu.
     * Dibatasi 5 percobaan per menit per username dan IP.
     *
     * Error bisnis: `INVALID_CREDENTIALS` (401), `ACCOUNT_INACTIVE` (403).
     */
    public function login(LoginRequest $request): UserResource
    {
        $user = User::query()->where('username', $request->string('username')->value())->first();

        if ($user === null || ! Hash::check($request->string('password')->value(), $user->password)) {
            throw new BusinessException(ErrorCode::InvalidCredentials, 'Username atau password salah.', 401);
        }

        if (! $user->is_active) {
            throw new BusinessException(ErrorCode::AccountInactive, 'Akun tidak aktif. Hubungi pengurus koperasi.', 403);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();

        return new UserResource($user);
    }

    /**
     * Keluar
     */
    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /**
     * Pengguna yang sedang masuk
     */
    public function me(Request $request): UserResource
    {
        /** @var User $user */
        $user = $request->user();

        return new UserResource($user);
    }
}
