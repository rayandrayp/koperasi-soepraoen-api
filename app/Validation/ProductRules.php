<?php

namespace App\Validation;

use App\Models\Product;
use Illuminate\Validation\Rule;

/**
 * Aturan data produk (mengikuti prototype), dipakai form API dan impor CSV.
 */
final class ProductRules
{
    public const SKU = ['string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'];

    public const NAME = ['string', 'max:150'];

    public const BARCODE = ['string', 'regex:/^\d{8,13}$/'];

    public const PURCHASE_PRICE = ['integer', 'min:0', 'max:1000000000'];

    public const SELLING_PRICE = ['integer', 'min:100', 'max:1000000000'];

    public const MIN_STOCK = ['integer', 'min:0', 'max:1000000'];

    public const OPENING_STOCK = ['integer', 'min:0', 'max:1000000'];

    /**
     * @return array<string, mixed>
     */
    public static function fields(?Product $product = null): array
    {
        $required = $product === null ? 'required' : 'sometimes';

        return [
            'sku' => [$required, ...self::SKU, Rule::unique('products', 'sku')->ignore($product?->id)],
            'name' => [$required, ...self::NAME],
            'category_id' => [$required, 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'unit_id' => [$required, 'integer', Rule::exists('units', 'id')->where('is_active', true)],
            'purchase_price' => [$required, ...self::PURCHASE_PRICE],
            'selling_price' => [$required, ...self::SELLING_PRICE],
            'min_stock' => ['sometimes', ...self::MIN_STOCK],
            'is_active' => ['sometimes', 'boolean'],
            'is_online' => ['sometimes', 'boolean'],
            'is_favorite' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<mixed>
     */
    public static function barcode(): array
    {
        return ['required', ...self::BARCODE, Rule::unique('product_barcodes', 'barcode')];
    }
}
