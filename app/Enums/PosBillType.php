<?php

namespace App\Enums;

/**
 * Jenis QR tagihan: dibayar dengan saldo anggota, atau dijadikan kredit belanja potong gaji.
 */
enum PosBillType: string
{
    case Wallet = 'wallet';
    case Credit = 'credit';
}
