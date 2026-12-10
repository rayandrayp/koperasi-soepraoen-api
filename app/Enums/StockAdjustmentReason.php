<?php

namespace App\Enums;

enum StockAdjustmentReason: string
{
    case Damaged = 'damaged';
    case Expired = 'expired';
    case Lost = 'lost';
    case Correction = 'correction';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Damaged => 'Rusak',
            self::Expired => 'Kedaluwarsa',
            self::Lost => 'Hilang',
            self::Correction => 'Koreksi',
            self::Other => 'Lainnya',
        };
    }
}
