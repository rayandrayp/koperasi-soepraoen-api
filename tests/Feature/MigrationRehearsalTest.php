<?php

use App\Enums\Role;
use App\Models\ImportBatch;
use App\Models\Loan;
use App\Models\Member;
use App\Models\Product;
use App\Models\StoreCredit;
use App\Models\WalletTransaction;
use Database\Seeders\UsipaReferenceSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * Gladi perpindahan data: keenam berkas contoh di docs/contoh/perpindahan diimpor berurutan seperti di
 * docs/PERPINDAHAN-DATA.md, 31 Desember 2026 malam (WIB), lalu dipakai untuk potong gaji Januari 2027.
 */
const REHEARSAL_FILES = [
    ['products', '1-produk.csv', null],
    ['members', '2-anggota.csv', null],
    ['opening-balances', '3-saldo-awal.csv', 1415500],
    ['opening-savings', '4-simpanan-awal.csv', 35550000],
    ['opening-loans', '5-pinjaman-berjalan.csv', 4200000],
    ['opening-store-credits', '6-kredit-belanja.csv', 700000],
];

beforeEach(function () {
    $this->travelTo('2026-12-31 14:00:00');
    config(['koperasi.savings_loan.posting_start_period' => '2027-01']);
    $this->seed(UsipaReferenceSeeder::class);
    $this->actingAs(userWithRole(Role::Admin));
});

function uploadImport(string $type, string $csv): ImportBatch
{
    $id = test()->post("/api/v1/imports/{$type}", ['file' => UploadedFile::fake()->createWithContent('impor.csv', $csv)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    return ImportBatch::query()->findOrFail($id);
}

function rehearsalCsv(string $file): string
{
    return (string) file_get_contents(base_path("docs/contoh/perpindahan/{$file}"));
}

function commitImport(ImportBatch $batch, ?int $controlTotal): void
{
    test()->postJson("/api/v1/imports/{$batch->id}/commit", $controlTotal === null ? [] : ['control_total' => $controlTotal])->assertOk();
}

function runRehearsal(): void
{
    foreach (REHEARSAL_FILES as [$type, $file, $controlTotal]) {
        $batch = uploadImport($type, rehearsalCsv($file));
        expect($batch->invalid_rows)->toBe(0, "{$file} memuat baris bermasalah");
        commitImport($batch, $controlTotal);
    }
}

/**
 * @return list<string>
 */
function rowErrors(ImportBatch $batch): array
{
    return $batch->rows()->get()->flatMap(fn ($row) => $row->errors ?? [])->values()->all();
}

it('mengimpor keenam berkas contoh berurutan dan hasilnya cocok dengan sistem lama', function () {
    runRehearsal();

    $dewi = Member::query()->where('member_number', '198705122010121003')->with(['wallet', 'savingsAccount'])->sole();
    expect(Member::query()->count())->toBe(5)
        ->and(Member::query()->where('member_number', '031050')->exists())->toBeTrue()
        ->and($dewi->wallet->balance)->toBe(1250500)
        ->and($dewi->savingsAccount->total())->toBe(7250000)
        ->and(Product::query()->where('sku', 'BRS-05')->sole()->stock_on_hand)->toBe(20)
        ->and(Loan::query()->where('legacy_number', 'P-2026-071')->sole()->principal_paid)->toBe(3000000);

    expect(Artisan::call('migration:check'))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('Rp 35.550.000', 'Stok awal: 70 barang, nilai beli Rp 2.085.000', '- 4 anggota aktif belum punya password', 'P-2026-080', '2026-12', 'menunggak')
        ->and($output)->not->toContain('P-2026-071', 'TIDAK COCOK', 'tidak seragam');
});

it('menolak keenam berkas yang sama bila diunggah lagi', function () {
    runRehearsal();

    foreach (REHEARSAL_FILES as [$type, $file]) {
        $batch = uploadImport($type, rehearsalCsv($file));
        // Saldo awal 0 (Siti) sah diunggah ulang: tidak pernah membuat mutasi.
        expect($batch->valid_rows)->toBe($type === 'opening-balances' ? 1 : 0, "{$file} bisa diimpor dua kali");
    }
});

it('memakai data hasil impor untuk potong gaji Januari 2027', function () {
    runRehearsal();
    $this->travelTo('2027-01-05 02:00:00');

    $posting = $this->postJson('/api/v1/savings-loan-postings', ['period' => '2027-01'])->assertCreated()->json('data.id');
    $lines = preg_split('/\r?\n/', trim((string) $this->get("/api/v1/savings-loan-postings/{$posting}/deduction-list.csv")->assertOk()->getContent())) ?: [];
    $rows = collect($lines)->skip(1)->map(fn (string $line) => str_getcsv($line, escape: ''))
        ->mapWithKeys(fn (array $row) => [$row[1] => array_map('intval', array_slice($row, 4))])
        ->all();

    // simpanan wajib, angsuran pinjaman, kredit belanja, total. Tunggakan Desember (Agus) ditagih tunai, bukan lewat gaji.
    expect($rows)->toEqualCanonicalizing([
        '11960012340001' => [50000, 560000, 0, 610000],
        '198705122010121003' => [50000, 0, 206000, 256000],
        '031050' => [50000, 0, 103000, 153000],
        '512' => [0, 220000, 0, 220000],
        '11960012340002' => [50000, 0, 0, 50000],
    ]);
});

it('mengenali NRP yang ditulis dengan spasi di semua berkas', function () {
    commitImport(uploadImport('members', "no_anggota;nama;unit_kerja;tanggal_bergabung\n19870512 201012 1 003;Dewi Lestari;Farmasi;2015-02-01"), null);

    $files = [
        'opening-balances' => "no_anggota;saldo;tanggal_cutoff\n19870512 201012 1 003;1000;2026-12-31",
        'opening-savings' => "no_anggota;pokok;wajib;sukarela;tanggal_cutoff\n19870512 201012 1 003;1000;0;0;2026-12-31",
        'opening-loans' => "no_anggota;nominal;tenor;bunga_persen;periode_angsuran_pertama;angsuran_terbayar;sisa_pokok;tanggal_cair\n19870512 201012 1 003;1000000;10;1;01/2027;0;1000000;2026-12-20",
        'opening-store-credits' => "no_anggota;tanggal_kredit;nominal;tenor;jasa_persen;periode_angsuran_pertama;angsuran_terbayar;sisa_pokok\n19870512 201012 1 003;2026-12-20;300000;3;1;01/2027;0;300000",
    ];

    foreach ($files as $type => $csv) {
        expect(rowErrors(uploadImport($type, $csv)))->toBe([], $type);
    }
});

it('menerima NRP 0 tanpa error server', function () {
    commitImport(uploadImport('members', "no_anggota;nama;unit_kerja;tanggal_bergabung;id_pelanggan_usipa\n0;Nomor Nol;Umum;2015-02-01;0"), null);
    commitImport(uploadImport('opening-balances', "no_anggota;saldo;tanggal_cutoff\n0;1000;2026-12-31"), 1000);

    expect(WalletTransaction::query()->count())->toBe(1);
});

it('menolak NRP 18 digit yang dibulatkan Excel', function () {
    $batch = uploadImport('members', "no_anggota;nama;unit_kerja;tanggal_bergabung\n198705122010121000;Dewi Lestari;Farmasi;2015-02-01");

    expect(rowErrors($batch))->toBe(['NRP 198705122010121000 berakhiran 000: kemungkinan dibulatkan Excel. Format kolom no_anggota sebagai Teks, lalu isi ulang.']);
});

it('membedakan huruf besar dan kecil sebagai nomor yang sama', function () {
    $members = uploadImport('members', "no_anggota;nama;unit_kerja;tanggal_bergabung;id_pelanggan_usipa\n1;Budi Santoso;Umum;2015-02-01;usp-1\n2;Dewi Lestari;Umum;2015-02-01;USP-1");
    expect($members->valid_rows)->toBe(0);

    commitImport(uploadImport('members', "no_anggota;nama;unit_kerja;tanggal_bergabung\n1;Budi Santoso;Umum;2015-02-01"), null);
    $credits = uploadImport('opening-store-credits', "no_anggota;no_kredit_lama;tanggal_kredit;nominal;tenor;jasa_persen;periode_angsuran_pertama;angsuran_terbayar;sisa_pokok\n1;k-1;2026-12-20;300000;3;1;2027-01;0;300000\n1;K-1;2026-12-21;300000;3;1;2027-01;0;300000");
    expect($credits->valid_rows)->toBe(0);
});

it('mendeteksi pembayaran kredit belanja yang tidak cocok dengan jadwalnya', function () {
    runRehearsal();
    $credit = StoreCredit::query()->where('legacy_number', 'K-0101')->sole();
    DB::table('store_credit_installments')->where('store_credit_id', $credit->id)->where('number', 1)->update(['principal' => 199000]);

    expect(Artisan::call('savings-loan:check'))->toBe(1)
        ->and(Artisan::output())->toContain($credit->number);
});

it('migration:check gagal bila angka tercatat berbeda dari total kontrol', function () {
    runRehearsal();
    ImportBatch::query()->where('type', 'opening_loans')->update(['control_total' => 4200001]);

    expect(Artisan::call('migration:check'))->toBe(1)
        ->and(Artisan::output())->toContain('TIDAK COCOK');
});

it('migration:check tetap cocok setelah angsuran impor dibayar', function () {
    runRehearsal();
    $loan = Loan::query()->where('legacy_number', 'P-2026-080')->sole();
    $this->withHeader('Idempotency-Key', 'gladi-angsuran-1')->postJson("/api/v1/loans/{$loan->id}/installments/pay")->assertCreated();

    $this->artisan('migration:check')->assertSuccessful();
});
