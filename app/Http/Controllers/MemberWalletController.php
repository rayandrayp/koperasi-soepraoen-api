<?php

namespace App\Http\Controllers;

use App\Enums\PosBillType;
use App\Enums\Role;
use App\Http\Requests\Wallet\AuthorizePosBillRequest;
use App\Http\Requests\Wallet\ChangePinRequest;
use App\Http\Requests\Wallet\ListWalletTransactionsRequest;
use App\Http\Requests\Wallet\PinRequest;
use App\Http\Resources\PayTokenResource;
use App\Http\Resources\PosBillScanResource;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\WalletTransactionQuery;
use App\Models\Member;
use App\Models\PosBill;
use App\Models\User;
use App\Models\WalletPayToken;
use App\Services\PayTokenService;
use App\Services\PosBillService;
use App\Services\StoreCreditService;
use App\Services\WalletPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saldo milik anggota yang sedang masuk (aplikasi anggota).
 *
 * @phpstan-import-type CreditSummary from StoreCreditService
 * @phpstan-import-type CreditQuote from StoreCreditService
 */
class MemberWalletController extends Controller
{
    public function __construct(
        private readonly WalletPinService $pins,
        private readonly PayTokenService $tokens,
        private readonly PosBillService $bills,
        private readonly StoreCreditService $credits,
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
    public function transactions(ListWalletTransactionsRequest $request): AnonymousResourceCollection|Response
    {
        $member = $this->member($request);

        if ($format = ReportExport::requested($request)) {
            return WalletTransactionQuery::report($member, $request, 'mutasi-saldo.csv')->download($request, $format);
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

        return new PosBillScanResource($bill, $member->wallet, $this->creditOptions($bill, $member));
    }

    /**
     * Setujui QR tagihan (saldo atau kredit)
     *
     * Menyetujui tagihan dengan PIN. Tagihan `wallet`: saldo baru dipotong saat kasir menyelesaikan penjualan.
     * Tagihan `credit`: wajib `tenor` dari `credit.options`; kredit dan jadwal angsurannya dibuat saat kasir
     * menyelesaikan penjualan. Error: `PIN_INVALID`, `PIN_LOCKED`, `POS_BILL_EXPIRED`, `POS_BILL_CLOSED`,
     * `WALLET_EMPTY`, `MEMBER_INACTIVE`, `STORE_CREDIT_LIMIT_EXCEEDED`, `STORE_CREDIT_OVERDUE`, `VALIDATION_FAILED`.
     */
    public function authorizeBill(AuthorizePosBillRequest $request, string $code): PosBillScanResource
    {
        $member = $this->member($request);
        $bill = PosBill::query()->with('cashier')->where('code', $code)->firstOrFail();
        $tenor = $request->filled('tenor') ? $request->integer('tenor') : null;
        $authorized = $this->bills->authorize($bill, $member, $request->string('pin')->value(), $tenor);

        return new PosBillScanResource($authorized->load('cashier'), $member->wallet, $this->creditOptions($authorized, $member->refresh()));
    }

    /**
     * @return array{summary: CreditSummary, options: list<CreditQuote>}|null
     */
    private function creditOptions(PosBill $bill, Member $member): ?array
    {
        if ($bill->type !== PosBillType::Credit) {
            return null;
        }

        return [
            'summary' => $this->credits->summary($member),
            'options' => array_values(array_filter(array_map(fn (int $tenor) => $this->credits->quote($bill->amount, $tenor), $this->credits->tenors()))),
        ];
    }

    private function member(Request $request): Member
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasRole(Role::Anggota->value) && $user->member !== null, 403);

        return $user->member;
    }
}
