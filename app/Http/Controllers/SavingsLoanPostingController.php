<?php

namespace App\Http\Controllers;

use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\SavingsLoanPosting\ListSavingsLoanPostingItemsRequest;
use App\Http\Requests\SavingsLoanPosting\ListSavingsLoanPostingsRequest;
use App\Http\Requests\SavingsLoanPosting\PostSavingsLoanPostingRequest;
use App\Http\Requests\SavingsLoanPosting\StoreSavingsLoanPostingRequest;
use App\Http\Requests\SavingsLoanPosting\UploadRealizationRequest;
use App\Http\Resources\SavingsLoanPostingIssueResource;
use App\Http\Resources\SavingsLoanPostingItemResource;
use App\Http\Resources\SavingsLoanPostingResource;
use App\Http\Support\ListQuery;
use App\Models\SavingsLoanPosting;
use App\Models\User;
use App\Services\LoanCalculator;
use App\Services\SalaryTopupService;
use App\Services\SavingsLoanPeriods;
use App\Services\SavingsLoanPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Potong gaji simpan pinjam (admin): daftar potongan → realisasi → rekonsiliasi → posting.
 */
class SavingsLoanPostingController extends Controller
{
    private const RELATIONS = ['creator', 'reconciler', 'poster'];

    public function __construct(private readonly SavingsLoanPostingService $postings) {}

    /**
     * Periode posting berikutnya
     *
     * Posting berurutan per bulan. `can_create` false bila bulannya belum tiba. `open_posting` adalah daftar
     * potongan periode itu yang sedang diproses (belum diposting), bila ada.
     */
    public function next(): JsonResponse
    {
        Gate::authorize('viewAny', SavingsLoanPosting::class);

        $period = SavingsLoanPeriods::next();
        $open = SavingsLoanPosting::query()->with(self::RELATIONS)->where('open_period', $period)->first();

        return new JsonResponse(['data' => [
            'period' => $period,
            'period_name' => SalaryTopupService::periodName($period),
            'current_period' => LoanCalculator::currentPeriod(),
            'can_create' => $period <= LoanCalculator::currentPeriod(),
            'last_posted_period' => SavingsLoanPeriods::lastPosted(),
            /**
             * Daftar potongan periode itu yang belum diposting; null bila belum dibuat.
             *
             * @var SavingsLoanPostingResource|null
             */
            'open_posting' => $open === null ? null : new SavingsLoanPostingResource($open),
        ]]);
    }

    /**
     * Riwayat posting potong gaji
     */
    public function index(ListSavingsLoanPostingsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SavingsLoanPosting::class);

        $query = SavingsLoanPosting::query()
            ->with(self::RELATIONS)
            ->when($request->filled('period'), fn ($q) => $q->where('period', $request->string('period')->value()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()));

        return SavingsLoanPostingResource::collection(ListQuery::sort($query, $request, '-period')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Buat daftar potongan
     *
     * Menyimpan snapshot daftar potongan periode berikutnya: simpanan wajib anggota aktif ditambah angsuran
     * pinjaman berjalan yang jatuh di periode itu dan belum dibayar. Membuat ulang membatalkan daftar lama
     * periode itu yang belum diposting. Error: `PERIOD_NOT_OPEN` (422, bukan periode berikutnya atau bulannya
     * belum tiba), `PERIOD_ALREADY_POSTED` (409).
     */
    public function store(StoreSavingsLoanPostingRequest $request): JsonResponse
    {
        Gate::authorize('create', SavingsLoanPosting::class);

        /** @var User $user */
        $user = $request->user();
        $posting = $this->postings->create($request->string('period')->value(), $user);

        return (new SavingsLoanPostingResource($posting->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /**
     * Detail posting potong gaji
     */
    public function show(SavingsLoanPosting $savingsLoanPosting): SavingsLoanPostingResource
    {
        Gate::authorize('view', $savingsLoanPosting);

        return new SavingsLoanPostingResource($savingsLoanPosting->load(self::RELATIONS));
    }

    /**
     * Anggota di daftar potongan
     *
     * Tagihan per anggota dan, setelah realisasi diunggah, hasil rekonsiliasinya per angsuran.
     */
    public function items(ListSavingsLoanPostingItemsRequest $request, SavingsLoanPosting $savingsLoanPosting): AnonymousResourceCollection
    {
        Gate::authorize('view', $savingsLoanPosting);

        $search = $request->string('q')->trim()->value();
        $sort = $request->string('sort', 'member_number')->value();
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-') === 'member_number' ? 'members.member_number' : 'savings_loan_posting_items.total_amount';

        $query = $savingsLoanPosting->items()->getQuery()
            ->select('savings_loan_posting_items.*')
            ->join('members', 'members.id', '=', 'savings_loan_posting_items.member_id')
            ->with(['member.workUnit', 'installments.loan', 'installments.loanInstallment'])
            ->when($request->filled('status'), fn ($q) => $q->where('savings_loan_posting_items.status', $request->string('status')->value()))
            ->when($request->has('has_installments'), fn ($q) => $q->where('savings_loan_posting_items.installment_amount', $request->boolean('has_installments') ? '>' : '=', 0))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('members.name', 'like', "%{$search}%")
                ->orWhere('members.member_number', 'like', mb_strtoupper($search).'%')))
            ->orderBy($column, $direction)
            ->orderBy('savings_loan_posting_items.id', $direction);

        return SavingsLoanPostingItemResource::collection($query->paginate(ListQuery::perPage($request)));
    }

    /**
     * Baris realisasi yang tidak cocok
     */
    public function issues(SavingsLoanPosting $savingsLoanPosting): AnonymousResourceCollection
    {
        Gate::authorize('view', $savingsLoanPosting);

        return SavingsLoanPostingIssueResource::collection($savingsLoanPosting->issues);
    }

    /**
     * Unduh daftar potongan (CSV)
     *
     * Kolom: `periode, no_anggota, nama, unit_kerja, simpanan_wajib, angsuran, total_potong`.
     */
    public function deductionList(SavingsLoanPosting $savingsLoanPosting): Response
    {
        Gate::authorize('view', $savingsLoanPosting);

        return self::csv($this->postings->deductionListCsv($savingsLoanPosting), "daftar-potongan-simpan-pinjam-{$savingsLoanPosting->period}.csv");
    }

    /**
     * Unduh realisasi yang perlu ditindaklanjuti (CSV)
     *
     * Anggota yang tidak terpotong penuh, dana yang belum teralokasi, dan baris berkas yang tidak cocok.
     */
    public function followUp(SavingsLoanPosting $savingsLoanPosting): Response
    {
        Gate::authorize('view', $savingsLoanPosting);

        return self::csv($this->postings->followUpCsv($savingsLoanPosting), "realisasi-perlu-tindak-lanjut-{$savingsLoanPosting->period}.csv");
    }

    /**
     * Unggah realisasi
     *
     * Mencocokkan realisasi dari bagian keuangan per anggota. Nominal terpotong dialokasikan ke simpanan wajib
     * dulu, lalu angsuran utuh satu per satu; angsuran yang tidak tertutup akan menjadi tunggakan. Nominal di
     * bawah simpanan wajib atau di atas tagihan tidak dicatat (`mismatch`). Belum ada simpanan atau pinjaman yang
     * berubah. Unggah ulang menggantikan hasil sebelumnya. Error: `IMPORT_ALREADY_COMMITTED`, `IMPORT_CANCELLED` (409).
     */
    public function realization(UploadRealizationRequest $request, SavingsLoanPosting $savingsLoanPosting): SavingsLoanPostingResource
    {
        Gate::authorize('update', $savingsLoanPosting);

        /** @var User $user */
        $user = $request->user();
        /** @var UploadedFile $file */
        $file = $request->file('file');

        return new SavingsLoanPostingResource($this->postings->reconcile($savingsLoanPosting, $file, $user)->load(self::RELATIONS));
    }

    /**
     * Posting potong gaji
     *
     * Wajib header `Idempotency-Key`. Mencatat simpanan wajib (`deposit`) dan pembayaran angsuran
     * (`payroll_deduction`) sesuai rekonsiliasi; angsuran gagal potong diberi alasan dan menjadi tunggakan.
     * Setelah itu periode terkunci. Pengulangan dengan key dan total yang sama mengembalikan posting yang sama
     * (200, `Idempotent-Replayed: true`). Error: `RECONCILIATION_MISMATCH` (422, total kontrol ≠ total terpotong
     * di berkas), `VALIDATION_FAILED` (realisasi belum diunggah), `PERIOD_ALREADY_POSTED` (409), `PERIOD_NOT_OPEN`
     * (422), `IMPORT_ALREADY_COMMITTED`, `IMPORT_CANCELLED` (409), `IMPORT_STALE` (409, angsuran sudah dibayar
     * dengan cara lain sejak unggah; unggah ulang realisasi).
     */
    #[IdempotencyKeyHeader]
    #[IdempotentReplayedHeader(200)]
    public function post(PostSavingsLoanPostingRequest $request, SavingsLoanPosting $savingsLoanPosting): JsonResponse
    {
        Gate::authorize('update', $savingsLoanPosting);

        /** @var User $user */
        $user = $request->user();

        [$posting, $replayed] = $this->postings->post($savingsLoanPosting, $request->integer('control_total'), $user, $request->idempotencyKey());

        return (new SavingsLoanPostingResource($posting->load(self::RELATIONS)))
            ->response()
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Batalkan daftar potongan
     *
     * Hanya yang belum diposting. Error: `IMPORT_ALREADY_COMMITTED`, `IMPORT_CANCELLED` (409).
     */
    public function cancel(SavingsLoanPosting $savingsLoanPosting): SavingsLoanPostingResource
    {
        Gate::authorize('update', $savingsLoanPosting);

        $posting = $this->postings->cancel($savingsLoanPosting);

        return new SavingsLoanPostingResource($posting->load(self::RELATIONS));
    }

    private static function csv(string $content, string $filename): Response
    {
        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
