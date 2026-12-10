<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Menghitung subtotal, diskon, dan total dari harga jual produk saat ini.
 * Diskon per transaksi dibagi ke item secara proporsional (metode sisa terbesar)
 * agar total diskon item sama persis dengan diskon transaksi.
 */
class SaleCalculator
{
    /**
     * Batas subtotal satu transaksi. Menjaga perkalian alokasi diskon tetap dalam bilangan bulat 64-bit.
     */
    public const MAX_SUBTOTAL = 1_000_000_000;

    /**
     * @param  Collection<int, Product>  $products  produk yang dijual, dikunci kolom id
     * @param  list<array{product_id: int, quantity: int}>  $items
     */
    public function calculate(Collection $products, array $items, ?DiscountType $discountType, ?int $discountValue): SaleCalculation
    {
        $lines = [];

        foreach ($items as $index => $item) {
            $product = $products->get($item['product_id']);

            if ($product === null || ! $product->is_active) {
                throw new BusinessException(ErrorCode::ValidationFailed, 'Ada produk yang tidak dapat dijual.', 422, [
                    "items.{$index}.product_id" => ['Produk tidak aktif atau tidak ditemukan.'],
                ]);
            }

            $lines[] = [
                'product' => $product,
                'quantity' => $item['quantity'],
                'unit_price' => $product->selling_price,
                'subtotal' => $item['quantity'] * $product->selling_price,
                'discount_amount' => 0,
                'total' => 0,
            ];
        }

        $subtotal = array_sum(array_column($lines, 'subtotal'));

        if ($subtotal > self::MAX_SUBTOTAL) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Total transaksi melebihi batas.', 422, [
                'items' => ['Subtotal satu transaksi maksimal Rp '.number_format(self::MAX_SUBTOTAL, 0, ',', '.').'.'],
            ]);
        }

        $discount = match ($discountType) {
            null => 0,
            DiscountType::Percent => intdiv($subtotal * (int) $discountValue, 100),
            DiscountType::Amount => (int) $discountValue,
        };

        if ($discount > $subtotal) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Diskon melebihi subtotal.', 422, [
                'discount.value' => ['Diskon tidak boleh melebihi subtotal.'],
            ]);
        }

        $allocation = $this->allocate($discount, array_column($lines, 'subtotal'));

        foreach ($lines as $index => $line) {
            $lines[$index]['discount_amount'] = $allocation[$index];
            $lines[$index]['total'] = $line['subtotal'] - $allocation[$index];
        }

        return new SaleCalculation(
            lines: $lines,
            subtotal: $subtotal,
            discountType: $discountType,
            discountValue: $discountType === null ? null : $discountValue,
            discountAmount: $discount,
            total: $subtotal - $discount,
            maxDiscountWithoutAuthorization: intdiv($subtotal * (int) config('koperasi.pos.max_discount_percent'), 100),
        );
    }

    /**
     * Bagian diskon per baris: dibulatkan ke bawah, sisanya +1 ke baris dengan pecahan terbesar.
     *
     * @param  list<int>  $subtotals
     * @return list<int>
     */
    private function allocate(int $discount, array $subtotals): array
    {
        $total = array_sum($subtotals);

        if ($discount === 0 || $total === 0) {
            return array_fill(0, count($subtotals), 0);
        }

        $shares = [];
        $remainders = [];

        foreach ($subtotals as $index => $subtotal) {
            $shares[$index] = intdiv($discount * $subtotal, $total);
            $remainders[$index] = ($discount * $subtotal) % $total;
        }

        $left = $discount - array_sum($shares);
        // Urutkan pecahan terbesar; baris lebih awal menang bila sama.
        uksort($remainders, fn (int $a, int $b) => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice(array_keys($remainders), 0, $left) as $index) {
            $shares[$index]++;
        }

        return array_values($shares);
    }
}
