<?php

use App\Enums\Role;
use App\Enums\StockMovementType;
use App\Http\Support\CsvExport;
use App\Services\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2026-12-10 16:30:00'); // 23.30 WIB
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir, ['name' => 'Kasir Satu']);
    $this->gula = productWithStock(20, ['sku' => 'GULA-1', 'name' => '=HYPERLINK("x")', 'purchase_price' => 10000, 'selling_price' => 16000]);
    $this->member = memberWithBalance(25000);
});

/**
 * @return list<list<string>>
 */
function csvRows(TestResponse $response): array
{
    $body = $response->streamedContent();
    expect(str_starts_with($body, "\u{FEFF}"))->toBeTrue();

    $lines = preg_split('/\r?\n/', trim(substr($body, 3))) ?: [];

    return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), $lines);
}

it('mengunduh kartu stok sebagai CSV UTF-8 dengan waktu WIB', function () {
    $response = $this->actingAs($this->admin)->get("/api/v1/products/{$this->gula->id}/stock-movements?format=csv")
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertDownload('kartu-stok-GULA-1.csv');

    expect(csvRows($response))->toBe([
        ['waktu', 'tipe', 'jumlah', 'stok_setelah', 'referensi', 'alasan', 'oleh'],
        ['2026-12-10 23:30:00', 'opening_stock', '20', '20', '', '', ''],
    ]);
});

it('menetralkan sel yang bisa dibaca sebagai rumus spreadsheet', function () {
    $response = $this->actingAs($this->admin)->get('/api/v1/reports/stock?format=csv')->assertOk();

    expect(csvRows($response)[1][1])->toBe("'=HYPERLINK(\"x\")")
        ->and(CsvExport::cell(-5000))->toBe('-5000')
        ->and(CsvExport::cell('-5000'))->toBe('-5000')
        ->and(CsvExport::cell('@SUM(A1)'))->toBe("'@SUM(A1)")
        ->and(CsvExport::cell(true))->toBe('ya')
        ->and(CsvExport::cell(null))->toBe('');
});

it('menyertakan dasar nilai persediaan di setiap baris CSV laporan stok', function () {
    $rows = csvRows($this->actingAs($this->admin)->get('/api/v1/reports/stock?format=csv')->assertOk());

    expect(end($rows[0]))->toBe('dasar_nilai')
        ->and(end($rows[1]))->toBe('stok fisik × harga beli saat laporan dibuat (2026-12-10 23:30 WIB)');
});

it('mengekspor laporan penjualan, produk, transaksi, dan saldo', function () {
    openShiftFor($this->kasir);
    $this->actingAs($this->kasir);
    postSale(cashSalePayload([[$this->gula, 2]], 32000))->assertCreated();
    $this->actingAs($this->admin);

    expect(csvRows($this->get('/api/v1/reports/sales?format=csv')->assertOk()))
        ->toBe([['tanggal', 'transaksi', 'total', 'laba_kotor'], ['2026-12-10', '1', '32000', '12000']]);

    expect(csvRows($this->get('/api/v1/reports/sales/products?format=csv')->assertOk())[1])
        ->toBe(['GULA-1', "'=HYPERLINK(\"x\")", '2', '1', '32000', '20000', '12000']);

    $transactions = csvRows($this->get('/api/v1/reports/sales/transactions?format=csv')->assertOk());
    expect($transactions[0])->toBe(['nomor', 'waktu', 'sumber', 'status', 'kasir', 'no_anggota', 'pesanan', 'subtotal', 'diskon', 'total', 'tunai', 'qris', 'saldo', 'hpp', 'laba_kotor'])
        ->and(array_slice($transactions[1], 1, 4))->toBe(['2026-12-10 23:30:00', 'kasir', 'completed', 'Kasir Satu'])
        ->and(array_slice($transactions[1], 9))->toBe(['32000', '32000', '0', '0', '20000', '12000']);

    expect(csvRows($this->get('/api/v1/reports/wallets?format=csv')->assertOk())[1])
        ->toBe([$this->member->member_number, $this->member->name, $this->member->workUnit->name, 'active', '25000', '0', '25000']);
});

it('mengekspor daftar yang sudah ada dengan format=csv', function () {
    openShiftFor($this->kasir);

    $this->actingAs($this->admin);
    expect(csvRows($this->get('/api/v1/shifts?format=csv')->assertOk())[1][1])->toBe('Kasir Satu');
    expect(csvRows($this->get("/api/v1/members/{$this->member->id}/wallet/transactions?format=csv")->assertOk())[1])
        ->toBe(['2026-12-10 23:30:00', 'adjustment', '25000', '25000', 'Saldo uji']);
    expect(csvRows($this->get('/api/v1/salary-topups?format=csv')->assertOk()))->toHaveCount(1);
    expect(csvRows($this->get('/api/v1/orders?format=csv')->assertOk())[0][0])->toBe('nomor');

    $this->actingAs($this->member->user);
    $this->get('/api/v1/me/wallet/transactions?format=csv')->assertOk()->assertDownload('mutasi-saldo.csv');

    // Kasir hanya mendapat shift miliknya sendiri, juga di CSV.
    $other = userWithRole(Role::Kasir);
    openShiftFor($other);
    $this->actingAs($this->kasir);
    expect(csvRows($this->get('/api/v1/shifts?format=csv')->assertOk()))->toHaveCount(2);
});

it('menolak format tidak dikenal dan ekspor yang terlalu besar', function () {
    $this->actingAs($this->admin)->getJson('/api/v1/reports/stock?format=xlsx')->assertUnprocessable()->assertJsonValidationErrors('format');

    config(['koperasi.export_max_rows' => 1]);
    DB::transaction(fn () => app(StockLedger::class)->record($this->gula, StockMovementType::Adjustment, -1, reason: 'Rusak'));

    $this->getJson("/api/v1/products/{$this->gula->id}/stock-movements?format=csv")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED');
});

it('membatasi laju unduhan laporan', function () {
    $this->actingAs($this->admin);

    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/v1/reports/dashboard')->assertOk();
    }

    $this->getJson('/api/v1/reports/dashboard')->assertTooManyRequests();
});
