<?php

namespace App\Enums;

/**
 * Status penjualan. `voided` dan `returned` hanya bisa dicapai dari `completed`, satu kali.
 */
enum SaleStatus: string
{
    case Completed = 'completed';
    case Voided = 'voided';
    case Returned = 'returned';
}
