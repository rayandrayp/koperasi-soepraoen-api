<?php

namespace App\Http\Controllers;

use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Http\Requests\Stock\ListStockMovementsRequest;
use App\Http\Requests\Stock\StoreStockAdjustmentRequest;
use App\Http\Resources\StockMovementResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\Labels;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class ProductStockController extends Controller
{
    public function __construct(private readonly StockAdjustmentService $adjustments) {}

    /**
     * Kartu stok produk
     *
     * Semua mutasi stok produk, terbaru di atas. `stock_after` = stok setelah mutasi.
     */
    public function movements(ListStockMovementsRequest $request, Product $product): AnonymousResourceCollection|Response
    {
        Gate::authorize('manageStock', $product);

        $query = StockMovement::query()
            ->where('product_id', $product->id)
            ->with(['reference', 'user'])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')->value()))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        $query = ListQuery::sort($query, $request, '-created_at');

        if ($format = ReportExport::requested($request)) {
            return Report::make('Kartu Stok '.$product->name, "kartu-stok-{$product->sku}.csv")
                ->dates($request->filled('from') ? $request->string('from')->value() : null, $request->filled('to') ? $request->string('to')->value() : null)
                ->filter('SKU', $product->sku)
                ->filter('Tipe', $request->filled('type') ? Labels::value(StockMovementType::class, $request->string('type')->value()) : null)
                ->summary('Stok fisik saat ini', $product->stock_on_hand, ColumnType::Integer)
                ->table('Kartu stok', [
                    Column::dateTime('waktu', 'Waktu', fn (StockMovement $m) => $m->created_at),
                    Column::text('tipe', 'Tipe', fn (StockMovement $m) => $m->type)->width(16),
                    Column::integer('jumlah', 'Jumlah', fn (StockMovement $m) => $m->quantity)->withTotal(),
                    Column::integer('stok_setelah', 'Stok setelah', fn (StockMovement $m) => $m->stock_after),
                    Column::code('referensi', 'Referensi', fn (StockMovement $m) => $m->reference_type === null ? null : "{$m->reference_type}#{$m->reference_id}")->width(20),
                    Column::text('alasan', 'Alasan', fn (StockMovement $m) => $m->reason)->width(26)->wrap(),
                    Column::text('oleh', 'Oleh', fn (StockMovement $m) => $m->user?->name)->width(16),
                ], $query)
                ->note('Jumlah positif = stok masuk, negatif = stok keluar.')
                ->portrait()
                ->download($request, $format);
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
