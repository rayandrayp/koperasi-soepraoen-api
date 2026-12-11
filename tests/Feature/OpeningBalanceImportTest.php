<?php

use App\Enums\Role;
use App\Models\ImportBatch;
use App\Models\WalletTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

const OPENING_HEADER = "no_anggota,saldo,tanggal_cutoff\n";

beforeEach(function () {
    $this->travelTo('2026-12-10 03:00:00');
    $this->actingAs(userWithRole(Role::Admin));
    $this->budi = memberWithBalance(0, null, ['member_number' => 'SPR-0001']);
    $this->dewi = memberWithBalance(0, null, ['member_number' => 'SPR-0002']);
    $this->siti = memberWithBalance(0, null, ['member_number' => 'SPR-0003']);
});

function uploadOpeningBalances(string $csv): ImportBatch
{
    $id = test()->post('/api/v1/imports/opening-balances', ['file' => UploadedFile::fake()->createWithContent('saldo.csv', $csv)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    return ImportBatch::query()->findOrFail($id);
}

it('mengimpor saldo awal setelah total kontrol cocok', function () {
    $batch = uploadOpeningBalances(OPENING_HEADER.implode("\n", [
        'SPR-0001,"Rp 125.000",30/11/2026',
        'spr-0002,75000,2026-11-30',
        'SPR-0003,0,2026-11-30',
    ]));

    expect($batch->valid_rows)->toBe(3)->and($batch->total_amount)->toBe(200000);
    expect($this->budi->wallet->fresh()?->balance)->toBe(0);

    $this->postJson("/api/v1/imports/{$batch->id}/commit")
        ->assertUnprocessable()->assertJsonValidationErrors(['control_total']);
    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 199000])
        ->assertUnprocessable()->assertJsonPath('code', 'RECONCILIATION_MISMATCH');
    expect(WalletTransaction::query()->count())->toBe(0);

    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 200000])
        ->assertOk()
        ->assertJsonPath('data.status', 'committed')
        ->assertJsonPath('data.control_total', 200000);

    $opening = WalletTransaction::query()->where('type', 'opening_balance')->orderBy('id')->get();
    expect($opening)->toHaveCount(2)
        ->and($opening[0]->description)->toBe('Saldo awal dari sistem lama per 2026-11-30')
        ->and($opening[0]->reference_type)->toBe('import_batch')
        ->and($this->budi->wallet->fresh()?->balance)->toBe(125000)
        ->and($this->dewi->wallet->fresh()?->balance)->toBe(75000)
        ->and($this->siti->wallet->fresh()?->balance)->toBe(0);

    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 200000])
        ->assertConflict()->assertJsonPath('code', 'IMPORT_ALREADY_COMMITTED');

    // Unggah ulang berkas yang sama tidak menggandakan saldo.
    $again = uploadOpeningBalances(OPENING_HEADER.'SPR-0001,125000,2026-11-30');
    expect($again->invalid_rows)->toBe(1);
    $this->getJson("/api/v1/imports/{$again->id}/rows")
        ->assertJsonPath('data.0.errors.0', 'Anggota SPR-0001 sudah punya saldo awal; koreksi lewat penyesuaian saldo.');

    $this->artisan('wallet:check')->assertSuccessful();
});

it('mendeteksi baris bermasalah dan menolak commit sebagian', function () {
    $batch = uploadOpeningBalances(OPENING_HEADER.implode("\n", [
        'SPR-0001,10000,2026-11-30',
        'SPR-9999,10000,2026-11-30',
        'SPR-0002,-500,2026-11-30',
        'SPR-0003,abc,2026-11-30',
        'SPR-0001,5000,2026-11-30',
        'SPR-0002,1000,2026-12-31',
    ]));

    expect($batch->valid_rows)->toBe(0)->and($batch->invalid_rows)->toBe(6);

    $errors = $this->getJson("/api/v1/imports/{$batch->id}/rows?per_page=10")->json('data.*.errors');
    expect($errors[0])->toContain('Nomor anggota SPR-0001 muncul lebih dari sekali di berkas.')
        ->and($errors[1])->toContain('Nomor anggota SPR-9999 tidak dikenal.')
        ->and(count($errors[2]))->toBeGreaterThan(0)
        ->and(count($errors[3]))->toBeGreaterThan(0)
        ->and(count($errors[5]))->toBeGreaterThan(0);

    $partial = uploadOpeningBalances(OPENING_HEADER."SPR-0001,10000,2026-11-30\nSPR-9999,10000,2026-11-30");
    $this->postJson("/api/v1/imports/{$partial->id}/commit", ['control_total' => 10000])
        ->assertUnprocessable()->assertJsonPath('code', 'RECONCILIATION_MISMATCH');

    expect(WalletTransaction::query()->count())->toBe(0);
});

it('database menolak saldo awal kedua untuk dompet yang sama', function () {
    $insert = fn () => DB::table('wallet_transactions')->insert([
        'wallet_id' => $this->budi->wallet->id, 'type' => 'opening_balance', 'amount' => 1000, 'balance_after' => 1000,
    ]);

    $insert();
    expect($insert)->toThrow(UniqueConstraintViolationException::class);
});
