<?php

namespace App\Enums;

/**
 * Metode pembayaran penjualan. `qris` merujuk ke pembayaran gateway yang sudah lunas (`payments`).
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Wallet = 'wallet';
    case Qris = 'qris';
}
