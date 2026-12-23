<?php

namespace App\Http\Controllers\Bridging;

use App\Enums\LoanStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Bridging\BridgingLoanPaymentResource;
use App\Http\Resources\Bridging\BridgingLoanResource;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Services\SavingsLoanPeriods;
use App\Support\BridgingApi;
use App\Support\SyncCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Pinjaman yang sudah cair (`active`, `paid_off`). Pengajuan yang menunggu atau ditolak tidak dikirim.
 */
class LoanController extends Controller
{
    private const DISBURSED = [LoanStatus::Active, LoanStatus::PaidOff];

    /**
     * Daftar pinjaman (sinkron bertahap)
     *
     * Urut `updated_at, id`. Pembayaran mengubah `updated_at`, jadi sisa pokok dan bunga ikut tersinkron. Sinkron
     * pertama tanpa `updated_since`; ikuti `meta.next_cursor` sampai `meta.has_more` false. Simpan `meta.server_time`
     * dari **halaman pertama** sebagai `updated_since` sinkron berikutnya. `server_time` dimundurkan 5 menit, jadi
     * sebagian baris terkirim ulang; simpan dengan upsert per `id`. Cakupan: `loans`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            /** Hanya pinjaman yang berubah pada/sesudah waktu ini (ISO 8601). Isi dengan `meta.server_time` halaman pertama sinkron sebelumnya. */
            'updated_since' => ['sometimes', 'date'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
            'status' => ['sometimes', Rule::in(['active', 'paid_off'])],
            /** Hanya pinjaman satu anggota (NRP). */
            'member_number' => ['sometimes', 'string', 'max:50'],
        ]);
        $serverTime = now()->subMinutes(SyncCursor::OVERLAP_MINUTES)->toIso8601ZuluString();
        $query = self::disbursed()
            ->with('member')
            ->withSum('installments as total_interest', 'interest')
            ->withCount(['installments as installments_paid' => fn ($q) => $q->whereNotNull('paid_at')])
            ->when($request->filled('status'), fn ($q) => $q->where('loans.status', $request->string('status')->value()))
            ->when($request->filled('member_number'), fn ($q) => $q->whereHas('member', fn ($q) => $q->where('member_number', $request->string('member_number')->value())));

        $page = SyncCursor::page(
            $query,
            $request->filled('updated_since') ? $request->string('updated_since')->value() : null,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return BridgingLoanResource::collection($page['items'])->additional(['meta' => [
            /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
            /** Waktu server saat permintaan diterima dikurangi 5 menit (ISO 8601 UTC). */
            'server_time' => $serverTime,
        ]]);
    }

    /**
     * Jadwal angsuran pinjaman
     *
     * Semua angsuran satu pinjaman, urut nomor. `is_overdue`: belum dibayar dan periodenya sudah lewat atau sudah
     * diposting (gagal potong). Cakupan: `loans`. Error: `NOT_FOUND` bila nomor tidak ada atau pinjaman belum cair.
     */
    public function installments(Request $request, string $number): JsonResponse
    {
        $loan = self::disbursed()->with(['installments' => fn ($q) => $q->orderBy('number'), 'installments.payment'])->where('number', $number)->firstOrFail();
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        BridgingApi::recordRows($request, $loan->installments->count());

        return response()->json([
            /** @var list<array{number: int, period: string, principal: int, interest: int, total: int, paid_at: string|null, payment_id: int|null, payment_type: string|null, is_overdue: bool, deduction_failure: string|null}> */
            'data' => $loan->installments->map(fn (LoanInstallment $installment) => self::installmentRow($installment, $loan->status, $cutoff))->all(),
            'meta' => [
                'loan_number' => $loan->number,
                /** Periode pertama yang belum terhitung menunggak (YYYY-MM). */
                'overdue_cutoff' => $cutoff,
            ],
        ]);
    }

    /**
     * Semua angsuran pinjaman
     *
     * Jadwal angsuran semua pinjaman sekaligus, urut `id`. Dengan `overdue=1` hanya tunggakan: belum dibayar dan
     * periodenya sudah lewat atau sudah diposting (gagal potong). Ini posisi saat permintaan diterima, bukan sinkron
     * bertahap: ambil semua halaman lalu ganti salinan lama. Cakupan: `loans`.
     */
    public function allInstallments(Request $request): JsonResponse
    {
        $request->validate([
            /** `1` = hanya angsuran yang menunggak. */
            'overdue' => ['sometimes', 'boolean'],
            /** Hanya angsuran satu pinjaman. */
            'loan_number' => ['sometimes', 'string', 'max:50'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
        ]);
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $serverTime = now()->toIso8601ZuluString();
        $overdue = $request->boolean('overdue');
        $number = $request->filled('loan_number') ? $request->string('loan_number')->value() : null;
        $query = LoanInstallment::query()
            ->with(['loan.member', 'payment'])
            ->whereHas('loan', fn ($q) => $q
                ->whereIn('status', $overdue ? [LoanStatus::Active] : self::DISBURSED)
                ->when($number !== null, fn ($q) => $q->where('number', $number)))
            ->when($overdue, fn ($q) => $q->whereNull('paid_at')->where('period', '<', $cutoff));

        $page = SyncCursor::byId(
            $query,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return response()->json([
            /** @var list<array{id: int, loan_number: string, loan_status: string, member_id: int, member_number: string, usipa_customer_id: string|null, number: int, period: string, principal: int, interest: int, total: int, paid_at: string|null, payment_id: int|null, payment_type: string|null, is_overdue: bool, deduction_failure: string|null}> */
            'data' => $page['items']->map(fn (LoanInstallment $installment) => [
                'id' => $installment->id,
                'loan_number' => $installment->loan->number,
                'loan_status' => $installment->loan->status->value,
                'member_id' => $installment->loan->member->id,
                'member_number' => $installment->loan->member->member_number,
                'usipa_customer_id' => $installment->loan->member->usipa_customer_id,
                ...self::installmentRow($installment, $installment->loan->status, $cutoff),
            ])->all(),
            'meta' => [
                /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
                'next_cursor' => $page['next_cursor'],
                'has_more' => $page['has_more'],
                /** Periode pertama yang belum terhitung menunggak (YYYY-MM). */
                'overdue_cutoff' => $cutoff,
                /** Waktu server saat permintaan diterima (ISO 8601 UTC). */
                'server_time' => $serverTime,
            ],
        ]);
    }

    /**
     * Pembayaran pinjaman (sinkron bertahap)
     *
     * Urut `created_at, id`; pembayaran tidak pernah berubah. Alur sinkron sama dengan `GET /loans`.
     * Cakupan: `loans`.
     */
    public function payments(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            /** Hanya pembayaran yang tercatat pada/sesudah waktu ini (ISO 8601). Isi dengan `meta.server_time` halaman pertama sinkron sebelumnya. */
            'updated_since' => ['sometimes', 'date'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
            /** Hanya pembayaran satu pinjaman. */
            'loan_number' => ['sometimes', 'string', 'max:50'],
        ]);
        $serverTime = now()->subMinutes(SyncCursor::OVERLAP_MINUTES)->toIso8601ZuluString();
        $query = LoanPayment::query()
            ->with(['loan.member', 'installments'])
            ->when($request->filled('loan_number'), fn ($q) => $q->whereHas('loan', fn ($q) => $q->where('number', $request->string('loan_number')->value())));

        $page = SyncCursor::page(
            $query,
            $request->filled('updated_since') ? $request->string('updated_since')->value() : null,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
            'created_at',
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return BridgingLoanPaymentResource::collection($page['items'])->additional(['meta' => [
            /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
            /** Waktu server saat permintaan diterima dikurangi 5 menit (ISO 8601 UTC). */
            'server_time' => $serverTime,
        ]]);
    }

    /**
     * @return Builder<Loan>
     */
    private static function disbursed(): Builder
    {
        return Loan::query()->whereIn('loans.status', array_map(fn (LoanStatus $status) => $status->value, self::DISBURSED));
    }

    /**
     * @return array{number: int, period: string, principal: int, interest: int, total: int, paid_at: string|null, payment_id: int|null, payment_type: string|null, is_overdue: bool, deduction_failure: string|null}
     */
    private static function installmentRow(LoanInstallment $installment, LoanStatus $status, string $cutoff): array
    {
        $unpaid = $installment->paid_at === null;

        return [
            'number' => $installment->number,
            'period' => $installment->period,
            'principal' => $installment->principal,
            'interest' => $installment->interest,
            'total' => $installment->total(),
            'paid_at' => $installment->paid_at?->toIso8601ZuluString(),
            'payment_id' => $installment->loan_payment_id,
            'payment_type' => $installment->payment?->type->value,
            'is_overdue' => $status === LoanStatus::Active && $unpaid && $installment->period < $cutoff,
            'deduction_failure' => $unpaid ? $installment->deduction_failure : null,
        ];
    }
}
