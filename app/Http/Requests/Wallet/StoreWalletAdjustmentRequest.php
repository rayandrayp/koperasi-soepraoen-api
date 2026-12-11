<?php

namespace App\Http\Requests\Wallet;

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class StoreWalletAdjustmentRequest extends FormRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Positif menambah, negatif mengurangi saldo (rupiah). Saldo tidak boleh menjadi negatif. */
            'amount' => ['required', 'integer', 'not_in:0', 'min:-1000000000', 'max:1000000000'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }
}
