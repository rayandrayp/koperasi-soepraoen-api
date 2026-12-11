<?php

namespace App\Http\Requests\Concerns;

use App\Enums\DiscountType;

/**
 * Membaca keranjang (item, diskon) dan kredensial supervisor yang sudah divalidasi.
 */
trait ReadsCart
{
    /**
     * @return list<array{product_id: int, quantity: int}>
     */
    public function cartItems(): array
    {
        /** @var list<array{product_id: int|string, quantity: int|string}> $items */
        $items = $this->validated('items') ?? [];

        return array_map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
        ], $items);
    }

    public function discountType(): ?DiscountType
    {
        $type = $this->validated('discount.type');

        return is_string($type) ? DiscountType::from($type) : null;
    }

    public function discountValue(): ?int
    {
        $value = $this->validated('discount.value');

        return $value === null ? null : (int) $value;
    }

    /**
     * @return array{username: string, password: string}|null
     */
    public function supervisor(): ?array
    {
        $supervisor = $this->validated('supervisor');

        if (! is_array($supervisor)) {
            return null;
        }

        return ['username' => (string) $supervisor['username'], 'password' => (string) $supervisor['password']];
    }
}
