<?php

namespace App\Enums;

/**
 * Asal penjualan. `online` dipakai pesanan online (M6).
 */
enum SaleSource: string
{
    case Kasir = 'kasir';
    case Online = 'online';
}
