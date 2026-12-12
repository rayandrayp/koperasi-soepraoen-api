<?php

namespace App\Http\Controllers;

use App\Enums\SaleStatus;
use App\Http\Requests\Report\ReportRequest;
use App\Http\Requests\Report\StockReportRequest;
use App\Http\Requests\Report\TransactionReportRequest;
use App\Http\Requests\Report\WalletReportRequest;
use App\Http\Support\CsvExport;
use App\Http\Support\ListQuery;
use App\Models\Member;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Services\ReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laporan dan dashboard admin. Penjualan bersih = transaksi `completed` pada tanggalnya (WIB); void/retur
 * dikeluarkan dari tanggal aslinya dan ditampilkan terpisah. Laba kotor = total item − harga beli snapshot × qty.
 */
class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    /**
     * Dashboard admin
     *
     * Penjualan hari ini (termasuk online), anggota aktif, saldo beredar, stok menipis, pesanan yang perlu
     * disiapkan, grafik 7/30 hari, 10 transaksi terbaru, dan 5 produk terlaris 30 hari.
     */
    public function dashboard(): JsonResponse
    {
        $this->authorizeAdmin();

        return response()->json(['data' => $this->reports->dashboard()]);
    }

    /**
     * Laporan penjualan
     *
     * Ringkasan (transaksi, subtotal, diskon, total, HPP, laba kotor, void/retur), per hari, per metode bayar, dan per
     * kasir (pesanan online sebagai kanal `online`). `format=csv` mengunduh rincian per hari.
     */
    public function sales(ReportRequest $request): JsonResponse|StreamedResponse
    {
        $this->authorizeAdmin();
        $report = $this->reports->sales($request->range());

        if (CsvExport::requested($request)) {
            /** @var list<array{date: string, transactions: int, total: int, gross_profit: int}> $days */
            $days = $report['by_day'];

            return CsvExport::download(
                "penjualan-{$report['range']['from']}-{$report['range']['to']}.csv",
                ['tanggal', 'transaksi', 'total', 'laba_kotor'],
                array_map(fn (array $day) => [$day['date'], $day['transactions'], $day['total'], $day['gross_profit']], $days),
            );
        }

        return response()->json(['data' => $report]);
    }

    /**
     * Produk terlaris
     *
     * Per produk dalam rentang: qty, omzet, HPP, laba kotor; urut qty terbanyak.
     */
    public function products(ReportRequest $request): JsonResponse|StreamedResponse
    {
        $this->authorizeAdmin();
        $range = $request->range();
        $query = $this->reports->products($range);
        $map = function (object $row): array {
            $r = (array) $row;

            return [
                'product_id' => (int) $r['product_id'],
                'sku' => (string) $r['sku'],
                'name' => (string) $r['name'],
                'quantity' => (int) $r['quantity'],
                'transactions' => (int) $r['transactions'],
                'revenue' => (int) $r['revenue'],
                'cost' => (int) $r['cost'],
                'gross_profit' => (int) $r['revenue'] - (int) $r['cost'],
            ];
        };

        if (CsvExport::requested($request)) {
            return CsvExport::download(
                "produk-terlaris-{$range->from}-{$range->to}.csv",
                ['sku', 'nama', 'qty', 'transaksi', 'omzet', 'hpp', 'laba_kotor'],
                (function () use ($query, $map) {
                    foreach ($query->cursor() as $row) {
                        $line = $map($row);
                        yield [$line['sku'], $line['name'], $line['quantity'], $line['transactions'], $line['revenue'], $line['cost'], $line['gross_profit']];
                    }
                })(),
            );
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{product_id: int, sku: string, name: string, quantity: int, transactions: int, revenue: int, cost: int, gross_profit: int}> */
            'data' => array_map($map, $page->items()),
            'range' => $range->toArray(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Daftar transaksi
     *
     * Semua penjualan dalam rentang (filter `status`, `source`, `cashier_id`) dengan rincian metode bayar dan laba kotor.
     */
    public function transactions(TransactionReportRequest $request): JsonResponse|StreamedResponse
    {
        $this->authorizeAdmin();
        $range = $request->range();

        $query = Sale::query()
            ->with(['cashier', 'member', 'order', 'payments'])
            ->withSum('items as cost', DB::raw('unit_cost * quantity'))
            ->whereBetween('completed_at', [$range->startUtc(), $range->endUtc()])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->string('source')->value()))
            ->when($request->filled('cashier_id'), fn ($q) => $q->where('cashier_id', $request->integer('cashier_id')))
            ->orderBy('completed_at')
            ->orderBy('id');

        $paid = fn (Sale $sale, string $method) => (int) $sale->payments->first(fn (SalePayment $p) => $p->method->value === $method)?->amount;

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery($query, "transaksi-{$range->from}-{$range->to}.csv", [
                'nomor' => fn (Sale $s) => $s->number,
                'waktu' => fn (Sale $s) => $s->completed_at,
                'sumber' => fn (Sale $s) => $s->source,
                'status' => fn (Sale $s) => $s->status,
                'kasir' => fn (Sale $s) => $s->cashier->name,
                'no_anggota' => fn (Sale $s) => $s->member?->member_number,
                'pesanan' => fn (Sale $s) => $s->order?->number,
                'subtotal' => fn (Sale $s) => $s->subtotal,
                'diskon' => fn (Sale $s) => $s->discount_amount,
                'total' => fn (Sale $s) => $s->total,
                'tunai' => fn (Sale $s) => $paid($s, 'cash'),
                'qris' => fn (Sale $s) => $paid($s, 'qris'),
                'saldo' => fn (Sale $s) => $paid($s, 'wallet'),
                'hpp' => fn (Sale $s) => (int) $s->getAttribute('cost'),
                'laba_kotor' => fn (Sale $s) => $s->status === SaleStatus::Completed ? $s->total - (int) $s->getAttribute('cost') : 0,
            ]);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /**
             * `gross_profit` nol untuk transaksi yang di-void/diretur.
             *
             * @var list<array{id: int, number: string, completed_at: string, source: string, status: string, cashier: array{id: int, name: string}, member: array{id: int, member_number: string, name: string}|null, order_number: string|null, subtotal: int, discount: int, total: int, payments: array{cash: int, qris: int, wallet: int}, cost: int, gross_profit: int}>
             */
            'data' => array_map(fn (Sale $s) => [
                'id' => $s->id,
                'number' => $s->number,
                'completed_at' => $s->completed_at->toIso8601String(),
                'source' => $s->source->value,
                'status' => $s->status->value,
                'cashier' => ['id' => $s->cashier->id, 'name' => $s->cashier->name],
                'member' => $s->member === null ? null : ['id' => $s->member->id, 'member_number' => $s->member->member_number, 'name' => $s->member->name],
                'order_number' => $s->order?->number,
                'subtotal' => $s->subtotal,
                'discount' => $s->discount_amount,
                'total' => $s->total,
                'payments' => ['cash' => $paid($s, 'cash'), 'qris' => $paid($s, 'qris'), 'wallet' => $paid($s, 'wallet')],
                'cost' => (int) $s->getAttribute('cost'),
                'gross_profit' => $s->status === SaleStatus::Completed ? $s->total - (int) $s->getAttribute('cost') : 0,
            ], $page->items()),
            'range' => $range->toArray(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Laporan stok
     *
     * Stok fisik, stok tersedia (dikurangi pesanan online), dan nilai persediaan (harga beli × stok fisik).
     * `totals` dihitung dari seluruh hasil filter. `valuation` menjelaskan dasar nilai: stok fisik dan harga beli
     * yang tercatat pada `valuation.as_of`, bukan posisi atau harga pada tanggal lampau. CSV memuat keterangan yang
     * sama di kolom `dasar_nilai`.
     */
    public function stock(StockReportRequest $request): JsonResponse|StreamedResponse
    {
        $this->authorizeAdmin();
        $search = $request->string('q')->trim()->value();
        $asOf = now((string) config('koperasi.timezone'));
        $valuationNote = 'stok fisik × harga beli saat laporan dibuat ('.$asOf->format('Y-m-d H:i').' WIB)';

        $query = Product::query()
            ->with(['category', 'unit'])
            ->where('products.is_active', $request->has('is_active') ? $request->boolean('is_active') : true)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('sku', $search)))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->boolean('low_stock'), fn ($q) => $q->where('min_stock', '>', 0)->whereColumn('stock_on_hand', '<=', 'min_stock'));

        $totals = (clone $query)->toBase()->selectRaw('COUNT(*) AS products, COALESCE(SUM(stock_on_hand), 0) AS stock, COALESCE(SUM(purchase_price * stock_on_hand), 0) AS value')->first();

        $query->withReservedQuantity()->selectRaw('purchase_price * stock_on_hand AS stock_value');
        $query = ListQuery::sort($query, $request, 'name');
        $columns = [
            'sku' => fn (Product $p) => $p->sku,
            'nama' => fn (Product $p) => $p->name,
            'kategori' => fn (Product $p) => $p->category->name,
            'satuan' => fn (Product $p) => $p->unit->name,
            'stok_fisik' => fn (Product $p) => $p->stock_on_hand,
            'stok_tersedia' => fn (Product $p) => $p->stockAvailable(),
            'stok_minimum' => fn (Product $p) => $p->min_stock,
            'harga_beli' => fn (Product $p) => $p->purchase_price,
            'nilai_persediaan' => fn (Product $p) => (int) $p->getAttribute('stock_value'),
            'menipis' => fn (Product $p) => $p->min_stock > 0 && $p->stock_on_hand <= $p->min_stock,
            'dasar_nilai' => fn () => $valuationNote,
        ];

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery($query, 'stok-'.$asOf->format('Y-m-d').'.csv', $columns);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{id: int, sku: string, name: string, category: string, unit: string, stock_on_hand: int, stock_available: int, min_stock: int, purchase_price: int, stock_value: int, is_low_stock: bool}> */
            'data' => array_map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'category' => $p->category->name,
                'unit' => $p->unit->name,
                'stock_on_hand' => $p->stock_on_hand,
                'stock_available' => $p->stockAvailable(),
                'min_stock' => $p->min_stock,
                'purchase_price' => $p->purchase_price,
                'stock_value' => (int) $p->getAttribute('stock_value'),
                'is_low_stock' => $p->min_stock > 0 && $p->stock_on_hand <= $p->min_stock,
            ], $page->items()),
            'totals' => [
                'products' => (int) ($totals->products ?? 0),
                'stock_on_hand' => (int) ($totals->stock ?? 0),
                'stock_value' => (int) ($totals->value ?? 0),
            ],
            'valuation' => [
                'method' => 'current_purchase_price',
                'description' => 'Nilai persediaan = '.$valuationNote.'.',
                'as_of' => $asOf->toIso8601String(),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Laporan saldo anggota
     *
     * Saldo saat ini per anggota serta total masuk dan keluar dalam rentang. `totals` dihitung dari seluruh hasil filter.
     */
    public function wallets(WalletReportRequest $request): JsonResponse|StreamedResponse
    {
        $this->authorizeAdmin();
        $range = $request->range();
        $search = $request->string('q')->trim()->value();

        $movements = fn (string $sign) => DB::table('wallet_transactions')
            ->whereColumn('wallet_transactions.wallet_id', 'wallets.id')
            ->whereBetween('wallet_transactions.created_at', [$range->startUtc(), $range->endUtc()])
            ->where('wallet_transactions.amount', $sign, 0)
            ->selectRaw('COALESCE(SUM(ABS(wallet_transactions.amount)), 0)');

        $query = Member::query()
            ->with('workUnit')
            ->join('wallets', 'wallets.member_id', '=', 'members.id')
            ->select('members.*', 'wallets.balance AS balance')
            ->selectSub($movements('>'), 'credit')
            ->selectSub($movements('<'), 'debit')
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('members.member_number', $search)->orWhere('members.name', 'like', '%'.addcslashes($search, '%_\\').'%')))
            ->when($request->filled('status'), fn (Builder $q) => $q->where('members.status', $request->string('status')->value()))
            ->when($request->filled('work_unit_id'), fn (Builder $q) => $q->where('members.work_unit_id', $request->integer('work_unit_id')))
            ->orderBy('members.member_number');

        $columns = [
            'no_anggota' => fn (Member $m) => $m->member_number,
            'nama' => fn (Member $m) => $m->name,
            'unit_kerja' => fn (Member $m) => $m->workUnit->name,
            'status' => fn (Member $m) => $m->status,
            'masuk' => fn (Member $m) => (int) $m->getAttribute('credit'),
            'keluar' => fn (Member $m) => (int) $m->getAttribute('debit'),
            'saldo' => fn (Member $m) => (int) $m->getAttribute('balance'),
        ];

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery($query, "saldo-anggota-{$range->from}-{$range->to}.csv", $columns);
        }

        $totals = DB::query()->fromSub((clone $query)->reorder()->toBase(), 'r')
            ->selectRaw('COUNT(*) AS members, COALESCE(SUM(balance), 0) AS balance, COALESCE(SUM(credit), 0) AS credit, COALESCE(SUM(debit), 0) AS debit')
            ->first();
        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{id: int, member_number: string, name: string, work_unit: string, status: string, credit: int, debit: int, balance: int}> */
            'data' => array_map(fn (Member $m) => [
                'id' => $m->id,
                'member_number' => $m->member_number,
                'name' => $m->name,
                'work_unit' => $m->workUnit->name,
                'status' => $m->status->value,
                'credit' => (int) $m->getAttribute('credit'),
                'debit' => (int) $m->getAttribute('debit'),
                'balance' => (int) $m->getAttribute('balance'),
            ], $page->items()),
            'range' => $range->toArray(),
            'totals' => [
                'members' => (int) ($totals->members ?? 0),
                'balance' => (int) ($totals->balance ?? 0),
                'credit' => (int) ($totals->credit ?? 0),
                'debit' => (int) ($totals->debit ?? 0),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function authorizeAdmin(): void
    {
        Gate::authorize('viewReports');
    }
}
