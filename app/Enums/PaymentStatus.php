<?php

namespace App\Enums;

/**
 * Status pembayaran gateway. Hanya status dari gateway yang mengubahnya: `pending` → `paid`,
 * `expired`, `cancelled`, atau `failed`. Pembayaran yang telanjur ditutup masih bisa menjadi
 * `paid` bila gateway kemudian mengonfirmasi pelunasan (uang sudah diterima).
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
