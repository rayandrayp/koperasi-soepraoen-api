<?php

namespace App\Enums;

/**
 * Status QR tagihan kasir. `expired` dihitung saat dibaca (lihat PosBill::effectiveStatus).
 */
enum PosBillStatus: string
{
    case Waiting = 'waiting';
    case Authorized = 'authorized';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
