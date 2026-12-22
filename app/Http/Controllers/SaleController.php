<?php

namespace App\Http\Controllers;

use App\Enums\SaleReversalType;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\Sale\ListSalesRequest;
use App\Http\Requests\Sale\PreviewSaleRequest;
use App\Http\Requests\Sale\ReverseSaleRequest;
use App\Http\Requests\Sale\StoreSaleRequest;
use App\Http\Resources\SalePreviewResource;
use App\Http\Resources\SaleReceiptResource;
use App\Http\Resources\SaleResource;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\Order;
use App\Models\Sale;
use App\Models\User;
use App\Services\SaleReversalService;
use App\Services\SaleService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SaleController extends Controller
{
    private const RELATIONS = ['cashier', 'member', 'order', 'discountAuthorizer', 'items', 'payments', 'storeCredit', 'reversal.requester', 'reversal.authorizer'];

    public function __construct(
        private readonly SaleService $sales,
        private readonly SaleReversalService $reversals,
    ) {}

    /**
     * Daftar penjualan
     */
    public function index(ListSalesRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Sale::class);

        $search = $request->string('q')->trim()->value();

        $query = Sale::query()
            ->with(['cashier', 'discountAuthorizer', 'member', 'items', 'payments'])
            ->when($search !== '', fn ($q) => $q->where('number', 'like', "{$search}%"))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('cashier_id'), fn ($q) => $q->where('cashier_id', $request->integer('cashier_id')))
            ->when($request->filled('cash_shift_id'), fn ($q) => $q->where('cash_shift_id', $request->integer('cash_shift_id')))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('completed_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('completed_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        return SaleResource::collection(ListQuery::sort($query, $request, '-completed_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Pratinjau penjualan
     *
     * Menghitung subtotal, diskon, dan total dari harga saat ini tanpa menyimpan apa pun.
     * Diskon persen dibulatkan ke bawah ke rupiah dan dibagi ke item secara proporsional.
     */
    public function preview(PreviewSaleRequest $request): SalePreviewResource
    {
        Gate::authorize('create', Sale::class);

        return new SalePreviewResource($this->sales->preview($request->cartItems(), $request->discountType(), $request->discountValue()));
    }

    /**
     * Buat penjualan
     *
     * Wajib header `Idempotency-Key` (mis. UUID per transaksi). Mengirim ulang dengan key dan isi yang sama
     * mengembalikan penjualan yang sama (200, header `Idempotent-Replayed: true`); key sama dengan isi berbeda
     * ditolak `IDEMPOTENCY_KEY_REUSED` (422).
     *
     * Harga dan total dihitung server; jumlah `payments[].amount` harus sama dengan total
     * (`PAYMENT_TOTAL_MISMATCH`, 422). Diskon di atas batas butuh `supervisor` (`SUPERVISOR_AUTH_FAILED`, 403).
     * Error lain: `SHIFT_NOT_OPEN` (409), `STOCK_INSUFFICIENT` (409).
     *
     * Pembayaran `qris` memakai `qris_payment_id` yang sudah `paid` milik kasir dan shift ini:
     * `QRIS_PAYMENT_NOT_PAID` (409), `QRIS_PAYMENT_USED` (409), `QRIS_PAYMENT_INVALID` (422).
     *
     * Pesanan online "bayar di toko": kirim `order_id` dan `pickup_code` tanpa `items`. Pesanan langsung selesai.
     * Error: `PICKUP_CODE_INVALID` (422), `ORDER_NOT_PAYABLE` (409), `ORDER_EXPIRED` (409),
     * `PAY_CODE_NOT_OWNER` (422) bila saldo bukan milik pemesan.
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Penjualan baru dibuat.', type: 'array{data: SaleResource}')]
    #[Response(200, 'Pengulangan: penjualan yang sudah dibuat dengan key ini.', type: 'array{data: SaleResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function store(StoreSaleRequest $request): JsonResponse
    {
        Gate::authorize('create', Sale::class);

        /** @var User $user */
        $user = $request->user();

        [$sale, $replayed] = $request->filled('order_id')
            ? $this->sales->createForOrder(
                $user,
                Order::query()->findOrFail($request->integer('order_id')),
                $request->string('pickup_code')->value(),
                $request->payments(),
                $request->idempotencyKey(),
                $request->fingerprint(),
            )
            : $this->sales->create(
                $user,
                $request->cartItems(),
                $request->discountType(),
                $request->discountValue(),
                $request->payments(),
                $request->supervisor(),
                $request->idempotencyKey(),
                $request->fingerprint(),
            );

        return (new SaleResource($sale->load(self::RELATIONS)))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Detail penjualan
     */
    public function show(Sale $sale): SaleResource
    {
        Gate::authorize('view', $sale);

        return new SaleResource($sale->load(self::RELATIONS));
    }

    /**
     * Data struk
     */
    public function receipt(Sale $sale): SaleReceiptResource
    {
        Gate::authorize('view', $sale);

        return new SaleReceiptResource($sale->load(['cashier', 'member', 'items', 'payments', 'storeCredit.installments']));
    }

    /**
     * Void penjualan
     *
     * Hanya selama shift penjualan masih terbuka; setelahnya gunakan retur (`VOID_NOT_ALLOWED`, 409).
     * Butuh alasan dan otorisasi admin (`supervisor`, kecuali pemroses admin). Kasir hanya bisa me-void
     * penjualannya sendiri. Stok dikembalikan dan tunai keluar dari kas shift penjualan.
     * Wajib header `Idempotency-Key`. Error: `SALE_ALREADY_REVERSED` (409), `SUPERVISOR_AUTH_FAILED` (403).
     */
    #[IdempotencyKeyHeader]
    #[IdempotentReplayedHeader(200)]
    public function void(ReverseSaleRequest $request, Sale $sale): JsonResponse
    {
        Gate::authorize('void', $sale);

        return $this->reverse($request, $sale, SaleReversalType::Void);
    }

    /**
     * Retur penjualan
     *
     * Retur seluruh transaksi dalam batas hari retur (`RETURN_PERIOD_EXPIRED`, 422). Tunai dikembalikan dari
     * shift terbuka pemroses (`SHIFT_NOT_OPEN`, 409). Butuh alasan dan otorisasi admin.
     * Wajib header `Idempotency-Key`. Error: `SALE_ALREADY_REVERSED` (409), `SUPERVISOR_AUTH_FAILED` (403).
     */
    #[IdempotencyKeyHeader]
    #[IdempotentReplayedHeader(200)]
    public function return(ReverseSaleRequest $request, Sale $sale): JsonResponse
    {
        Gate::authorize('return', $sale);

        return $this->reverse($request, $sale, SaleReversalType::Return);
    }

    private function reverse(ReverseSaleRequest $request, Sale $sale, SaleReversalType $type): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        [, $replayed] = $this->reversals->reverse(
            $sale,
            $type,
            $user,
            $request->string('reason')->value(),
            $request->supervisor(),
            $request->idempotencyKey(),
        );

        return (new SaleResource($sale->refresh()->load(self::RELATIONS)))
            ->response()
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }
}
