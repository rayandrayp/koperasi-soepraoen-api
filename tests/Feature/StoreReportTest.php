<?php

use App\Enums\Role;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\PdfWriter;
use App\Http\Support\Export\Report;
use App\Models\Rank;
use App\Models\Sale;
use App\Models\Satker;
use App\Models\Supplier;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Laporan toko format PUSKOPAD (E2). Data (WIB = UTC+7):
 * - 20 Nov: pembelian gula ×10 @10.000 (stok awal 20 → 30).
 * - 10 Des 10.00: gula ×2 = 32.000 tunai, tanpa anggota (HPP 20.000).
 * - 10 Des 11.00: anggota membeli kopi ×4 = 10.000, saldo 6.000 + tunai 4.000 (HPP 8.000).
 * - 10 Des 12.00: gula ×1 = 16.000 tunai, lalu di-void.
 * - 10 Des 13.00: pembelian kopi ×10 @2.000 (aktif) dan gula ×5 @10.000 (dibatalkan).
 */
beforeEach(function () {
    $this->travelTo('2026-11-01 03:00:00');
    $this->admin = userWithRole(Role::Admin, ['name' => 'Admin Koperasi', 'username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir, ['name' => 'Kasir Satu']);
    $this->gula = productWithStock(20, ['sku' => 'GULA-1', 'name' => 'Gula 1 kg', 'purchase_price' => 10000, 'selling_price' => 16000]);
    $this->kopi = productWithStock(30, ['sku' => 'KOPI-1', 'name' => 'Kopi sachet', 'purchase_price' => 2000, 'selling_price' => 2500]);
    $this->gula->barcodes()->create(['barcode' => '8990001']);
    $this->member = memberWithBalance(6000, '135790', ['name' => 'Budi Anggota']);
    $this->supplier = Supplier::query()->create(['name' => 'CV Sumber']);

    $this->actingAs($this->admin);
    $this->travelTo('2026-11-20 03:00:00');
    $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'invoice_number' => 'N-1', 'purchased_on' => '2026-11-20',
        'items' => [['product_id' => $this->gula->id, 'quantity' => 10, 'unit_cost' => 10000]]])->assertCreated();

    $this->travelTo('2026-12-10 02:00:00');
    openShiftFor($this->kasir);
    $this->actingAs($this->kasir);
    postSale(cashSalePayload([[$this->gula, 2]], 32000))->assertCreated();

    $this->travelTo('2026-12-10 04:00:00');
    $code = $this->actingAs($this->member->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated()->json('data.code');
    $token = $this->actingAs($this->kasir)->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => 10000])->assertOk()->json('data.id');
    postSale([
        'items' => [['product_id' => $this->kopi->id, 'quantity' => 4]],
        'payments' => [
            ['method' => 'wallet', 'amount' => 6000, 'pay_token_id' => $token],
            ['method' => 'cash', 'amount' => 4000, 'cash_received' => 5000],
        ],
    ])->assertCreated();

    $this->travelTo('2026-12-10 05:00:00');
    $voided = Sale::findOrFail(postSale(cashSalePayload([[$this->gula, 1]], 16000))->json('data.id'));
    reverseSale($voided, 'void', ['reason' => 'Batal', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])->assertOk();

    $this->actingAs($this->admin);
    $this->travelTo('2026-12-10 06:00:00');
    $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'invoice_number' => 'D-1', 'purchased_on' => '2026-12-10',
        'items' => [['product_id' => $this->kopi->id, 'quantity' => 10, 'unit_cost' => 2000]]])->assertCreated();
    $batal = $this->postJson('/api/v1/purchases', ['supplier_id' => $this->supplier->id, 'invoice_number' => 'D-2', 'purchased_on' => '2026-12-10',
        'items' => [['product_id' => $this->gula->id, 'quantity' => 5, 'unit_cost' => 10000]]])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/purchases/{$batal}/void", ['reason' => 'Salah input'])->assertOk();

    $this->travelTo('2026-12-10 07:30:00'); // 14.30 WIB
});

/**
 * Baris sheet pertama sebuah unduhan Excel.
 *
 * @return list<list<mixed>>
 */
function firstSheet(TestResponse $response): array
{
    $reader = new Reader;
    $reader->open($response->baseResponse->getFile()->getPathname());
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
        break;
    }
    $reader->close();

    return $rows;
}

/** @param  list<list<mixed>>  $rows */
function headerRowIndex(array $rows): int
{
    return (int) array_search('No', array_column($rows, 0), true);
}

it('memakai kolom PUSKOPAD persis di setiap laporan toko', function (string $url, array $header, string $orientation) {
    $response = $this->get($url)->assertOk();
    $rows = firstSheet($response);
    expect($rows[headerRowIndex($rows)])->toBe(['No', ...$header]);

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    expect((string) $zip->getFromName('xl/worksheets/sheet1.xml'))->toContain("orientation=\"{$orientation}\"");
    $zip->close();
})->with([
    'persediaan' => ['/api/v1/reports/stock?format=xlsx', ['Kode', 'Barcode', 'Nama Barang', 'Kategori', 'Stok', 'Satuan', 'HPP', 'HPJ', 'Nominal HPP'], 'portrait'],
    'riwayat belanja' => ['/api/v1/purchases?format=xlsx', ['ID Faktur', 'Jenis', 'Tanggal', 'Jatuh Tempo', 'Nama Pemasok', 'Metode Bayar', 'Qty Item', 'Total Belanja', 'Modal (HPP)', 'Nilai Jual (HPJ)', 'Estimasi Jasa'], 'landscape'],
    'riwayat opname' => ['/api/v1/reports/stocktakes?format=xlsx', ['Tanggal', 'No. Opname', 'Nama Produk', 'Stok Sistem', 'Stok Fisik', 'Selisih', 'HPP', 'HPJ', 'Selisih×HPP', 'Selisih×HPJ', 'Petugas'], 'landscape'],
    'barang terjual' => ['/api/v1/reports/sales/products?format=xlsx', ['Kode Barang', 'Nama Barang', 'Barcode', 'Kategori', 'Qty', 'Satuan', 'Total HPP', 'Total HPJ', 'Total Jasa'], 'portrait'],
    'transaksi' => ['/api/v1/reports/sales/transactions?format=xlsx', ['ID Transaksi', 'Tanggal', 'Pelanggan', 'Kasir', 'Pembayaran', 'Total', 'Status'], 'portrait'],
    'rekap anggota' => ['/api/v1/reports/member-purchases?format=xlsx', ['Nama', 'Pangkat', 'NRP/NIP', 'Jml Trans.', 'Tunai', 'Kredit', 'Kupon', 'Saldo', 'Transfer', 'Total Belanja', 'Total Jasa'], 'landscape'],
    'rekap bulanan' => ['/api/v1/reports/monthly?format=xlsx&period=2026-12', ['Uraian', 'Keterangan', 'Jumlah/Nilai'], 'portrait'],
]);

it('menulis lembar kerja opname dengan kepala MUTASI STOK BARANG dua baris dan mutasi bulan berjalan', function () {
    $id = $this->postJson('/api/v1/stocktakes', [])->assertCreated()->json('data.id');

    $this->getJson("/api/v1/stocktakes/{$id}/worksheet")->assertOk()
        ->assertJsonPath('meta.total', 2)
        // Gula: akhir Nov = 20 + 10 = 30; Des: jual 2 + 1 − 1 (void) = 2; tidak ada pembelian aktif bersih (5 − 5).
        ->assertJsonPath('data.0', ['product' => ['id' => $this->gula->id, 'sku' => 'GULA-1', 'name' => 'Gula 1 kg', 'unit' => $this->gula->unit->name],
            'opening' => 30, 'purchased' => 0, 'sold' => 2, 'system_quantity' => 28])
        // Kopi: akhir Nov 30; Des: beli 10, jual 4.
        ->assertJsonPath('data.1.opening', 30)
        ->assertJsonPath('data.1.purchased', 10)
        ->assertJsonPath('data.1.sold', 4)
        ->assertJsonPath('data.1.system_quantity', 36);

    $response = $this->get("/api/v1/stocktakes/{$id}/worksheet?format=xlsx")->assertOk();
    $rows = firstSheet($response);
    $top = headerRowIndex($rows);
    expect($rows[$top])->toBe(['No', 'Kode', 'Nama Barang', 'Satuan', 'MUTASI STOK BARANG', '', '', '', 'Sisa Fisik'])
        ->and($rows[$top + 1])->toBe(['', '', '', '', 'Bln Lalu', 'Belanja (+)', 'Jual (−)', 'Sisa', ''])
        ->and(array_slice($rows[$top + 2], 4, 5))->toBe([30, 0, 2, 28, ''])
        ->and(collect($rows)->flatten()->contains('Petugas,'))->toBeTrue()
        ->and(collect($rows)->flatten()->contains('Penanggung Jawab Toko,'))->toBeTrue()
        ->and(collect($rows)->flatten()->contains('Mengetahui,'))->toBeFalse();

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    // Judul kelompok digabung mendatar (E:H); No digabung tegak dua baris.
    expect($sheet)->toMatch('/<mergeCell ref="E(\d+):H\1"\/>/')
        ->toMatch('/<mergeCell ref="A(\d+):A\d+"\/>/');

    $number = $this->getJson("/api/v1/stocktakes/{$id}")->json('data.number');
    $pdf = $this->get("/api/v1/stocktakes/{$id}/worksheet?format=pdf")->assertOk()->assertDownload("Daftar Stok Opname {$number}.pdf");
    expect(substr((string) $pdf->getContent(), 0, 5))->toBe('%PDF-');
});

it('menyusun kepala dua baris dan blok tanda tangan tanpa "Mengetahui" di PDF', function () {
    $html = (new PdfWriter)->html(Report::make('Uji', 'uji.csv')
        ->approver('Petugas,', '')
        ->table('Data', [
            Column::text('nama', 'Nama', fn (array $r) => $r['nama']),
            Column::integer('a', 'A', fn (array $r) => 1)->group('Mutasi Stok Barang'),
            Column::integer('b', 'B', fn (array $r) => 2)->group('Mutasi Stok Barang'),
            Column::text('tempo', 'Jatuh Tempo', fn () => '–')->excelOnly(),
        ], [['nama' => 'X']]));

    expect($html)->toContain('<th colspan="2">MUTASI STOK BARANG</th>')
        ->toContain('<th rowspan="2" style="width: 4%">No</th>')
        ->toContain('Petugas,')
        ->not->toContain('Mengetahui,')
        ->not->toContain('Jatuh Tempo');
});

it('mencatat HPP/HPJ saat hitungan opname dan melaporkan nilai selisih opname yang dikonfirmasi', function () {
    $id = $this->postJson('/api/v1/stocktakes', [])->assertCreated()->json('data.id');
    $this->putJson("/api/v1/stocktakes/{$id}/items", ['items' => [
        ['product_id' => $this->gula->id, 'counted_quantity' => 25],
        ['product_id' => $this->kopi->id, 'counted_quantity' => 36],
    ]])->assertOk();
    $this->postJson("/api/v1/stocktakes/{$id}/confirm")->assertOk();
    $this->postJson('/api/v1/stocktakes', [])->assertCreated(); // draft: tidak masuk laporan

    // Harga berubah sesudahnya: nilai selisih tetap memakai harga saat hitungan.
    $this->gula->update(['purchase_price' => 99999, 'selling_price' => 99999]);

    $this->getJson('/api/v1/reports/stocktakes?has_difference=true')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.difference', -3)
        ->assertJsonPath('data.0.unit_cost', 10000)
        ->assertJsonPath('data.0.unit_price', 16000)
        ->assertJsonPath('data.0.difference_cost', -30000)
        ->assertJsonPath('data.0.counted_by.name', 'Admin Koperasi')
        ->assertJsonPath('totals', ['items' => 1, 'difference' => -3, 'difference_cost' => -30000, 'difference_price' => -48000]);

    $this->getJson('/api/v1/reports/stocktakes')->assertJsonPath('totals.items', 2);

    $rows = firstSheet($this->get('/api/v1/reports/stocktakes?format=xlsx&has_difference=true')->assertOk());
    $flat = collect($rows)->flatten();
    expect($flat->contains('Mengetahui / Menyetujui,'))->toBeTrue()
        ->and($flat->contains('Kalak Toko / Pengurus Koperasi'))->toBeTrue()
        ->and($flat->contains('Petugas,'))->toBeTrue();
});

it('merekap belanja anggota per cara bayar tanpa transaksi void dan non-anggota', function () {
    $rank = Rank::factory()->create(['name' => 'Serka']);
    $this->member->update(['rank_id' => $rank->id]);

    $this->getJson('/api/v1/reports/member-purchases')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0', [
            'member' => ['id' => $this->member->id, 'member_number' => $this->member->member_number, 'name' => 'Budi Anggota', 'nrp' => $this->member->member_number, 'rank' => 'Serka'],
            'transactions' => 1, 'cash' => 4000, 'credit' => 0, 'coupon' => 0, 'wallet' => 6000, 'transfer' => 0, 'total' => 10000, 'service' => 2000,
        ])
        ->assertJsonPath('totals.total', 10000);

    $this->getJson("/api/v1/reports/member-purchases?rank_id={$rank->id}")->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/reports/member-purchases?rank_id='.Rank::factory()->create()->id)->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/reports/member-purchases?satker_id='.Satker::factory()->create()->id)->assertJsonPath('meta.total', 0);

    $rows = firstSheet($this->get('/api/v1/reports/member-purchases?format=xlsx')->assertOk());
    $header = headerRowIndex($rows);
    expect($rows[$header + 1])->toBe([1, 'Budi Anggota', 'Serka', $this->member->member_number, 1, 4000, 0, 0, 6000, 0, 10000, 2000])
        ->and(collect($rows)->flatten()->contains(fn ($c) => is_string($c) && str_contains($c, 'Transaksi tanpa anggota: 1 transaksi, Rp 32.000')))->toBeTrue()
        ->and(collect($rows)->flatten()->contains('Mengetahui,'))->toBeTrue();
});

it('merekap bulanan toko dengan angka yang sama dengan laporan penjualan', function () {
    $monthly = $this->getJson('/api/v1/reports/monthly?period=2026-12')->assertOk()
        ->assertJsonPath('data', [
            'period' => '2026-12',
            'transactions' => 2,
            'sales' => ['total' => 42000, 'cash' => 36000, 'credit' => 0, 'coupon' => 0, 'wallet' => 6000, 'transfer' => 0],
            'cost' => 28000,
            'quantity' => 6,
            'purchases' => ['count' => 1, 'total' => 20000],
            'service' => 14000,
        ]);

    $sales = $this->getJson('/api/v1/reports/sales?range=custom&from=2026-12-01&to=2026-12-31')->json('data.summary');
    expect($monthly->json('data.sales.total'))->toBe($sales['total'])
        ->and($monthly->json('data.service'))->toBe($sales['gross_profit']);

    $this->getJson('/api/v1/reports/monthly?period=2026-13')->assertUnprocessable()->assertJsonValidationErrors('period');
    $this->getJson('/api/v1/reports/monthly')->assertUnprocessable()->assertJsonValidationErrors('period');

    $rows = firstSheet($this->get('/api/v1/reports/monthly?format=xlsx&period=2026-12')->assertOk());
    $header = headerRowIndex($rows);
    expect(array_column(array_slice($rows, $header + 1, 10), 3))->toBe([42000, 36000, 0, 0, 6000, 0, 28000, 6, 20000, 14000]);
});

it('mengekspor riwayat belanja hanya faktur aktif secara bawaan, dengan jatuh tempo hanya di Excel', function () {
    $rows = firstSheet($this->get('/api/v1/purchases?format=xlsx&from=2026-12-01')->assertOk());
    $header = headerRowIndex($rows);
    // Kopi ×10: HPP 20.000, HPJ 25.000.
    expect($rows[$header + 1])->toBe([1, $rows[$header + 1][1], 'Primer', $rows[$header + 1][3], '–', 'CV Sumber', '–', 10, 20000, 20000, 25000, 5000])
        ->and($rows[$header + 2][0])->toBe('TOTAL KESELURUHAN');

    $voided = firstSheet($this->get('/api/v1/purchases?format=xlsx&status=voided')->assertOk());
    expect($voided[headerRowIndex($voided) + 1][9])->toBe(50000);

    // JSON tetap memuat semua status.
    $this->getJson('/api/v1/purchases')->assertJsonPath('meta.total', 3);
    $this->getJson('/api/v1/purchases?format=csv')->assertOk()->assertDownload('pembelian.csv');
});

it('menampilkan pelanggan dan cara bayar di riwayat transaksi', function () {
    $rows = firstSheet($this->get('/api/v1/reports/sales/transactions?format=xlsx')->assertOk());
    $header = headerRowIndex($rows);
    $data = array_slice($rows, $header + 1, 3);
    expect(array_column($data, 3))->toBe(['Umum', 'Budi Anggota', 'Umum'])
        ->and(array_column($data, 5))->toBe(['Tunai', 'Saldo + Tunai', 'Tunai'])
        ->and(array_column($data, 7))->toBe(['Selesai', 'Selesai', 'Void'])
        ->and(collect($rows)->flatten()->contains('Petugas/Kasir,'))->toBeTrue()
        ->and(collect($rows)->flatten()->contains('Pengurus Koperasi'))->toBeTrue();
});

it('hanya mengizinkan admin membuka laporan toko baru', function (string $url) {
    $this->actingAs($this->kasir)->getJson($url)->assertForbidden();
})->with([
    '/api/v1/reports/member-purchases',
    '/api/v1/reports/monthly?period=2026-12',
    '/api/v1/reports/stocktakes',
]);
