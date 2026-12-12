<?php

namespace App\Http\Resources;

use App\Services\SaleCalculation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SaleCalculation
 */
class SalePreviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * Baris keranjang; `stock_sufficient` false bila stok saat ini kurang dari jumlah (penjualan akan ditolak `STOCK_INSUFFICIENT`).
             *
             * @var list<array{product: ProductSummaryResource, unit_price: int, quantity: int, subtotal: int, discount_amount: int, total: int, stock_sufficient: bool}>
             */
            'items' => array_map(fn (array $line) => [
                'product' => new ProductSummaryResource($line['product']),
                'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'subtotal' => $line['subtotal'],
                'discount_amount' => $line['discount_amount'],
                'total' => $line['total'],
                'stock_sufficient' => $line['product']->stock_on_hand >= $line['quantity'],
            ], $this->lines),
            'subtotal' => $this->subtotal,
            'discount' => [
                'type' => $this->discountType,
                'value' => $this->discountValue,
                'amount' => $this->discountAmount,
            ],
            /** Total yang harus dibayar; kirim sebagai jumlah `payments[].amount`. */
            'total' => $this->total,
            /** Diskon maksimal tanpa otorisasi admin (rupiah). */
            'max_discount_without_authorization' => $this->maxDiscountWithoutAuthorization,
            'requires_authorization' => $this->requiresAuthorization(),
        ];
    }
}
