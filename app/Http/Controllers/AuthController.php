<?php

namespace App\Http\Controllers;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Requests\Auth\ChangePasswordRequest;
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
     * Error bisnis: `INVALID_CREDENTIALS` (401), `ACCOUNT_INACTIVE` (403),
     * `TEMPORARY_PASSWORD_EXPIRED` (403; anggota meminta password baru ke pengurus).
     */
    public function login(LoginRequest $request): UserResource
    {
        $user = User::query()->where('username', $request->string('username')->value())->first();

        // Akun tanpa password (hasil impor, belum di-reset admin) tidak dapat masuk.
        if ($user === null || $user->password === null || ! Hash::check($request->string('password')->value(), $user->password)) {
            throw new BusinessException(ErrorCode::InvalidCredentials, 'Username atau password salah.', 401);
        }

        if (! $user->is_active) {
            throw new BusinessException(ErrorCode::AccountInactive, 'Akun tidak aktif. Hubungi pengurus koperasi.', 403);
        }

        if ($user->temporaryPasswordExpired()) {
            throw new BusinessException(ErrorCode::TemporaryPasswordExpired, 'Password sementara sudah kedaluwarsa. Minta password baru ke pengurus koperasi.', 403);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();

        return new UserResource($user->load('member.workUnit'));
    }

    /**
     * Ganti password
     *
     * Wajib dilakukan bila `must_change_password` bernilai true; sebelum itu endpoint lain
     * menolak dengan `PASSWORD_CHANGE_REQUIRED` (403). Password baru minimal 8 karakter dengan huruf dan angka.
     */
    public function changePassword(ChangePasswordRequest $request): UserResource
    {
        /** @var User $user */
        $user = $request->user();

        $user->update([
            'password' => $request->string('password')->value(),
            'must_change_password' => false,
            'temporary_password_expires_at' => null,
        ]);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return new UserResource($user->load('member.workUnit'));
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

        return new UserResource($user->load('member.workUnit'));
    }
}
