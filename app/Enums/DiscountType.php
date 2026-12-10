<?php

namespace App\Enums;

/**
 * Diskon per transaksi: persen dari subtotal (dibulatkan ke bawah) atau nominal rupiah.
 */
enum DiscountType: string
{
    case Percent = 'percent';
    case Amount = 'amount';
}
