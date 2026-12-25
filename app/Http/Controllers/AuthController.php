<?php

namespace App\Http\Controllers;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\LoginFailureLimiter;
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
     * Dibatasi 5 percobaan per menit per username dan IP. Login gagal juga dibatasi per IP dan per akun dalam 10 menit;
     * selama tertahan, password yang benar pun dijawab 429 dengan `Retry-After`.
     *
     * Error bisnis: `INVALID_CREDENTIALS` (401), `ACCOUNT_INACTIVE` (403),
     * `TEMPORARY_PASSWORD_EXPIRED` (403; anggota meminta password baru ke pengurus).
     */
    public function login(LoginRequest $request, LoginFailureLimiter $failures): UserResource
    {
        $user = $this->findUser($request->string('username')->value());

        $failures->ensureAllowed($user);

        // Akun tanpa password (hasil impor, belum di-reset admin) tidak dapat masuk.
        if ($user === null || $user->password === null || ! Hash::check($request->string('password')->value(), $user->password)) {
            $failures->recordFailure($user);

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
     * menolak dengan `PASSWORD_CHANGE_REQUIRED` (403). Password baru minimal 8 karakter dengan huruf dan angka,
     * tidak memuat NRP atau username, dan bukan kata umum yang ditambah angka (mis. `password123`).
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

    /**
     * Username harus sama selain besar/kecil huruf. Kolomnya menyamakan "１" dengan "1"; bentuk seperti itu
     * akan lolos dari hitungan throttle `login`.
     */
    private function findUser(string $username): ?User
    {
        $user = User::query()->where('username', $username)->first();

        return $user !== null && strcasecmp($user->username, $username) === 0 ? $user : null;
    }
}
