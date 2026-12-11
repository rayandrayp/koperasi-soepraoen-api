<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pesanan online. `pickup_code` hanya terlihat oleh anggota pemesan; staf harus memintanya saat serah terima.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();
        $isOwner = $user !== null && $user->hasRole(Role::Anggota->value) && $user->member?->id === $this->member_id;
        $status = $this->effectiveStatus();

        return [
            'id' => $this->id,
            /** Nomor pesanan, mis. `ORD-261211001`. */
            'number' => $this->number,
            /** `pending_payment` → `paid` → `preparing` → `ready_for_pickup` → `completed`; cabang `cancelled`, `expired`. */
            'status' => $status,
            /** `wallet`, `qris`, atau `pay_at_store`. */
            'payment_method' => $this->payment_method,
            'total' => $this->total,
            /** Kode ambil 4 digit; hanya untuk anggota pemesan dan selama pesanan belum selesai/batal. */
            'pickup_code' => $isOwner && ! $status->isFinal() ? $this->pickup_code : null,
            /** Batas bayar/ambil untuk pesanan yang belum dibayar. */
            'reservation_expires_at' => $status === OrderStatus::PendingPayment ? $this->reservation_expires_at?->toIso8601String() : null,
            'member' => $this->whenLoaded('member', fn () => [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
            ]),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (OrderItem $item) => [
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit_name' => $item->unit_name,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'total' => $item->total,
            ])),
            /** QRIS untuk dibayar (pesanan `qris` yang masih menunggu pembayaran). */
            'qris' => $this->whenLoaded('payment', fn () => $this->payment === null || $status !== OrderStatus::PendingPayment ? null : [
                'status' => $this->payment->status,
                'qr_string' => $this->payment->qr_string,
                'qr_url' => $this->payment->qr_url,
                'expires_at' => $this->payment->expires_at->toIso8601String(),
            ]),
            /** Nomor struk setelah diserahkan. */
            'sale_number' => $this->whenLoaded('sale', fn () => $this->sale?->number),
            'history' => $this->whenLoaded('histories', fn () => $this->histories->map(fn (OrderStatusHistory $history) => [
                'status' => $history->status,
                'note' => $history->note,
                'by' => $history->user?->name,
                'at' => $history->created_at->toIso8601String(),
            ])),
            'cancel_reason' => $this->cancel_reason,
            /** Saldo yang dikembalikan saat batal. */
            'wallet_refunded' => $this->wallet_refunded,
            /** QRIS yang dikembalikan tunai saat batal. */
            'qris_refunded_cash' => $this->qris_refunded_cash,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
