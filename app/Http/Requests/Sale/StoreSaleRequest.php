<?php

namespace App\Http\Requests\Sale;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\ReadsCart;
use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use App\Validation\SaleRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaleRequest extends FormRequest
{
    use ReadsCart, RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...SaleRules::cart($this->string('discount.type')->value()),
            /** Pembayaran. Jumlah `amount` harus sama persis dengan total hitungan server. Kosong bila total 0. */
            'payments' => ['present', 'array', 'max:3'],
            /** Saat ini hanya `cash`; `wallet` dan `qris` menyusul. */
            'payments.*.method' => ['required', 'distinct', Rule::in([PaymentMethod::Cash->value])],
            /** Bagian total yang dibayar dengan metode ini (rupiah, tanpa kembalian). */
            'payments.*.amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            /** Uang tunai yang diterima kasir; kembalian = cash_received − amount. */
            'payments.*.cash_received' => ['required', 'integer', 'min:1', 'max:1000000000'],
            ...SaleRules::supervisor(),
        ];
    }

    /**
     * @return list<array{method: PaymentMethod, amount: int, cash_received: int|null}>
     */
    public function payments(): array
    {
        /** @var list<array{method: string, amount: int|string, cash_received?: int|string|null}> $payments */
        $payments = $this->validated('payments');

        return array_map(fn (array $payment) => [
            'method' => PaymentMethod::from($payment['method']),
            'amount' => (int) $payment['amount'],
            'cash_received' => isset($payment['cash_received']) ? (int) $payment['cash_received'] : null,
        ], $payments);
    }

    /**
     * Sidik isi permintaan untuk mendeteksi Idempotency-Key yang dipakai ulang dengan isi berbeda.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            'items' => $this->cartItems(),
            'discount' => [$this->discountType()?->value, $this->discountValue()],
            'payments' => array_map(fn (array $payment) => [$payment['method']->value, $payment['amount'], $payment['cash_received']], $this->payments()),
        ]));
    }
}
