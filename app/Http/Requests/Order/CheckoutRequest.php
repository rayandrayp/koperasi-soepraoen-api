<?php

namespace App\Http\Requests\Order;

use App\Enums\OrderPaymentMethod;
use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Validation\Rule;

class CheckoutRequest extends PreviewOrderRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** `wallet` (saldo menutup seluruh total, PIN wajib), `qris`, atau `pay_at_store`. */
            'payment_method' => ['required', Rule::enum(OrderPaymentMethod::class)],
            /** PIN saldo 6 digit, hanya untuk `wallet`. */
            'pin' => ['required_if:payment_method,wallet', 'prohibited_unless:payment_method,wallet', 'string', 'digits:6'],
        ];
    }

    public function paymentMethod(): OrderPaymentMethod
    {
        return OrderPaymentMethod::from($this->string('payment_method')->value());
    }

    /**
     * Sidik isi permintaan untuk mendeteksi Idempotency-Key yang dipakai ulang dengan isi berbeda.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode(['items' => $this->cartItems(), 'payment_method' => $this->paymentMethod()->value]));
    }
}
