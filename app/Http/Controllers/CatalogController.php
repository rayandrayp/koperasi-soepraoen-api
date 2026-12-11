<?php

namespace App\Http\Controllers;

use App\Http\Requests\Catalog\ListCatalogRequest;
use App\Http\Resources\CatalogProductResource;
use App\Http\Support\ListQuery;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Katalog belanja online untuk anggota.
 */
class CatalogController extends Controller
{
    /**
     * Katalog produk
     *
     * Hanya produk aktif yang dijual online. `stock_available` sudah dikurangi pesanan online yang masih
     * menahan stok.
     */
    public function products(ListCatalogRequest $request): AnonymousResourceCollection
    {
        $search = $request->string('q')->trim()->value();

        $query = $this->online(Product::query())
            ->with(['category', 'unit'])
            ->withReservedQuantity()
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->boolean('in_stock'), fn ($q) => $q->havingRaw('products.stock_on_hand > reserved_quantity'));

        return CatalogProductResource::collection(ListQuery::sort($query, $request, 'name')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Detail produk katalog
     *
     * Bentuk sama dengan item katalog. 404 `NOT_FOUND` bila produk tidak aktif atau tidak dijual online.
     */
    public function product(int $product): CatalogProductResource
    {
        return new CatalogProductResource(
            $this->online(Product::query())->with(['category', 'unit'])->withReservedQuantity()->whereKey($product)->firstOrFail(),
        );
    }

    /**
     * Kategori katalog
     *
     * Kategori aktif yang punya produk online.
     */
    public function categories(): JsonResponse
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->whereIn('id', $this->online(Product::query())->whereNotNull('category_id')->select('category_id'))
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json(['data' => $categories->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name])]);
    }

    /**
     * Info toko
     *
     * Jam buka untuk ditampilkan di aplikasi; pemesanan tetap bisa di luar jam buka.
     */
    public function store(): JsonResponse
    {
        return response()->json(['data' => [
            /** Jam buka (HH:MM, zona waktu toko). */
            'open_at' => (string) config('koperasi.orders.store_hours.open'),
            'close_at' => (string) config('koperasi.orders.store_hours.close'),
            'timezone' => (string) config('koperasi.timezone'),
            /** Batas bayar QRIS dan batas ambil pesanan bayar di toko (menit). */
            'qris_reservation_minutes' => (int) config('koperasi.orders.qris_reservation_minutes'),
            'pay_at_store_reservation_minutes' => (int) config('koperasi.orders.pay_at_store_reservation_minutes'),
        ]]);
    }

    /**
     * @template TQuery of Builder<Product>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function online(Builder $query): Builder
    {
        return $query->where('products.is_active', true)->where('products.is_online', true);
    }
}
