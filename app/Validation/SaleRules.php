<?php

namespace App\Validation;

use App\Enums\DiscountType;
use Illuminate\Validation\Rule;

/**
 * Aturan keranjang kasir (item + diskon) dan otorisasi supervisor.
 */
final class SaleRules
{
    public const MAX_ITEMS = 100;

    public const MAX_QUANTITY = 9999;

    /**
     * @return array<string, mixed>
     */
    public static function cart(?string $discountType, bool $orderAllowed = false): array
    {
        return [
            'items' => [$orderAllowed ? 'required_without:order_id' : 'required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('is_active', true)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY],
            /** Diskon per transaksi. Kosongkan bila tanpa diskon. */
            'discount' => ['nullable', 'array:type,value'],
            'discount.type' => ['required_with:discount', Rule::enum(DiscountType::class)],
            /** Persen (1–100, dibulatkan ke bawah ke rupiah) atau nominal rupiah. */
            'discount.value' => ['required_with:discount', 'integer', 'min:1', $discountType === DiscountType::Percent->value ? 'max:100' : 'max:1000000000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function supervisor(): array
    {
        return [
            /** Kredensial admin untuk otorisasi. Tidak perlu bila yang memproses admin. */
            'supervisor' => ['nullable', 'array:username,password'],
            'supervisor.username' => ['required_with:supervisor', 'string', 'max:50'],
            'supervisor.password' => ['required_with:supervisor', 'string', 'max:255'],
        ];
    }
}
