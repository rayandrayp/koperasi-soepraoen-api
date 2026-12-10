<?php

namespace App\Http\Controllers;

use App\Http\Requests\Purchase\ListPurchasesRequest;
use App\Http\Requests\Purchase\StorePurchaseRequest;
use App\Http\Requests\Purchase\VoidPurchaseRequest;
use App\Http\Resources\PurchaseResource;
use App\Http\Support\ListQuery;
use App\Models\Purchase;
use App\Models\User;
use App\Services\PurchaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class PurchaseController extends Controller
{
    private const RELATIONS = ['supplier', 'items.product', 'creator', 'voider'];

    public function __construct(private readonly PurchaseService $purchases) {}

    /**
     * Daftar pembelian
     */
    public function index(ListPurchasesRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Purchase::class);

        $search = $request->string('q')->trim()->value();

        $query = Purchase::query()
            ->with(['supplier', 'creator', 'voider'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('number', 'like', "{$search}%")
                ->orWhere('invoice_number', 'like', "{$search}%")))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('purchased_on', '>=', $request->string('from')->value()))
            ->when($request->filled('to'), fn ($q) => $q->where('purchased_on', '<=', $request->string('to')->value()))
            ->when($request->input('status') === 'active', fn ($q) => $q->whereNull('voided_at'))
            ->when($request->input('status') === 'voided', fn ($q) => $q->whereNotNull('voided_at'));

        return PurchaseResource::collection(ListQuery::sort($query, $request, '-purchased_on')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Catat pembelian (barang masuk)
     *
     * Stok setiap produk bertambah (mutasi `purchase_in`) dan harga beli produk diperbarui ke `unit_cost`
     * (tercatat di audit log). Total dihitung server. Pembelian langsung final; koreksi lewat void.
     */
    public function store(StorePurchaseRequest $request): JsonResponse
    {
        Gate::authorize('create', Purchase::class);

        /** @var User $user */
        $user = $request->user();
        $purchase = $this->purchases->create(
            $request->safe()->only(['supplier_id', 'invoice_number', 'purchased_on', 'notes']),
            $request->items(),
            $user,
        );

        return (new PurchaseResource($purchase->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /**
     * Detail pembelian
     */
    public function show(Purchase $purchase): PurchaseResource
    {
        Gate::authorize('view', $purchase);

        return new PurchaseResource($purchase->load(self::RELATIONS));
    }

    /**
     * Batalkan pembelian
     *
     * Membuat mutasi pembalik `purchase_void`. Error: `STOCK_INSUFFICIENT` (409) bila stok sudah terpakai,
     * `PURCHASE_ALREADY_VOIDED` (409). Harga beli produk tidak dikembalikan.
     */
    public function void(VoidPurchaseRequest $request, Purchase $purchase): PurchaseResource
    {
        Gate::authorize('update', $purchase);

        /** @var User $user */
        $user = $request->user();
        $voided = $this->purchases->void($purchase, $request->string('reason')->value(), $user);

        return new PurchaseResource($voided->load(self::RELATIONS));
    }
}
