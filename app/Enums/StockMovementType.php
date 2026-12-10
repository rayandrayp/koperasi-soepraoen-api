<?php

namespace App\Enums;

/**
 * Tipe mutasi stok. Tipe reservasi online ditambahkan di M6. `sale_return_in` dipakai void maupun retur.
 */
enum StockMovementType: string
{
    case OpeningStock = 'opening_stock';
    case PurchaseIn = 'purchase_in';
    case PurchaseVoid = 'purchase_void';
    case Adjustment = 'adjustment';
    case Stocktake = 'stocktake';
    case SaleOut = 'sale_out';
    case SaleReturnIn = 'sale_return_in';
}
