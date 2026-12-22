<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\PosBillStatus;
use App\Enums\PosBillType;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\Order;
use App\Models\PosBill;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * QR tagihan: kasir membuat tagihan, anggota memindai dan menyetujui dengan PIN. Tagihan `wallet` dibayar
 * dengan saldo (dipotong saat penjualan difinalisasi); tagihan `credit` menjadi kredit belanja potong gaji
 * dengan tenor pilihan anggota (kredit dibuat saat penjualan difinalisasi).
 */
class PosBillService
{
    public function __construct(
        private readonly WalletPinService $pins,
        private readonly CashShiftService $shifts,
        private readonly StoreCreditService $credits,
    ) {}

    public function create(User $cashier, int $amount, ?Order $order = null, PosBillType $type = PosBillType::Wallet): PosBill
    {
        return DB::transaction(function () use ($cashier, $amount, $order, $type) {
            $shift = $this->shifts->lockOpenShift($cashier);

            // Tagihan lama kasir ini yang masih menunggu dengan jenis sama dibatalkan.
            PosBill::query()
                ->where('cashier_id', $cashier->id)
                ->where('type', $type->value)
                ->where('status', PosBillStatus::Waiting->value)
                ->update(['status' => PosBillStatus::Cancelled->value, 'cancelled_at' => now()]);

            return PosBill::create([
                'code' => bin2hex(random_bytes(16)),
                'type' => $type,
                'cashier_id' => $cashier->id,
                'cash_shift_id' => $shift->id,
                'amount' => $amount,
                'order_id' => $order?->id,
                'expires_at' => now()->addSeconds((int) config('koperasi.wallet.pos_bill_ttl_seconds')),
                'status' => PosBillStatus::Waiting,
            ]);
        });
    }

    /**
     * Anggota menyetujui tagihan dengan PIN. Tagihan `wallet`: nominal saldo = min(saldo, nominal tagihan).
     * Tagihan `credit`: seluruh nominal menjadi kredit dengan tenor pilihan anggota, bila masih dalam sisa limit.
     */
    public function authorize(PosBill $bill, Member $member, string $pin, ?int $tenor = null): PosBill
    {
        PayTokenService::assertActive($member);
        self::assertWaiting($bill);

        if ($bill->type === PosBillType::Credit) {
            return $this->authorizeCredit($bill, $member, $pin, $tenor);
        }

        if ($bill->order_id !== null && $bill->order?->member_id !== $member->id) {
            throw new BusinessException(ErrorCode::PayCodeNotOwner, 'Tagihan ini untuk pesanan anggota lain.', 422);
        }
        $this->pins->verify($member->wallet, $pin);

        return DB::transaction(function () use ($bill, $member) {
            /** @var PosBill $locked */
            $locked = PosBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            self::assertWaiting($locked);

            $balance = $member->wallet->refresh()->balance;
            if ($balance <= 0) {
                throw new BusinessException(ErrorCode::WalletEmpty, 'Saldo Anda kosong.', 422);
            }

            $locked->update([
                'status' => PosBillStatus::Authorized,
                'member_id' => $member->id,
                'wallet_amount' => min($balance, $locked->amount),
                'authorized_at' => now(),
                'authorization_expires_at' => now()->addSeconds((int) config('koperasi.wallet.claim_ttl_seconds')),
            ]);

            return $locked;
        });
    }

    private function authorizeCredit(PosBill $bill, Member $member, string $pin, ?int $tenor): PosBill
    {
        if ($tenor === null || $this->credits->quote($bill->amount, $tenor) === null) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Pilih tenor kredit yang tersedia.', 422, [
                'tenor' => ['Pilihan tenor: '.implode(', ', $this->credits->tenors()).' bulan; nominal harus dapat dibagi ke tenor itu.'],
            ]);
        }
        $this->pins->verify($member->wallet, $pin);

        return DB::transaction(function () use ($bill, $member, $tenor) {
            /** @var PosBill $locked */
            $locked = PosBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            self::assertWaiting($locked);

            /** @var Member $lockedMember */
            $lockedMember = Member::query()->with('rank')->whereKey($member->id)->lockForUpdate()->firstOrFail();
            $this->credits->assertCanUse($lockedMember, $locked->amount);

            $locked->update([
                'status' => PosBillStatus::Authorized,
                'member_id' => $member->id,
                'credit_amount' => $locked->amount,
                'credit_tenor' => $tenor,
                'authorized_at' => now(),
                'authorization_expires_at' => now()->addSeconds((int) config('koperasi.wallet.claim_ttl_seconds')),
            ]);

            return $locked;
        });
    }

    public function cancel(PosBill $bill): PosBill
    {
        return DB::transaction(function () use ($bill) {
            /** @var PosBill $locked */
            $locked = PosBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PosBillStatus::Completed) {
                throw new BusinessException(ErrorCode::PosBillClosed, 'Tagihan sudah dibayar.', 409);
            }

            if ($locked->status !== PosBillStatus::Cancelled) {
                $locked->update(['status' => PosBillStatus::Cancelled, 'cancelled_at' => now()]);
            }

            return $locked;
        });
    }

    private static function assertWaiting(PosBill $bill): void
    {
        match ($bill->effectiveStatus()) {
            PosBillStatus::Waiting => null,
            PosBillStatus::Expired => throw new BusinessException(ErrorCode::PosBillExpired, 'Tagihan sudah kedaluwarsa. Minta kasir membuat QR baru.', 422),
            default => throw new BusinessException(ErrorCode::PosBillClosed, 'Tagihan sudah tidak dapat dibayar.', 409),
        };
    }
}
