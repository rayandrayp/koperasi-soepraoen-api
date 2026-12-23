<?php

namespace App\Http\Controllers;

use App\Enums\MemberStatus;
use App\Enums\PaymentMethod;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Http\Requests\Report\ReportRequest;
use App\Http\Requests\Report\StockReportRequest;
use App\Http\Requests\Report\TransactionReportRequest;
use App\Http\Requests\Report\WalletReportRequest;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\ExportFormat;
use App\Http\Support\Export\Formatter;
use App\Http\Support\Export\Labels;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Models\Category;
use App\Models\Member;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Models\WorkUnit;
use App\Services\ReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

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
     * kasir (pesanan online sebagai kanal `online`). `format=csv` mengunduh rincian per hari; `xlsx`/`pdf` memuat ringkasan, per hari, per metode bayar, dan per kasir.
     */
    public function sales(ReportRequest $request): JsonResponse|Response
    {
        $this->authorizeAdmin();
        $report = $this->reports->sales($request->range());

        if ($format = ReportExport::requested($request)) {
            return $this->salesExport($report)->download($request, $format);
        }

        return response()->json(['data' => $report]);
    }

    /**
     * Produk terlaris
     *
     * Per produk dalam rentang: qty, omzet, HPP, laba kotor; urut qty terbanyak.
     */
    public function products(ReportRequest $request): JsonResponse|Response
    {
        $this->authorizeAdmin();
        $range = $request->range();
        $query = $this->reports->products($range);
        $map = function (object $row): array {
            $r = (array) $row;

            return [
                'product_id' => (int) $r['product_id'],
                'sku' => (string) $r['sku'],
                'barcodes' => $r['barcodes'] === null ? [] : explode(', ', (string) $r['barcodes']),
                'name' => (string) $r['name'],
                'category' => (string) $r['category'],
                'unit' => (string) $r['unit'],
                'quantity' => (int) $r['quantity'],
                'transactions' => (int) $r['transactions'],
                'revenue' => (int) $r['revenue'],
                'cost' => (int) $r['cost'],
                'gross_profit' => (int) $r['revenue'] - (int) $r['cost'],
            ];
        };

        if ($format = ReportExport::requested($request)) {
            $totals = DB::query()->fromSub((clone $query)->reorder(), 'r')
                ->selectRaw('COALESCE(SUM(quantity), 0) AS quantity, COALESCE(SUM(revenue), 0) AS revenue, COALESCE(SUM(cost), 0) AS cost')
                ->first();
            $revenue = (int) ($totals->revenue ?? 0);
            $cost = (int) ($totals->cost ?? 0);

            return Report::make('Laporan Barang Terjual', "produk-terlaris-{$range->from}-{$range->to}.csv")
                ->portrait()
                ->range($range)
                ->summary('Total Penjualan (HPJ)', $revenue)
                ->summary('Modal (HPP)', $cost)
                ->summary('Jasa (Laba)', $revenue - $cost)
                ->summary('Qty', (int) ($totals->quantity ?? 0), ColumnType::Integer)
                ->table('Barang terjual', [
                    Column::code('sku', 'Kode Barang', fn (object $r) => $map($r)['sku']),
                    Column::text('nama', 'Nama Barang', fn (object $r) => $map($r)['name'])->width(30),
                    Column::code('barcode', 'Barcode', fn (object $r) => implode(', ', $map($r)['barcodes']))->wrap(),
                    Column::text('kategori', 'Kategori', fn (object $r) => $map($r)['category'])->width(14),
                    Column::integer('qty', 'Qty', fn (object $r) => $map($r)['quantity'])->withTotal(),
                    Column::text('satuan', 'Satuan', fn (object $r) => $map($r)['unit'])->width(9),
                    Column::integer('transaksi', 'Transaksi', fn (object $r) => $map($r)['transactions'])->csvOnly(),
                    Column::money('hpp', 'Total HPP', fn (object $r) => $map($r)['cost'])->withTotal(),
                    Column::money('omzet', 'Total HPJ', fn (object $r) => $map($r)['revenue'])->withTotal(),
                    Column::money('laba_kotor', 'Total Jasa', fn (object $r) => $map($r)['gross_profit'])->withTotal(),
                ], $query)
                ->csvOrder('sku', 'nama', 'qty', 'transaksi', 'omzet', 'hpp', 'laba_kotor')
                ->note('Hanya transaksi selesai; void/retur tidak dihitung. HPJ = penjualan setelah diskon; HPP = harga beli saat transaksi × qty; Jasa = HPJ − HPP.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{product_id: int, sku: string, barcodes: list<string>, name: string, category: string, unit: string, quantity: int, transactions: int, revenue: int, cost: int, gross_profit: int}> */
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
    public function transactions(TransactionReportRequest $request): JsonResponse|Response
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

        if ($format = ReportExport::requested($request)) {
            $profit = fn (Sale $s) => $s->status === SaleStatus::Completed ? $s->total - (int) $s->getAttribute('cost') : 0;
            $methods = [PaymentMethod::Wallet, PaymentMethod::Credit, PaymentMethod::Cash, PaymentMethod::Qris];
            $paymentText = fn (Sale $s) => implode(' + ', array_map(
                fn (PaymentMethod $m) => Labels::of($m),
                array_values(array_filter($methods, fn (PaymentMethod $m) => $paid($s, $m->value) > 0)),
            ));
            $byStatus = (clone $query)->reorder()->toBase()->cloneWithout(['columns'])->cloneWithoutBindings(['select'])->groupBy('status')
                ->selectRaw('status, COUNT(*) AS count, COALESCE(SUM(total), 0) AS total')->get()->keyBy('status');
            $statusCount = fn (SaleStatus $s) => (int) ($byStatus->get($s->value)->count ?? 0);
            $statusTotal = fn (SaleStatus $s) => (int) ($byStatus->get($s->value)->total ?? 0);

            return Report::make('Laporan Riwayat Transaksi Penjualan', "transaksi-{$range->from}-{$range->to}.csv")
                ->portrait()
                ->signer('Petugas/Kasir')
                ->approver()
                ->range($range)
                ->filter('Status', $request->filled('status') ? Labels::value(SaleStatus::class, $request->string('status')->value()) : null)
                ->filter('Sumber', $request->filled('source') ? Labels::value(SaleSource::class, $request->string('source')->value()) : null)
                ->filter('Kasir', $request->filled('cashier_id') ? (string) User::query()->whereKey($request->integer('cashier_id'))->value('name') : null)
                ->summary('Jumlah transaksi', array_sum(array_map($statusCount, SaleStatus::cases())), ColumnType::Integer)
                ->summary('Penjualan selesai', $statusTotal(SaleStatus::Completed))
                ->summary('Void ('.$statusCount(SaleStatus::Voided).' transaksi)', $statusTotal(SaleStatus::Voided))
                ->summary('Retur ('.$statusCount(SaleStatus::Returned).' transaksi)', $statusTotal(SaleStatus::Returned))
                ->table('Transaksi', [
                    Column::code('nomor', 'ID Transaksi', fn (Sale $s) => $s->number),
                    Column::dateTime('waktu', 'Tanggal', fn (Sale $s) => $s->completed_at),
                    Column::text('pelanggan', 'Pelanggan', fn (Sale $s) => $s->member->name ?? 'Umum')->width(22),
                    Column::text('kasir', 'Kasir', fn (Sale $s) => $s->cashier->name)->width(16),
                    Column::text('pembayaran', 'Pembayaran', $paymentText)->width(16),
                    Column::money('total', 'Total', fn (Sale $s) => $s->total)->withTotal(),
                    Column::text('status', 'Status', fn (Sale $s) => $s->status)->width(9),
                    Column::text('sumber', 'Sumber', fn (Sale $s) => $s->source)->csvOnly(),
                    Column::code('no_anggota', 'No. anggota', fn (Sale $s) => $s->member?->member_number)->csvOnly(),
                    Column::code('pesanan', 'No. pesanan', fn (Sale $s) => $s->order?->number)->csvOnly(),
                    Column::money('subtotal', 'Subtotal', fn (Sale $s) => $s->subtotal)->csvOnly(),
                    Column::money('diskon', 'Diskon', fn (Sale $s) => $s->discount_amount)->csvOnly(),
                    Column::money('tunai', 'Tunai', fn (Sale $s) => $paid($s, 'cash'))->csvOnly(),
                    Column::money('qris', 'QRIS', fn (Sale $s) => $paid($s, 'qris'))->csvOnly(),
                    Column::money('saldo', 'Saldo', fn (Sale $s) => $paid($s, 'wallet'))->csvOnly(),
                    Column::money('hpp', 'HPP', fn (Sale $s) => (int) $s->getAttribute('cost'))->csvOnly(),
                    Column::money('laba_kotor', 'Laba kotor', $profit)->csvOnly(),
                    Column::money('kredit', 'Kredit', fn (Sale $s) => $paid($s, 'credit'))->csvOnly(),
                ], $query)
                ->csvOrder('nomor', 'waktu', 'sumber', 'status', 'kasir', 'no_anggota', 'pesanan', 'subtotal', 'diskon', 'total', 'tunai', 'qris', 'saldo', 'hpp', 'laba_kotor')
                ->note('Baris total menjumlahkan semua transaksi yang tampil, termasuk void/retur; penjualan selesai ada di ringkasan.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /**
             * `gross_profit` nol untuk transaksi yang di-void/diretur.
             *
             * @var list<array{id: int, number: string, completed_at: string, source: string, status: string, cashier: array{id: int, name: string}, member: array{id: int, member_number: string, name: string}|null, order_number: string|null, subtotal: int, discount: int, total: int, payments: array{cash: int, qris: int, wallet: int, credit: int}, cost: int, gross_profit: int}>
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
                'payments' => ['cash' => $paid($s, 'cash'), 'qris' => $paid($s, 'qris'), 'wallet' => $paid($s, 'wallet'), 'credit' => $paid($s, 'credit')],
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
    public function stock(StockReportRequest $request): JsonResponse|Response
    {
        $this->authorizeAdmin();
        $search = $request->string('q')->trim()->value();
        $asOf = now((string) config('koperasi.timezone'));
        $valuationNote = 'stok fisik × harga beli saat laporan dibuat ('.$asOf->format('Y-m-d H:i').' WIB)';

        $query = Product::query()
            ->with(['category', 'unit', 'barcodes' => fn ($q) => $q->orderBy('id')])
            ->where('products.is_active', $request->has('is_active') ? $request->boolean('is_active') : true)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('sku', $search)))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->boolean('low_stock'), fn ($q) => $q->where('min_stock', '>', 0)->whereColumn('stock_on_hand', '<=', 'min_stock'));

        $totals = (clone $query)->toBase()->selectRaw('COUNT(*) AS products, COALESCE(SUM(stock_on_hand), 0) AS stock, COALESCE(SUM(purchase_price * stock_on_hand), 0) AS value')->first();

        $query->withReservedQuantity()->selectRaw('purchase_price * stock_on_hand AS stock_value');
        $query = ListQuery::sort($query, $request, 'name');
        $columns = [
            Column::code('sku', 'Kode', fn (Product $p) => $p->sku),
            Column::code('barcode', 'Barcode', fn (Product $p) => self::barcodes($p))->wrap(),
            Column::text('nama', 'Nama Barang', fn (Product $p) => $p->name)->width(32),
            Column::text('kategori', 'Kategori', fn (Product $p) => $p->category->name)->width(16),
            Column::integer('stok_fisik', 'Stok', fn (Product $p) => $p->stock_on_hand)->withTotal(),
            Column::text('satuan', 'Satuan', fn (Product $p) => $p->unit->name)->width(9),
            Column::money('harga_beli', 'HPP', fn (Product $p) => $p->purchase_price),
            Column::money('harga_jual', 'HPJ', fn (Product $p) => $p->selling_price),
            Column::money('nilai_persediaan', 'Nominal HPP', fn (Product $p) => (int) $p->getAttribute('stock_value'))->withTotal(),
            Column::integer('stok_tersedia', 'Stok tersedia', fn (Product $p) => $p->stockAvailable())->csvOnly(),
            Column::integer('stok_minimum', 'Stok min.', fn (Product $p) => $p->min_stock)->csvOnly(),
            Column::boolean('menipis', 'Menipis', fn (Product $p) => $p->min_stock > 0 && $p->stock_on_hand <= $p->min_stock)->csvOnly(),
            Column::text('dasar_nilai', 'Dasar nilai', fn () => $valuationNote)->csvOnly(),
        ];

        if ($format = ReportExport::requested($request)) {
            return Report::make('Daftar Persediaan Barang Toko Primer', 'stok-'.$asOf->format('Y-m-d').'.csv')
                ->periodText('Posisi '.Formatter::longDate($asOf->toDateString()).' pukul '.$asOf->format('H:i').' WIB', $asOf->format('Y-m-d'))
                ->portrait()
                ->filter('Cari', $search !== '' ? $search : null)
                ->filter('Kategori', $request->filled('category_id') ? (string) Category::query()->whereKey($request->integer('category_id'))->value('name') : null)
                ->filter('Status produk', $request->has('is_active') && ! $request->boolean('is_active') ? 'Nonaktif' : null)
                ->filter('Hanya stok menipis', $request->boolean('low_stock') ? 'Ya' : null)
                ->summary('Jumlah produk', (int) ($totals->products ?? 0), ColumnType::Integer)
                ->summary('Total stok', (int) ($totals->stock ?? 0), ColumnType::Integer)
                ->summary('Total nominal HPP', (int) ($totals->value ?? 0))
                ->table('Persediaan', $columns, $query)
                ->csvOrder('sku', 'nama', 'kategori', 'satuan', 'stok_fisik', 'stok_tersedia', 'stok_minimum', 'harga_beli', 'nilai_persediaan', 'menipis', 'dasar_nilai')
                ->note('Stok = stok fisik. HPP = harga beli, HPJ = harga jual saat laporan dibuat. Nominal HPP = '.$valuationNote.'.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{id: int, sku: string, barcodes: list<string>, name: string, category: string, unit: string, stock_on_hand: int, stock_available: int, min_stock: int, purchase_price: int, selling_price: int, stock_value: int, is_low_stock: bool}> */
            'data' => array_map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'barcodes' => $p->barcodes->pluck('barcode')->values()->all(),
                'name' => $p->name,
                'category' => $p->category->name,
                'unit' => $p->unit->name,
                'stock_on_hand' => $p->stock_on_hand,
                'stock_available' => $p->stockAvailable(),
                'min_stock' => $p->min_stock,
                'purchase_price' => $p->purchase_price,
                'selling_price' => $p->selling_price,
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
    public function wallets(WalletReportRequest $request): JsonResponse|Response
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
            Column::code('no_anggota', 'No. anggota', fn (Member $m) => $m->member_number),
            Column::text('nama', 'Nama anggota', fn (Member $m) => $m->name)->width(28),
            Column::text('unit_kerja', 'Unit kerja', fn (Member $m) => $m->workUnit->name)->width(20),
            Column::text('status', 'Status', fn (Member $m) => $m->status)->width(10),
            Column::money('masuk', 'Masuk', fn (Member $m) => (int) $m->getAttribute('credit'))->withTotal(),
            Column::money('keluar', 'Keluar', fn (Member $m) => (int) $m->getAttribute('debit'))->withTotal(),
            Column::money('saldo', 'Saldo saat ini', fn (Member $m) => (int) $m->getAttribute('balance'))->withTotal(),
        ];

        if (($format = ReportExport::requested($request)) === ExportFormat::Csv) {
            return Report::make('Laporan Saldo Anggota', "saldo-anggota-{$range->from}-{$range->to}.csv")->table('Saldo anggota', $columns, $query)->download($request, $format);
        }

        $totals = DB::query()->fromSub((clone $query)->reorder()->toBase(), 'r')
            ->selectRaw('COUNT(*) AS members, COALESCE(SUM(balance), 0) AS balance, COALESCE(SUM(credit), 0) AS credit, COALESCE(SUM(debit), 0) AS debit')
            ->first();

        if ($format !== null) {
            return Report::make('Laporan Saldo Anggota', "saldo-anggota-{$range->from}-{$range->to}.csv")
                ->signer(ReportExport::boardTitle())
                ->range($range)
                ->filter('Cari', $search !== '' ? $search : null)
                ->filter('Status', $request->filled('status') ? Labels::value(MemberStatus::class, $request->string('status')->value()) : null)
                ->filter('Unit kerja', $request->filled('work_unit_id') ? (string) WorkUnit::query()->whereKey($request->integer('work_unit_id'))->value('name') : null)
                ->summary('Jumlah anggota', (int) ($totals->members ?? 0), ColumnType::Integer)
                ->summary('Saldo masuk (periode)', (int) ($totals->credit ?? 0))
                ->summary('Saldo keluar (periode)', (int) ($totals->debit ?? 0))
                ->summary('Saldo beredar saat ini', (int) ($totals->balance ?? 0))
                ->table('Saldo anggota', $columns, $query)
                ->note('Masuk dan keluar dihitung dalam periode laporan; saldo adalah posisi saat laporan dibuat.')
                ->download($request, $format);
        }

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

    /**
     * @param  array<string, mixed>  $report  hasil ReportService::sales()
     */
    private function salesExport(array $report): Report
    {
        /** @var array{from: string, to: string} $range */
        $range = $report['range'];
        /** @var array{transactions: int, subtotal: int, discount: int, total: int, cost: int, gross_profit: int, voided: array{count: int, total: int}, returned: array{count: int, total: int}} $summary */
        $summary = $report['summary'];
        /** @var array{cashiers: list<array{cashier: array{id: int, name: string}, transactions: int, total: int}>, online: array{transactions: int, total: int}} $channels */
        $channels = $report['by_channel'];
        $channelRows = array_map(fn (array $c) => ['name' => 'Kasir: '.$c['cashier']['name'], 'transactions' => $c['transactions'], 'total' => $c['total']], $channels['cashiers']);
        $channelRows[] = ['name' => 'Pesanan online', 'transactions' => $channels['online']['transactions'], 'total' => $channels['online']['total']];

        return Report::make('Laporan Penjualan', "penjualan-{$range['from']}-{$range['to']}.csv")
            ->dates($range['from'], $range['to'])
            ->summary('Jumlah transaksi', $summary['transactions'], ColumnType::Integer)
            ->summary('Subtotal', $summary['subtotal'])
            ->summary('Diskon', $summary['discount'])
            ->summary('Penjualan bersih', $summary['total'])
            ->summary('HPP', $summary['cost'])
            ->summary('Laba kotor', $summary['gross_profit'])
            ->summary('Void ('.$summary['voided']['count'].' transaksi)', $summary['voided']['total'])
            ->summary('Retur ('.$summary['returned']['count'].' transaksi)', $summary['returned']['total'])
            ->table('Per hari', [
                Column::date('tanggal', 'Tanggal', fn (array $d) => $d['date']),
                Column::integer('transaksi', 'Transaksi', fn (array $d) => $d['transactions'])->withTotal(),
                Column::money('total', 'Penjualan bersih', fn (array $d) => $d['total'])->withTotal(),
                Column::money('laba_kotor', 'Laba kotor', fn (array $d) => $d['gross_profit'])->withTotal(),
            ], $report['by_day'])
            ->table('Per metode bayar', [
                Column::text(null, 'Metode bayar', fn (array $m) => PaymentMethod::from($m['method'])),
                Column::integer(null, 'Transaksi', fn (array $m) => $m['transactions']),
                Column::money(null, 'Nominal', fn (array $m) => $m['amount'])->withTotal(),
            ], $report['by_payment_method'])
            ->table('Per kasir', [
                Column::text(null, 'Kanal', fn (array $c) => $c['name'])->width(30),
                Column::integer(null, 'Transaksi', fn (array $c) => $c['transactions'])->withTotal(),
                Column::money(null, 'Penjualan bersih', fn (array $c) => $c['total'])->withTotal(),
            ], $channelRows)
            ->note('Penjualan bersih = transaksi selesai pada tanggalnya (WIB). Void dan retur dikeluarkan dari penjualan dan ditampilkan terpisah.')
            ->note('Laba kotor = penjualan bersih − harga beli saat transaksi × qty. Satu transaksi dapat dibayar dengan lebih dari satu metode.');
    }

    /** Semua barcode produk, dipisah koma (produk boleh punya lebih dari satu barcode). */
    private static function barcodes(Product $product): string
    {
        return $product->barcodes->pluck('barcode')->implode(', ');
    }

    private function authorizeAdmin(): void
    {
        Gate::authorize('viewReports');
    }
}
