<?php

namespace App\Enums;

enum StoreCreditStatus: string
{
    /** Masih punya angsuran yang belum dibayar. */
    case Active = 'active';
    /** Dibatalkan karena penjualannya di-void atau diretur. */
    case Cancelled = 'cancelled';
}
