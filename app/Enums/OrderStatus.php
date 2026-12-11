<?php

namespace App\Enums;

/**
 * Status pesanan online: `pending_payment` → `paid` → `preparing` → `ready_for_pickup` → `completed`;
 * cabang `cancelled` dan `expired`. Reservasi stok aktif selama status belum final
 * (untuk `pending_payment`, hanya sampai batas waktunya).
 */
enum OrderStatus: string
{
    case PendingPayment = 'pending_payment';
    case Paid = 'paid';
    case Preparing = 'preparing';
    case ReadyForPickup = 'ready_for_pickup';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    /**
     * Status yang menahan reservasi stok.
     *
     * @return list<self>
     */
    public static function reserving(): array
    {
        return [self::PendingPayment, self::Paid, self::Preparing, self::ReadyForPickup];
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled, self::Expired], true);
    }
}
