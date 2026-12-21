<?php

use App\Enums\DisbursementMethod;
use App\Enums\Role;
use App\Http\Support\Export\ColumnType;
use App\Http\Support\Export\Formatter;
use App\Services\LoanService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    $this->travelTo('2026-12-10 07:30:00'); // 14.30 WIB
    config([
        'koperasi.store.address' => 'Jl. Contoh No. 1',
        'koperasi.store.phone' => '0341-000000',
        'koperasi.export.city' => 'Malang',
    ]);
    $this->admin = userWithRole(Role::Admin, ['name' => 'Admin Koperasi']);
    $this->kasir = userWithRole(Role::Kasir, ['name' => 'Kasir Satu']);
    $this->gula = productWithStock(20, ['sku' => 'GULA-1', 'name' => '=HYPERLINK("x")', 'purchase_price' => 10000, 'selling_price' => 16000]);
    $this->beras = productWithStock(8, ['sku' => 'BRS-5', 'name' => 'Beras 5 kg', 'purchase_price' => 62000, 'selling_price' => 70000]);
    $this->member = memberWithBalance(25000);

    openShiftFor($this->kasir);
    $this->actingAs($this->kasir);
    postSale(cashSalePayload([[$this->gula, 2]], 32000))->assertCreated();
    postSale(cashSalePayload([[$this->beras, 1]], 70000))->assertCreated();
    $this->actingAs($this->admin);
});

/**
 * Isi semua sheet Excel sebagai [nama sheet => baris berisi nilai sel].
 *
 * @return array<string, list<list<mixed>>>
 */
function xlsxSheets(TestResponse $response): array
{
    $file = $response->baseResponse->getFile()->getPathname();
    saveExportSample($file, $response);
    $reader = new Reader;
    $reader->open($file);
    $sheets = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $sheets[$sheet->getName()][] = $row->toArray();
        }
    }
    $reader->close();

    return $sheets;
}

/** EXPORT_SAMPLES_DIR=/tmp/x menyimpan berkas hasil uji untuk diperiksa manual. */
function saveExportSample(string $file, TestResponse $response): void
{
    $dir = getenv('EXPORT_SAMPLES_DIR');
    if (is_string($dir) && $dir !== '') {
        preg_match('/filename="?([^";]+)"?/', (string) $response->headers->get('Content-Disposition'), $m);
        @mkdir($dir, 0777, true);
        copy($file, $dir.'/'.($m[1] ?? basename($file)));
    }
}

function pdfBody(TestResponse $response): string
{
    $body = (string) $response->getContent();
    $tmp = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($tmp, $body);
    saveExportSample($tmp, $response);

    return $body;
}

it('mengunduh laporan stok sebagai Excel dengan kop, ringkasan, header, total, dan format angka', function () {
    $response = $this->get('/api/v1/reports/stock?format=xlsx')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertDownload('Laporan Stok dan Nilai Persediaan 2026-12-10.xlsx');

    $sheets = xlsxSheets($response);
    expect(array_keys($sheets))->toBe(['Ringkasan', 'Stok']);

    $summary = $sheets['Ringkasan'];
    expect($summary[0][0])->toBe('Koperasi Soepraoen')
        ->and($summary[1][0])->toContain('Jl. Contoh No. 1')
        ->and($summary[2][0])->toBe('Laporan Stok dan Nilai Persediaan')
        ->and($summary[3][0])->toBe('Periode: Posisi 10 Desember 2026 pukul 14:30 WIB')
        ->and($summary[4][0])->toBe('Dicetak 10/12/2026 14:30 WIB oleh Admin Koperasi')
        ->and(array_slice($summary, 6, 3))->toBe([
            ['Jumlah produk', 2],
            ['Total stok fisik', 25],
            ['Nilai persediaan', 18 * 10000 + 7 * 62000],
        ]);

    $rows = $sheets['Stok'];
    $header = array_search('SKU', array_column($rows, 0), true);
    expect($rows[$header])->toBe(['SKU', 'Nama produk', 'Kategori', 'Satuan', 'Stok fisik', 'Stok tersedia', 'Stok min.', 'Harga beli', 'Nilai persediaan', 'Menipis']);

    $data = array_slice($rows, $header + 1, 2);
    // Urut nama: "=HYPERLINK..." lebih dulu. Teks yang diawali "=" tetap teks, bukan rumus.
    expect($data[0][0])->toBe('GULA-1')
        ->and($data[0][1])->toBe('=HYPERLINK("x")')
        ->and($data[0][4])->toBe(18)
        ->and($data[0][8])->toBe(180000)
        ->and($data[1][9])->toBe('Tidak');

    // Baris total memakai SUBTOTAL agar ikut menyesuaikan saat kolom difilter di Excel.
    $total = $rows[$header + 3];
    expect($total[0])->toBe('TOTAL')
        ->and((string) $total[8])->toContain('SUBTOTAL(9,I');
});

it('menulis rumus total, format Rupiah, header beku, filter kolom, dan pengaturan cetak di berkas Excel', function () {
    $response = $this->get('/api/v1/reports/sales/transactions?format=xlsx&range=today')->assertOk();
    $file = $response->baseResponse->getFile()->getPathname();
    saveExportSample($file, $response);

    $zip = new ZipArchive;
    $zip->open($file);
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $styles = (string) $zip->getFromName('xl/styles.xml');
    $workbook = (string) $zip->getFromName('xl/workbook.xml');
    $zip->close();

    expect($sheet)->toContain('<pane ')
        ->toContain('state="frozen"')
        ->toContain('<autoFilter ')
        ->toContain('SUBTOTAL(9,')
        ->toContain('orientation="landscape"')
        ->toContain('paperSize="9"')
        ->toContain('fitToWidth="1"')
        ->toContain('Halaman &amp;P dari &amp;N')
        ->and($styles)->toContain('&quot;Rp&quot;')
        ->and($workbook)->toContain('_xlnm.Print_Titles');
});

it('membuat laporan penjualan Excel dengan sheet ringkasan, per hari, per metode, dan per kasir', function () {
    $sheets = xlsxSheets($this->get('/api/v1/reports/sales?format=xlsx&range=7d')->assertOk()
        ->assertDownload('Laporan Penjualan 2026-12-04 sd 2026-12-10.xlsx'));

    expect(array_keys($sheets))->toBe(['Ringkasan', 'Per hari', 'Per metode bayar', 'Per kasir']);
    $summary = array_column(array_slice($sheets['Ringkasan'], 6), 1, 0);
    expect($summary['Jumlah transaksi'])->toBe(2)
        ->and($summary['Penjualan bersih'])->toBe(102000)
        ->and($summary['Laba kotor'])->toBe(102000 - 20000 - 62000);

    $methods = $sheets['Per metode bayar'];
    $tunai = array_values(array_filter($methods, fn (array $r) => ($r[0] ?? null) === 'Tunai'));
    expect($tunai[0])->toBe(['Tunai', 2, 102000]);
});

it('mengunduh PDF A4 untuk setiap laporan', function (string $url, string $filename) {
    $response = $this->get($url)->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload($filename);

    expect(substr(pdfBody($response), 0, 5))->toBe('%PDF-');
})->with([
    'penjualan' => ['/api/v1/reports/sales?format=pdf&range=7d', 'Laporan Penjualan 2026-12-04 sd 2026-12-10.pdf'],
    'produk' => ['/api/v1/reports/sales/products?format=pdf', 'Laporan Produk Terlaris 2026-12-10.pdf'],
    'transaksi' => ['/api/v1/reports/sales/transactions?format=pdf&status=completed', 'Laporan Transaksi Penjualan 2026-12-10.pdf'],
    'stok' => ['/api/v1/reports/stock?format=pdf', 'Laporan Stok dan Nilai Persediaan 2026-12-10.pdf'],
    'saldo' => ['/api/v1/reports/wallets?format=pdf', 'Laporan Saldo Anggota 2026-12-10.pdf'],
    'shift' => ['/api/v1/shifts?format=pdf', 'Laporan Shift Kasir 2026-12-10.pdf'],
    'pesanan' => ['/api/v1/orders?format=pdf', 'Laporan Pesanan Online 2026-12-10.pdf'],
    'potong gaji' => ['/api/v1/salary-topups?format=pdf', 'Riwayat Isi Saldo Potong Gaji 2026-12-10.pdf'],
    'audit' => ['/api/v1/audit-logs?format=pdf', 'Log Audit 2026-12-10.pdf'],
]);

it('mengunduh Excel untuk daftar lain dengan filter yang sama seperti JSON', function () {
    $sheets = xlsxSheets($this->get('/api/v1/shifts?format=xlsx&status=open')->assertOk());
    $rows = $sheets['Shift'];
    expect(collect($rows)->flatten()->contains('Filter: Status: Dibuka'))->toBeTrue()
        ->and(collect($rows)->flatten()->contains('Kasir Satu'))->toBeTrue();

    $sheets = xlsxSheets($this->get("/api/v1/members/{$this->member->id}/wallet/transactions?format=xlsx")->assertOk());
    expect(array_keys($sheets))->toBe(['Ringkasan', 'Mutasi saldo'])
        ->and(collect($sheets['Mutasi saldo'])->flatten()->contains('Saldo uji'))->toBeTrue();

    xlsxSheets($this->get("/api/v1/products/{$this->gula->id}/stock-movements?format=xlsx")->assertOk());
    xlsxSheets($this->get('/api/v1/orders?format=xlsx')->assertOk());
    xlsxSheets($this->get('/api/v1/salary-topups?format=xlsx')->assertOk());
    xlsxSheets($this->get('/api/v1/audit-logs?format=xlsx')->assertOk());

    $this->actingAs($this->member->user);
    $this->get('/api/v1/me/wallet/transactions?format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('membatasi baris PDF lebih ketat daripada Excel', function () {
    config(['koperasi.export.pdf_max_rows' => 1]);

    $this->getJson('/api/v1/reports/stock?format=pdf')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', 'Hasil ekspor melebihi 1 baris. Gunakan Excel untuk data sebanyak ini, atau persempit filter.');

    $this->get('/api/v1/reports/stock?format=xlsx')->assertOk();
});

it('memformat nilai dengan aturan Indonesia', function () {
    expect(Formatter::display(1250000, ColumnType::Money))->toBe('Rp 1.250.000')
        ->and(Formatter::display(-5000, ColumnType::Money))->toBe('-Rp 5.000')
        ->and(Formatter::display(12345, ColumnType::Integer))->toBe('12.345')
        ->and(Formatter::display('2026-12', ColumnType::Period))->toBe('Des 2026')
        ->and(Formatter::display('2026-12-01', ColumnType::Date))->toBe('01/12/2026')
        ->and(Formatter::display(now(), ColumnType::DateTime))->toBe('10/12/2026 14:30')
        ->and(Formatter::display(true, ColumnType::Boolean))->toBe('Ya')
        ->and(Formatter::display(150, ColumnType::BasisPoints))->toBe('1,50%')
        ->and(Formatter::range('2026-12-01', '2026-12-18'))->toBe('1 – 18 Desember 2026')
        ->and(Formatter::range('2026-11-20', '2026-12-18'))->toBe('20 November 2026 – 18 Desember 2026');
});

it('mengunduh laporan simpanan, mutasi simpanan, pinjaman, dan ringkasan simpan pinjam', function () {
    $saver = memberWithSavings(1000000);
    $service = app(LoanService::class);
    [$loan] = $service->apply($saver, 1200000, 12, 'Uji ekspor', (string) Str::uuid());
    $service->approve($loan, DisbursementMethod::Transfer, null, $this->admin);
    $this->actingAs($this->admin);

    $newcomer = memberWithSavings(0);
    $sheets = xlsxSheets($this->get('/api/v1/savings?format=xlsx')->assertOk()->assertDownload('Laporan Simpanan Anggota 2026-12-10.xlsx'));
    $savingsRows = collect($sheets['Simpanan anggota']);
    expect($savingsRows->firstWhere(0, $saver->member_number)[6])->toBe(1000000)
        ->and($savingsRows->firstWhere(0, $saver->member_number)[8])->toBe(5000000)
        // Anggota tanpa simpanan tetap mendapat plafon dasar (AR-18).
        ->and($savingsRows->firstWhere(0, $newcomer->member_number)[8])->toBe(500000)
        ->and(collect($sheets)->flatten()->contains('Plafon pinjaman = 5 × total simpanan (dibulatkan ke bawah ke Rp 100.000), paling sedikit Rp 500.000 untuk setiap anggota termasuk yang simpanannya 0, paling banyak Rp 25.000.000; menurut aturan pinjaman saat laporan dibuat.'))->toBeTrue();
    $plafonColumn = array_search('plafon', ($csv = csvRows($this->get('/api/v1/savings?format=csv')->assertOk()))[0], true);
    expect(collect($csv)->firstWhere(0, $newcomer->member_number)[$plafonColumn])->toBe('500000');

    $sheets = xlsxSheets($this->get("/api/v1/members/{$saver->id}/savings/transactions?format=xlsx")->assertOk());
    expect(collect($sheets['Mutasi simpanan'])->flatten()->contains('Simpanan uji'))->toBeTrue();

    $sheets = xlsxSheets($this->get('/api/v1/loans?format=xlsx&status=active')->assertOk()->assertDownload('Laporan Pinjaman Anggota 2026-12-10.xlsx'));
    $row = collect($sheets['Pinjaman'])->firstWhere(0, $loan->number);
    expect($row[3])->toBe('Berjalan')->and($row[5])->toBe(1200000)->and($row[6])->toBe(12)->and($row[8])->toBe(112000)
        ->and(collect($sheets['Pinjaman'])->flatten()->contains('Filter: Status: Berjalan'))->toBeTrue();

    $sheets = xlsxSheets($this->get('/api/v1/savings-loans/summary?format=xlsx')->assertOk());
    $summary = collect($sheets['Ringkasan simpan pinjam']);
    expect($summary->firstWhere(0, 'Pinjaman berjalan (sisa pokok)'))->toBe(['Pinjaman berjalan (sisa pokok)', 1, 1200000]);

    foreach (['/api/v1/savings?format=pdf', '/api/v1/loans?format=pdf', '/api/v1/savings-loans/summary?format=pdf', "/api/v1/members/{$saver->id}/savings/transactions?format=pdf"] as $url) {
        expect(substr(pdfBody($this->get($url)->assertOk()), 0, 5))->toBe('%PDF-');
    }

    expect(csvRows($this->get('/api/v1/loans?format=csv')->assertOk())[0][0])->toBe('nomor');
    $this->getJson('/api/v1/savings-loans/summary')->assertOk()->assertJsonPath('data.loans.active_count', 1);

    // Anggota tidak bisa mengunduh daftar admin.
    $this->actingAs($saver->user)->getJson('/api/v1/loans?format=xlsx')->assertForbidden();
});

it('menghitung sisa pokok hanya untuk pinjaman berjalan dan menulis filter tanggal keputusan', function () {
    $service = app(LoanService::class);
    $active = memberWithSavings(1000000);
    [$activeLoan] = $service->apply($active, 1200000, 12, 'Uji ekspor', (string) Str::uuid());
    $service->approve($activeLoan, DisbursementMethod::Transfer, null, $this->admin);
    $pending = memberWithSavings(1000000);
    [$pendingLoan] = $service->apply($pending, 900000, 6, 'Masih diajukan', (string) Str::uuid());
    $this->actingAs($this->admin);

    $rows = csvRows($this->get('/api/v1/loans?format=csv')->assertOk());
    $column = array_search('sisa_pokok', $rows[0], true);
    $byNumber = collect(array_slice($rows, 1))->keyBy(0);
    expect($byNumber[$activeLoan->number][$column])->toBe('1200000')
        ->and($byNumber[$pendingLoan->number][$column])->toBe('0');

    // Angsuran/bln pengajuan = perkiraan bila disetujui (AR-16): 900000 / 6 + bunga 1%.
    $monthly = array_search('angsuran_per_bulan', $rows[0], true);
    expect($byNumber[$pendingLoan->number][$monthly])->toBe('159000')
        ->and($byNumber[$activeLoan->number][$monthly])->toBe((string) $activeLoan->fresh()?->installments()->first()?->total());

    $sheets = xlsxSheets($this->get('/api/v1/loans?format=xlsx&decided_from=2026-12-01')->assertOk());
    $cells = collect($sheets['Pinjaman'])->flatten();
    expect($cells->contains('Filter: Diputuskan sejak: 1 Desember 2026'))->toBeTrue()
        ->and($cells->contains(fn ($cell) => is_string($cell) && str_starts_with($cell, 'Periode:')))->toBeFalse();
});

it('membatasi unduhan Excel/PDF per pengguna tanpa membatasi JSON dan CSV', function () {
    $this->actingAs($this->member->user);

    foreach (range(1, 10) as $_) {
        $this->get('/api/v1/me/wallet/transactions?format=xlsx')->assertOk();
    }

    $this->get('/api/v1/me/wallet/transactions?format=xlsx')->assertTooManyRequests();
    $this->get('/api/v1/me/wallet/transactions?format=pdf')->assertTooManyRequests();
    $this->get('/api/v1/me/wallet/transactions?format=csv')->assertOk();
    $this->getJson('/api/v1/me/wallet/transactions')->assertOk();

    // Batas per pengguna: admin tetap bisa mengunduh.
    $this->actingAs($this->admin)->get('/api/v1/reports/stock?format=xlsx')->assertOk();
});
