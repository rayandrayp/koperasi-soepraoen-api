<?php

namespace App\Enums;

/**
 * Cara bayar pesanan online. Saldo menutup seluruh total; bayar di toko dibayar di kasir.
 */
enum OrderPaymentMethod: string
{
    case Wallet = 'wallet';
    case Qris = 'qris';
    case PayAtStore = 'pay_at_store';
}
