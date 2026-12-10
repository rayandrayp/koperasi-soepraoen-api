<?php

namespace App\Enums;

/**
 * Tipe mutasi stok. Tipe penjualan dan reservasi online ditambahkan di M3/M6.
 */
enum StockMovementType: string
{
    case OpeningStock = 'opening_stock';
    case PurchaseIn = 'purchase_in';
    case PurchaseVoid = 'purchase_void';
    case Adjustment = 'adjustment';
    case Stocktake = 'stocktake';
}
