<?php

namespace App\Http\Controllers;

use App\Enums\StockAdjustmentReason;
use App\Http\Requests\Stock\ListStockMovementsRequest;
use App\Http\Requests\Stock\StoreStockAdjustmentRequest;
use App\Http\Resources\StockMovementResource;
use App\Http\Support\CsvExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductStockController extends Controller
{
    public function __construct(private readonly StockAdjustmentService $adjustments) {}

    /**
     * Kartu stok produk
     *
     * Semua mutasi stok produk, terbaru di atas. `stock_after` = stok setelah mutasi.
     */
    public function movements(ListStockMovementsRequest $request, Product $product): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('manageStock', $product);

        $query = StockMovement::query()
            ->where('product_id', $product->id)
            ->with(['reference', 'user'])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')->value()))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        $query = ListQuery::sort($query, $request, '-created_at');

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery($query, "kartu-stok-{$product->sku}.csv", [
                'waktu' => fn (StockMovement $m) => $m->created_at,
                'tipe' => fn (StockMovement $m) => $m->type,
                'jumlah' => fn (StockMovement $m) => $m->quantity,
                'stok_setelah' => fn (StockMovement $m) => $m->stock_after,
                'referensi' => fn (StockMovement $m) => $m->reference_type === null ? null : "{$m->reference_type}#{$m->reference_id}",
                'alasan' => fn (StockMovement $m) => $m->reason,
                'oleh' => fn (StockMovement $m) => $m->user?->name,
            ]);
        }

        return StockMovementResource::collection($query->paginate(ListQuery::perPage($request)));
    }

    /**
     * Penyesuaian stok
     *
     * Menambah (positif) atau mengurangi (negatif) stok dengan alasan; tercatat di audit log.
     * Error: `STOCK_INSUFFICIENT` (409) bila stok akan negatif.
     */
    public function adjust(StoreStockAdjustmentRequest $request, Product $product): JsonResponse
    {
        Gate::authorize('manageStock', $product);

        /** @var User $user */
        $user = $request->user();
        $movement = $this->adjustments->adjust(
            $product,
            $request->integer('quantity'),
            StockAdjustmentReason::from($request->string('reason')->value()),
            $request->string('note')->trim()->value(),
            $user,
        );

        return (new StockMovementResource($movement->load(['reference', 'user'])))->response()->setStatusCode(201);
    }
}
