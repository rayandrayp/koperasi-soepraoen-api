<?php

namespace App\Enums;

/**
 * Void: sebelum shift penjualan ditutup. Retur: sesudahnya, dalam batas hari retur.
 */
enum SaleReversalType: string
{
    case Void = 'void';
    case Return = 'return';
}
