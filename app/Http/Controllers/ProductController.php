<?php

namespace App\Http\Controllers;

use App\Http\Requests\Product\ListProductsRequest;
use App\Http\Requests\Product\LookupProductRequest;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Http\Support\ListQuery;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ProductController extends Controller
{
    private const RELATIONS = ['category', 'unit', 'barcodes'];

    public function __construct(private readonly ProductService $products) {}

    /**
     * Daftar produk
     *
     * Untuk admin dan kasir.
     */
    public function index(ListProductsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Product::class);

        $search = $request->string('q')->trim()->value();

        $query = Product::query()
            ->with(self::RELATIONS)
            ->withReservedQuantity()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('sku', 'like', "{$search}%")
                ->orWhereIn('id', ProductBarcode::query()->select('product_id')->where('barcode', $search))))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->has('is_online'), fn ($q) => $q->where('is_online', $request->boolean('is_online')))
            ->when($request->has('is_favorite'), fn ($q) => $q->where('is_favorite', $request->boolean('is_favorite')))
            ->when($request->boolean('low_stock'), fn ($q) => $q->where('min_stock', '>', 0)->whereColumn('stock_on_hand', '<=', 'min_stock'));

        return ProductResource::collection(ListQuery::sort($query, $request, 'name')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Cari produk dari barcode
     *
     * Pencocokan tepat untuk pemindaian di kasir. 404 `NOT_FOUND` bila barcode tidak dikenal.
     * Produk nonaktif tetap dikembalikan (`is_active: false`) agar kasir mendapat pesan yang jelas.
     */
    public function lookup(LookupProductRequest $request): ProductResource
    {
        Gate::authorize('viewAny', Product::class);

        $product = Product::query()
            ->with(self::RELATIONS)
            ->withReservedQuantity()
            ->whereHas('barcodes', fn ($q) => $q->where('barcode', $request->string('barcode')->value()))
            ->firstOrFail();

        return new ProductResource($product);
    }

    /**
     * Tambah produk
     *
     * Stok awal tidak diisi di sini; gunakan impor produk, pembelian, atau penyesuaian stok.
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $data = $request->safe()->except('barcodes');
        /** @var list<string> $barcodes */
        $barcodes = $request->validated('barcodes', []);

        return (new ProductResource($this->products->create($data, $barcodes)->load(self::RELATIONS)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Detail produk
     */
    public function show(Product $product): ProductResource
    {
        Gate::authorize('view', $product);

        return new ProductResource($product->load(self::RELATIONS));
    }

    /**
     * Ubah produk
     *
     * Perubahan harga beli/jual tercatat di audit log. Produk tidak dihapus; nonaktifkan dengan `is_active: false`.
     */
    public function update(UpdateProductRequest $request, Product $product): ProductResource
    {
        Gate::authorize('update', $product);

        return new ProductResource($this->products->update($product, $request->validated())->load(self::RELATIONS));
    }
}
