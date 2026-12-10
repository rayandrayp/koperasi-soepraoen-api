<?php

namespace App\Http\Controllers;

use App\Http\Requests\Product\StoreProductBarcodeRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Support\Facades\Gate;

class ProductBarcodeController extends Controller
{
    public function __construct(private readonly ProductService $products) {}

    /**
     * Tambah barcode produk
     */
    public function store(StoreProductBarcodeRequest $request, Product $product): ProductResource
    {
        Gate::authorize('update', $product);

        $this->products->addBarcode($product, $request->string('barcode')->value());

        return new ProductResource($product->load(['category', 'unit', 'barcodes']));
    }

    /**
     * Hapus barcode produk
     */
    public function destroy(Product $product, string $barcode): ProductResource
    {
        Gate::authorize('update', $product);

        $record = $product->barcodes()->where('barcode', $barcode)->firstOrFail();
        $this->products->removeBarcode($product, $record);

        return new ProductResource($product->load(['category', 'unit', 'barcodes']));
    }
}
