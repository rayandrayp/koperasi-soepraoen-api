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
     * dari **halaman pertama** sebagai `updated_since` sinkron berikutnya; simpan dengan upsert per `id`.
     * Cakupan: `loans`.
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
        $serverTime = now()->toIso8601ZuluString();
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
            /** Waktu server saat permintaan diterima (ISO 8601 UTC). */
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
            'data' => $loan->installments->map(fn (LoanInstallment $installment) => [
                'number' => $installment->number,
                /** Periode potong gaji (YYYY-MM). */
                'period' => $installment->period,
                'principal' => $installment->principal,
                'interest' => $installment->interest,
                'total' => $installment->total(),
                'paid_at' => $installment->paid_at?->toIso8601ZuluString(),
                'payment_id' => $installment->loan_payment_id,
                'payment_type' => $installment->payment?->type->value,
                'is_overdue' => $installment->paid_at === null && $installment->period < $cutoff,
                'deduction_failure' => $installment->paid_at === null ? $installment->deduction_failure : null,
            ])->all(),
            'meta' => [
                'loan_number' => $loan->number,
                /** Periode pertama yang belum terhitung menunggak (YYYY-MM). */
                'overdue_cutoff' => $cutoff,
            ],
        ]);
    }

    /**
     * Pembayaran pinjaman (sinkron bertahap)
     *
     * Urut `created_at, id`; pembayaran tidak pernah berubah. Alur sinkron sama dengan `GET /loans`, tetapi
     * `meta.server_time` dimundurkan 5 menit sehingga sebagian baris terkirim ulang; simpan dengan upsert per `id`.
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
        $serverTime = now()->subMinutes(SyncCursor::LEDGER_OVERLAP_MINUTES)->toIso8601ZuluString();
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
}
