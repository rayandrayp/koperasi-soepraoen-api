<?php

namespace App\Http\Controllers;

use App\Enums\LoanStatus;
use App\Enums\MemberStatus;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\SavingsLoan\ExportSavingsTransactionsRequest;
use App\Http\Requests\SavingsLoan\ListSavingsRequest;
use App\Http\Requests\SavingsLoan\ListSavingsTransactionsRequest;
use App\Http\Requests\SavingsLoan\ReverseSavingsTransactionRequest;
use App\Http\Requests\SavingsLoan\SavingsLoanSummaryRequest;
use App\Http\Requests\SavingsLoan\StoreSavingsDepositRequest;
use App\Http\Resources\SavingsAccountResource;
use App\Http\Resources\SavingsTransactionResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\Formatter;
use App\Http\Support\Export\Labels;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Member;
use App\Models\SavingsAccount;
use App\Models\SavingsLoanPosting;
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
use Symfony\Component\HttpFoundation\Response as HttpResponse;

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
     * `format=xlsx|pdf|csv` mengunduh ringkasan yang sama sebagai laporan.
     */
    public function summary(SavingsLoanSummaryRequest $request): JsonResponse|HttpResponse
    {
        Gate::authorize('viewAny', SavingsAccount::class);

        $current = LoanCalculator::currentPeriod();
        $active = Loan::query()->where('status', LoanStatus::Active);
        $unpaidActive = LoanInstallment::query()->whereNull('paid_at')
            ->whereIn('loan_id', Loan::query()->select('id')->where('status', LoanStatus::Active));
        $overdue = (clone $unpaidActive)->where('period', '<', SavingsLoanPeriods::overdueCutoff());
        $lastPosted = SavingsLoanPeriods::lastPosted();

        $savings = SavingsAccount::query()->selectRaw('COALESCE(SUM(balance_pokok), 0) AS pokok, COALESCE(SUM(balance_wajib), 0) AS wajib, COALESCE(SUM(balance_sukarela), 0) AS sukarela')->firstOrFail();

        $data = [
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
        ];

        if ($format = ReportExport::requested($request)) {
            return $this->summaryReport($data)->download($request, $format);
        }

        return new JsonResponse(['data' => $data]);
    }

    /**
     * Daftar simpanan anggota
     *
     * Saldo per jenis dan plafon tiap anggota.
     */
    public function index(ListSavingsRequest $request): AnonymousResourceCollection|HttpResponse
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

        $query = ListQuery::sort($query, $request, 'member_number');

        if ($format = ReportExport::requested($request)) {
            $calculator = app(LoanCalculator::class);
            $totals = SavingsAccount::query()->whereIn('member_id', (clone $query)->reorder()->select('members.id'))
                ->selectRaw('COUNT(*) AS members, COALESCE(SUM(balance_pokok), 0) AS pokok, COALESCE(SUM(balance_wajib), 0) AS wajib, COALESCE(SUM(balance_sukarela), 0) AS sukarela')
                ->firstOrFail();

            return Report::make('Laporan Simpanan Anggota', 'simpanan-anggota.csv')
                ->signer(ReportExport::boardTitle())
                ->periodText('Posisi '.Formatter::longDate(Formatter::now()->toDateString()))
                ->filter('Cari', $search !== '' ? $search : null)
                ->filter('Status', $request->filled('status') ? Labels::value(MemberStatus::class, $request->string('status')->value()) : null)
                ->summary('Jumlah anggota', (int) $totals->getAttribute('members'), ColumnType::Integer)
                ->summary('Simpanan pokok', (int) $totals->getAttribute('pokok'))
                ->summary('Simpanan wajib', (int) $totals->getAttribute('wajib'))
                ->summary('Simpanan sukarela', (int) $totals->getAttribute('sukarela'))
                ->summary('Total simpanan', (int) $totals->getAttribute('pokok') + (int) $totals->getAttribute('wajib') + (int) $totals->getAttribute('sukarela'))
                ->table('Simpanan anggota', [
                    Column::code('no_anggota', 'No. anggota', fn (Member $m) => $m->member_number),
                    Column::text('nama', 'Nama anggota', fn (Member $m) => $m->name)->width(28),
                    Column::text('unit_kerja', 'Unit kerja', fn (Member $m) => $m->workUnit->name)->width(20),
                    Column::text('status', 'Status', fn (Member $m) => $m->status)->width(10),
                    Column::money('pokok', 'Pokok', fn (Member $m) => $m->savingsAccount->balance_pokok)->withTotal(),
                    Column::money('wajib', 'Wajib', fn (Member $m) => $m->savingsAccount->balance_wajib)->withTotal(),
                    Column::money('sukarela', 'Sukarela', fn (Member $m) => $m->savingsAccount->balance_sukarela)->withTotal(),
                    Column::money('total', 'Total simpanan', fn (Member $m) => $m->savingsAccount->total())->withTotal(),
                    Column::money('plafon', 'Plafon pinjaman', fn (Member $m) => $calculator->plafon($m->savingsAccount->total())),
                ], $query)
                ->note(sprintf(
                    'Plafon pinjaman = %d × total simpanan (dibulatkan ke bawah ke %s), paling sedikit %s untuk setiap anggota termasuk yang simpanannya 0, paling banyak %s; menurut aturan pinjaman saat laporan dibuat.',
                    (int) config('koperasi.savings_loan.plafon_multiplier'),
                    Formatter::money(max(1, (int) config('koperasi.savings_loan.plafon_rounding'))),
                    Formatter::money($calculator->plafonBase()),
                    Formatter::money((int) config('koperasi.savings_loan.plafon_max')),
                ))
                ->download($request, $format);
        }

        $members = $query->paginate(ListQuery::perPage($request));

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
    public function transactions(ExportSavingsTransactionsRequest $request, Member $member): AnonymousResourceCollection|HttpResponse
    {
        Gate::authorize('view', SavingsAccount::class);

        $query = self::transactionQuery($member->savingsAccount, $request)->with('reversal');

        if ($format = ReportExport::requested($request)) {
            $account = $member->savingsAccount;

            return Report::make('Mutasi Simpanan '.$member->member_number.' '.$member->name, "mutasi-simpanan-{$member->member_number}.csv")
                ->signer(ReportExport::boardTitle())
                ->filter('Jenis', $request->filled('kind') ? Labels::value(SavingKind::class, $request->string('kind')->value()) : null)
                ->filter('Tipe', $request->filled('type') ? Labels::value(SavingsTransactionType::class, $request->string('type')->value()) : null)
                ->summary('Simpanan pokok', $account->balance_pokok)
                ->summary('Simpanan wajib', $account->balance_wajib)
                ->summary('Simpanan sukarela', $account->balance_sukarela)
                ->summary('Total simpanan', $account->total())
                ->table('Mutasi simpanan', [
                    Column::dateTime('waktu', 'Waktu', fn (SavingsTransaction $t) => $t->created_at),
                    Column::text('jenis', 'Jenis', fn (SavingsTransaction $t) => $t->kind)->width(10),
                    Column::text('tipe', 'Tipe', fn (SavingsTransaction $t) => $t->type)->width(11),
                    Column::code('nomor_bukti', 'No. bukti', fn (SavingsTransaction $t) => $t->number),
                    Column::period('periode', 'Periode', fn (SavingsTransaction $t) => $t->reference_type === 'savings_loan_posting' && $t->reference instanceof SavingsLoanPosting ? $t->reference->period : null),
                    Column::money('jumlah', 'Jumlah', fn (SavingsTransaction $t) => $t->amount)->withTotal(),
                    Column::money('saldo_setelah', 'Saldo jenis setelah', fn (SavingsTransaction $t) => $t->balance_after),
                    Column::text('keterangan', 'Keterangan', fn (SavingsTransaction $t) => $t->description)->width(32)->wrap(),
                    Column::boolean('dikoreksi', 'Dikoreksi', fn (SavingsTransaction $t) => $t->reversal !== null),
                ], $query)
                ->note('Saldo setelah adalah saldo jenis simpanan pada baris itu (pokok, wajib, atau sukarela). Koreksi bernilai negatif.')
                ->download($request, $format);
        }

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
     * @param  array<string, mixed>  $data  isi ringkasan simpan pinjam
     */
    private function summaryReport(array $data): Report
    {
        /** @var array{pokok: int, wajib: int, sukarela: int, total: int} $savings */
        $savings = $data['savings'];
        /** @var array{active_count: int, outstanding_principal: int, due_this_period: int, overdue_loan_count: int, overdue_amount: int, pending_count: int} $loans */
        $loans = $data['loans'];
        /** @var array{last_posted_period: string|null, next_period: string, current_posted: bool} $posting */
        $posting = $data['posting'];
        $rows = [
            ['Simpanan pokok', null, $savings['pokok']],
            ['Simpanan wajib', null, $savings['wajib']],
            ['Simpanan sukarela', null, $savings['sukarela']],
            ['Total simpanan', null, $savings['total']],
            ['Pinjaman berjalan (sisa pokok)', $loans['active_count'], $loans['outstanding_principal']],
            ['Tagihan angsuran periode berjalan', null, $loans['due_this_period']],
            ['Pinjaman menunggak', $loans['overdue_loan_count'], $loans['overdue_amount']],
            ['Pengajuan menunggu persetujuan', $loans['pending_count'], null],
        ];

        return Report::make('Ringkasan Simpan Pinjam', 'ringkasan-simpan-pinjam.csv')
            ->signer(ReportExport::boardTitle())
            ->periodText('Periode berjalan '.Formatter::period((string) $data['period']).' · posisi '.Formatter::longDate(Formatter::now()->toDateString()), (string) $data['period'])
            ->portrait()
            ->table('Ringkasan simpan pinjam', [
                Column::text('uraian', 'Uraian', fn (array $r) => $r[0])->width(40),
                Column::integer('jumlah', 'Jumlah', fn (array $r) => $r[1])->width(12),
                Column::money('nominal', 'Nominal', fn (array $r) => $r[2])->width(20),
            ], $rows)
            ->note('Potong gaji terakhir diposting: '.($posting['last_posted_period'] === null ? 'belum ada' : Formatter::period($posting['last_posted_period'])).'; periode berikutnya: '.Formatter::period($posting['next_period']).'.')
            ->note('Tunggakan = angsuran belum dibayar yang periodenya sudah lewat atau sudah diposting.');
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
