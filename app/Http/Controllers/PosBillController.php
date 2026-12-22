<?php

namespace App\Http\Controllers;

use App\Enums\PosBillType;
use App\Enums\Role;
use App\Http\Requests\Wallet\StorePosBillRequest;
use App\Http\Resources\PosBillResource;
use App\Models\Order;
use App\Models\PosBill;
use App\Models\Sale;
use App\Models\User;
use App\Services\PosBillService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * QR tagihan kasir untuk pembayaran saldo.
 */
class PosBillController extends Controller
{
    public function __construct(private readonly PosBillService $bills) {}

    /**
     * Buat QR tagihan
     *
     * Butuh shift terbuka. Berlaku 5 menit; tagihan menunggu sebelumnya milik kasir ini dengan jenis sama dibatalkan.
     * Pantau dengan `GET /pos-bills/{id}` sampai `authorized`, lalu selesaikan dengan `POST /sales`
     * (pembayaran `wallet` atau `credit` + `pos_bill_id`). Tagihan `credit` tidak untuk pesanan online.
     */
    public function store(StorePosBillRequest $request): JsonResponse
    {
        Gate::authorize('create', Sale::class);

        /** @var User $user */
        $user = $request->user();

        $order = $request->filled('order_id') ? Order::query()->find($request->integer('order_id')) : null;

        $type = $request->filled('type') ? PosBillType::from($request->string('type')->value()) : PosBillType::Wallet;

        return (new PosBillResource($this->bills->create($user, $request->integer('amount'), $order, $type)))->response()->setStatusCode(201);
    }

    /**
     * Status QR tagihan
     */
    public function show(Request $request, PosBill $posBill): PosBillResource
    {
        $this->authorizeOwner($request, $posBill);

        return new PosBillResource($posBill->load(['member', 'sale']));
    }

    /**
     * Batalkan QR tagihan
     *
     * Saldo tidak berubah. Error: `POS_BILL_CLOSED` (409) bila sudah dibayar.
     */
    public function cancel(Request $request, PosBill $posBill): PosBillResource
    {
        $this->authorizeOwner($request, $posBill);

        return new PosBillResource($this->bills->cancel($posBill)->load(['member', 'sale']));
    }

    private function authorizeOwner(Request $request, PosBill $bill): void
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($bill->cashier_id === $user->id || $user->hasRole(Role::Admin->value), 403);
    }
}
