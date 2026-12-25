<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Batas login gagal per IP dan per akun. NRP mudah diketahui, sedangkan throttle `login` hanya menghitung
 * pasangan username dan IP: tanpa ini satu password bisa dicoba ke semua NRP, atau satu akun dari banyak IP.
 */
class LoginFailureLimiter
{
    /** Di atas 50 (5 percobaan per menit × 10 menit), supaya satu IP saja tidak bisa menahan akun orang lain. */
    public const MAX_PER_ACCOUNT = 60;

    private const WINDOW_SECONDS = 600;

    public function __construct(
        private readonly Request $request,
        private readonly AuditLogger $audit,
    ) {}

    /** Dipanggil sebelum password diperiksa, sehingga jawaban saat tertahan sama untuk password benar dan salah. */
    public function ensureAllowed(?User $user): void
    {
        foreach ($this->limits($user) as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new ThrottleRequestsException(headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
            }
        }
    }

    public function recordFailure(?User $user): void
    {
        foreach ($this->limits($user) as $scope => [$key, $max]) {
            if (RateLimiter::hit($key, self::WINDOW_SECONDS) === $max) {
                $this->audit->record('auth.login_limited', $scope === 'account' ? $user : null, null, [
                    'scope' => $scope,
                    'failures' => $max,
                    ...($scope === 'account' ? ['username' => $user?->username] : []),
                ]);
            }
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    private function limits(?User $user): array
    {
        $limits = ['ip' => ['login-failed|ip|'.$this->request->ip(), (int) config('koperasi.login_failures_per_ip')]];

        if ($user !== null) {
            $limits['account'] = ['login-failed|user|'.$user->id, self::MAX_PER_ACCOUNT];
        }

        return $limits;
    }
}
