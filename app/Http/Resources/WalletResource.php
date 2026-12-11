<?php

namespace App\Http\Resources;

use App\Models\SalaryTopupItem;
use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Wallet
 */
class WalletResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'member' => [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
                'status' => $this->member->status,
            ],
            /** Saldo dalam rupiah. Hanya untuk belanja; tidak dapat ditarik tunai. */
            'balance' => $this->balance,
            'pin' => [
                'is_set' => $this->pin_hash !== null,
                'is_locked' => $this->isPinLocked(),
                'locked_until' => $this->isPinLocked() ? $this->locked_until?->toIso8601String() : null,
            ],
            'salary_topup' => $this->salaryTopup(),
        ];
    }

    /**
     * Status top-up potong gaji bulan berjalan (zona waktu toko).
     *
     * @return array{period: string, expected_amount: int, status: 'credited'|'pending', credited_amount: int|null, credited_at: string|null}
     */
    private function salaryTopup(): array
    {
        $period = now((string) config('koperasi.timezone'))->format('Y-m');

        $item = SalaryTopupItem::query()
            ->with('walletTransaction')
            ->where('member_id', $this->member->id)
            ->where('credited_period', $period)
            ->first();

        return [
            /** Bulan berjalan, `YYYY-MM`. */
            'period' => $period,
            /** Nominal potong gaji bulanan yang disepakati (data anggota). */
            'expected_amount' => $this->member->salary_deduction_amount,
            /** `credited` bila top-up periode ini sudah masuk saldo; selain itu `pending` (menunggu diproses pengurus). */
            'status' => $item === null ? 'pending' : 'credited',
            'credited_amount' => $item?->amount,
            'credited_at' => $item?->walletTransaction?->created_at->toIso8601String(),
        ];
    }
}
