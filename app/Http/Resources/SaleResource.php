<?php

namespace App\Http\Resources;

use App\Enums\PaymentMethod;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Sale
 */
class SaleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Nomor struk, mis. `TRX-20261210-0001`. */
            'number' => $this->number,
            /** `completed`, `voided`, atau `returned`. */
            'status' => $this->status,
            'source' => $this->source,
            /** Pesanan online asal penjualan (sumber `online`). */
            'order' => $this->whenLoaded('order', fn () => $this->order === null ? null : ['id' => $this->order->id, 'number' => $this->order->number]),
            /** Kosong untuk pesanan online yang dibayar sebelum diserahkan. */
            'cash_shift_id' => $this->cash_shift_id,
            'cashier' => new ActorResource($this->whenLoaded('cashier')),
            /** Anggota yang membayar dengan saldo atau kredit (terisi dari kode bayar / QR tagihan). */
            'member' => $this->whenLoaded('member', fn () => $this->member === null ? null : [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ]),
            'subtotal' => $this->subtotal,
            'discount' => [
                'type' => $this->discount_type,
                'value' => $this->discount_value,
                /** Nominal diskon dalam rupiah. */
                'amount' => $this->discount_amount,
                'authorized_by' => new ActorResource($this->whenLoaded('discountAuthorizer')),
            ],
            'total' => $this->total,
            /** @var list<array{product_id: int, sku: string, name: string, unit_name: string, unit_price: int, quantity: int, subtotal: int, discount_amount: int, total: int}> */
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (SaleItem $item) => [
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit_name' => $item->unit_name,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
                /** Bagian diskon transaksi untuk baris ini. */
                'discount_amount' => $item->discount_amount,
                'total' => $item->total,
            ])->all()),
            /** @var list<array{method: PaymentMethod, amount: int, cash_received: int|null, change_amount: int|null, pay_token_id: int|null, pos_bill_id: int|null, qris_payment_id: int|null}> */
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn (SalePayment $payment) => [
                'method' => $payment->method,
                'amount' => $payment->amount,
                'cash_received' => $payment->cash_received,
                'change_amount' => $payment->change_amount,
                'pay_token_id' => $payment->wallet_pay_token_id,
                'pos_bill_id' => $payment->pos_bill_id,
                /** Pembayaran QRIS (`GET /qris-payments/{id}`). */
                'qris_payment_id' => $payment->payment_id,
            ])->all()),
            /** Kredit belanja dari pembayaran `credit`; null bila tidak ada. Rincian: `GET /store-credits/{id}`. */
            'store_credit' => $this->whenLoaded('storeCredit', fn () => $this->storeCredit === null ? null : [
                'id' => $this->storeCredit->id,
                'number' => $this->storeCredit->number,
                'tenor' => $this->storeCredit->tenor,
                'status' => $this->storeCredit->status,
            ]),
            'reversal' => $this->whenLoaded('reversal', fn () => $this->reversal === null ? null : [
                /** `void` atau `return`. */
                'type' => $this->reversal->type,
                'reason' => $this->reversal->reason,
                'cash_refunded' => $this->reversal->cash_refunded,
                'wallet_refunded' => $this->reversal->wallet_refunded,
                /** Kredit belanja yang dibatalkan (tanpa uang keluar). */
                'credit_cancelled' => $this->reversal->credit_cancelled,
                /** Porsi QRIS yang dikembalikan tunai dari kas. */
                'qris_refunded_cash' => $this->reversal->qris_refunded_cash,
                'cash_shift_id' => $this->reversal->cash_shift_id,
                'requested_by' => new ActorResource($this->reversal->requester),
                'authorized_by' => new ActorResource($this->reversal->authorizer),
                'created_at' => $this->reversal->created_at->toIso8601String(),
            ]),
            'completed_at' => $this->completed_at->toIso8601String(),
        ];
    }
}
