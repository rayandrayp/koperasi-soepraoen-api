<?php

namespace App\Http\Controllers;

use App\Enums\StoreCreditStatus;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\StoreCredit\ListStoreCreditsRequest;
use App\Http\Requests\StoreCredit\PayStoreCreditInstallmentRequest;
use App\Http\Requests\StoreCredit\StoreCreditCardRequest;
use App\Http\Resources\StoreCreditPaymentReceiptResource;
use App\Http\Resources\StoreCreditPaymentResource;
use App\Http\Resources\StoreCreditResource;
use App\Http\Resources\StoreCreditSummaryResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\ExportFormat;
use App\Http\Support\Export\Formatter;
use App\Http\Support\Export\Report;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\Member;
use App\Models\StoreCredit;
use App\Models\StoreCreditInstallment;
use App\Models\StoreCreditPayment;
use App\Models\User;
use App\Services\SavingsLoanPeriods;
use App\Services\StoreCreditService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Kredit belanja potong gaji (admin): daftar kredit, rincian angsuran, dan limit anggota.
 * Kredit dibuat kasir lewat QR tagihan `credit` yang disetujui anggota (`POST /pos-bills`, `POST /sales`).
 */
class StoreCreditController extends Controller
{
    public function __construct(private readonly StoreCreditService $credits) {}

    /**
     * Daftar kredit belanja
     */
    public function index(ListStoreCreditsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', StoreCredit::class);

        $search = $request->string('q')->trim()->value();
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $overdue = fn ($q) => $q->whereNull('paid_at')->where('period', '<', $cutoff);
        $query = StoreCredit::query()
            ->with(['member', 'sale', 'installments'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->has('overdue'), fn ($q) => $request->boolean('overdue')
                ? $q->where('status', StoreCreditStatus::Active)->whereHas('installments', $overdue)
                : $q->where(fn ($q) => $q->where('status', '!=', StoreCreditStatus::Active->value)->orWhereDoesntHave('installments', $overdue)))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('number', 'like', mb_strtoupper($search).'%')
                ->orWhereHas('member', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('member_number', 'like', $search.'%'))));

        return StoreCreditResource::collection(ListQuery::sort($query, $request, '-created_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Detail kredit belanja
     *
     * Termasuk jadwal angsuran dan riwayat pembayaran.
     */
    public function show(StoreCredit $storeCredit): StoreCreditResource
    {
        Gate::authorize('view', $storeCredit);

        return new StoreCreditResource($storeCredit->load(['member', 'sale', 'installments', 'payments.installments']));
    }

    /**
     * Bayar angsuran kredit tunai
     *
     * Melunasi angsuran tertua yang belum dibayar (termasuk tunggakan potong gaji), tunai di kantor koperasi. Kredit
     * otomatis `paid_off` setelah angsuran terakhir. Wajib header `Idempotency-Key`; pengulangan mengembalikan
     * pembayaran yang sama (200). Error: `STORE_CREDIT_INVALID_STATUS` (409, kredit tidak berjalan),
     * `IDEMPOTENCY_KEY_REUSED`.
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Pembayaran angsuran baru dicatat.', type: 'array{data: StoreCreditPaymentResource}')]
    #[Response(200, 'Pengulangan: pembayaran angsuran yang sudah dicatat dengan key ini.', type: 'array{data: StoreCreditPaymentResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function payInstallment(PayStoreCreditInstallmentRequest $request, StoreCredit $storeCredit): JsonResponse
    {
        Gate::authorize('update', StoreCredit::class);

        /** @var User $user */
        $user = $request->user();
        [$payment, $replayed] = $this->credits->payInstallment($storeCredit, $user, $request->idempotencyKey());

        return (new StoreCreditPaymentResource($payment->load('installments')))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Kartu angsuran kredit belanja
     *
     * Dokumen satu kredit: data anggota dan kredit, lalu jadwal angsuran beserta tanggal dan cara bayar. Angsuran yang
     * gagal potong gaji mencantumkan alasannya. `format` wajib: `pdf`, `xlsx`, atau `csv`.
     */
    public function card(StoreCreditCardRequest $request, StoreCredit $storeCredit): HttpResponse
    {
        Gate::authorize('view', $storeCredit);

        $storeCredit->load(['member.rank', 'sale', 'installments', 'payments']);
        $payments = $storeCredit->payments->keyBy('id');
        $payment = fn (StoreCreditInstallment $installment) => $installment->store_credit_payment_id === null ? null : $payments->get($installment->store_credit_payment_id);
        $remaining = $storeCredit->installments->whereNull('paid_at');

        return Report::make('Kartu Angsuran Kredit', "kartu-angsuran-{$storeCredit->number}.csv")
            ->periodText('Posisi '.Formatter::longDate(LocalDate::today()), $storeCredit->number)
            ->portrait()
            ->approver()
            ->filter('Nama anggota', $storeCredit->member->name)
            ->filter('NRP/NIP', $storeCredit->member->member_number)
            ->filter('Pangkat', $storeCredit->member->rank?->name)
            ->filter('No kredit', $storeCredit->number)
            ->filter('No kredit PUSKOPAD', $storeCredit->legacy_number)
            ->filter('No penjualan', $storeCredit->sale?->number)
            ->filter('Tanggal kredit', Formatter::display($storeCredit->created_at, ColumnType::Date))
            ->filter('Status', Formatter::display($storeCredit->status, ColumnType::Text))
            ->summary('Pokok', $storeCredit->amount)
            ->summary('Tenor (bulan)', $storeCredit->tenor, ColumnType::Integer)
            ->summary('Total jasa', $storeCredit->total_service)
            ->summary('Sisa hutang', (int) $remaining->sum(fn (StoreCreditInstallment $installment) => $installment->total()))
            ->table('Jadwal angsuran', [
                Column::integer('angsuran_ke', 'Ke', fn (StoreCreditInstallment $i) => $i->number)->width(6),
                Column::period('periode', 'Periode', fn (StoreCreditInstallment $i) => $i->period)->width(14),
                Column::money('pokok', 'Pokok', fn (StoreCreditInstallment $i) => $i->principal)->withTotal(),
                Column::money('jasa', 'Jasa', fn (StoreCreditInstallment $i) => $i->service)->withTotal(),
                Column::money('total', 'Total', fn (StoreCreditInstallment $i) => $i->total())->withTotal(),
                Column::date('tanggal_bayar', 'Tgl Bayar', fn (StoreCreditInstallment $i) => $i->paid_at),
                Column::text('cara_bayar', 'Cara Bayar', fn (StoreCreditInstallment $i) => $payment($i)?->type)->width(16),
                Column::text('keterangan', 'Keterangan', fn (StoreCreditInstallment $i) => $i->paid_at === null ? $i->deduction_failure : null)->width(24)->wrap(),
            ], $storeCredit->installments->sortBy('number')->values())
            ->download($request, ExportFormat::from($request->string('format')->value()));
    }

    /**
     * Limit kredit anggota
     *
     * Limit efektif (batas khusus anggota → batas pangkat → batas bawaan), terpakai, sisa, dan status tunggakan.
     * Ubah batas lewat `PUT /members/{id}` atau `PUT /ranks/{id}` (`credit_limit`).
     */
    public function member(Member $member): StoreCreditSummaryResource
    {
        Gate::authorize('viewAny', StoreCredit::class);

        return new StoreCreditSummaryResource($this->credits->overview($member->load('rank')));
    }

    /**
     * Kwitansi pembayaran angsuran kredit
     *
     * Data kwitansi satu pembayaran (tunai, potong gaji, atau migrasi) untuk dicetak frontend, termasuk sisa hutang
     * kredit sesudah pembayaran itu.
     */
    public function receipt(StoreCreditPayment $storeCreditPayment): StoreCreditPaymentReceiptResource
    {
        Gate::authorize('view', $storeCreditPayment->credit);

        return new StoreCreditPaymentReceiptResource($storeCreditPayment->load(['credit.member', 'credit.installments', 'installments', 'user']));
    }
}
