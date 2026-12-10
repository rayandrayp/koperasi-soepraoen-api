<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Models\Product;

/**
 * Hasil perhitungan harga penjualan oleh server.
 */
final readonly class SaleCalculation
{
    /**
     * @param  list<array{product: Product, quantity: int, unit_price: int, subtotal: int, discount_amount: int, total: int}>  $lines
     */
    public function __construct(
        public array $lines,
        public int $subtotal,
        public ?DiscountType $discountType,
        public ?int $discountValue,
        public int $discountAmount,
        public int $total,
        public int $maxDiscountWithoutAuthorization,
    ) {}

    public function requiresAuthorization(): bool
    {
        return $this->discountAmount > $this->maxDiscountWithoutAuthorization;
    }
}
