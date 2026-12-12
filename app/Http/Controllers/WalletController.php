<?php

namespace App\Http\Controllers;

use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\Wallet\ListWalletTransactionsRequest;
use App\Http\Requests\Wallet\ReconciliationRequest;
use App\Http\Requests\Wallet\StoreWalletAdjustmentRequest;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Http\Support\CsvExport;
use App\Http\Support\LocalDate;
use App\Http\Support\WalletTransactionQuery;
use App\Models\Member;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletPinService;
use App\Services\WalletService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
/**
 * Pengelolaan saldo anggota oleh admin. Tidak ada top-up tunai/online dan tidak ada penarikan.
 */
use Symfony\Component\HttpFoundation\StreamedResponse;

class WalletController extends Controller
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly WalletPinService $pins,
    ) {}

    /**
     * Saldo anggota
     */
    public function show(Member $member): WalletResource
    {
        Gate::authorize('view', Wallet::class);

        return new WalletResource($member->wallet->setRelation('member', $member));
    }

    /**
     * Mutasi saldo anggota
     */
    public function transactions(ListWalletTransactionsRequest $request, Member $member): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('view', Wallet::class);

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery(WalletTransactionQuery::query($member->wallet, $request), "mutasi-saldo-{$member->member_number}.csv", WalletTransactionQuery::csvColumns());
        }

        return WalletTransactionResource::collection(WalletTransactionQuery::paginate($member->wallet, $request));
    }

    /**
     * Penyesuaian saldo
     *
     * Menambah (positif) atau mengurangi (negatif) saldo dengan alasan; tercatat di audit log.
     * Wajib header `Idempotency-Key`; pengulangan mengembalikan mutasi yang sama (200).
     * Error: `WALLET_INSUFFICIENT` (409) bila saldo menjadi negatif, `IDEMPOTENCY_KEY_REUSED` (422).
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Mutasi saldo baru dicatat.', type: 'array{data: WalletTransactionResource}')]
    #[Response(200, 'Pengulangan: mutasi saldo yang sudah dicatat dengan key ini.', type: 'array{data: WalletTransactionResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function adjust(StoreWalletAdjustmentRequest $request, Member $member): JsonResponse
    {
        Gate::authorize('update', Wallet::class);

        /** @var User $user */
        $user = $request->user();
        [$transaction, $replayed] = $this->wallets->adjust(
            $member->wallet,
            $request->integer('amount'),
            $request->string('reason')->value(),
            $user,
            $request->idempotencyKey(),
        );

        return (new WalletTransactionResource($transaction))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Reset PIN saldo
     *
     * Mengosongkan PIN dan membuka kunci; anggota membuat PIN baru di aplikasi. Tercatat di audit log.
     */
    public function resetPin(Member $member): WalletResource
    {
        Gate::authorize('update', Wallet::class);

        $this->pins->reset($member->wallet);

        return new WalletResource($member->wallet->setRelation('member', $member));
    }

    /**
     * Rekonsiliasi saldo
     *
     * Total cache saldo harus sama dengan total ledger (`difference` = 0, `mismatched_wallets` kosong),
     * disertai total mutasi per tipe pada `date`.
     */
    public function reconciliation(ReconciliationRequest $request): JsonResponse
    {
        Gate::authorize('view', Wallet::class);

        $date = $request->filled('date') ? $request->string('date')->value() : LocalDate::today();

        return new JsonResponse([
            /**
             * `day_totals`: total mutasi per tipe transaksi saldo pada `date` (zona waktu toko).
             *
             * @var array{wallet_count: int, total_balance: int, total_ledger: int, difference: int, mismatched_wallets: list<array{wallet_id: int, member_id: int, balance: int, ledger_total: int}>, date: string, day_totals: array<string, int>}
             */
            'data' => $this->wallets->reconcile($date),
        ]);
    }
}
