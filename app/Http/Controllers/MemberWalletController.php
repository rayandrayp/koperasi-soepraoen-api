<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\Wallet\ChangePinRequest;
use App\Http\Requests\Wallet\ListWalletTransactionsRequest;
use App\Http\Requests\Wallet\PinRequest;
use App\Http\Resources\PayTokenResource;
use App\Http\Resources\PosBillScanResource;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Http\Support\CsvExport;
use App\Http\Support\WalletTransactionQuery;
use App\Models\Member;
use App\Models\PosBill;
use App\Models\User;
use App\Models\WalletPayToken;
use App\Services\PayTokenService;
use App\Services\PosBillService;
use App\Services\WalletPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Saldo milik anggota yang sedang masuk (aplikasi anggota).
 */
class MemberWalletController extends Controller
{
    public function __construct(
        private readonly WalletPinService $pins,
        private readonly PayTokenService $tokens,
        private readonly PosBillService $bills,
    ) {}

    /**
     * Saldo saya
     */
    public function show(Request $request): WalletResource
    {
        $member = $this->member($request);

        return new WalletResource($member->wallet->setRelation('member', $member));
    }

    /**
     * Mutasi saldo saya
     */
    public function transactions(ListWalletTransactionsRequest $request): AnonymousResourceCollection|StreamedResponse
    {
        $member = $this->member($request);

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery(WalletTransactionQuery::query($member->wallet, $request), 'mutasi-saldo.csv', WalletTransactionQuery::csvColumns());
        }

        return WalletTransactionResource::collection(WalletTransactionQuery::paginate($member->wallet, $request));
    }

    /**
     * Buat atau ganti PIN saldo
     *
     * PIN 6 digit. Mengganti PIN wajib menyertakan `current_pin` (salah → `PIN_INVALID`, terkunci → `PIN_LOCKED`).
     */
    public function changePin(ChangePinRequest $request): WalletResource
    {
        $member = $this->member($request);
        $current = $request->validated('current_pin');
        $this->pins->change($member->wallet, $request->string('pin')->value(), is_string($current) ? $current : null);

        return new WalletResource($member->wallet->setRelation('member', $member));
    }

    /**
     * Tampilkan kode bayar
     *
     * Memverifikasi PIN lalu menerbitkan kode 12 digit (berlaku 60 detik, sekali pakai) untuk dipindai kasir.
     * Kode aktif lama dibatalkan. Error: `PIN_INVALID`, `PIN_LOCKED` (423), `PIN_NOT_SET`, `WALLET_EMPTY`, `MEMBER_INACTIVE` (403).
     */
    public function issueToken(PinRequest $request): JsonResponse
    {
        $token = $this->tokens->issue($this->member($request), $request->string('pin')->value());

        return (new PayTokenResource($token))->response()->setStatusCode(201);
    }

    /**
     * Status kode bayar saya
     *
     * Untuk polling: `active` → `claimed` → `used` (dengan nomor struk, saldo terpakai, total belanja, sisa saldo) / `cancelled` / `expired`.
     */
    public function showToken(Request $request, WalletPayToken $payToken): PayTokenResource
    {
        abort_unless($payToken->member_id === $this->member($request)->id, 404);

        return new PayTokenResource($payToken->load('sale'));
    }

    /**
     * Lihat QR tagihan kasir
     *
     * Detail tagihan hasil pindai: nama toko, kasir, nominal, saldo yang akan dipakai, dan sisa yang dibayar di kasir.
     */
    public function showBill(Request $request, string $code): PosBillScanResource
    {
        $member = $this->member($request);
        $bill = PosBill::query()->with('cashier')->where('code', $code)->firstOrFail();
        abort_if($bill->member_id !== null && $bill->member_id !== $member->id, 404);

        return new PosBillScanResource($bill, $member->wallet);
    }

    /**
     * Bayar QR tagihan dengan saldo
     *
     * Menyetujui tagihan dengan PIN. Saldo baru dipotong saat kasir menyelesaikan penjualan.
     * Error: `PIN_INVALID`, `PIN_LOCKED`, `POS_BILL_EXPIRED`, `POS_BILL_CLOSED`, `WALLET_EMPTY`, `MEMBER_INACTIVE`.
     */
    public function authorizeBill(PinRequest $request, string $code): PosBillScanResource
    {
        $member = $this->member($request);
        $bill = PosBill::query()->with('cashier')->where('code', $code)->firstOrFail();
        $authorized = $this->bills->authorize($bill, $member, $request->string('pin')->value());

        return new PosBillScanResource($authorized->load('cashier'), $member->wallet);
    }

    private function member(Request $request): Member
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasRole(Role::Anggota->value) && $user->member !== null, 403);

        return $user->member;
    }
}
