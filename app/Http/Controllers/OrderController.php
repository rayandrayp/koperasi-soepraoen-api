<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Http\Requests\Order\AdvanceOrderRequest;
use App\Http\Requests\Order\CancelOrderRequest;
use App\Http\Requests\Order\CompleteOrderRequest;
use App\Http\Requests\Order\ListOrdersRequest;
use App\Http\Resources\OrderResource;
use App\Http\Support\OrderQuery;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Pemrosesan pesanan online oleh staf toko.
 */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    /**
     * Daftar pesanan
     */
    public function index(ListOrdersRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Order::class);

        return OrderResource::collection(OrderQuery::paginate(Order::query()->with('member'), $request, search: true));
    }

    /**
     * Detail pesanan
     *
     * Kode ambil tidak ditampilkan ke staf; minta anggota menunjukkannya saat serah terima.
     */
    public function show(Order $order): OrderResource
    {
        Gate::authorize('view', $order);

        return new OrderResource(OrderQuery::loadDetail($order));
    }

    /**
     * Ubah status pesanan
     *
     * `preparing` (dari `paid`) atau `ready_for_pickup` (dari `paid`/`preparing`). Error: `ORDER_INVALID_TRANSITION` (409).
     */
    public function status(AdvanceOrderRequest $request, Order $order): OrderResource
    {
        Gate::authorize('process', $order);

        /** @var User $user */
        $user = $request->user();
        $order = $this->orders->advance($order, OrderStatus::from($request->string('status')->value()), $user);

        return new OrderResource(OrderQuery::loadDetail($order));
    }

    /**
     * Serahkan pesanan
     *
     * Untuk pesanan yang sudah dibayar online (`wallet`/`qris`). Kode ambil harus cocok; stok berkurang dan
     * pesanan dicatat sebagai penjualan sumber `online`. Pesanan `pay_at_store` diselesaikan lewat `POST /sales`
     * dengan `order_id`. Error: `PICKUP_CODE_INVALID` (422), `ORDER_NOT_PAYABLE` (409), `ORDER_INVALID_TRANSITION` (409).
     */
    public function complete(CompleteOrderRequest $request, Order $order): OrderResource
    {
        Gate::authorize('process', $order);

        /** @var User $user */
        $user = $request->user();

        return new OrderResource(OrderQuery::loadDetail($this->orders->complete($order, $request->string('pickup_code')->value(), $user)));
    }

    /**
     * Batalkan pesanan (admin)
     *
     * Alasan wajib; bisa sebelum pesanan selesai. Saldo dikembalikan otomatis. Pesanan QRIS yang sudah dibayar
     * dikembalikan tunai dari shift terbuka admin (masuk `cash_out` shift). Error: `ORDER_NOT_CANCELLABLE` (409),
     * `SHIFT_NOT_OPEN` (409).
     */
    public function cancel(CancelOrderRequest $request, Order $order): OrderResource
    {
        Gate::authorize('cancel', $order);

        /** @var User $user */
        $user = $request->user();

        return new OrderResource(OrderQuery::loadDetail($this->orders->cancel($order, $user, $request->string('reason')->value())));
    }
}
