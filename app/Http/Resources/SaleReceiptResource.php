<?php

namespace App\Http\Resources;

use App\Enums\PaymentMethod;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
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
            /** Anggota (terisi mulai M4 saat bayar dengan saldo/kode bayar). */
            'member' => null,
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
            'payments' => $this->payments->map(fn (SalePayment $payment) => [
                'method' => $payment->method,
                'amount' => $payment->amount,
            ])->all(),
            'cash_received' => $cash?->cash_received,
            'change_amount' => $cash?->change_amount,
            /** Sisa saldo anggota setelah transaksi (terisi mulai M4). */
            'wallet_balance_after' => null,
        ];
    }
}
