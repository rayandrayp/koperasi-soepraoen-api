<?php

namespace App\Http\Controllers;

use App\Enums\DisbursementMethod;
use App\Enums\ErrorCode;
use App\Enums\LoanStatus;
use App\Exceptions\BusinessException;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\SavingsLoan\ApproveLoanRequest;
use App\Http\Requests\SavingsLoan\ExportLoansRequest;
use App\Http\Requests\SavingsLoan\PayLoanInstallmentRequest;
use App\Http\Requests\SavingsLoan\PayoffLoanRequest;
use App\Http\Requests\SavingsLoan\RejectLoanRequest;
use App\Http\Resources\LoanPaymentResource;
use App\Http\Resources\LoanResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\Formatter;
use App\Http\Support\Export\Labels;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\User;
use App\Services\LoanCalculator;
use App\Services\LoanService;
use App\Services\SavingsLoanPeriods;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Pinjaman anggota (admin): pengajuan, pencairan, angsuran tunai, dan pelunasan dipercepat.
 */
class LoanController extends Controller
{
    public function __construct(
        private readonly LoanService $loans,
        private readonly LoanCalculator $calculator,
    ) {}

    /**
     * Daftar pinjaman
     */
    public function index(ExportLoansRequest $request): AnonymousResourceCollection|HttpResponse
    {
        Gate::authorize('viewAny', Loan::class);

        $search = $request->string('q')->trim()->value();
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $query = Loan::query()
            ->with(['member', 'installments', 'decider'])
            ->when($request->statuses() !== [], fn ($q) => $q->whereIn('status', $request->statuses()))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->filled('decided_from'), fn ($q) => $q->where('decided_at', '>=', LocalDate::startOfDayUtc($request->string('decided_from')->value())))
            ->when($request->has('overdue'), fn ($q) => $request->boolean('overdue')
                ? $q->where('status', LoanStatus::Active)->whereHas('installments', fn ($q) => $q->whereNull('paid_at')->where('period', '<', $cutoff))
                : $q->whereDoesntHave('installments', fn ($q) => $q->whereNull('paid_at')->where('period', '<', $cutoff)))
            ->when(ltrim($request->string('sort')->value(), '-') === 'overdue_amount', fn ($q) => $q->withSum(
                ['installments as overdue_amount' => fn ($q) => $q->whereNull('paid_at')->where('period', '<', $cutoff)],
                DB::raw('principal + interest'),
            ))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('number', 'like', mb_strtoupper($search).'%')
                ->orWhereHas('member', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('member_number', 'like', mb_strtoupper($search).'%'))));

        $query = ListQuery::sort($query, $request, '-submitted_at');

        if ($format = ReportExport::requested($request)) {
            return $this->listReport($query, $request, $cutoff)->download($request, $format);
        }

        return LoanResource::collection($query->paginate(ListQuery::perPage($request)));
    }

    /**
     * @param  Builder<Loan>  $query
     */
    private function listReport(Builder $query, ExportLoansRequest $request, string $cutoff): Report
    {
        $unpaid = fn (Loan $l) => $l->installments->filter(fn (LoanInstallment $i) => $i->paid_at === null);
        $overdue = fn (Loan $l) => $unpaid($l)->filter(fn (LoanInstallment $i) => $i->period < $cutoff);
        $statuses = array_map(fn (string $s) => Labels::value(LoanStatus::class, $s), $request->statuses());

        return Report::make('Laporan Pinjaman Anggota', 'pinjaman.csv')
            ->signer(ReportExport::boardTitle())
            ->filter('Diputuskan sejak', $request->filled('decided_from') ? Formatter::longDate($request->string('decided_from')->value()) : null)
            ->filter('Status', $statuses === [] ? null : implode(', ', $statuses))
            ->filter('Menunggak', $request->has('overdue') ? ($request->boolean('overdue') ? 'Ya' : 'Tidak') : null)
            ->filter('Cari', $request->filled('q') ? $request->string('q')->value() : null)
            ->table('Pinjaman', [
                Column::code('nomor', 'No. pinjaman', fn (Loan $l) => $l->number)->width(15),
                Column::code('no_anggota', 'No. anggota', fn (Loan $l) => $l->member->member_number)->width(12),
                Column::text('nama', 'Nama anggota', fn (Loan $l) => $l->member->name)->width(22),
                Column::text('status', 'Status', fn (Loan $l) => $l->status)->width(13),
                Column::date('diajukan', 'Diajukan', fn (Loan $l) => $l->submitted_at),
                Column::money('pokok', 'Pokok pinjaman', fn (Loan $l) => $l->amount)->withTotal(),
                Column::integer('tenor', 'Tenor (bln)', fn (Loan $l) => $l->tenor)->width(8),
                Column::make('bunga_per_bulan', 'Bunga/bln', ColumnType::BasisPoints, fn (Loan $l) => $l->interest_rate_bp),
                Column::money('angsuran_per_bulan', 'Angsuran/bln', fn (Loan $l) => $this->calculator->monthlyInstallment($l)),
                Column::integer('angsuran_dibayar', 'Sudah dibayar (x)', fn (Loan $l) => $l->installments->count() - $unpaid($l)->count())->width(9),
                // Hanya pinjaman berjalan yang punya sisa pokok; pengajuan/ditolak belum (atau tidak) dicairkan.
                Column::money('sisa_pokok', 'Sisa pokok', fn (Loan $l) => $l->status === LoanStatus::Active ? $l->amount - $l->principal_paid : 0)->withTotal(),
                Column::integer('tunggakan_kali', 'Tunggakan (x)', fn (Loan $l) => $overdue($l)->count())->width(9),
                Column::money('tunggakan', 'Nominal tunggakan', fn (Loan $l) => $overdue($l)->sum(fn (LoanInstallment $i) => $i->total()))->withTotal(),
                Column::date('lunas', 'Lunas', fn (Loan $l) => $l->paid_off_at),
            ], $query)
            ->note('Sisa pokok hanya dihitung untuk pinjaman berjalan; pengajuan, ditolak, dan lunas ditulis 0. Angsuran/bln pengajuan dan pinjaman ditolak adalah perkiraan bila disetujui. Tunggakan = angsuran belum dibayar yang periodenya sudah lewat atau sudah diposting. Bunga flat per bulan dari pokok pinjaman.');
    }

    /**
     * Detail pinjaman
     *
     * Termasuk jadwal angsuran dan riwayat pembayaran.
     */
    public function show(Loan $loan): LoanResource
    {
        Gate::authorize('view', Loan::class);

        return new LoanResource($loan->load(['member', 'installments', 'payments', 'decider']));
    }

    /**
     * Setujui dan cairkan pinjaman
     *
     * Pencairan hanya dicatat (metode + referensi); dana ditransfer/diserahkan di luar sistem.
     * Jadwal angsuran dimulai periode berjalan. Tercatat di audit log.
     * Error: `LOAN_INVALID_STATUS` (409, sudah diputuskan), `MEMBER_INACTIVE` (403).
     */
    public function approve(ApproveLoanRequest $request, Loan $loan): LoanResource
    {
        Gate::authorize('update', Loan::class);

        /** @var User $user */
        $user = $request->user();
        $reference = $request->validated('disbursement_reference');
        $approved = $this->loans->approve(
            $loan,
            DisbursementMethod::from($request->string('disbursement_method')->value()),
            is_string($reference) && trim($reference) !== '' ? trim($reference) : null,
            $user,
        );

        return new LoanResource($approved->load(['member', 'installments', 'payments', 'decider']));
    }

    /**
     * Tolak pengajuan pinjaman
     *
     * Error: `LOAN_INVALID_STATUS` (409, sudah diputuskan).
     */
    public function reject(RejectLoanRequest $request, Loan $loan): LoanResource
    {
        Gate::authorize('update', Loan::class);

        /** @var User $user */
        $user = $request->user();
        $rejected = $this->loans->reject($loan, $request->string('reason')->trim()->value(), $user);

        return new LoanResource($rejected->load(['member', 'installments', 'payments', 'decider']));
    }

    /**
     * Bayar angsuran tunai
     *
     * Melunasi angsuran tertua yang belum dibayar, tunai di kantor koperasi. Pinjaman otomatis `paid_off`
     * setelah angsuran terakhir. Wajib header `Idempotency-Key`; pengulangan mengembalikan pembayaran yang sama (200).
     * Error: `LOAN_INVALID_STATUS` (409, pinjaman tidak berjalan), `IDEMPOTENCY_KEY_REUSED`.
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Pembayaran angsuran baru dicatat.', type: 'array{data: LoanPaymentResource}')]
    #[Response(200, 'Pengulangan: pembayaran angsuran yang sudah dicatat dengan key ini.', type: 'array{data: LoanPaymentResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function payInstallment(PayLoanInstallmentRequest $request, Loan $loan): JsonResponse
    {
        Gate::authorize('update', Loan::class);

        /** @var User $user */
        $user = $request->user();
        [$payment, $replayed] = $this->loans->payInstallment($loan, $user, $request->idempotencyKey());

        return (new LoanPaymentResource($payment))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Rincian pelunasan dipercepat
     *
     * Sisa pokok + bunga angsuran menunggak + bunga sejumlah `early_payoff_interest_months` angsuran
     * berikutnya; bunga sisanya tidak ditagih (`waived_interest`).
     * Error: `LOAN_INVALID_STATUS` (409, pinjaman tidak berjalan).
     */
    public function payoffQuote(Loan $loan): JsonResponse
    {
        Gate::authorize('view', Loan::class);

        if ($loan->status !== LoanStatus::Active) {
            throw new BusinessException(ErrorCode::LoanInvalidStatus, 'Pinjaman ini tidak sedang berjalan.', 409);
        }

        return new JsonResponse([
            /** @var array{principal: int, interest: int, total: int, waived_interest: int, installment_count: int} */
            'data' => $this->calculator->payoffQuote($loan->load('installments')),
        ]);
    }

    /**
     * Lunasi dipercepat
     *
     * Tunai di kantor koperasi. `amount` harus sama dengan `total` dari rincian pelunasan saat ini.
     * Semua angsuran tersisa ditandai lunas dan pinjaman menjadi `paid_off`. Tercatat di audit log.
     * Wajib header `Idempotency-Key`; pengulangan mengembalikan pembayaran yang sama (200).
     * Error: `PAYMENT_TOTAL_MISMATCH` (409, nominal sudah berubah), `LOAN_INVALID_STATUS` (409), `IDEMPOTENCY_KEY_REUSED`.
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Pembayaran pelunasan baru dicatat.', type: 'array{data: LoanPaymentResource}')]
    #[Response(200, 'Pengulangan: pembayaran pelunasan yang sudah dicatat dengan key ini.', type: 'array{data: LoanPaymentResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function payoff(PayoffLoanRequest $request, Loan $loan): JsonResponse
    {
        Gate::authorize('update', Loan::class);

        /** @var User $user */
        $user = $request->user();
        [$payment, $replayed] = $this->loans->payoff($loan, $request->integer('amount'), $user, $request->idempotencyKey());

        return (new LoanPaymentResource($payment))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }
}
