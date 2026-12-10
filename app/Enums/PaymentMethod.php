<?php

namespace App\Enums;

/**
 * Metode pembayaran. M3 hanya menerima `cash`; `wallet` (M4) dan `qris` (M5) menyusul.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Wallet = 'wallet';
    case Qris = 'qris';
}
