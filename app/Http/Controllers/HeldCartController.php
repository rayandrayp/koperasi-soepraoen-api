<?php

namespace App\Http\Controllers;

use App\Http\Requests\HeldCart\HeldCartRequest;
use App\Http\Resources\HeldCartResource;
use App\Models\HeldCart;
use App\Models\Product;
use App\Models\User;
use App\Services\HeldCartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class HeldCartController extends Controller
{
    public function __construct(private readonly HeldCartService $carts) {}

    /**
     * Daftar keranjang tertahan saya
     *
     * Harga produk yang ditampilkan adalah harga saat ini, bukan saat ditahan.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', HeldCart::class);

        /** @var User $user */
        $user = $request->user();
        $carts = HeldCart::query()->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->get();

        $productIds = $carts->flatMap(fn (HeldCart $cart) => array_column($cart->items, 'product_id'))->unique()->values()->all();
        $products = Product::query()->whereIn('id', $productIds)->get()->keyBy('id')->toBase();

        return new JsonResponse([
            /** @var list<HeldCartResource> */
            'data' => $carts->map(fn (HeldCart $cart) => (new HeldCartResource($cart, $products))->resolve($request))->all(),
        ]);
    }

    /**
     * Tahan keranjang
     *
     * Butuh shift terbuka (`SHIFT_NOT_OPEN`). Maksimal 10 keranjang per kasir. Semua keranjang
     * tertahan dihapus saat shift ditutup.
     */
    public function store(HeldCartRequest $request): JsonResponse
    {
        Gate::authorize('create', HeldCart::class);

        /** @var User $user */
        $user = $request->user();
        $cart = $this->carts->hold($user, $request->cart());

        return $this->present($cart)->response()->setStatusCode(201);
    }

    /**
     * Ubah keranjang tertahan
     */
    public function update(HeldCartRequest $request, HeldCart $heldCart): HeldCartResource
    {
        Gate::authorize('update', $heldCart);

        $heldCart->update($request->cart());

        return $this->present($heldCart);
    }

    /**
     * Hapus keranjang tertahan
     *
     * Dipanggil setelah keranjang dilanjutkan (dibayar) atau dibatalkan.
     */
    public function destroy(HeldCart $heldCart): Response
    {
        Gate::authorize('delete', $heldCart);

        $heldCart->delete();

        return response()->noContent();
    }

    private function present(HeldCart $cart): HeldCartResource
    {
        $products = Product::query()->whereIn('id', array_column($cart->items, 'product_id'))->get()->keyBy('id')->toBase();

        return new HeldCartResource($cart, $products);
    }
}
