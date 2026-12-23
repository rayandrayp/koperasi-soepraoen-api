<?php

namespace App\Http\Controllers\Bridging;

use App\Enums\SaleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bridging\StorePeriodRequest;
use App\Http\Resources\Bridging\BridgingSaleResource;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\StocktakeItem;
use App\Services\ReportService;
use App\Support\BridgingApi;
use App\Support\SyncCursor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Data toko. Laporan per periode memakai query yang sama dengan laporan format PUSKOPAD di API utama dan dikirim
 * utuh (tanpa halaman). Bulan berjalan ditolak `PERIOD_NOT_CLOSED` (409) kecuali `include_open=1`.
 */
class StoreController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    /**
     * Rekap bulanan toko
     *
     * Penjualan bersih per cara bayar, HPP, qty terjual, pembelian/kulakan, dan jasa; sama dengan Laporan
     * Rekapitulasi Bulanan Toko. Cakupan: `store`.
     * Error: `PERIOD_NOT_CLOSED` (409) untuk bulan berjalan tanpa `include_open=1`.
     */
    public function monthly(StorePeriodRequest $request): JsonResponse
    {
        BridgingApi::recordRows(request(), 1);

        return response()->json([
            'data' => $this->reports->monthly($request->period()),
            'meta' => self::periodMeta($request),
        ]);
    }

    /**
     * Rekap belanja per anggota
     *
     * Anggota dengan minimal satu transaksi selesai pada bulan itu; sama dengan Laporan Rekapitulasi Belanja Anggota.
     * Transaksi tanpa anggota tidak masuk. Cakupan: `store`.
     * Error: `PERIOD_NOT_CLOSED` (409) untuk bulan berjalan tanpa `include_open=1`.
     */
    public function memberPurchases(StorePeriodRequest $request): JsonResponse
    {
        $rows = $this->reports->memberPurchases($request->range())->addSelect('members.usipa_customer_id')->get();
        BridgingApi::recordRows(request(), $rows->count());

        return response()->json([
            /** @var list<array{member_id: int, member_number: string, usipa_customer_id: string|null, name: string, rank: string|null, transactions: int, cash: int, credit: int, coupon: int, wallet: int, transfer: int, total: int, service: int}> */
            'data' => $rows->map(function (object $row) {
                $r = (array) $row;

                return [
                    'member_id' => (int) $r['id'],
                    'member_number' => (string) $r['member_number'],
                    'usipa_customer_id' => $r['usipa_customer_id'],
                    'name' => (string) $r['name'],
                    'rank' => $r['rank_name'],
                    'transactions' => (int) $r['transactions'],
                    'cash' => (int) $r['cash'],
                    'credit' => (int) $r['credit'],
                    'coupon' => 0,
                    'wallet' => (int) $r['wallet'],
                    'transfer' => (int) $r['qris'],
                    'total' => (int) $r['total'],
                    'service' => (int) $r['service'],
                ];
            })->all(),
            'meta' => self::periodMeta($request),
        ]);
    }

    /**
     * Barang terjual
     *
     * Per barang pada bulan itu, urut qty terbanyak; sama dengan Laporan Barang Terjual. Cakupan: `store`.
     * Error: `PERIOD_NOT_CLOSED` (409) untuk bulan berjalan tanpa `include_open=1`.
     */
    public function productsSold(StorePeriodRequest $request): JsonResponse
    {
        $rows = $this->reports->products($request->range())->get();
        BridgingApi::recordRows(request(), $rows->count());

        return response()->json([
            /** @var list<array{product_id: int, sku: string, barcodes: list<string>, name: string, category: string, unit: string, quantity: int, revenue: int, cost: int, service: int}> */
            'data' => $rows->map(function (object $row) {
                $r = (array) $row;

                return [
                    'product_id' => (int) $r['product_id'],
                    'sku' => (string) $r['sku'],
                    'barcodes' => $r['barcodes'] === null ? [] : explode(', ', (string) $r['barcodes']),
                    'name' => (string) $r['name'],
                    'category' => (string) $r['category'],
                    'unit' => (string) $r['unit'],
                    'quantity' => (int) $r['quantity'],
                    'revenue' => (int) $r['revenue'],
                    'cost' => (int) $r['cost'],
                    'service' => (int) $r['revenue'] - (int) $r['cost'],
                ];
            })->all(),
            'meta' => self::periodMeta($request),
        ]);
    }

    /**
     * Riwayat pembelian barang (kulakan)
     *
     * Faktur aktif dengan tanggal pembelian pada bulan itu; sama dengan Laporan Riwayat Belanja Barang. Faktur yang
     * dibatalkan tidak dikirim. `payment_method` dan `due_date` selalu null karena belum dicatat. Cakupan: `store`.
     * Error: `PERIOD_NOT_CLOSED` (409) untuk bulan berjalan tanpa `include_open=1`.
     */
    public function purchases(StorePeriodRequest $request): JsonResponse
    {
        $range = $request->range();
        $purchases = $this->reports->purchaseHistory(Purchase::query()->with('supplier')
            ->whereNull('voided_at')
            ->whereBetween('purchased_on', [$range->from, $range->to]))->get();
        BridgingApi::recordRows(request(), $purchases->count());

        return response()->json([
            /** @var list<array{id: int, number: string, supplier_invoice_number: string|null, supplier: string, purchased_on: string, due_date: string|null, payment_method: string|null, quantity: int, total: int, selling_value: int, estimated_service: int}> */
            'data' => $purchases->map(function (Purchase $purchase) {
                $sellingValue = (int) $purchase->getAttribute('selling_value');

                return [
                    'id' => $purchase->id,
                    'number' => $purchase->number,
                    'supplier_invoice_number' => $purchase->invoice_number,
                    'supplier' => $purchase->supplier->name,
                    'purchased_on' => $purchase->purchased_on->toDateString(),
                    'due_date' => null,
                    'payment_method' => null,
                    'quantity' => (int) $purchase->getAttribute('item_quantity'),
                    'total' => $purchase->total_amount,
                    /** Qty × harga jual saat permintaan diterima. */
                    'selling_value' => $sellingValue,
                    'estimated_service' => $sellingValue - (int) $purchase->getAttribute('cost_value'),
                ];
            })->values()->all(),
            'meta' => self::periodMeta($request),
        ]);
    }

    /**
     * Riwayat stok opname
     *
     * Satu baris per barang dari opname yang dikonfirmasi pada bulan itu; sama dengan Laporan Riwayat Stok Opname.
     * Cakupan: `store`.
     * Error: `PERIOD_NOT_CLOSED` (409) untuk bulan berjalan tanpa `include_open=1`.
     */
    public function stocktakes(StorePeriodRequest $request): JsonResponse
    {
        $items = $this->reports->stocktakeItems($request->range())->get();
        BridgingApi::recordRows(request(), $items->count());

        return response()->json([
            'data' => $items->map(fn (StocktakeItem $item) => [
                'id' => $item->id,
                'stocktake_number' => (string) $item->getAttribute('stocktake_number'),
                'confirmed_at' => Carbon::parse((string) $item->getAttribute('confirmed_at'), 'UTC')->toIso8601ZuluString(),
                'product_id' => $item->product_id,
                'sku' => $item->product->sku,
                'name' => $item->product->name,
                'system_quantity' => $item->system_quantity,
                'counted_quantity' => $item->counted_quantity,
                'difference' => $item->difference,
                'unit_cost' => $item->unit_cost,
                'unit_price' => $item->unit_price,
                'difference_cost' => $item->difference * $item->unit_cost,
                'difference_price' => $item->difference * $item->unit_price,
                'counted_by' => (string) $item->getAttribute('counter_name'),
            ])->values()->all(),
            'meta' => self::periodMeta($request),
        ]);
    }

    /**
     * Persediaan barang
     *
     * Posisi saat ini untuk semua barang aktif, urut `id`; sama dengan Daftar Persediaan Barang. Nominal = stok ×
     * harga beli saat ini. Ikuti `meta.next_cursor` sampai `meta.has_more` false. Cakupan: `store`.
     */
    public function stock(Request $request): JsonResponse
    {
        $request->validate([
            /** `meta.next_cursor` dari halaman sebelumnya. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
        ]);
        $serverTime = now()->toIso8601ZuluString();
        $page = SyncCursor::byId(
            Product::query()->where('is_active', true)->with(['category', 'unit', 'barcodes' => fn ($q) => $q->orderBy('id')]),
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return response()->json([
            /** @var list<array{id: int, sku: string, barcodes: list<string>, name: string, category: string, unit: string, stock: int, purchase_price: int, selling_price: int, stock_value: int}> */
            'data' => $page['items']->map(fn (Product $product) => [
                'id' => $product->id,
                'sku' => $product->sku,
                'barcodes' => $product->barcodes->pluck('barcode')->values()->all(),
                'name' => $product->name,
                'category' => $product->category->name,
                'unit' => $product->unit->name,
                'stock' => $product->stock_on_hand,
                'purchase_price' => $product->purchase_price,
                'selling_price' => $product->selling_price,
                'stock_value' => $product->stock_on_hand * $product->purchase_price,
            ])->all(),
            'meta' => [
                /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
                'next_cursor' => $page['next_cursor'],
                'has_more' => $page['has_more'],
                /** Waktu server saat permintaan diterima (ISO 8601 UTC). */
                'server_time' => $serverTime,
            ],
        ]);
    }

    /**
     * Transaksi penjualan (sinkron bertahap)
     *
     * Urut `updated_at, id`, tanpa rincian barang. Void dan retur mengubah `status` transaksi asal, sehingga barisnya
     * terkirim ulang. Sinkron pertama tanpa `updated_since`; ikuti `meta.next_cursor` sampai `meta.has_more` false.
     * Simpan `meta.server_time` dari **halaman pertama** sebagai `updated_since` sinkron berikutnya. `server_time`
     * dimundurkan 5 menit, jadi sebagian baris terkirim ulang; simpan dengan upsert per `id`. Cakupan: `store`.
     */
    public function sales(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            /** Hanya transaksi yang berubah pada/sesudah waktu ini (ISO 8601). Isi dengan `meta.server_time` halaman pertama sinkron sebelumnya. */
            'updated_since' => ['sometimes', 'date'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
            'status' => ['sometimes', Rule::enum(SaleStatus::class)],
            /** Hanya transaksi satu anggota (NRP). */
            'member_number' => ['sometimes', 'string', 'max:50'],
        ]);
        $serverTime = now()->subMinutes(SyncCursor::OVERLAP_MINUTES)->toIso8601ZuluString();
        $query = Sale::query()
            ->with(['member', 'cashier', 'payments', 'reversal'])
            ->withSum('items as cost', DB::raw('unit_cost * quantity'))
            ->when($request->filled('status'), fn ($q) => $q->where('sales.status', $request->string('status')->value()))
            ->when($request->filled('member_number'), fn ($q) => $q->whereHas('member', fn ($q) => $q->where('member_number', $request->string('member_number')->value())));

        $page = SyncCursor::page(
            $query,
            $request->filled('updated_since') ? $request->string('updated_since')->value() : null,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return BridgingSaleResource::collection($page['items'])->additional(['meta' => [
            /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
            /** Waktu server saat permintaan diterima dikurangi 5 menit (ISO 8601 UTC). */
            'server_time' => $serverTime,
        ]]);
    }

    /**
     * @return array{period: string, period_status: 'open'|'closed', server_time: string}
     */
    private static function periodMeta(StorePeriodRequest $request): array
    {
        return [
            'period' => $request->period(),
            'period_status' => $request->periodStatus(),
            'server_time' => now()->toIso8601ZuluString(),
        ];
    }
}
