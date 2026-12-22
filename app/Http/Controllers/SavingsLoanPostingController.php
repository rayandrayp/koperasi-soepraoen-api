<?php

namespace App\Http\Controllers;

use App\Enums\DeductionResult;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\SavingsLoanPosting\ListSavingsLoanPostingItemsRequest;
use App\Http\Requests\SavingsLoanPosting\ListSavingsLoanPostingsRequest;
use App\Http\Requests\SavingsLoanPosting\PostingDocumentRequest;
use App\Http\Requests\SavingsLoanPosting\PostSavingsLoanPostingRequest;
use App\Http\Requests\SavingsLoanPosting\StoreSavingsLoanPostingRequest;
use App\Http\Requests\SavingsLoanPosting\UploadRealizationRequest;
use App\Http\Resources\SavingsLoanPostingIssueResource;
use App\Http\Resources\SavingsLoanPostingItemResource;
use App\Http\Resources\SavingsLoanPostingResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ExportFormat;
use App\Http\Support\Export\Formatter;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Models\SavingsLoanPosting;
use App\Models\SavingsLoanPostingItem;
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
            ->with(['member.workUnit', 'installments.loan', 'installments.loanInstallment', 'creditInstallments.credit', 'creditInstallments.creditInstallment'])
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

    /**
     * Daftar potongan (Excel/PDF/CSV)
     *
     * Daftar potongan gaji simpan pinjam per anggota untuk bagian keuangan, dengan kop, total, dan tanda tangan.
     * Isi sama dengan `deduction-list.csv`.
     */
    public function deductionListDocument(PostingDocumentRequest $request, SavingsLoanPosting $savingsLoanPosting): Response
    {
        Gate::authorize('view', $savingsLoanPosting);
        $period = $savingsLoanPosting->period;

        return Report::make('Daftar Potongan Gaji Simpan Pinjam', "daftar-potongan-simpan-pinjam-{$period}.csv")
            ->signer(ReportExport::boardTitle())
            ->periodText('Periode potong gaji '.Formatter::period($period), $period)
            ->portrait()
            ->table('Daftar potongan', [
                Column::period('periode', 'Periode', fn () => $period)->csvOnly(),
                Column::code('no_anggota', 'No. anggota', fn (SavingsLoanPostingItem $i) => $i->member->member_number)->width(13),
                Column::text('nama', 'Nama anggota', fn (SavingsLoanPostingItem $i) => $i->member->name)->width(26),
                Column::text('unit_kerja', 'Unit kerja', fn (SavingsLoanPostingItem $i) => $i->member->workUnit->name)->width(18),
                Column::money('simpanan_wajib', 'Simpanan wajib', fn (SavingsLoanPostingItem $i) => $i->wajib_amount)->withTotal(),
                Column::money('angsuran', 'Angsuran pinjaman', fn (SavingsLoanPostingItem $i) => $i->installment_amount)->withTotal(),
                Column::money('kredit_belanja', 'Kredit belanja', fn (SavingsLoanPostingItem $i) => $i->credit_amount)->withTotal(),
                Column::money('total_potong', 'Total potong', fn (SavingsLoanPostingItem $i) => $i->total_amount)->withTotal(),
            ], $this->postings->itemsForExport($savingsLoanPosting)->all())
            ->download($request, ExportFormat::from($request->string('format')->value()));
    }

    /**
     * Realisasi perlu tindak lanjut (Excel/PDF/CSV)
     *
     * Anggota yang tidak terpotong penuh, dana belum teralokasi, dan baris berkas realisasi yang tidak cocok.
     * Isi sama dengan `follow-up.csv`.
     */
    public function followUpDocument(PostingDocumentRequest $request, SavingsLoanPosting $savingsLoanPosting): Response
    {
        Gate::authorize('view', $savingsLoanPosting);
        $period = $savingsLoanPosting->period;
        $rows = [];

        foreach ($this->postings->itemsForExport($savingsLoanPosting) as $item) {
            if ($item->status === null || ($item->status === DeductionResult::Full && $item->unallocated === 0)) {
                continue;
            }
            $rows[] = [null, $item->member->member_number, $item->member->name, $item->total_amount, $item->deducted ?? 0, $item->unallocated, $item->status->label(), $item->note];
        }
        foreach ($savingsLoanPosting->issues as $issue) {
            $rows[] = [$issue->row_number, $issue->member_number, $issue->name, null, $issue->raw_amount, $issue->amount ?? 0, $issue->issue->label(), $issue->note];
        }

        return Report::make('Realisasi Potong Gaji Perlu Tindak Lanjut', "realisasi-perlu-tindak-lanjut-{$period}.csv")
            ->signer(ReportExport::boardTitle())
            ->periodText('Periode potong gaji '.Formatter::period($period), $period)
            ->table('Perlu tindak lanjut', [
                Column::period('periode', 'Periode', fn () => $period)->csvOnly(),
                Column::integer('baris', 'Baris berkas', fn (array $r) => $r[0])->width(8),
                Column::code('no_anggota', 'No. anggota', fn (array $r) => $r[1])->width(13),
                Column::text('nama', 'Nama', fn (array $r) => $r[2])->width(24),
                Column::money('total_potong', 'Seharusnya dipotong', fn (array $r) => $r[3])->withTotal(),
                Column::money('terpotong', 'Terpotong', fn (array $r) => $r[4])->withTotal(),
                Column::money('belum_teralokasi', 'Belum teralokasi', fn (array $r) => $r[5])->withTotal(),
                Column::text('status', 'Status', fn (array $r) => $r[6])->width(20),
                Column::text('keterangan', 'Keterangan', fn (array $r) => $r[7])->width(30)->wrap(),
            ], $rows, 'Tidak ada yang perlu ditindaklanjuti.')
            ->note('Baris berkas terisi untuk baris realisasi yang tidak cocok dengan daftar potongan.')
            ->download($request, ExportFormat::from($request->string('format')->value()));
    }

    private static function csv(string $content, string $filename): Response
    {
        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
