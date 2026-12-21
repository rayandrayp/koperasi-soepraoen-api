<?php

namespace App\Http\Controllers;

use App\Http\Requests\Purchase\ListPurchasesRequest;
use App\Http\Requests\Purchase\StorePurchaseRequest;
use App\Http\Requests\Purchase\VoidPurchaseRequest;
use App\Http\Resources\PurchaseResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PurchaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class PurchaseController extends Controller
{
    private const RELATIONS = ['supplier', 'items.product', 'creator', 'voider'];

    public function __construct(private readonly PurchaseService $purchases) {}

    /**
     * Daftar pembelian
     *
     * `format=xlsx|pdf|csv` mengunduh Laporan Riwayat Belanja Barang (format PUSKOPAD) dengan filter yang sama;
     * tanpa `status`, unduhan hanya memuat pembelian aktif.
     */
    public function index(ListPurchasesRequest $request): AnonymousResourceCollection|Response
    {
        Gate::authorize('viewAny', Purchase::class);

        $search = $request->string('q')->trim()->value();
        $format = ReportExport::requested($request);
        $status = $request->input('status', $format !== null ? 'active' : null);

        $query = Purchase::query()
            ->with(['supplier', 'creator', 'voider'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('number', 'like', "{$search}%")
                ->orWhere('invoice_number', 'like', "{$search}%")))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('purchased_on', '>=', $request->string('from')->value()))
            ->when($request->filled('to'), fn ($q) => $q->where('purchased_on', '<=', $request->string('to')->value()))
            ->when($status === 'active', fn ($q) => $q->whereNull('voided_at'))
            ->when($status === 'voided', fn ($q) => $q->whereNotNull('voided_at'));

        if ($format !== null) {
            return $this->historyReport($request, $query, $status)->download($request, $format);
        }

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

    /**
     * Laporan Riwayat Belanja Barang (PUSKOPAD). Jenis selalu "Primer" (Toko Sekunder belum ada); metode bayar dan
     * jatuh tempo belum dicatat di pembelian, jadi ditulis "–". HPJ memakai harga jual produk saat laporan dibuat.
     *
     * @param  Builder<Purchase>  $query
     */
    private function historyReport(ListPurchasesRequest $request, Builder $query, ?string $status): Report
    {
        $sellingValue = DB::table('purchase_items')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')
            ->whereColumn('purchase_items.purchase_id', 'purchases.id')
            ->selectRaw('COALESCE(SUM(purchase_items.quantity * products.selling_price), 0)');

        $query->withSum('items as item_quantity', 'quantity')
            ->withSum('items as cost_value', 'subtotal')
            ->selectSub($sellingValue, 'selling_value')
            ->orderBy('purchased_on')
            ->orderBy('id');

        $totals = DB::query()->fromSub((clone $query)->reorder()->toBase(), 'p')
            ->selectRaw('COUNT(*) AS purchases, COALESCE(SUM(total_amount), 0) AS total, COALESCE(SUM(selling_value), 0) AS selling, COALESCE(SUM(cost_value), 0) AS cost')
            ->first();
        $cost = fn (Purchase $p) => (int) $p->getAttribute('cost_value');
        $selling = fn (Purchase $p) => (int) $p->getAttribute('selling_value');
        $from = $request->filled('from') ? $request->string('from')->value() : null;
        $to = $request->filled('to') ? $request->string('to')->value() : null;

        return Report::make('Laporan Riwayat Belanja Barang', 'pembelian.csv')
            ->dates($from, $to)
            ->filter('Pemasok', $request->filled('supplier_id') ? (string) Supplier::query()->whereKey($request->integer('supplier_id'))->value('name') : null)
            ->filter('Status', match ($status) {
                'active' => 'Aktif',
                'voided' => 'Dibatalkan',
                default => null,
            })
            ->filter('Cari', $request->filled('q') ? $request->string('q')->trim()->value() : null)
            ->summary('Total Faktur (primer)', (int) ($totals->purchases ?? 0), ColumnType::Integer)
            ->summary('Total Belanja', (int) ($totals->total ?? 0))
            ->summary('Estimasi Jasa', (int) ($totals->selling ?? 0) - (int) ($totals->cost ?? 0))
            ->table('Riwayat belanja', [
                Column::code('nomor', 'ID Faktur', fn (Purchase $p) => $p->number),
                Column::code('no_faktur_pemasok', 'No. faktur pemasok', fn (Purchase $p) => $p->invoice_number)->csvOnly(),
                Column::text('jenis', 'Jenis', fn () => 'Primer')->width(8),
                Column::date('tanggal', 'Tanggal', fn (Purchase $p) => $p->purchased_on->toDateString()),
                Column::text('jatuh_tempo', 'Jatuh Tempo', fn () => '–')->width(11)->excelOnly(),
                Column::text('pemasok', 'Nama Pemasok', fn (Purchase $p) => $p->supplier->name)->width(22),
                Column::text('metode_bayar', 'Metode Bayar', fn () => '–')->width(10),
                Column::integer('qty_item', 'Qty Item', fn (Purchase $p) => (int) $p->getAttribute('item_quantity'))->withTotal(),
                Column::money('total_belanja', 'Total Belanja', fn (Purchase $p) => $p->total_amount)->withTotal(),
                Column::money('modal_hpp', 'Modal (HPP)', $cost)->withTotal(),
                Column::money('nilai_jual_hpj', 'Nilai Jual (HPJ)', $selling)->withTotal(),
                Column::money('estimasi_jasa', 'Estimasi Jasa', fn (Purchase $p) => $selling($p) - $cost($p))->withTotal(),
                Column::text('status', 'Status', fn (Purchase $p) => $p->voided_at === null ? 'Aktif' : 'Dibatalkan')->csvOnly(),
            ], $query)
            ->note('Nilai Jual (HPJ) = qty × harga jual produk saat laporan dibuat; Estimasi Jasa = HPJ − HPP. Metode bayar dan jatuh tempo belum dicatat pada pembelian.');
    }
}
