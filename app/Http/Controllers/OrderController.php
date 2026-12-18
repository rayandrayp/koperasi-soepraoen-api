<?php

namespace App\Http\Controllers;

use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Http\Requests\Order\AdvanceOrderRequest;
use App\Http\Requests\Order\CancelOrderRequest;
use App\Http\Requests\Order\CompleteOrderRequest;
use App\Http\Requests\Order\ListOrdersRequest;
use App\Http\Resources\OrderResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\Labels;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\OrderQuery;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pemrosesan pesanan online oleh staf toko.
 */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    /**
     * Daftar pesanan
     */
    public function index(ListOrdersRequest $request): AnonymousResourceCollection|Response
    {
        Gate::authorize('viewAny', Order::class);

        if ($format = ReportExport::requested($request)) {
            return Report::make('Laporan Pesanan Online', 'pesanan.csv')
                ->dates($request->filled('from') ? $request->string('from')->value() : null, $request->filled('to') ? $request->string('to')->value() : null)
                ->filter('Cari', $request->filled('q') ? $request->string('q')->value() : null)
                ->filter('Status', $request->filled('status') ? Labels::value(OrderStatus::class, $request->string('status')->value()) : null)
                ->filter('Metode bayar', $request->filled('payment_method') ? Labels::value(OrderPaymentMethod::class, $request->string('payment_method')->value()) : null)
                ->filter('Berjalan', $request->has('active') ? ($request->boolean('active') ? 'Ya' : 'Tidak') : null)
                ->table('Pesanan', [
                    Column::code('nomor', 'No. pesanan', fn (Order $o) => $o->number),
                    Column::dateTime('dibuat', 'Dibuat', fn (Order $o) => $o->created_at),
                    Column::code('no_anggota', 'No. anggota', fn (Order $o) => $o->member->member_number)->width(12),
                    Column::text('nama', 'Nama anggota', fn (Order $o) => $o->member->name)->width(22),
                    Column::text('metode_bayar', 'Metode bayar', fn (Order $o) => $o->payment_method)->width(13),
                    Column::text('status', 'Status', fn (Order $o) => $o->effectiveStatus())->width(16),
                    Column::money('total', 'Total', fn (Order $o) => $o->total)->withTotal(),
                    Column::dateTime('dibayar', 'Dibayar', fn (Order $o) => $o->paid_at),
                    Column::dateTime('selesai', 'Selesai', fn (Order $o) => $o->completed_at),
                    Column::code('struk', 'No. struk', fn (Order $o) => $o->sale?->number),
                    Column::dateTime('dibatalkan', 'Dibatalkan', fn (Order $o) => $o->cancelled_at),
                    Column::text('alasan_batal', 'Alasan batal', fn (Order $o) => $o->cancel_reason)->width(22)->wrap(),
                    Column::money('refund_saldo', 'Refund saldo', fn (Order $o) => $o->wallet_refunded)->withTotal(),
                    Column::money('refund_tunai_qris', 'Refund tunai (QRIS)', fn (Order $o) => $o->qris_refunded_cash)->withTotal(),
                ], OrderQuery::filter(Order::query()->with(['member', 'sale']), $request, search: true))
                ->download($request, $format);
        }

        return OrderResource::collection(OrderQuery::paginate(Order::query()->with(['member', 'items']), $request, search: true));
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
