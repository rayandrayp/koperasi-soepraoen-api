<?php

namespace App\Enums;

/**
 * Tipe mutasi stok. M1 hanya memakai stok awal; tipe lain ditambahkan di M2.
 */
enum StockMovementType: string
{
    case OpeningStock = 'opening_stock';
}
