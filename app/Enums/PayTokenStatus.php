<?php

namespace App\Enums;

/**
 * Status kode bayar. `expired` tidak disimpan oleh job; dihitung saat dibaca (lihat WalletPayToken::effectiveStatus).
 */
enum PayTokenStatus: string
{
    case Active = 'active';
    case Claimed = 'claimed';
    case Used = 'used';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
