<?php

namespace App\Http\Resources;

use App\Enums\PaymentMethod;
use App\Enums\WalletTransactionType;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StoreCreditInstallment;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Data struk untuk dicetak frontend.
 *
 * @mixin Sale
 */
class SaleReceiptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cash = $this->payments->first(fn (SalePayment $payment) => $payment->method === PaymentMethod::Cash);

        return [
            'store' => [
                'cooperative_name' => (string) config('koperasi.store.cooperative_name'),
                'name' => (string) config('koperasi.store.name'),
                'address' => (string) config('koperasi.store.address'),
                'phone' => (string) config('koperasi.store.phone'),
            ],
            'number' => $this->number,
            'status' => $this->status,
            /** Waktu transaksi (UTC); tampilkan dalam zona waktu toko. */
            'completed_at' => $this->completed_at->toIso8601String(),
            'cashier_name' => $this->cashier->name,
            /** Anggota yang membayar dengan saldo atau kredit. */
            'member' => $this->member === null ? null : [
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ],
            /** @var list<array{name: string, unit_name: string, quantity: int, unit_price: int, subtotal: int, discount_amount: int, total: int}> */
            'items' => $this->items->map(fn (SaleItem $item) => [
                'name' => $item->name,
                'unit_name' => $item->unit_name,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'subtotal' => $item->subtotal,
                'discount_amount' => $item->discount_amount,
                'total' => $item->total,
            ])->all(),
            'subtotal' => $this->subtotal,
            'discount_amount' => $this->discount_amount,
            'total' => $this->total,
            /** @var list<array{method: PaymentMethod, amount: int}> */
            'payments' => $this->payments->map(fn (SalePayment $payment) => [
                'method' => $payment->method,
                'amount' => $payment->amount,
            ])->all(),
            /** Struk kredit: nomor kredit dan jadwal angsuran potong gaji; null bila tidak ada pembayaran `credit`. */
            'store_credit' => $this->storeCredit === null ? null : [
                'number' => $this->storeCredit->number,
                'amount' => $this->storeCredit->amount,
                'tenor' => $this->storeCredit->tenor,
                'total_service' => $this->storeCredit->total_service,
                /** @var list<array{number: int, period: string, principal: int, service: int, total: int}> */
                'installments' => $this->storeCredit->installments->map(fn (StoreCreditInstallment $installment) => [
                    'number' => $installment->number,
                    /** Periode potong gaji (YYYY-MM). */
                    'period' => $installment->period,
                    'principal' => $installment->principal,
                    'service' => $installment->service,
                    'total' => $installment->total(),
                ])->all(),
            ],
            'cash_received' => $cash?->cash_received,
            'change_amount' => $cash?->change_amount,
            /**
             * Sisa saldo anggota setelah transaksi (bila bayar dengan saldo).
             *
             * @var int|null
             */
            'wallet_balance_after' => WalletTransaction::query()
                ->where('type', WalletTransactionType::Purchase->value)
                // Pesanan online yang dibayar saldo saat checkout: mutasinya merujuk ke pesanan.
                ->where(fn ($q) => $this->order_id === null
                    ? $q->where('reference_type', $this->resource->getMorphClass())->where('reference_id', $this->id)
                    : $q->where(fn ($q) => $q->where('reference_type', $this->resource->getMorphClass())->where('reference_id', $this->id))
                        ->orWhere(fn ($q) => $q->where('reference_type', 'order')->where('reference_id', $this->order_id)))
                ->value('balance_after'),
        ];
    }
}
