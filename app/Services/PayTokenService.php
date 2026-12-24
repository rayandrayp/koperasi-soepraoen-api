<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\MemberStatus;
use App\Enums\PayTokenStatus;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletPayToken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Kode bayar: anggota menerbitkan dengan PIN, kasir menebus, saldo dipotong saat penjualan difinalisasi.
 */
class PayTokenService
{
    public function __construct(
        private readonly WalletPinService $pins,
        private readonly CashShiftService $shifts,
    ) {}

    public function issue(Member $member, string $pin): WalletPayToken
    {
        self::assertActive($member);
        $this->pins->verify($member->wallet, $pin);

        if ($member->wallet->refresh()->balance <= 0) {
            throw new BusinessException(ErrorCode::WalletEmpty, 'Saldo Anda kosong.', 422);
        }

        return StockReservations::transaction(function () use ($member) {
            // Anggota dikunci agar permintaan bersamaan darinya tidak menghasilkan dua kode aktif. READ COMMITTED
            // mencegah deadlock antar-anggota: UPDATE tanpa baris yang cocok tidak mengunci celah indeks.
            Member::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();

            // Kode aktif lama dibatalkan; kode yang sedang diproses kasir dibiarkan selesai.
            WalletPayToken::query()
                ->where('member_id', $member->id)
                ->where('status', PayTokenStatus::Active->value)
                ->update(['status' => PayTokenStatus::Cancelled->value, 'cancelled_at' => now()]);

            for ($attempt = 1; ; $attempt++) {
                try {
                    return WalletPayToken::create([
                        'code' => self::randomCode(),
                        'member_id' => $member->id,
                        'status' => PayTokenStatus::Active,
                        'expires_at' => now()->addSeconds((int) config('koperasi.wallet.pay_token_ttl_seconds')),
                    ]);
                } catch (UniqueConstraintViolationException $e) {
                    if ($attempt >= 3) {
                        throw $e;
                    }
                }
            }
        });
    }

    /**
     * Kasir menebus kode untuk penjualan yang sedang dibayar. Nominal saldo = min(saldo, sisa tagihan).
     * Kode dikunci sehingga dua kasir yang menebus bersamaan hanya satu yang berhasil. Untuk pesanan
     * bayar di toko, kode harus milik anggota pemesan.
     */
    public function claim(string $code, int $amountDue, User $cashier, ?Order $order = null): WalletPayToken
    {
        return DB::transaction(function () use ($code, $amountDue, $cashier, $order) {
            $shift = $this->shifts->lockOpenShift($cashier);

            $token = WalletPayToken::query()->where('code', $code)->lockForUpdate()->first();

            if ($token === null) {
                throw new BusinessException(ErrorCode::PayCodeInvalid, 'Kode bayar tidak dikenal.', 422);
            }

            match ($token->effectiveStatus()) {
                PayTokenStatus::Active => null,
                PayTokenStatus::Claimed, PayTokenStatus::Used => throw new BusinessException(ErrorCode::PayCodeUsed, 'Kode bayar sudah dipakai.', 409),
                PayTokenStatus::Expired, PayTokenStatus::Cancelled => throw new BusinessException(ErrorCode::PayCodeExpired, 'Kode bayar sudah tidak berlaku. Minta anggota membuat kode baru.', 422),
            };

            if ($order !== null && $token->member_id !== $order->member_id) {
                throw new BusinessException(ErrorCode::PayCodeNotOwner, 'Kode bayar bukan milik anggota pemesan.', 422);
            }

            $member = $token->member;
            self::assertActive($member);

            $balance = $member->wallet->balance;
            if ($balance <= 0) {
                throw new BusinessException(ErrorCode::WalletEmpty, 'Saldo anggota kosong.', 422);
            }

            $token->update([
                'status' => PayTokenStatus::Claimed,
                'claimed_by' => $cashier->id,
                'cash_shift_id' => $shift->id,
                'claimed_at' => now(),
                'claim_expires_at' => now()->addSeconds((int) config('koperasi.wallet.claim_ttl_seconds')),
                'claimed_amount' => min($balance, $amountDue),
            ]);

            return $token;
        });
    }

    /**
     * Kasir membatalkan tebusan: kode menjadi `cancelled`, saldo tidak berubah.
     */
    public function cancel(WalletPayToken $token): WalletPayToken
    {
        return DB::transaction(function () use ($token) {
            /** @var WalletPayToken $locked */
            $locked = WalletPayToken::query()->whereKey($token->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PayTokenStatus::Used) {
                throw new BusinessException(ErrorCode::PayCodeUsed, 'Kode bayar sudah dipakai untuk penjualan.', 409);
            }

            if ($locked->status !== PayTokenStatus::Cancelled) {
                $locked->update(['status' => PayTokenStatus::Cancelled, 'cancelled_at' => now()]);
            }

            return $locked;
        });
    }

    public static function assertActive(Member $member): void
    {
        if ($member->status !== MemberStatus::Active) {
            throw new BusinessException(ErrorCode::MemberInactive, 'Anggota tidak aktif dan tidak dapat memakai saldo.', 403);
        }
    }

    private static function randomCode(): string
    {
        return str_pad((string) random_int(0, 999_999_999_999), 12, '0', STR_PAD_LEFT);
    }
}
