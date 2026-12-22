<?php

namespace App\Enums;

enum StoreCreditStatus: string
{
    /** Masih punya angsuran yang belum dibayar. */
    case Active = 'active';
    /** Semua angsuran sudah dibayar. */
    case PaidOff = 'paid_off';
    /** Dibatalkan karena penjualannya di-void atau diretur. */
    case Cancelled = 'cancelled';
}
