<?php

namespace App\Http\Controllers;

use App\Http\Requests\Stocktake\CountStocktakeRequest;
use App\Http\Requests\Stocktake\ListStocktakeItemsRequest;
use App\Http\Requests\Stocktake\ListStocktakesRequest;
use App\Http\Requests\Stocktake\StoreStocktakeRequest;
use App\Http\Resources\StocktakeItemResource;
use App\Http\Resources\StocktakeResource;
use App\Http\Support\ListQuery;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\StocktakeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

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
