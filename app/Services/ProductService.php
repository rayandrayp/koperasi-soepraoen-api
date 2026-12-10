<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductBarcode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductService
{
    private const PRICE_FIELDS = ['purchase_price', 'selling_price'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $barcodes
     */
    public function create(array $data, array $barcodes = []): Product
    {
        return DB::transaction(function () use ($data, $barcodes) {
            $product = Product::create($data);

            foreach ($barcodes as $barcode) {
                $product->barcodes()->create(['barcode' => $barcode]);
            }

            return $product->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {
            $old = $product->only(self::PRICE_FIELDS);
            $product->update($data);

            if ($product->wasChanged(self::PRICE_FIELDS)) {
                $this->audit->record('product.price_changed', $product, $old, $product->only(self::PRICE_FIELDS));
            }

            return $product;
        });
    }

    public function addBarcode(Product $product, string $barcode): ProductBarcode
    {
        return DB::transaction(function () use ($product, $barcode) {
            $created = $product->barcodes()->create(['barcode' => $barcode]);
            $this->audit->record('product.barcode_added', $product, null, ['barcode' => $barcode]);

            return $created;
        });
    }

    public function removeBarcode(Product $product, ProductBarcode $barcode): void
    {
        DB::transaction(function () use ($product, $barcode) {
            $barcode->delete();
            $this->audit->record('product.barcode_removed', $product, ['barcode' => $barcode->barcode], null);
        });
    }

    public function replacePhoto(Product $product, UploadedFile $photo): Product
    {
        $old = $product->photo_path;
        $path = $photo->store("products/{$product->id}", 'public');

        $product->forceFill(['photo_path' => $path])->save();

        if ($old !== null) {
            Storage::disk('public')->delete($old);
        }

        return $product;
    }

    public function removePhoto(Product $product): Product
    {
        if ($product->photo_path !== null) {
            Storage::disk('public')->delete($product->photo_path);
            $product->forceFill(['photo_path' => null])->save();
        }

        return $product;
    }
}
