<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\Order\CancelOrderRequest;
use App\Http\Requests\Order\CheckoutRequest;
use App\Http\Requests\Order\ListOrdersRequest;
use App\Http\Requests\Order\PreviewOrderRequest;
use App\Http\Resources\OrderPreviewResource;
use App\Http\Resources\OrderResource;
use App\Http\Support\OrderQuery;
use App\Models\Member;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Pesanan online milik anggota yang sedang masuk (aplikasi anggota).
 */
class MemberOrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    /**
     * Pratinjau checkout
     *
     * Menghitung harga dan total dari harga saat ini serta memeriksa stok tersedia, tanpa menyimpan apa pun.
     * Error: `STOCK_INSUFFICIENT` (409).
     */
    public function preview(PreviewOrderRequest $request): OrderPreviewResource
    {
        $this->member($request);

        return new OrderPreviewResource($this->orders->preview($request->cartItems()));
    }

    /**
     * Checkout
     *
     * Wajib header `Idempotency-Key`. Stok direservasi saat pesanan dibuat; harga dan total dihitung server.
     * - `wallet`: PIN wajib, saldo harus menutup seluruh total dan langsung dipotong; pesanan `paid`.
     * - `qris`: pesanan `pending_payment` dengan QR di `qris`; bayar sebelum `reservation_expires_at`.
     * - `pay_at_store`: pesanan `pending_payment`; bayar dan ambil di kasir sebelum `reservation_expires_at`.
     *
     * Pengulangan dengan key dan isi sama mengembalikan pesanan yang sama (200, header `Idempotent-Replayed: true`).
     * Error: `STOCK_INSUFFICIENT` (409), `WALLET_INSUFFICIENT` (409), `PIN_INVALID`, `PIN_LOCKED`, `PIN_NOT_SET`,
     * `MEMBER_INACTIVE`, `PAYMENT_GATEWAY_ERROR` (502, pesanan QRIS dibatalkan), `IDEMPOTENCY_KEY_REUSED` (422).
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Pesanan baru dicatat.', type: 'array{data: OrderResource}')]
    #[Response(200, 'Pengulangan: pesanan yang sudah dicatat dengan key ini.', type: 'array{data: OrderResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function store(CheckoutRequest $request): JsonResponse
    {
        $member = $this->member($request);

        [$order, $replayed] = $this->orders->checkout(
            $member,
            $request->cartItems(),
            $request->paymentMethod(),
            $request->filled('pin') ? $request->string('pin')->value() : null,
            $request->idempotencyKey(),
            $request->fingerprint(),
        );

        return (new OrderResource(OrderQuery::loadDetail($order)))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Pesanan saya
     */
    public function index(ListOrdersRequest $request): AnonymousResourceCollection
    {
        $member = $this->member($request);

        return OrderResource::collection(OrderQuery::paginate(Order::query()->with('items')->where('member_id', $member->id), $request, search: false));
    }

    /**
     * Detail pesanan saya
     *
     * Untuk pesanan QRIS yang belum dibayar, server menanyakan status ke gateway (polling).
     */
    public function show(Request $request, Order $order): OrderResource
    {
        $this->authorizeOwner($request, $order);

        return new OrderResource(OrderQuery::loadDetail($this->orders->refresh($order)));
    }

    /**
     * Batalkan pesanan saya
     *
     * Bisa selama belum disiapkan, kecuali pesanan QRIS yang sudah dibayar (hubungi pengurus). Saldo
     * dikembalikan otomatis. Error: `ORDER_NOT_CANCELLABLE` (409).
     */
    public function cancel(CancelOrderRequest $request, Order $order): OrderResource
    {
        $this->authorizeOwner($request, $order);

        /** @var User $user */
        $user = $request->user();
        $reason = $request->filled('reason') ? $request->string('reason')->value() : null;

        return new OrderResource(OrderQuery::loadDetail($this->orders->cancel($order, $user, $reason)));
    }

    private function authorizeOwner(Request $request, Order $order): void
    {
        abort_unless($order->member_id === $this->member($request)->id, 404);
    }

    private function member(Request $request): Member
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasRole(Role::Anggota->value) && $user->member !== null, 403);

        return $user->member;
    }
}
