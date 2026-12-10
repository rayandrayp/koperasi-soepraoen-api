<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\HeldCart;
use App\Models\User;

class HeldCartService
{
    public function __construct(private readonly CashShiftService $shifts) {}

    /**
     * @param  array{label?: string|null, items: list<array{product_id: int, quantity: int}>, discount_type: string|null, discount_value: int|null}  $data
     */
    public function hold(User $user, array $data): HeldCart
    {
        $shift = $this->shifts->currentFor($user);

        if ($shift === null) {
            throw new BusinessException(ErrorCode::ShiftNotOpen, 'Buka shift terlebih dahulu.', 409);
        }

        $max = (int) config('koperasi.pos.max_held_carts');

        if (HeldCart::query()->where('user_id', $user->id)->count() >= $max) {
            throw new BusinessException(ErrorCode::ValidationFailed, "Maksimal {$max} keranjang tertahan. Lanjutkan atau hapus salah satu dulu.", 422, [
                'items' => ["Maksimal {$max} keranjang tertahan."],
            ]);
        }

        return HeldCart::create([...$data, 'user_id' => $user->id, 'cash_shift_id' => $shift->id]);
    }
}
