<?php

namespace App\Http\Controllers\Bridging;

use App\Enums\StoreCreditStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Bridging\BridgingStoreCreditPaymentResource;
use App\Http\Resources\Bridging\BridgingStoreCreditResource;
use App\Models\StoreCredit;
use App\Models\StoreCreditInstallment;
use App\Models\StoreCreditPayment;
use App\Services\ReportService;
use App\Services\SavingsLoanPeriods;
use App\Support\BridgingApi;
use App\Support\SyncCursor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Kredit belanja potong gaji. Kredit yang dibatalkan ikut dikirim agar salinan di PUSKOPAD ikut berubah.
 */
class StoreCreditController extends Controller
{
    /**
     * Daftar kredit belanja (sinkron bertahap)
     *
     * Urut `updated_at, id`. Pembayaran dan pembatalan mengubah `updated_at`, jadi sisa dan status ikut tersinkron.
     * Sinkron pertama tanpa `updated_since`; ikuti `meta.next_cursor` sampai `meta.has_more` false. Simpan
     * `meta.server_time` dari **halaman pertama** sebagai `updated_since` sinkron berikutnya. `server_time`
     * dimundurkan 5 menit, jadi sebagian baris terkirim ulang; simpan dengan upsert per `id`. Cakupan: `store`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            /** Hanya kredit yang berubah pada/sesudah waktu ini (ISO 8601). Isi dengan `meta.server_time` halaman pertama sinkron sebelumnya. */
            'updated_since' => ['sometimes', 'date'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
            'status' => ['sometimes', Rule::enum(StoreCreditStatus::class)],
            /** Hanya kredit satu anggota (NRP). */
            'member_number' => ['sometimes', 'string', 'max:50'],
        ]);
        $serverTime = now()->subMinutes(SyncCursor::OVERLAP_MINUTES)->toIso8601ZuluString();
        $query = StoreCredit::query()
            ->with(['member', 'sale'])
            ->withSum(['installments as service_paid' => fn ($q) => $q->whereNotNull('paid_at')], 'service')
            ->withCount(['installments as installments_paid' => fn ($q) => $q->whereNotNull('paid_at')])
            ->when($request->filled('status'), fn ($q) => $q->where('store_credits.status', $request->string('status')->value()))
            ->when($request->filled('member_number'), fn ($q) => $q->whereHas('member', fn ($q) => $q->where('member_number', $request->string('member_number')->value())));

        $page = SyncCursor::page(
            $query,
            $request->filled('updated_since') ? $request->string('updated_since')->value() : null,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return BridgingStoreCreditResource::collection($page['items'])->additional(['meta' => [
            /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
            /** Waktu server saat permintaan diterima dikurangi 5 menit (ISO 8601 UTC). */
            'server_time' => $serverTime,
        ]]);
    }

    /**
     * Jadwal angsuran kredit belanja
     *
     * Semua angsuran satu kredit, urut nomor. `is_overdue`: kredit berjalan, belum dibayar, dan periodenya sudah lewat
     * atau sudah diposting (gagal potong). Angsuran kredit yang dibatalkan tidak lagi ditagih. Cakupan: `store`.
     * Error: `NOT_FOUND` bila nomor tidak ada.
     */
    public function installments(Request $request, string $number): JsonResponse
    {
        $credit = StoreCredit::query()->with(['installments' => fn ($q) => $q->orderBy('number'), 'installments.payment'])->where('number', $number)->firstOrFail();
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        BridgingApi::recordRows($request, $credit->installments->count());

        return response()->json([
            /** @var list<array{number: int, period: string, principal: int, service: int, total: int, paid_at: string|null, payment_id: int|null, payment_type: string|null, is_overdue: bool, deduction_failure: string|null}> */
            'data' => $credit->installments->map(fn (StoreCreditInstallment $installment) => self::installmentRow($installment, $credit->status, $cutoff))->all(),
            'meta' => [
                'credit_number' => $credit->number,
                'status' => $credit->status,
                /** Periode pertama yang belum terhitung menunggak (YYYY-MM). */
                'overdue_cutoff' => $cutoff,
            ],
        ]);
    }

    /**
     * Semua angsuran kredit belanja
     *
     * Jadwal angsuran semua kredit belanja sekaligus, urut `id`. Dengan `overdue=1` hanya tunggakan: kredit berjalan,
     * angsuran belum dibayar, dan periodenya sudah lewat atau sudah diposting (gagal potong). Ini posisi saat permintaan
     * diterima, bukan sinkron bertahap: ambil semua halaman lalu ganti salinan lama. Cakupan: `store`.
     */
    public function allInstallments(Request $request): JsonResponse
    {
        $request->validate([
            /** `1` = hanya angsuran yang menunggak. */
            'overdue' => ['sometimes', 'boolean'],
            /** Hanya angsuran satu kredit belanja. */
            'credit_number' => ['sometimes', 'string', 'max:50'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
        ]);
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $serverTime = now()->toIso8601ZuluString();
        $overdue = $request->boolean('overdue');
        $number = $request->filled('credit_number') ? $request->string('credit_number')->value() : null;
        $query = StoreCreditInstallment::query()
            ->with(['credit.member', 'payment'])
            ->whereHas('credit', fn ($q) => $q
                ->when($overdue, fn ($q) => $q->where('status', StoreCreditStatus::Active))
                ->when($number !== null, fn ($q) => $q->where('number', $number)))
            ->when($overdue, fn ($q) => $q->whereNull('paid_at')->where('period', '<', $cutoff));

        $page = SyncCursor::byId(
            $query,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return response()->json([
            /** @var list<array{id: int, credit_number: string, credit_status: string, member_id: int, member_number: string, usipa_customer_id: string|null, number: int, period: string, principal: int, service: int, total: int, paid_at: string|null, payment_id: int|null, payment_type: string|null, is_overdue: bool, deduction_failure: string|null}> */
            'data' => $page['items']->map(fn (StoreCreditInstallment $installment) => [
                'id' => $installment->id,
                'credit_number' => $installment->credit->number,
                'credit_status' => $installment->credit->status->value,
                'member_id' => $installment->credit->member->id,
                'member_number' => $installment->credit->member->member_number,
                'usipa_customer_id' => $installment->credit->member->usipa_customer_id,
                ...self::installmentRow($installment, $installment->credit->status, $cutoff),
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
     * Pembayaran kredit belanja (sinkron bertahap)
     *
     * Urut `created_at, id`; pembayaran tidak pernah berubah. Alur sinkron sama dengan `GET /store/credits`.
     * Cakupan: `store`.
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
            /** Hanya pembayaran satu kredit. */
            'credit_number' => ['sometimes', 'string', 'max:50'],
        ]);
        $serverTime = now()->subMinutes(SyncCursor::OVERLAP_MINUTES)->toIso8601ZuluString();
        $query = StoreCreditPayment::query()
            ->with(['credit.member', 'installments'])
            ->when($request->filled('credit_number'), fn ($q) => $q->whereHas('credit', fn ($q) => $q->where('number', $request->string('credit_number')->value())));

        $page = SyncCursor::page(
            $query,
            $request->filled('updated_since') ? $request->string('updated_since')->value() : null,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
            'created_at',
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return BridgingStoreCreditPaymentResource::collection($page['items'])->additional(['meta' => [
            /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
            /** Waktu server saat permintaan diterima dikurangi 5 menit (ISO 8601 UTC). */
            'server_time' => $serverTime,
        ]]);
    }

    /**
     * Limit kredit belanja per anggota
     *
     * Posisi saat ini untuk semua anggota dengan akun aktif, dikirim utuh; sama dengan Laporan Master Limit Kredit
     * Anggota. `used` = sisa pokok kredit berjalan. Cakupan: `store`.
     */
    public function limits(Request $request, ReportService $reports): JsonResponse
    {
        $rows = $reports->storeCreditLimits(null, null, null, false)->addSelect('members.usipa_customer_id')->get();
        BridgingApi::recordRows($request, $rows->count());

        return response()->json([
            /** @var list<array{member_id: int, member_number: string, usipa_customer_id: string|null, name: string, limit: int, limit_source: 'member'|'rank'|'default', used: int, available: int}> */
            'data' => $rows->map(function (object $row) {
                $r = (array) $row;

                return [
                    'member_id' => (int) $r['id'],
                    'member_number' => (string) $r['member_number'],
                    'usipa_customer_id' => $r['usipa_customer_id'],
                    'name' => (string) $r['name'],
                    'limit' => (int) $r['credit_limit'],
                    'limit_source' => (string) $r['limit_source'],
                    'used' => (int) $r['used'],
                    'available' => (int) $r['available'],
                ];
            })->all(),
            'meta' => ['server_time' => now()->toIso8601ZuluString()],
        ]);
    }

    /**
     * @return array{number: int, period: string, principal: int, service: int, total: int, paid_at: string|null, payment_id: int|null, payment_type: string|null, is_overdue: bool, deduction_failure: string|null}
     */
    private static function installmentRow(StoreCreditInstallment $installment, StoreCreditStatus $status, string $cutoff): array
    {
        $unpaid = $installment->paid_at === null;

        return [
            'number' => $installment->number,
            'period' => $installment->period,
            'principal' => $installment->principal,
            'service' => $installment->service,
            'total' => $installment->total(),
            'paid_at' => $installment->paid_at?->toIso8601ZuluString(),
            'payment_id' => $installment->store_credit_payment_id,
            'payment_type' => $installment->payment?->type->value,
            'is_overdue' => $status === StoreCreditStatus::Active && $unpaid && $installment->period < $cutoff,
            'deduction_failure' => $unpaid ? $installment->deduction_failure : null,
        ];
    }
}
