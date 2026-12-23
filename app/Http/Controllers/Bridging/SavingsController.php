<?php

namespace App\Http\Controllers\Bridging;

use App\Enums\MembershipStatus;
use App\Enums\SavingKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\Bridging\BridgingSavingsTransactionResource;
use App\Http\Support\LocalDate;
use App\Models\Member;
use App\Models\SavingsTransaction;
use App\Services\LoanCalculator;
use App\Services\SavingsBalances;
use App\Support\BridgingApi;
use App\Support\SyncCursor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class SavingsController extends Controller
{
    public function __construct(private readonly SavingsBalances $balances, private readonly LoanCalculator $calculator) {}

    /**
     * Saldo simpanan per anggota
     *
     * Semua anggota (termasuk yang sudah keluar dan yang saldonya 0), urut `member_id`. Tanpa `as_of`: saldo saat
     * ini, sama dengan Laporan Simpanan Anggota. Dengan `as_of`: saldo pada akhir tanggal itu (WIB), dihitung dari
     * mutasi. Ikuti `meta.next_cursor` sampai `meta.has_more` false. Cakupan: `savings`.
     */
    public function balances(Request $request): JsonResponse
    {
        $request->validate([
            /** Tanggal posisi saldo (YYYY-MM-DD, WIB); tidak boleh di masa depan. Kosong = saat ini. */
            'as_of' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
            'membership_status' => ['sometimes', Rule::enum(MembershipStatus::class)],
        ]);
        $asOf = $request->filled('as_of') ? $request->string('as_of')->value() : null;
        $serverTime = now()->toIso8601ZuluString();

        $page = SyncCursor::byId(
            Member::query()
                ->with('savingsAccount')
                ->when($request->filled('membership_status'), fn ($q) => $q->where('membership_status', $request->string('membership_status')->value())),
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        $ledger = $asOf === null ? null : $this->balances->asOf(array_values($page['items']->modelKeys()), $asOf);
        BridgingApi::recordRows($request, $page['items']->count());

        return response()->json([
            /** @var list<array{member_id: int, member_number: string, usipa_customer_id: string|null, name: string, pokok: int, wajib: int, sukarela: int, total: int, usipa_limit: int}> */
            'data' => $page['items']->map(function (Member $member) use ($ledger) {
                $balance = $ledger[$member->id] ?? [
                    'pokok' => $member->savingsAccount->balance_pokok,
                    'wajib' => $member->savingsAccount->balance_wajib,
                    'sukarela' => $member->savingsAccount->balance_sukarela,
                ];

                $total = $balance['pokok'] + $balance['wajib'] + $balance['sukarela'];

                return [
                    'member_id' => $member->id,
                    'member_number' => $member->member_number,
                    'usipa_customer_id' => $member->usipa_customer_id,
                    'name' => $member->name,
                    ...$balance,
                    'total' => $total,
                    /** Limit USIPA: plafon pinjaman dari `total` menurut aturan saat ini, sama dengan berkas ekspor USIPA. */
                    'usipa_limit' => $this->calculator->plafon($total),
                ];
            })->all(),
            'meta' => [
                /** Tanggal posisi saldo; null = saat permintaan diterima. */
                'as_of' => $asOf,
                /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
                'next_cursor' => $page['next_cursor'],
                'has_more' => $page['has_more'],
                /** Waktu server saat permintaan diterima (ISO 8601 UTC). */
                'server_time' => $serverTime,
            ],
        ]);
    }

    /**
     * Mutasi simpanan (sinkron bertahap)
     *
     * Urut `created_at, id`; mutasi tidak pernah berubah, koreksi muncul sebagai baris `reversal` baru. Sinkron
     * pertama tanpa `updated_since`; ikuti `meta.next_cursor` sampai `meta.has_more` false. Simpan `meta.server_time`
     * dari **halaman pertama** sebagai `updated_since` sinkron berikutnya. `server_time` dimundurkan 5 menit, jadi
     * sebagian baris terkirim ulang; simpan dengan upsert per `id`. Cakupan: `savings`.
     */
    public function transactions(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            /** Hanya mutasi yang tercatat pada/sesudah waktu ini (ISO 8601). Isi dengan `meta.server_time` halaman pertama sinkron sebelumnya. */
            'updated_since' => ['sometimes', 'date'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
            /** Hanya mutasi satu anggota (NRP). */
            'member_number' => ['sometimes', 'string', 'max:50'],
            'kind' => ['sometimes', Rule::enum(SavingKind::class)],
        ]);
        $serverTime = now()->subMinutes(SyncCursor::OVERLAP_MINUTES)->toIso8601ZuluString();
        $query = SavingsTransaction::query()
            ->with('account.member')
            ->when($request->filled('member_number'), fn ($q) => $q->whereHas('account.member', fn ($q) => $q->where('member_number', $request->string('member_number')->value())))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->value()));

        $page = SyncCursor::page(
            $query,
            $request->filled('updated_since') ? $request->string('updated_since')->value() : null,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
            'created_at',
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return BridgingSavingsTransactionResource::collection($page['items'])->additional(['meta' => [
            /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
            /** Waktu server saat permintaan diterima dikurangi 5 menit (ISO 8601 UTC). */
            'server_time' => $serverTime,
        ]]);
    }
}
