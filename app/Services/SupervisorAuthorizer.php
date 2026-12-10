<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Otorisasi admin untuk void/retur dan diskon di atas batas. Admin yang memproses
 * sendiri dianggap sudah berwenang; kasir mengirim username + password admin.
 * PIN anggota tidak pernah dipakai di sini.
 */
class SupervisorAuthorizer
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{username: string, password: string}|null  $credentials
     */
    public function authorize(User $actor, ?array $credentials, string $purpose): User
    {
        if ($actor->hasRole(Role::Admin->value)) {
            return $actor;
        }

        if ($credentials === null) {
            throw new BusinessException(ErrorCode::SupervisorAuthFailed, "Butuh otorisasi admin untuk {$purpose}.", 403);
        }

        $key = 'supervisor-auth:'.$actor->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            throw new BusinessException(ErrorCode::TooManyRequests, "Terlalu banyak percobaan otorisasi. Coba lagi dalam {$seconds} detik.", 429);
        }

        $admin = User::query()->where('username', $credentials['username'])->first();

        if ($admin === null
            || ! $admin->is_active
            || $admin->password === null
            || ! Hash::check($credentials['password'], $admin->password)
            || ! $admin->hasRole(Role::Admin->value)) {
            RateLimiter::hit($key, 60);
            $this->audit->record('supervisor.auth_failed', null, null, [
                'username' => $credentials['username'],
                'purpose' => $purpose,
            ]);

            throw new BusinessException(ErrorCode::SupervisorAuthFailed, 'Otorisasi admin gagal: username atau password salah.', 403);
        }

        RateLimiter::clear($key);

        return $admin;
    }
}
