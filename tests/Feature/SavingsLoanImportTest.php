<?php

use App\Enums\Role;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Models\ImportBatch;
use App\Models\Loan;
use App\Models\SavingsTransaction;
use App\Services\SavingsLedger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

const SAVINGS_HEADER = "no_anggota,pokok,wajib,sukarela,tanggal_cutoff\n";
const LOANS_HEADER = "no_anggota,no_pinjaman_lama,nominal,tenor,bunga_persen,periode_angsuran_pertama,angsuran_terbayar,sisa_pokok,tanggal_cair,keperluan\n";

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    $this->actingAs(userWithRole(Role::Admin));
    $this->budi = memberWithSavings(0, ['member_number' => 'SPR-0001']);
    $this->dewi = memberWithSavings(0, ['member_number' => 'SPR-0002']);
    $this->siti = memberWithSavings(0, ['member_number' => 'SPR-0003']);
});

function uploadSavingsLoanImport(string $type, string $csv): ImportBatch
{
    $id = test()->post("/api/v1/imports/{$type}", ['file' => UploadedFile::fake()->createWithContent('impor.csv', $csv)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    return ImportBatch::query()->findOrFail($id);
}

/**
 * @return list<string>
 */
function importErrors(ImportBatch $batch): array
{
    return collect(test()->getJson("/api/v1/imports/{$batch->id}/rows?is_valid=0&per_page=100")->json('data'))
        ->flatMap(fn (array $row) => $row['errors'])
        ->all();
}

it('mengimpor simpanan awal per jenis setelah total kontrol cocok', function () {
    $batch = uploadSavingsLoanImport('opening-savings', SAVINGS_HEADER.implode("\n", [
        'SPR-0001,100000,"Rp 1.250.000",0,30/11/2026',
        'spr-0002,100000,600000,250000,2026-11-30',
    ]));

    expect($batch->type->value)->toBe('opening_savings')
        ->and($batch->valid_rows)->toBe(2)
        ->and($batch->total_amount)->toBe(2300000)
        ->and(SavingsTransaction::query()->count())->toBe(0);

    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertUnprocessable()->assertJsonValidationErrors(['control_total']);
    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 2299999])
        ->assertUnprocessable()->assertJsonPath('code', 'RECONCILIATION_MISMATCH');
    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 2300000])->assertOk()->assertJsonPath('data.status', 'committed');

    expect($this->budi->savingsAccount->refresh()->only(['balance_pokok', 'balance_wajib', 'balance_sukarela']))
        ->toBe(['balance_pokok' => 100000, 'balance_wajib' => 1250000, 'balance_sukarela' => 0])
        ->and($this->dewi->savingsAccount->refresh()->total())->toBe(950000)
        ->and(SavingsTransaction::query()->where('type', 'opening_balance')->count())->toBe(5)
        ->and(SavingsTransaction::query()->where('type', 'opening_balance')->value('reference_type'))->toBe('import_batch');

    $this->getJson("/api/v1/members/{$this->budi->id}/savings/transactions?kind=wajib")
        ->assertJsonPath('data.0.description', 'Simpanan wajib dari sistem lama per 2026-11-30');

    // Unggah ulang tidak menggandakan simpanan.
    $again = uploadSavingsLoanImport('opening-savings', SAVINGS_HEADER.'SPR-0001,0,1250000,0,2026-11-30');
    expect($again->invalid_rows)->toBe(1)
        ->and(importErrors($again))->toBe(['Anggota SPR-0001 sudah punya simpanan wajib; koreksi lewat mutasi koreksi.']);

    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('mendeteksi baris simpanan awal yang bermasalah', function () {
    // Siti sudah mendapat simpanan pokok saat pendaftaran.
    DB::transaction(fn () => app(SavingsLedger::class)->record($this->siti->savingsAccount, SavingKind::Pokok, SavingsTransactionType::Deposit, 100000, null, 'Simpanan pokok (pendaftaran anggota)'));

    $batch = uploadSavingsLoanImport('opening-savings', SAVINGS_HEADER.implode("\n", [
        'SPR-9999,100000,0,0,2026-11-30',
        'SPR-0001,-5,0,0,2026-11-30',
        'SPR-0002,100000,0,0,2026-11-30',
        'SPR-0002,100000,0,0,2026-11-30',
        'SPR-0003,100000,0,0,2026-11-30',
        'SPR-0003,0,0,0,2027-01-01',
    ]));

    expect($batch->valid_rows)->toBe(0)->and(importErrors($batch))->toContain(
        'Nomor anggota SPR-9999 tidak dikenal.',
        'Nomor anggota SPR-0002 muncul lebih dari sekali di berkas.',
        'Anggota SPR-0003 sudah punya simpanan pokok; koreksi lewat mutasi koreksi.',
    );

    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 0])->assertUnprocessable()->assertJsonPath('code', 'IMPORT_EMPTY');
});

it('mengimpor pinjaman berjalan dari sistem lama dengan jadwal dan angsuran terbayar', function () {
    $batch = uploadSavingsLoanImport('opening-loans', LOANS_HEADER.implode("\n", [
        'SPR-0001,LAMA-77,6000000,12,"1,5",2026-06,6,3000000,2026-05-20,Renovasi rumah',
        'SPR-0002,,"Rp 1.000.000",10,1%,2026-11,0,1000000,25/10/2026,',
    ]));

    expect($batch->valid_rows)->toBe(2)->and($batch->total_amount)->toBe(4000000)->and(Loan::query()->count())->toBe(0);

    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 4500000])
        ->assertUnprocessable()->assertJsonPath('code', 'RECONCILIATION_MISMATCH');
    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 4000000])->assertOk();

    $budiLoan = Loan::query()->where('member_id', $this->budi->id)->firstOrFail();
    $this->getJson("/api/v1/loans/{$budiLoan->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.is_migrated', true)
        ->assertJsonPath('data.legacy_number', 'LAMA-77')
        ->assertJsonPath('data.purpose', 'Renovasi rumah')
        ->assertJsonPath('data.interest_rate_bp', 150)
        ->assertJsonPath('data.admin_fee', 0)
        ->assertJsonPath('data.monthly_installment', 590000)
        ->assertJsonPath('data.principal_paid', 3000000)
        ->assertJsonPath('data.interest_paid', 540000)
        ->assertJsonPath('data.total_interest', 1080000)
        ->assertJsonPath('data.remaining_principal', 3000000)
        ->assertJsonPath('data.paid_count', 6)
        ->assertJsonPath('data.overdue_count', 0)
        ->assertJsonPath('data.next_installment', ['number' => 7, 'period' => '2026-12', 'amount' => 590000])
        ->assertJsonPath('data.disbursement.method', null)
        ->assertJsonPath('data.disbursement.disbursed_at', '2026-05-19T17:00:00+00:00')
        ->assertJsonPath('data.payments.0.type', 'migration')
        ->assertJsonPath('data.payments.0.installment_numbers', [1, 2, 3, 4, 5, 6]);

    expect($budiLoan->number)->toStartWith("PJM-L{$batch->id}-");

    $dewiLoan = Loan::query()->where('member_id', $this->dewi->id)->firstOrFail();
    $this->getJson("/api/v1/loans/{$dewiLoan->id}")
        ->assertJsonPath('data.purpose', 'Pinjaman dari sistem lama')
        ->assertJsonPath('data.paid_count', 0)
        ->assertJsonPath('data.overdue_count', 1)
        ->assertJsonCount(0, 'data.payments');

    // Pinjaman hasil migrasi diperlakukan sama: anggota tidak boleh mengajukan lagi, dan bisa dilunasi.
    $this->getJson("/api/v1/members/{$this->budi->id}/savings")
        ->assertJsonPath('data.loan_eligibility.reason', 'Masih ada pinjaman berjalan. Pinjaman baru dapat diajukan setelah lunas.');
    $total = $this->getJson("/api/v1/loans/{$budiLoan->id}/payoff-quote")->assertJsonPath('data.principal', 3000000)->json('data.total');
    $this->withHeader('Idempotency-Key', 'lunas-migrasi-1')->postJson("/api/v1/loans/{$budiLoan->id}/payoff", ['amount' => $total])->assertCreated();

    $again = uploadSavingsLoanImport('opening-loans', LOANS_HEADER.'SPR-0002,,1000000,10,1,2026-11,0,1000000,2026-10-25,');
    expect(importErrors($again))->toBe(['Anggota SPR-0002 sudah punya pengajuan atau pinjaman berjalan.']);

    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('mendeteksi baris pinjaman lama yang bermasalah', function () {
    $batch = uploadSavingsLoanImport('opening-loans', LOANS_HEADER.implode("\n", [
        'SPR-9999,A-1,1000000,10,1,2026-11,0,1000000,2026-10-25,',
        'SPR-0001,,1000000,10,1,2026-11,10,100000,2026-10-25,',
        'SPR-0002,,1000000,10,1,2026-11,2,1200000,2026-10-25,',
        'SPR-0003,A-1,1000000,10,abc,2026-11,0,900000,2026-10-25,',
        'SPR-0003,,1000000,10,1,2026/11,0,1000000,2026-10-25,',
    ]));

    expect($batch->valid_rows)->toBe(0)->and(importErrors($batch))->toContain(
        'Nomor anggota SPR-9999 tidak dikenal.',
        'Angsuran terbayar harus kurang dari tenor; pinjaman yang sudah lunas tidak perlu dimigrasi.',
        'Sisa pokok tidak boleh lebih besar dari nominal pinjaman.',
        'Nomor pinjaman lama A-1 muncul lebih dari sekali di berkas.',
        'Bunga harus persen 0–100 dengan paling banyak dua desimal, mis. 1 atau 1,5.',
        'Periode angsuran pertama harus berformat YYYY-MM.',
        'Nomor anggota SPR-0003 muncul lebih dari sekali di berkas; satu anggota hanya boleh punya satu pinjaman berjalan.',
    );

    $inconsistent = uploadSavingsLoanImport('opening-loans', LOANS_HEADER.'SPR-0001,,1000000,10,1,2026-11,0,900000,2026-10-25,');
    expect(importErrors($inconsistent))->toBe(['Belum ada angsuran terbayar, jadi sisa pokok harus sama dengan nominal.']);
});

it('impor simpanan dan pinjaman lama hanya untuk admin', function () {
    $this->actingAs(userWithRole(Role::Kasir));
    $this->post('/api/v1/imports/opening-savings', ['file' => UploadedFile::fake()->createWithContent('a.csv', SAVINGS_HEADER)], ['Accept' => 'application/json'])->assertForbidden();
    $this->post('/api/v1/imports/opening-loans', ['file' => UploadedFile::fake()->createWithContent('a.csv', LOANS_HEADER)], ['Accept' => 'application/json'])->assertForbidden();
});
