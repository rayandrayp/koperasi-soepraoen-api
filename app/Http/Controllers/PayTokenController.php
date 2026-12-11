<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\Wallet\ClaimPayTokenRequest;
use App\Http\Resources\ClaimedPayTokenResource;
use App\Models\Order;
use App\Models\Sale;
use App\Models\User;
use App\Models\WalletPayToken;
use App\Services\PayTokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Kasir menebus atau membatalkan kode bayar anggota. Kasir tidak pernah memasukkan PIN anggota.
 */
class PayTokenController extends Controller
{
    public function __construct(private readonly PayTokenService $tokens) {}

    /**
     * Tebus kode bayar
     *
     * Butuh shift terbuka. Mengembalikan anggota dan saldo yang akan dipakai = min(saldo, `amount_due`).
     * Selesaikan dengan `POST /sales` (pembayaran `wallet` + `pay_token_id`) sebelum `claim_expires_at`.
     * Error: `PAY_CODE_INVALID`, `PAY_CODE_EXPIRED` (422), `PAY_CODE_USED` (409), `WALLET_EMPTY`, `MEMBER_INACTIVE`, `SHIFT_NOT_OPEN`,
     * `PAY_CODE_NOT_OWNER` (422, bila `order_id` diisi dan kode bukan milik pemesan).
     */
    public function claim(ClaimPayTokenRequest $request): ClaimedPayTokenResource
    {
        Gate::authorize('create', Sale::class);

        /** @var User $user */
        $user = $request->user();
        $order = $request->filled('order_id') ? Order::query()->find($request->integer('order_id')) : null;
        $token = $this->tokens->claim($request->string('code')->value(), $request->integer('amount_due'), $user, $order);

        return new ClaimedPayTokenResource($token->load('member'));
    }

    /**
     * Batalkan tebusan kode bayar
     *
     * Kode menjadi `cancelled` dan saldo tidak berubah.
     */
    public function cancel(Request $request, WalletPayToken $payToken): ClaimedPayTokenResource
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($payToken->claimed_by === $user->id || $user->hasRole(Role::Admin->value), 403);

        return new ClaimedPayTokenResource($this->tokens->cancel($payToken)->load('member'));
    }
}
