<?php

namespace App\Http\Controllers;

use App\Enums\SaleStatus;
use App\Enums\StocktakeStatus;
use App\Http\Requests\Report\MemberPurchaseReportRequest;
use App\Http\Requests\Report\MonthlyReportRequest;
use App\Http\Requests\Report\StocktakeReportRequest;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\ReportRange;
use App\Models\Rank;
use App\Models\Sale;
use App\Models\Satker;
use App\Models\StocktakeItem;
use App\Models\WorkUnit;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laporan toko format PUSKOPAD yang belum ada padanannya (E2): rekap belanja anggota, rekap bulanan toko, dan riwayat
 * stok opname. Cara bayar dipetakan ke kolom PUSKOPAD: tunai → Tunai, QRIS → Transfer, saldo anggota → Saldo (kolom
 * tambahan), kredit belanja → Kredit; Kupon 0 sampai fiturnya ada. Jasa = total item setelah diskon − harga beli snapshot × qty.
 */
class StoreReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    /**
     * Rekapitulasi belanja anggota
     *
     * Per anggota dengan ≥ 1 penjualan selesai dalam rentang (kasir dan online): jumlah transaksi, nominal per cara bayar
     * (`credit` = kredit belanja; `coupon` selalu 0 sampai fiturnya ada; `transfer` = QRIS), total belanja, dan jasa. Transaksi tanpa
     * anggota tidak masuk. `nrp` = NRP (`member_number`); `rank` null bila pangkat belum diisi. `totals` dari seluruh hasil filter.
     */
    public function memberPurchases(MemberPurchaseReportRequest $request): JsonResponse|Response
    {
        Gate::authorize('viewReports');
        $range = $request->range();
        $search = $request->string('q')->trim()->value();
        $workUnitId = $request->filled('work_unit_id') ? $request->integer('work_unit_id') : null;
        $rankId = $request->filled('rank_id') ? $request->integer('rank_id') : null;
        $satkerId = $request->filled('satker_id') ? $request->integer('satker_id') : null;
        $query = $this->reports->memberPurchases($range, $search, $workUnitId, $rankId, $satkerId);

        $totals = DB::query()->fromSub((clone $query)->reorder(), 'r')
            ->selectRaw('COUNT(*) AS members, COALESCE(SUM(transactions), 0) AS transactions, COALESCE(SUM(cash), 0) AS cash, COALESCE(SUM(wallet), 0) AS wallet, COALESCE(SUM(qris), 0) AS qris, COALESCE(SUM(credit), 0) AS credit, COALESCE(SUM(total), 0) AS total, COALESCE(SUM(service), 0) AS service')
            ->first();
        $int = fn (object $r, string $key) => (int) ((array) $r)[$key];

        if ($format = ReportExport::requested($request)) {
            $guests = Sale::query()->whereNull('member_id')->where('status', SaleStatus::Completed->value)
                ->whereBetween('completed_at', [$range->startUtc(), $range->endUtc()])
                ->selectRaw('COUNT(*) AS count, COALESCE(SUM(total), 0) AS total')->toBase()->first();

            return Report::make('Laporan Rekapitulasi Belanja Anggota', "rekap-belanja-anggota-{$range->from}-{$range->to}.csv")
                ->approver()
                ->range($range)
                ->filter('Cari', $search !== '' ? $search : null)
                ->filter('Unit kerja', $workUnitId !== null ? (string) WorkUnit::query()->whereKey($workUnitId)->value('name') : null)
                ->filter('Pangkat', $rankId !== null ? (string) Rank::query()->whereKey($rankId)->value('name') : null)
                ->filter('Satker', $satkerId !== null ? (string) Satker::query()->whereKey($satkerId)->value('name') : null)
                ->summary('Jumlah anggota', (int) ($totals->members ?? 0), ColumnType::Integer)
                ->summary('Jumlah transaksi', (int) ($totals->transactions ?? 0), ColumnType::Integer)
                ->summary('Total belanja', (int) ($totals->total ?? 0))
                ->summary('Total jasa', (int) ($totals->service ?? 0))
                ->table('Rekap belanja anggota', [
                    Column::text('nama', 'Nama', fn (object $r) => ((array) $r)['name'])->width(26),
                    Column::text('pangkat', 'Pangkat', fn (object $r) => ((array) $r)['rank_name'] ?? '–')->width(9),
                    Column::code('nrp_nip', 'NRP/NIP', fn (object $r) => ((array) $r)['member_number'])->width(14),
                    Column::integer('jml_transaksi', 'Jml Trans.', fn (object $r) => $int($r, 'transactions'))->withTotal(),
                    Column::money('tunai', 'Tunai', fn (object $r) => $int($r, 'cash'))->withTotal(),
                    Column::money('kredit', 'Kredit', fn (object $r) => $int($r, 'credit'))->withTotal(),
                    Column::money('kupon', 'Kupon', fn () => 0)->withTotal(),
                    Column::money('saldo', 'Saldo', fn (object $r) => $int($r, 'wallet'))->withTotal(),
                    Column::money('transfer', 'Transfer', fn (object $r) => $int($r, 'qris'))->withTotal(),
                    Column::money('total_belanja', 'Total Belanja', fn (object $r) => $int($r, 'total'))->withTotal(),
                    Column::money('total_jasa', 'Total Jasa', fn (object $r) => $int($r, 'service'))->withTotal(),
                ], $query)
                ->note('Transfer = QRIS; Saldo = saldo anggota; Kredit = kredit belanja potong gaji. Kupon belum tersedia.')
                ->note('Hanya transaksi selesai milik anggota. Transaksi tanpa anggota: '.(int) ($guests->count ?? 0).' transaksi, Rp '.number_format((int) ($guests->total ?? 0), 0, ',', '.').'.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{member: array{id: int, member_number: string, name: string, nrp: string, rank: string|null}, transactions: int, cash: int, credit: int, coupon: int, wallet: int, transfer: int, total: int, service: int}> */
            'data' => array_map(fn (object $r) => [
                'member' => ['id' => $int($r, 'id'), 'member_number' => (string) ((array) $r)['member_number'], 'name' => (string) ((array) $r)['name'], 'nrp' => (string) ((array) $r)['member_number'], 'rank' => ((array) $r)['rank_name'] ?? null],
                'transactions' => $int($r, 'transactions'),
                'cash' => $int($r, 'cash'),
                'credit' => $int($r, 'credit'),
                'coupon' => 0,
                'wallet' => $int($r, 'wallet'),
                'transfer' => $int($r, 'qris'),
                'total' => $int($r, 'total'),
                'service' => $int($r, 'service'),
            ], $page->items()),
            'range' => $range->toArray(),
            'totals' => [
                'members' => (int) ($totals->members ?? 0),
                'transactions' => (int) ($totals->transactions ?? 0),
                'cash' => (int) ($totals->cash ?? 0),
                'credit' => (int) ($totals->credit ?? 0),
                'coupon' => 0,
                'wallet' => (int) ($totals->wallet ?? 0),
                'transfer' => (int) ($totals->qris ?? 0),
                'total' => (int) ($totals->total ?? 0),
                'service' => (int) ($totals->service ?? 0),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Rekapitulasi bulanan toko
     *
     * Penjualan bersih bulan itu beserta rincian cara bayar (`credit` = kredit belanja; `coupon` 0 sampai fiturnya ada;
     * `transfer` = QRIS), HPP, qty terjual, pembelian/kulakan (faktur aktif dengan tanggal pembelian di bulan itu), dan jasa
     * (penjualan − HPP). Angka sama dengan laporan penjualan untuk rentang bulan yang sama.
     */
    public function monthly(MonthlyReportRequest $request): JsonResponse|Response
    {
        Gate::authorize('viewReports');
        $period = $request->string('period')->value();
        $data = $this->reports->monthly($period);

        if ($format = ReportExport::requested($request)) {
            $range = ReportRange::month($period);
            $sales = $data['sales'];
            $rows = [
                ['Penjualan', 'Total penjualan bersih (Rp)', $sales['total']],
                ['', 'Tunai (Rp)', $sales['cash']],
                ['', 'Kredit (Rp)', $sales['credit']],
                ['', 'Kupon (Rp)', $sales['coupon']],
                ['', 'Saldo anggota (Rp)', $sales['wallet']],
                ['', 'Transfer/QRIS (Rp)', $sales['transfer']],
                ['HPP', 'Harga pokok penjualan (Rp)', $data['cost']],
                ['Qty Terjual', 'Jumlah barang (pcs)', $data['quantity']],
                ['Pembelian/Kulakan', $data['purchases']['count'].' faktur (Rp)', $data['purchases']['total']],
                ['Jasa Penjualan', 'Penjualan − HPP (Rp)', $data['service']],
            ];

            return Report::make('Laporan Rekapitulasi Bulanan Toko', "rekap-bulanan-{$period}.csv")
                ->portrait()
                ->approver()
                ->range($range)
                ->summary('Jumlah transaksi', $data['transactions'], ColumnType::Integer)
                ->table('Rekap bulanan', [
                    Column::text('uraian', 'Uraian', fn (array $r) => $r[0])->width(22),
                    Column::text('keterangan', 'Keterangan', fn (array $r) => $r[1])->width(32),
                    Column::integer('nilai', 'Jumlah/Nilai', fn (array $r) => $r[2])->width(18),
                ], $rows)
                ->note('Penjualan = transaksi selesai pada bulan itu (WIB), setelah diskon; void/retur tidak dihitung. Kupon belum tersedia.')
                ->note('Pembelian/Kulakan = faktur aktif dengan tanggal pembelian pada bulan itu; metode bayar pembelian belum dicatat.')
                ->download($request, $format);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Riwayat stok opname
     *
     * Satu baris per barang dari opname yang sudah dikonfirmasi dalam rentang tanggal konfirmasi (WIB): stok sistem,
     * stok fisik, selisih, HPP/HPJ saat hitungan diisi, nilai selisih, dan petugas penghitung. `totals` dari seluruh hasil filter.
     */
    public function stocktakes(StocktakeReportRequest $request): JsonResponse|Response
    {
        Gate::authorize('viewReports');
        $range = $request->range();

        $query = StocktakeItem::query()
            ->join('stocktakes', 'stocktakes.id', '=', 'stocktake_items.stocktake_id')
            ->join('users', 'users.id', '=', 'stocktake_items.counted_by')
            ->with('product')
            ->select('stocktake_items.*', 'stocktakes.number AS stocktake_number', 'stocktakes.confirmed_at AS confirmed_at', 'users.name AS counter_name')
            ->where('stocktakes.status', StocktakeStatus::Confirmed->value)
            ->whereBetween('stocktakes.confirmed_at', [$range->startUtc(), $range->endUtc()])
            ->when($request->filled('stocktake_id'), fn ($q) => $q->where('stocktakes.id', $request->integer('stocktake_id')))
            ->when($request->has('has_difference'), fn ($q) => $request->boolean('has_difference')
                ? $q->where('stocktake_items.difference', '<>', 0)
                : $q->where('stocktake_items.difference', 0))
            ->orderBy('stocktakes.confirmed_at')
            ->orderBy('stocktake_items.id');

        $totals = DB::query()->fromSub((clone $query)->reorder()->toBase(), 'r')
            ->selectRaw('COUNT(*) AS items, COALESCE(SUM(difference), 0) AS difference, COALESCE(SUM(difference * CAST(unit_cost AS SIGNED)), 0) AS cost, COALESCE(SUM(difference * CAST(unit_price AS SIGNED)), 0) AS price')
            ->first();
        $confirmedAt = fn (StocktakeItem $i) => Carbon::parse((string) $i->getAttribute('confirmed_at'), 'UTC');

        if ($format = ReportExport::requested($request)) {
            return Report::make('Laporan Riwayat Stok Opname', "riwayat-opname-{$range->from}-{$range->to}.csv")
                ->signer('Petugas')
                ->approver('Kalak Toko / '.ReportExport::boardTitle(), 'Mengetahui / Menyetujui,')
                ->range($range)
                ->summary('Total baris', (int) ($totals->items ?? 0), ColumnType::Integer)
                ->summary('Selisih qty', (int) ($totals->difference ?? 0), ColumnType::Integer)
                ->summary('Selisih × HPP', (int) ($totals->cost ?? 0))
                ->summary('Selisih × HPJ', (int) ($totals->price ?? 0))
                ->table('Riwayat stok opname', [
                    Column::dateTime('tanggal', 'Tanggal', $confirmedAt),
                    Column::code('no_opname', 'No. Opname', fn (StocktakeItem $i) => (string) $i->getAttribute('stocktake_number')),
                    Column::text('nama_produk', 'Nama Produk', fn (StocktakeItem $i) => $i->product->name)->width(28),
                    Column::integer('stok_sistem', 'Stok Sistem', fn (StocktakeItem $i) => $i->system_quantity),
                    Column::integer('stok_fisik', 'Stok Fisik', fn (StocktakeItem $i) => $i->counted_quantity),
                    Column::integer('selisih', 'Selisih', fn (StocktakeItem $i) => $i->difference)->withTotal(),
                    Column::money('hpp', 'HPP', fn (StocktakeItem $i) => $i->unit_cost),
                    Column::money('hpj', 'HPJ', fn (StocktakeItem $i) => $i->unit_price),
                    Column::money('selisih_hpp', 'Selisih×HPP', fn (StocktakeItem $i) => $i->difference * $i->unit_cost)->withTotal(),
                    Column::money('selisih_hpj', 'Selisih×HPJ', fn (StocktakeItem $i) => $i->difference * $i->unit_price)->withTotal(),
                    Column::text('petugas', 'Petugas', fn (StocktakeItem $i) => (string) $i->getAttribute('counter_name'))->width(16),
                ], $query)
                ->note('Hanya opname yang sudah dikonfirmasi. Selisih = stok fisik − stok sistem; HPP dan HPJ adalah harga saat hitungan diisi.')
                ->download($request, $format);
        }

        $page = $query->paginate(ListQuery::perPage($request));

        return response()->json([
            /** @var list<array{stocktake: array{id: int, number: string, confirmed_at: string}, product: array{id: int, sku: string, name: string}, system_quantity: int, counted_quantity: int, difference: int, unit_cost: int, unit_price: int, difference_cost: int, difference_price: int, counted_by: array{id: int, name: string}}> */
            'data' => array_map(fn (StocktakeItem $i) => [
                'stocktake' => ['id' => $i->stocktake_id, 'number' => (string) $i->getAttribute('stocktake_number'), 'confirmed_at' => $confirmedAt($i)->toIso8601String()],
                'product' => ['id' => $i->product->id, 'sku' => $i->product->sku, 'name' => $i->product->name],
                'system_quantity' => $i->system_quantity,
                'counted_quantity' => $i->counted_quantity,
                'difference' => $i->difference,
                'unit_cost' => $i->unit_cost,
                'unit_price' => $i->unit_price,
                'difference_cost' => $i->difference * $i->unit_cost,
                'difference_price' => $i->difference * $i->unit_price,
                'counted_by' => ['id' => $i->counted_by, 'name' => (string) $i->getAttribute('counter_name')],
            ], $page->items()),
            'range' => $range->toArray(),
            'totals' => [
                'items' => (int) ($totals->items ?? 0),
                'difference' => (int) ($totals->difference ?? 0),
                'difference_cost' => (int) ($totals->cost ?? 0),
                'difference_price' => (int) ($totals->price ?? 0),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
