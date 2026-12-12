<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\Payment\StoreQrisPaymentRequest;
use App\Http\Resources\QrisPaymentResource;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Services\QrisPaymentService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Pembayaran QRIS di kasir lewat payment gateway.
 */
class QrisPaymentController extends Controller
{
    public function __construct(private readonly QrisPaymentService $payments) {}

    /**
     * Buat QRIS
     *
     * Butuh shift terbuka dan header `Idempotency-Key`. Tampilkan QR (`qr_string` atau `qr_url`), pantau dengan
     * `GET /qris-payments/{id}` sampai `paid`, lalu selesaikan dengan `POST /sales` (pembayaran `qris` +
     * `qris_payment_id`, jumlah sama dengan `amount`). Pengulangan dengan key sama mengembalikan QRIS yang sama
     * (200, header `Idempotent-Replayed: true`). Error: `SHIFT_NOT_OPEN` (409), `PAYMENT_GATEWAY_ERROR` (502).
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Pembayaran QRIS baru dicatat.', type: 'array{data: QrisPaymentResource}')]
    #[Response(200, 'Pengulangan: pembayaran QRIS yang sudah dicatat dengan key ini.', type: 'array{data: QrisPaymentResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function store(StoreQrisPaymentRequest $request): JsonResponse
    {
        Gate::authorize('create', Sale::class);

        /** @var User $user */
        $user = $request->user();

        [$payment, $replayed] = $this->payments->create($user, $request->integer('amount'), $request->idempotencyKey());

        return (new QrisPaymentResource($payment->load('sale')))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Status QRIS
     *
     * Untuk polling (mis. tiap 2 detik). Selama `pending`, server menanyakan status ke gateway; QRIS yang lewat
     * masa berlaku dibatalkan di gateway dan menjadi `expired`.
     */
    public function show(Request $request, Payment $payment): QrisPaymentResource
    {
        $this->authorizeOwner($request, $payment);

        return new QrisPaymentResource($this->payments->sync($payment)->load('sale'));
    }

    /**
     * Batalkan QRIS
     *
     * Hanya untuk QRIS yang belum dibayar. Error: `QRIS_PAYMENT_PAID` (409) bila pelanggan telanjur membayar;
     * pakai pembayaran itu untuk penjualan. `PAYMENT_GATEWAY_ERROR` (502).
     */
    public function cancel(Request $request, Payment $payment): QrisPaymentResource
    {
        $this->authorizeOwner($request, $payment);

        return new QrisPaymentResource($this->payments->cancel($payment)->load('sale'));
    }

    private function authorizeOwner(Request $request, Payment $payment): void
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($payment->user_id === $user->id || $user->hasRole(Role::Admin->value), 403);
    }
}
