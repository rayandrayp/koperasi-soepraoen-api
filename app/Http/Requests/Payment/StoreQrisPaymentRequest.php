<?php

namespace App\Http\Requests\Payment;

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class StoreQrisPaymentRequest extends FormRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Bagian tagihan yang dibayar dengan QRIS (rupiah). */
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ];
    }
}
