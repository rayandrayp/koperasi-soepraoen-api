<?php

namespace App\Http\Controllers;

use App\Enums\LoanStatus;
use App\Enums\SavingKind;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\SavingsLoan\ListSavingsRequest;
use App\Http\Requests\SavingsLoan\ListSavingsTransactionsRequest;
use App\Http\Requests\SavingsLoan\ReverseSavingsTransactionRequest;
use App\Http\Requests\SavingsLoan\StoreSavingsDepositRequest;
use App\Http\Resources\SavingsAccountResource;
use App\Http\Resources\SavingsTransactionResource;
use App\Http\Support\ListQuery;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Member;
use App\Models\SavingsAccount;
use App\Models\SavingsTransaction;
use App\Models\User;
use App\Services\LoanCalculator;
use App\Services\LoanService;
use App\Services\SavingsLoanPeriods;
use App\Services\SavingsService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Simpanan anggota (admin). Tidak ada penarikan simpanan.
 */
class SavingsController extends Controller
{
    public function __construct(
        private readonly SavingsService $savings,
        private readonly LoanService $loans,
    ) {}

    /**
     * Ringkasan simpan pinjam
     *
     * Total simpanan per jenis, pinjaman beredar, tagihan angsuran bulan berjalan, tunggakan, dan pengajuan yang menunggu.
     */
    public function summary(): JsonResponse
    {
        Gate::authorize('viewAny', SavingsAccount::class);

        $current = LoanCalculator::currentPeriod();
        $active = Loan::query()->where('status', LoanStatus::Active);
        $unpaidActive = LoanInstallment::query()->whereNull('paid_at')
            ->whereIn('loan_id', Loan::query()->select('id')->where('status', LoanStatus::Active));
        $overdue = (clone $unpaidActive)->where('period', '<', SavingsLoanPeriods::overdueCutoff());
        $lastPosted = SavingsLoanPeriods::lastPosted();

        $savings = SavingsAccount::query()->selectRaw('COALESCE(SUM(balance_pokok), 0) AS pokok, COALESCE(SUM(balance_wajib), 0) AS wajib, COALESCE(SUM(balance_sukarela), 0) AS sukarela')->firstOrFail();

        return new JsonResponse(['data' => [
            'period' => $current,
            /** Potong gaji simpan pinjam: periode terakhir yang diposting, periode berikutnya, dan apakah periode berjalan sudah diposting. */
            'posting' => [
                'last_posted_period' => $lastPosted,
                'next_period' => SavingsLoanPeriods::next(),
                'current_posted' => $lastPosted !== null && $lastPosted >= $current,
            ],
            'savings' => [
                'pokok' => (int) $savings->getAttribute('pokok'),
                'wajib' => (int) $savings->getAttribute('wajib'),
                'sukarela' => (int) $savings->getAttribute('sukarela'),
                'total' => (int) $savings->getAttribute('pokok') + (int) $savings->getAttribute('wajib') + (int) $savings->getAttribute('sukarela'),
            ],
            'loans' => [
                'active_count' => (clone $active)->count(),
                /** Sisa pokok seluruh pinjaman berjalan. */
                'outstanding_principal' => (int) (clone $active)->sum(DB::raw('amount - principal_paid')),
                /** Angsuran berperiode bulan berjalan yang belum dibayar. */
                'due_this_period' => (int) (clone $unpaidActive)->where('period', $current)->sum(DB::raw('principal + interest')),
                'overdue_loan_count' => (clone $overdue)->distinct()->count('loan_id'),
                'overdue_amount' => (int) (clone $overdue)->sum(DB::raw('principal + interest')),
                'pending_count' => Loan::query()->where('status', LoanStatus::Submitted)->count(),
            ],
        ]]);
    }

    /**
     * Daftar simpanan anggota
     *
     * Saldo per jenis dan plafon tiap anggota.
     */
    public function index(ListSavingsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SavingsAccount::class);

        $search = $request->string('q')->trim()->value();
        $query = Member::query()
            ->with(['savingsAccount', 'workUnit'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('member_number', 'like', mb_strtoupper($search).'%')
                ->orWhereHas('workUnit', fn ($q) => $q->where('name', 'like', "%{$search}%"))))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()));

        $members = ListQuery::sort($query, $request, 'member_number')->paginate(ListQuery::perPage($request));

        return SavingsAccountResource::collection($members->through(fn (Member $member) => $member->savingsAccount->setRelation('member', $member)));
    }

    /**
     * Simpanan anggota
     *
     * Termasuk kelayakan mengajukan pinjaman baru.
     */
    public function show(Member $member): SavingsAccountResource
    {
        Gate::authorize('view', SavingsAccount::class);

        $account = $member->savingsAccount->setRelation('member', $member->load('workUnit'));

        return (new SavingsAccountResource($account))->withEligibility($this->loans->eligibility($member, $account));
    }

    /**
     * Mutasi simpanan anggota
     */
    public function transactions(ListSavingsTransactionsRequest $request, Member $member): AnonymousResourceCollection
    {
        Gate::authorize('view', SavingsAccount::class);

        $query = self::transactionQuery($member->savingsAccount, $request)->with('reversal');

        return SavingsTransactionResource::collection($query->paginate(ListQuery::perPage($request)));
    }

    /**
     * Setor simpanan sukarela
     *
     * Setoran tunai di kantor koperasi; tercatat di audit log. Wajib header `Idempotency-Key`;
     * pengulangan mengembalikan mutasi yang sama (200). Error: `IDEMPOTENCY_KEY_REUSED` (422).
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Setoran simpanan baru dicatat.', type: 'array{data: SavingsTransactionResource}')]
    #[Response(200, 'Pengulangan: setoran simpanan yang sudah dicatat dengan key ini.', type: 'array{data: SavingsTransactionResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function deposit(StoreSavingsDepositRequest $request, Member $member): JsonResponse
    {
        Gate::authorize('update', SavingsAccount::class);

        /** @var User $user */
        $user = $request->user();
        $note = $request->validated('note');
        [$transaction, $replayed] = $this->savings->deposit(
            $member,
            $request->integer('amount'),
            is_string($note) && trim($note) !== '' ? trim($note) : null,
            $user,
            $request->idempotencyKey(),
        );

        return (new SavingsTransactionResource($transaction))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Koreksi mutasi simpanan
     *
     * Membalik setoran atau saldo awal yang salah catat dengan baris `reversal` (nominal negatif) dan alasan;
     * tercatat di audit log. Bukan penarikan simpanan. Error: `SAVINGS_ALREADY_REVERSED` (409),
     * `SAVINGS_INSUFFICIENT` (409), `VALIDATION_FAILED` (mutasi koreksi tidak dapat dibalik).
     */
    public function reverse(ReverseSavingsTransactionRequest $request, SavingsTransaction $savingsTransaction): JsonResponse
    {
        Gate::authorize('update', SavingsAccount::class);

        $reversal = $this->savings->reverse($savingsTransaction, $request->string('reason')->trim()->value());

        return (new SavingsTransactionResource($reversal))->response()->setStatusCode(201);
    }

    /**
     * @return Builder<SavingsTransaction>
     */
    public static function transactionQuery(SavingsAccount $account, ListSavingsTransactionsRequest $request): Builder
    {
        $query = SavingsTransaction::query()
            ->with('reference')
            ->where('savings_account_id', $account->id)
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', SavingKind::from($request->string('kind')->value())))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')->value()));

        return ListQuery::sort($query, $request, '-created_at');
    }
}
