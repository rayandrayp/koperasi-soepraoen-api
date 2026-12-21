<?php

namespace App\Http\Controllers;

use App\Enums\StockMovementType;
use App\Http\Requests\Stocktake\CountStocktakeRequest;
use App\Http\Requests\Stocktake\ListStocktakeItemsRequest;
use App\Http\Requests\Stocktake\ListStocktakesRequest;
use App\Http\Requests\Stocktake\StocktakeWorksheetRequest;
use App\Http\Requests\Stocktake\StoreStocktakeRequest;
use App\Http\Resources\StocktakeItemResource;
use App\Http\Resources\StocktakeResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\Formatter;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Models\Category;
use App\Models\Product;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\StocktakeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class StocktakeController extends Controller
{
    public function __construct(private readonly StocktakeService $stocktakes) {}

    /**
     * Daftar opname
     */
    public function index(ListStocktakesRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Stocktake::class);

        $query = Stocktake::query()
            ->with(['creator', 'confirmer'])
            ->withCount($this->counts())
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()));

        return StocktakeResource::collection(ListQuery::sort($query, $request, '-created_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Mulai opname
     *
     * Membuat opname berstatus `draft`. Isi hitungan lewat `PUT /stocktakes/{id}/items`.
     */
    public function store(StoreStocktakeRequest $request): JsonResponse
    {
        Gate::authorize('create', Stocktake::class);

        /** @var User $user */
        $user = $request->user();
        $stocktake = $this->stocktakes->create($request->validated('notes'), $user);

        return (new StocktakeResource($this->present($stocktake)))->response()->setStatusCode(201);
    }

    /**
     * Detail opname
     */
    public function show(Stocktake $stocktake): StocktakeResource
    {
        Gate::authorize('view', $stocktake);

        return new StocktakeResource($this->present($stocktake));
    }

    /**
     * Hitungan opname (pratinjau selisih)
     */
    public function items(ListStocktakeItemsRequest $request, Stocktake $stocktake): AnonymousResourceCollection
    {
        Gate::authorize('view', $stocktake);

        $query = StocktakeItem::query()
            ->where('stocktake_id', $stocktake->id)
            ->with('product')
            ->when($request->has('has_difference'), fn ($q) => $request->boolean('has_difference')
                ? $q->where('difference', '<>', 0)
                : $q->where('difference', 0));

        return StocktakeItemResource::collection(ListQuery::sort($query, $request, 'counted_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Lembar kerja opname
     *
     * Daftar Stok Opname (format PUSKOPAD) untuk dicetak sebelum menghitung: semua produk aktif (filter `category_id`)
     * dengan mutasi bulan opname dibuat (WIB) sampai sekarang. `opening` = stok akhir bulan lalu, `purchased` = pembelian
     * bersih (dikurangi pembatalan), `sold` = penjualan bersih (dikurangi void/retur), `system_quantity` = stok sistem
     * saat ini. Mutasi lain (penyesuaian, opname, stok awal) tidak berkolom sendiri. `format=xlsx|pdf|csv` mengunduh
     * lembar kerja dengan kolom Sisa Fisik kosong.
     */
    public function worksheet(StocktakeWorksheetRequest $request, Stocktake $stocktake): JsonResponse|Response
    {
        Gate::authorize('view', $stocktake);

        $timezone = (string) config('koperasi.timezone');
        $start = $stocktake->created_at->copy()->setTimezone($timezone)->startOfMonth();
        $now = now($timezone);
        $startUtc = $start->copy()->utc();

        $movements = DB::table('stock_movements')
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw('SUM(CASE WHEN created_at < ? THEN quantity ELSE 0 END) AS opening', [$startUtc])
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND type IN (?, ?) THEN quantity ELSE 0 END) AS purchased', [$startUtc, StockMovementType::PurchaseIn->value, StockMovementType::PurchaseVoid->value])
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND type IN (?, ?) THEN -quantity ELSE 0 END) AS sold', [$startUtc, StockMovementType::SaleOut->value, StockMovementType::SaleReturnIn->value]);

        $query = Product::query()
            ->with('unit')
            ->leftJoinSub($movements, 'm', 'm.product_id', '=', 'products.id')
            ->select('products.*')
            ->selectRaw('COALESCE(m.opening, 0) AS opening, COALESCE(m.purchased, 0) AS purchased, COALESCE(m.sold, 0) AS sold')
            ->where('products.is_active', true)
            ->when($request->filled('category_id'), fn ($q) => $q->where('products.category_id', $request->integer('category_id')))
            ->orderBy('products.name')
            ->orderBy('products.id');

        $int = fn (Product $p, string $key) => (int) $p->getAttribute($key);

        if ($format = ReportExport::requested($request)) {
            $group = 'Mutasi Stok Barang';

            return Report::make('Daftar Stok Opname', "lembar-opname-{$stocktake->number}.csv")
                ->portrait()
                ->periodText('Mutasi '.Formatter::range($start->toDateString(), $now->toDateString()).' pukul '.$now->format('H:i').' WIB', $stocktake->number)
                ->filter('Kode opname', $stocktake->number)
                ->filter('Unit', 'Toko Primer')
                ->filter('Kategori', $request->filled('category_id') ? (string) Category::query()->whereKey($request->integer('category_id'))->value('name') : 'Semua')
                ->filter('Petugas', $stocktake->creator->name)
                ->signer('Penanggung Jawab Toko', ReportExport::letterhead()['signer_name'])
                ->approver('Petugas,', '')
                ->table('Lembar kerja', [
                    Column::code('sku', 'Kode', fn (Product $p) => $p->sku),
                    Column::text('nama', 'Nama Barang', fn (Product $p) => $p->name)->width(32),
                    Column::text('satuan', 'Satuan', fn (Product $p) => $p->unit->name)->width(9),
                    Column::integer('bulan_lalu', 'Bln Lalu', fn (Product $p) => $int($p, 'opening'))->group($group),
                    Column::integer('belanja', 'Belanja (+)', fn (Product $p) => $int($p, 'purchased'))->group($group),
                    Column::integer('jual', 'Jual (−)', fn (Product $p) => $int($p, 'sold'))->group($group),
                    Column::integer('sisa', 'Sisa', fn (Product $p) => $p->stock_on_hand)->group($group),
                    Column::text('sisa_fisik', 'Sisa Fisik', fn () => null)->width(11),
                ], $query)
                ->note('Bln Lalu = stok akhir bulan sebelumnya; Sisa = stok sistem saat dicetak. Selisih Bln Lalu + Belanja − Jual dengan Sisa berasal dari penyesuaian atau opname.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{product: array{id: int, sku: string, name: string, unit: string}, opening: int, purchased: int, sold: int, system_quantity: int}> */
            'data' => array_map(fn (Product $p) => [
                'product' => ['id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'unit' => $p->unit->name],
                'opening' => $int($p, 'opening'),
                'purchased' => $int($p, 'purchased'),
                'sold' => $int($p, 'sold'),
                'system_quantity' => $p->stock_on_hand,
            ], $page->items()),
            /** Awal periode mutasi (awal bulan opname dibuat, WIB) dan waktu data diambil. */
            'period' => ['from' => $start->toIso8601String(), 'to' => $now->toIso8601String()],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Isi hitungan fisik
     *
     * Menyimpan hitungan dan stok sistem saat ini per produk; mengisi ulang produk yang sama menimpa hitungan lama.
     * `counted_quantity: null` menghapus produk dari opname. Error: `STOCKTAKE_CLOSED` (409).
     */
    public function count(CountStocktakeRequest $request, Stocktake $stocktake): StocktakeResource
    {
        Gate::authorize('update', $stocktake);

        /** @var User $user */
        $user = $request->user();

        return new StocktakeResource($this->present($this->stocktakes->count($stocktake, $request->counts(), $user)));
    }

    /**
     * Konfirmasi opname
     *
     * Menerapkan selisih setiap produk sebagai mutasi `stocktake`; tercatat di audit log.
     * Error: `STOCKTAKE_CLOSED` (409), `STOCKTAKE_EMPTY` (422), `STOCK_INSUFFICIENT` (409) bila selisih membuat stok negatif.
     */
    public function confirm(Request $request, Stocktake $stocktake): StocktakeResource
    {
        Gate::authorize('update', $stocktake);

        /** @var User $user */
        $user = $request->user();

        return new StocktakeResource($this->present($this->stocktakes->confirm($stocktake, $user)));
    }

    /**
     * Batalkan opname
     *
     * Error: `STOCKTAKE_CLOSED` (409).
     */
    public function cancel(Stocktake $stocktake): StocktakeResource
    {
        Gate::authorize('update', $stocktake);

        return new StocktakeResource($this->present($this->stocktakes->cancel($stocktake)));
    }

    private function present(Stocktake $stocktake): Stocktake
    {
        return $stocktake->load(['creator', 'confirmer'])->loadCount($this->counts());
    }

    /**
     * @return array<int|string, mixed>
     */
    private function counts(): array
    {
        return ['items', 'items as items_with_difference_count' => fn ($q) => $q->where('difference', '<>', 0)];
    }
}
