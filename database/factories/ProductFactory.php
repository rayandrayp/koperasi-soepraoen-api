<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $purchase = fake()->numberBetween(10, 500) * 100;

        return [
            'sku' => fake()->unique()->bothify('SKU-#####'),
            'name' => fake()->words(3, true),
            'category_id' => Category::factory(),
            'unit_id' => Unit::factory(),
            'purchase_price' => $purchase,
            'selling_price' => $purchase + 1000,
            'min_stock' => 5,
            'is_active' => true,
            'is_online' => false,
            'is_favorite' => false,
        ];
    }

    public function withBarcode(string $barcode): static
    {
        return $this->afterCreating(fn (Product $product) => $product->barcodes()->create(['barcode' => $barcode]));
    }
}
