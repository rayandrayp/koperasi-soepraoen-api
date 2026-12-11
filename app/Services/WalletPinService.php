<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * PIN saldo 6 digit. Satu penghitung percobaan untuk semua pemakaian PIN (ganti PIN,
 * menerbitkan kode bayar, menyetujui QR tagihan); terkunci sementara setelah batas salah.
 * PIN tidak pernah diminta di endpoint kasir.
 */
class WalletPinService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Memverifikasi PIN dalam transaksinya sendiri sehingga hitungan salah tetap tersimpan
     * walau proses sesudahnya gagal. Panggil SEBELUM transaksi pembayaran.
     */
    public function verify(Wallet $wallet, string $pin): void
    {
        $error = DB::transaction(function () use ($wallet, $pin) {
            /** @var Wallet $locked */
            $locked = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            if ($locked->pin_hash === null) {
                return new BusinessException(ErrorCode::PinNotSet, 'PIN saldo belum dibuat. Buat PIN di menu profil.', 422);
            }

            if ($locked->isPinLocked()) {
                return $this->lockedError($locked);
            }

            if (Hash::check($pin, $locked->pin_hash)) {
                if ($locked->pin_failed_attempts > 0) {
                    $locked->forceFill(['pin_failed_attempts' => 0])->save();
                }

                return null;
            }

            $attempts = $locked->pin_failed_attempts + 1;
            $max = (int) config('koperasi.wallet.pin_max_attempts');

            if ($attempts >= $max) {
                $locked->forceFill([
                    'pin_failed_attempts' => 0,
                    'locked_until' => now()->addMinutes((int) config('koperasi.wallet.pin_lock_minutes')),
                ])->save();
                $this->audit->record('wallet.pin_locked', $locked->member);

                return $this->lockedError($locked);
            }

            $locked->forceFill(['pin_failed_attempts' => $attempts])->save();
            $left = $max - $attempts;

            return new BusinessException(ErrorCode::PinInvalid, "PIN salah. Sisa {$left} kali percobaan sebelum terkunci.", 422);
        });

        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * Membuat atau mengganti PIN. Mengganti PIN wajib menyertakan PIN lama yang benar.
     */
    public function change(Wallet $wallet, string $newPin, ?string $currentPin): void
    {
        if ($wallet->pin_hash !== null) {
            $this->verify($wallet, (string) $currentPin);
        }

        $wallet->forceFill([
            'pin_hash' => Hash::make($newPin),
            'pin_failed_attempts' => 0,
            'locked_until' => null,
            'pin_set_at' => now(),
        ])->save();
    }

    /**
     * Reset oleh admin: PIN dikosongkan dan kunci dibuka; anggota membuat PIN baru sendiri.
     */
    public function reset(Wallet $wallet): void
    {
        $wallet->forceFill([
            'pin_hash' => null,
            'pin_failed_attempts' => 0,
            'locked_until' => null,
            'pin_set_at' => null,
        ])->save();

        $this->audit->record('wallet.pin_reset', $wallet->member);
    }

    private function lockedError(Wallet $wallet): BusinessException
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($wallet->locked_until) / 60));

        return new BusinessException(ErrorCode::PinLocked, "PIN terkunci karena terlalu banyak salah. Coba lagi dalam {$minutes} menit.", 423);
    }
}
