<?php

namespace App\Enums;

/**
 * Metode pembayaran penjualan. `qris` merujuk ke pembayaran gateway yang sudah lunas (`payments`); `credit` adalah
 * kredit belanja potong gaji yang disetujui anggota lewat QR tagihan bertipe `credit`.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Wallet = 'wallet';
    case Qris = 'qris';
    case Credit = 'credit';
}
