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
            ...SaleRules::cart($this->string('discount.type')->value(), orderAllowed: true),
            /** Pesanan online "bayar di toko" yang dibayar di kasir. Item, harga, dan total diambil dari pesanan; jangan kirim `items`, `discount`, atau `supervisor`. */
            'order_id' => ['nullable', 'integer', 'exists:orders,id', 'prohibits:items,discount,supervisor'],
            /** Kode ambil 4 digit dari aplikasi anggota (wajib bila `order_id` diisi). */
            'pickup_code' => ['required_with:order_id', 'nullable', 'string', 'digits:4'],
            /** Pembayaran. Jumlah `amount` harus sama persis dengan total hitungan server. Kosong bila total 0. */
            'payments' => ['present', 'array', 'max:4'],
            /** `cash`, `wallet`, `qris`, atau `credit` (paling banyak satu per metode). `credit` tidak untuk pesanan online. */
            'payments.*.method' => ['required', 'distinct', Rule::enum(PaymentMethod::class)],
            /** Bagian total yang dibayar dengan metode ini (rupiah, tanpa kembalian). */
            'payments.*.amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            /** Tunai: uang yang diterima kasir; kembalian = cash_received − amount. */
            'payments.*.cash_received' => ['required_if:payments.*.method,cash', 'prohibited_unless:payments.*.method,cash', 'integer', 'min:1', 'max:1000000000'],
            /** Saldo: ID kode bayar yang sudah ditebus (`POST /pay-tokens/claim`). Isi salah satu dengan `pos_bill_id`. */
            'payments.*.pay_token_id' => ['prohibited_unless:payments.*.method,wallet', 'nullable', 'integer'],
            /** Saldo: ID QR tagihan `wallet` yang sudah disetujui anggota. Kredit: ID QR tagihan `credit` yang sudah disetujui (wajib). */
            'payments.*.pos_bill_id' => ['prohibited_unless:payments.*.method,wallet,credit', 'required_if:payments.*.method,credit', 'nullable', 'integer'],
            /** QRIS: ID pembayaran QRIS yang sudah `paid` (`POST /qris-payments`); `amount` harus sama dengan nominalnya. */
            'payments.*.qris_payment_id' => ['required_if:payments.*.method,qris', 'prohibited_unless:payments.*.method,qris', 'integer'],
            ...SaleRules::supervisor(),
        ];
    }

    /**
     * @return list<array{method: PaymentMethod, amount: int, cash_received: int|null, pay_token_id: int|null, pos_bill_id: int|null, qris_payment_id: int|null}>
     */
    public function payments(): array
    {
        /** @var list<array{method: string, amount: int|string, cash_received?: int|string|null, pay_token_id?: int|string|null, pos_bill_id?: int|string|null, qris_payment_id?: int|string|null}> $payments */
        $payments = $this->validated('payments');

        return array_map(fn (array $payment) => [
            'method' => PaymentMethod::from($payment['method']),
            'amount' => (int) $payment['amount'],
            'cash_received' => isset($payment['cash_received']) ? (int) $payment['cash_received'] : null,
            'pay_token_id' => isset($payment['pay_token_id']) ? (int) $payment['pay_token_id'] : null,
            'pos_bill_id' => isset($payment['pos_bill_id']) ? (int) $payment['pos_bill_id'] : null,
            'qris_payment_id' => isset($payment['qris_payment_id']) ? (int) $payment['qris_payment_id'] : null,
        ], $payments);
    }

    /**
     * Sidik isi permintaan untuk mendeteksi Idempotency-Key yang dipakai ulang dengan isi berbeda.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            'items' => $this->filled('order_id') ? ['order' => $this->integer('order_id')] : $this->cartItems(),
            'discount' => [$this->discountType()?->value, $this->discountValue()],
            // qris_payment_id hanya ikut bila terisi, agar sidik penjualan lama tetap sama.
            'payments' => array_map(fn (array $payment) => [
                $payment['method']->value, $payment['amount'], $payment['cash_received'], $payment['pay_token_id'], $payment['pos_bill_id'],
                ...($payment['qris_payment_id'] === null ? [] : [$payment['qris_payment_id']]),
            ], $this->payments()),
        ]));
    }
}
