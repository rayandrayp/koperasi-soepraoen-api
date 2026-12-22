<?php

namespace App\Http\Controllers;

use App\Http\Requests\Report\StoreCreditCustomerReportRequest;
use App\Http\Requests\Report\StoreCreditLimitReportRequest;
use App\Http\Requests\Report\StoreCreditReportRequest;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\Formatter;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\Rank;
use App\Models\Satker;
use App\Services\ReportService;
use App\Services\SavingsLoanPeriods;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laporan kredit belanja format PUSKOPAD (KB3): limit kredit anggota, angsuran macet, dan pelanggan kredit.
 * Semua posisi saat laporan dibuat. Tunggakan = angsuran kredit aktif yang belum dibayar dengan periode sudah lewat
 * atau sudah diposting (gagal potong).
 */
class StoreCreditReportController extends Controller
{
    private const STATUS_LABELS = ['current' => 'Lancar', 'overdue' => 'Menunggak', 'paid_off' => 'Lunas'];

    private const SOURCE_LABELS = ['member' => 'Khusus anggota', 'rank' => 'Pangkat', 'default' => 'Bawaan'];

    public function __construct(private readonly ReportService $reports) {}

    /**
     * Laporan master limit kredit anggota
     *
     * Anggota aktif dengan batas kredit (`limit_source`: `member` = batas khusus anggota, `rank` = batas pangkat,
     * `default` = batas bawaan), terpakai (pokok angsuran kredit berjalan yang belum dibayar), dan sisa limit (tidak
     * pernah negatif; kredit lama hasil impor bisa melebihi limit). `totals` dari seluruh hasil filter.
     */
    public function limits(StoreCreditLimitReportRequest $request): JsonResponse|Response
    {
        Gate::authorize('viewReports');
        $search = $request->string('q')->trim()->value();
        $rankId = $request->filled('rank_id') ? $request->integer('rank_id') : null;
        $satkerId = $request->filled('satker_id') ? $request->integer('satker_id') : null;
        $query = $this->reports->storeCreditLimits($search, $rankId, $satkerId, $request->boolean('with_credit'));

        $totals = DB::query()->fromSub((clone $query)->reorder(), 'r')
            ->selectRaw('COUNT(*) AS members, COALESCE(SUM(credit_limit), 0) AS credit_limit, COALESCE(SUM(used), 0) AS used, COALESCE(SUM(available), 0) AS available')
            ->first();
        $int = fn (object $r, string $key) => (int) ((array) $r)[$key];
        $str = fn (object $r, string $key) => ((array) $r)[$key] === null ? null : (string) ((array) $r)[$key];

        if ($format = ReportExport::requested($request)) {
            $asOf = Formatter::now();

            return Report::make('Laporan Master Limit Kredit Anggota', 'limit-kredit-'.$asOf->format('Y-m-d').'.csv')
                ->periodText('Posisi '.Formatter::longDate($asOf->toDateString()), $asOf->format('Y-m-d'))
                ->portrait()
                ->approver()
                ->filter('Cari', $search !== '' ? $search : null)
                ->filter('Pangkat', $rankId !== null ? (string) Rank::query()->whereKey($rankId)->value('name') : null)
                ->filter('Satker', $satkerId !== null ? (string) Satker::query()->whereKey($satkerId)->value('name') : null)
                ->filter('Hanya yang punya kredit berjalan', $request->boolean('with_credit') ? 'Ya' : null)
                ->summary('Jumlah anggota', $totals === null ? 0 : $int($totals, 'members'), ColumnType::Integer)
                ->summary('Total terpakai', $totals === null ? 0 : $int($totals, 'used'))
                ->table('Limit kredit', [
                    Column::code('nrp_nip', 'NRP/NIP', fn (object $r) => $str($r, 'member_number'))->width(14),
                    Column::text('nama', 'Nama Anggota', fn (object $r) => $str($r, 'name'))->width(24),
                    Column::text('pangkat', 'Pangkat', fn (object $r) => $str($r, 'rank_name') ?? '–')->width(9),
                    Column::text('satker', 'Satker', fn (object $r) => $str($r, 'satker_name') ?? '–')->width(14)->wrap(),
                    Column::money('batas_kredit', 'Batas Kredit', fn (object $r) => $int($r, 'credit_limit')),
                    Column::money('terpakai', 'Terpakai', fn (object $r) => $int($r, 'used'))->withTotal(),
                    Column::money('sisa_limit', 'Sisa Limit', fn (object $r) => $int($r, 'available')),
                    Column::text('asal_limit', 'Asal limit', fn (object $r) => self::SOURCE_LABELS[(string) $str($r, 'limit_source')])->csvOnly(),
                ], $query)
                ->note('Terpakai = pokok angsuran kredit belanja berjalan yang belum dibayar.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{member: array{id: int, member_number: string, name: string, rank: string|null, satker: string|null}, limit: int, limit_source: 'member'|'rank'|'default', used: int, available: int}> */
            'data' => array_map(fn (object $r) => [
                'member' => ['id' => $int($r, 'id'), 'member_number' => (string) $str($r, 'member_number'), 'name' => (string) $str($r, 'name'), 'rank' => $str($r, 'rank_name'), 'satker' => $str($r, 'satker_name')],
                'limit' => $int($r, 'credit_limit'),
                'limit_source' => $str($r, 'limit_source'),
                'used' => $int($r, 'used'),
                'available' => $int($r, 'available'),
            ], $page->items()),
            'totals' => [
                'members' => $totals === null ? 0 : $int($totals, 'members'),
                'limit' => $totals === null ? 0 : $int($totals, 'credit_limit'),
                'used' => $totals === null ? 0 : $int($totals, 'used'),
                'available' => $totals === null ? 0 : $int($totals, 'available'),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Laporan angsuran kredit macet
     *
     * Satu baris per angsuran menunggak: anggota, kredit (`legacy_number` = nomor PUSKOPAD untuk kredit impor), sisa
     * keseluruhan kredit (pokok dan jasa belum dibayar, berulang di tiap baris kredit yang sama), bulan menunggak, rincian
     * tunggakan, dan alasan gagal potong bila ada. `cutoff` = periode pertama yang belum terhitung menunggak. `totals.remaining_*`
     * menjumlah sisa tiap kredit sekali.
     */
    public function overdue(StoreCreditReportRequest $request): JsonResponse|Response
    {
        Gate::authorize('viewReports');
        $search = $request->string('q')->trim()->value();
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $query = $this->reports->storeCreditOverdue($cutoff, $search);

        $totals = DB::query()->fromSub((clone $query)->reorder(), 'r')
            ->selectRaw('COUNT(DISTINCT member_id) AS members, COUNT(DISTINCT credit_id) AS credits, COUNT(*) AS installments, COALESCE(SUM(principal), 0) AS principal, COALESCE(SUM(service), 0) AS service')
            ->first();
        $remaining = DB::query()->fromSub((clone $query)->reorder()->select('store_credits.id')->selectRaw('r.principal AS principal, r.service AS service')->distinct(), 'k')
            ->selectRaw('COALESCE(SUM(principal), 0) AS principal, COALESCE(SUM(service), 0) AS service')
            ->first();
        $int = fn (?object $r, string $key) => $r === null ? 0 : (int) ((array) $r)[$key];
        $str = fn (object $r, string $key) => ((array) $r)[$key] === null ? null : (string) ((array) $r)[$key];
        $creditedOn = fn (object $r) => Carbon::parse((string) $str($r, 'created_at'), 'UTC')->setTimezone((string) config('koperasi.timezone'))->toDateString();
        $today = LocalDate::today();

        if ($format = ReportExport::requested($request)) {
            return Report::make('Laporan Angsuran Kredit Primer Macet', "kredit-macet-{$today}.csv")
                ->periodText('Per tanggal '.Formatter::longDate($today), $today)
                ->approver()
                ->filter('Cari', $search !== '' ? $search : null)
                ->summary('Jumlah anggota', $int($totals, 'members'), ColumnType::Integer)
                ->summary('Total tunggakan', $int($totals, 'principal') + $int($totals, 'service'))
                ->summary('Total sisa kredit', $int($remaining, 'principal') + $int($remaining, 'service'))
                ->table('Angsuran macet', [
                    Column::text('nama', 'Nama Pelanggan', fn (object $r) => $str($r, 'name'))->width(22),
                    Column::code('nrp', 'NRP', fn (object $r) => $str($r, 'member_number'))->width(13),
                    Column::code('no_transaksi', 'No Transaksi', fn (object $r) => $str($r, 'legacy_number') ?? $str($r, 'number'))->width(16),
                    Column::date('tgl_kredit', 'Tgl Kredit', fn (object $r) => $creditedOn($r)),
                    Column::money('sisa_pokok', 'Pokok', fn (object $r) => $int($r, 'remaining_principal'))->group('Sisa Keseluruhan'),
                    Column::money('sisa_jasa', 'Jasa', fn (object $r) => $int($r, 'remaining_service'))->group('Sisa Keseluruhan'),
                    Column::money('sisa_total', 'Total', fn (object $r) => $int($r, 'remaining_principal') + $int($r, 'remaining_service'))->group('Sisa Keseluruhan'),
                    Column::period('bulan_menunggak', 'Bulan Menunggak', fn (object $r) => $str($r, 'period'))->width(14),
                    Column::money('tunggakan_pokok', 'Pokok', fn (object $r) => $int($r, 'principal'))->group('Rincian Tunggakan')->withTotal(),
                    Column::money('tunggakan_jasa', 'Jasa', fn (object $r) => $int($r, 'service'))->group('Rincian Tunggakan')->withTotal(),
                    Column::money('tunggakan_total', 'Total', fn (object $r) => $int($r, 'principal') + $int($r, 'service'))->group('Rincian Tunggakan')->withTotal(),
                    Column::code('no_kredit', 'No kredit', fn (object $r) => $str($r, 'number'))->csvOnly(),
                    Column::integer('angsuran_ke', 'Angsuran ke', fn (object $r) => $int($r, 'installment_number'))->csvOnly(),
                    Column::text('alasan_gagal', 'Alasan gagal potong', fn (object $r) => $str($r, 'deduction_failure'))->csvOnly(),
                ], $query)
                ->note('Sisa keseluruhan = pokok dan jasa kredit yang belum dibayar; berulang di setiap bulan menunggak kredit yang sama.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{member: array{id: int, member_number: string, name: string}, credit: array{id: int, number: string, legacy_number: string|null, credited_on: string}, remaining: array{principal: int, service: int, total: int}, installment: array{number: int, period: string, principal: int, service: int, total: int, deduction_failure: string|null}}> */
            'data' => array_map(fn (object $r) => [
                'member' => ['id' => $int($r, 'member_id'), 'member_number' => (string) $str($r, 'member_number'), 'name' => (string) $str($r, 'name')],
                'credit' => ['id' => $int($r, 'credit_id'), 'number' => (string) $str($r, 'number'), 'legacy_number' => $str($r, 'legacy_number'), 'credited_on' => $creditedOn($r)],
                'remaining' => ['principal' => $int($r, 'remaining_principal'), 'service' => $int($r, 'remaining_service'), 'total' => $int($r, 'remaining_principal') + $int($r, 'remaining_service')],
                'installment' => [
                    'number' => $int($r, 'installment_number'),
                    'period' => (string) $str($r, 'period'),
                    'principal' => $int($r, 'principal'),
                    'service' => $int($r, 'service'),
                    'total' => $int($r, 'principal') + $int($r, 'service'),
                    'deduction_failure' => $str($r, 'deduction_failure'),
                ],
            ], $page->items()),
            'as_of' => $today,
            'cutoff' => $cutoff,
            'totals' => [
                'members' => $int($totals, 'members'),
                'credits' => $int($totals, 'credits'),
                'installments' => $int($totals, 'installments'),
                'principal' => $int($totals, 'principal'),
                'service' => $int($totals, 'service'),
                'total' => $int($totals, 'principal') + $int($totals, 'service'),
                'remaining_principal' => $int($remaining, 'principal'),
                'remaining_service' => $int($remaining, 'service'),
                'remaining_total' => $int($remaining, 'principal') + $int($remaining, 'service'),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Laporan pelanggan kredit
     *
     * Anggota yang pernah memakai kredit belanja (kredit yang dibatalkan tidak dihitung): jumlah transaksi kredit, sisa
     * hutang (pokok + jasa belum dibayar), tunggakan, dan status `overdue` (ada tunggakan), `current` (masih ada sisa,
     * tanpa tunggakan), atau `paid_off` (semua lunas). `totals` dari seluruh hasil filter.
     */
    public function customers(StoreCreditCustomerReportRequest $request): JsonResponse|Response
    {
        Gate::authorize('viewReports');
        $search = $request->string('q')->trim()->value();
        $status = $request->filled('status') ? $request->string('status')->value() : null;
        $query = $this->reports->storeCreditCustomers(SavingsLoanPeriods::overdueCutoff(), $search, $status);

        $totals = DB::query()->fromSub((clone $query)->reorder(), 'r')
            ->selectRaw('COUNT(*) AS members, COALESCE(SUM(credits), 0) AS credits, COALESCE(SUM(debt), 0) AS debt, COALESCE(SUM(overdue), 0) AS overdue')
            ->first();
        $int = fn (?object $r, string $key) => $r === null ? 0 : (int) ((array) $r)[$key];
        $str = fn (object $r, string $key) => (string) ((array) $r)[$key];

        if ($format = ReportExport::requested($request)) {
            $today = LocalDate::today();

            return Report::make('Laporan Pelanggan Kredit', "pelanggan-kredit-{$today}.csv")
                ->periodText('Posisi '.Formatter::longDate($today), $today)
                ->portrait()
                ->approver()
                ->filter('Cari', $search !== '' ? $search : null)
                ->filter('Status', $status !== null ? self::STATUS_LABELS[$status] : null)
                ->summary('Jumlah pelanggan', $int($totals, 'members'), ColumnType::Integer)
                ->summary('Total sisa hutang', $int($totals, 'debt'))
                ->summary('Total tunggakan', $int($totals, 'overdue'))
                ->table('Pelanggan kredit', [
                    Column::text('nama', 'Nama Pelanggan', fn (object $r) => $str($r, 'name'))->width(30),
                    Column::code('nrp', 'NRP', fn (object $r) => $str($r, 'member_number'))->csvOnly(),
                    Column::integer('jumlah_transaksi', 'Jumlah Transaksi', fn (object $r) => $int($r, 'credits'))->withTotal(),
                    Column::money('sisa_hutang', 'Sisa Hutang', fn (object $r) => $int($r, 'debt'))->withTotal(),
                    Column::money('tunggakan', 'Tunggakan', fn (object $r) => $int($r, 'overdue'))->csvOnly(),
                    Column::text('status', 'Status', fn (object $r) => self::STATUS_LABELS[$str($r, 'status')])->width(12),
                ], $query)
                ->note('Sisa hutang = pokok dan jasa kredit belanja yang belum dibayar.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{member: array{id: int, member_number: string, name: string}, credits: int, debt: int, overdue: int, status: 'current'|'overdue'|'paid_off'}> */
            'data' => array_map(fn (object $r) => [
                'member' => ['id' => $int($r, 'id'), 'member_number' => $str($r, 'member_number'), 'name' => $str($r, 'name')],
                'credits' => $int($r, 'credits'),
                'debt' => $int($r, 'debt'),
                'overdue' => $int($r, 'overdue'),
                'status' => $str($r, 'status'),
            ], $page->items()),
            'totals' => [
                'members' => $int($totals, 'members'),
                'credits' => $int($totals, 'credits'),
                'debt' => $int($totals, 'debt'),
                'overdue' => $int($totals, 'overdue'),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
