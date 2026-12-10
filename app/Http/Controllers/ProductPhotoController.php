<?php

namespace App\Http\Controllers;

use App\Http\Requests\Product\UpdateProductPhotoRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

class ProductPhotoController extends Controller
{
    public function __construct(private readonly ProductService $products) {}

    /**
     * Unggah/ganti foto produk
     *
     * Kirim sebagai `multipart/form-data`.
     */
    public function store(UpdateProductPhotoRequest $request, Product $product): ProductResource
    {
        Gate::authorize('update', $product);

        /** @var UploadedFile $photo */
        $photo = $request->file('photo');

        return new ProductResource($this->products->replacePhoto($product, $photo)->load(['category', 'unit', 'barcodes']));
    }

    /**
     * Hapus foto produk
     */
    public function destroy(Product $product): ProductResource
    {
        Gate::authorize('update', $product);

        return new ProductResource($this->products->removePhoto($product)->load(['category', 'unit', 'barcodes']));
    }
}
