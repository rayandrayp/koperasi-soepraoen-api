<?php

use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\SalaryTopupBatch;
use App\Models\WalletTransaction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    $this->admin = userWithRole(Role::Admin);
    $this->actingAs($this->admin);
    $this->ani = memberWithBalance(10000, null, ['name' => 'Ani', 'salary_deduction_amount' => 200000]);
    $this->budi = memberWithBalance(0, null, ['name' => 'Budi']);
});

/**
 * @param  list<array{0: string, 1: string, 2?: string, 3?: string, 4?: string}>  $rows  [periode, no_anggota, nominal, nama?, unit_kerja?]
 */
function topupCsv(array $rows, string $delimiter = ','): string
{
    $lines = ['periode'.$delimiter.'no_anggota'.$delimiter.'nama'.$delimiter.'unit_kerja'.$delimiter.'nominal_potong'];

    foreach ($rows as $row) {
        $lines[] = implode($delimiter, [$row[0], $row[1], $row[3] ?? '', $row[4] ?? '', $row[2] ?? '']);
    }

    return "\xEF\xBB\xBF".implode("\n", $lines)."\n";
}

function uploadTopup(string $csv, string $period = '2026-12', ?string $label = null): TestResponse
{
    return test()->post('/api/v1/salary-topups', [
        'period' => $period,
        'label' => $label,
        'file' => UploadedFile::fake()->createWithContent('potong-gaji.csv', $csv),
    ], ['Accept' => 'application/json']);
}

function confirmTopup(int $id, int $funds, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->postJson("/api/v1/salary-topups/{$id}/confirm", ['funds_received' => $funds]);
}

function balanceOf(Member $member): int
{
    return $member->wallet->refresh()->balance;
}

it('mengkredit saldo hanya setelah konfirmasi', function () {
    $id = uploadTopup(topupCsv([
        ['2026-12', $this->ani->member_number, '200000', 'Ani'],
        ['2026-12', $this->budi->member_number, 'Rp 150.000'],
    ], ';'))
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.period_name', 'Desember 2026')
        ->assertJsonPath('data.reconciliation.valid_rows', 2)
        ->assertJsonPath('data.reconciliation.total_credit', 350000)
        ->json('data.id');

    expect(balanceOf($this->ani))->toBe(10000)->and(balanceOf($this->budi))->toBe(0);

    confirmTopup($id, 360000)
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.reconciliation.funds_received', 360000)
        ->assertJsonPath('data.reconciliation.surplus', 10000);

    expect(balanceOf($this->ani))->toBe(210000)->and(balanceOf($this->budi))->toBe(150000);

    $transaction = WalletTransaction::query()->where('wallet_id', $this->ani->wallet->id)->latest('id')->firstOrFail();
    expect($transaction->type->value)->toBe('topup_salary')
        ->and($transaction->description)->toBe('Top-up potong gaji Desember 2026')
        ->and($transaction->reference_type)->toBe('salary_topup_batch');

    $audit = AuditLog::query()->where('action', 'salary_topup.confirmed')->sole();
    expect($audit->new_values['surplus'])->toBe(10000);
});

it('mendeteksi setiap jenis baris bermasalah dan bisa diunduh', function () {
    $nonaktif = memberWithBalance(0, null);
    $nonaktif->update(['status' => MemberStatus::Inactive]);

    $id = uploadTopup(topupCsv([
        ['2026-12', 'SPR-9999', '100000'],
        ['2026-12', $this->ani->member_number, '0'],
        ['2026-12', $this->budi->member_number, 'seratus'],
        ['2026-12', $nonaktif->member_number, '100000'],
        ['2026-11', $this->ani->member_number, '100000'],
        ['2026-12', $this->budi->member_number, '100000'],
        ['2026-12', '', '100000'],
        ['2026-12', $this->ani->member_number, '20000000'],
    ]))
        ->assertCreated()
        ->assertJsonPath('data.reconciliation.valid_rows', 0)
        ->assertJsonPath('data.reconciliation.invalid_rows', 8)
        ->json('data.id');

    $errors = collect($this->getJson("/api/v1/salary-topups/{$id}/items?is_valid=0&per_page=100")->assertOk()->json('data'))
        ->flatMap(fn (array $item) => $item['errors'])
        ->implode(' | ');

    expect($errors)
        ->toContain('SPR-9999 tidak dikenal')
        ->toContain('lebih dari 0')
        ->toContain('nonaktif')
        ->toContain('berbeda dari periode yang dipilih')
        ->toContain('muncul lebih dari sekali')
        ->toContain('Nomor anggota kosong')
        ->toContain('melebihi batas');

    $csv = $this->get("/api/v1/salary-topups/{$id}/invalid-items.csv")->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
    expect(substr_count((string) $csv, "\n"))->toBe(9);

    confirmTopup($id, 1000000)->assertUnprocessable()->assertJsonPath('code', 'IMPORT_EMPTY');
});

it('menandai beda nama, unit kerja, dan nominal bulanan hanya sebagai peringatan', function () {
    $id = uploadTopup(topupCsv([
        ['2026-12', $this->ani->member_number, '150000', 'Ani Lestari', 'Unit Lain'],
    ]))->assertCreated()->assertJsonPath('data.reconciliation.valid_rows', 1)->json('data.id');

    $item = $this->getJson("/api/v1/salary-topups/{$id}/items?has_warnings=1")->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($item['is_valid'])->toBeTrue()
        ->and($item['warnings'])->toHaveCount(3)
        ->and($item['member']['id'])->toBe($this->ani->id);
});

it('menolak konfirmasi bila dana diterima kurang dari total kredit', function () {
    $id = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');

    confirmTopup($id, 199999)->assertUnprocessable()->assertJsonPath('code', 'RECONCILIATION_MISMATCH');
    expect(balanceOf($this->ani))->toBe(10000);
    expect(SalaryTopupBatch::findOrFail($id)->status->value)->toBe('draft');
});

it('idempoten: konfirmasi ulang dengan key sama tidak menggandakan saldo', function () {
    $id = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');
    $key = (string) Str::uuid();

    confirmTopup($id, 200000, $key)->assertOk()->assertHeader('Idempotent-Replayed', 'false');
    confirmTopup($id, 200000, $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    confirmTopup($id, 300000, $key)->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    confirmTopup($id, 200000)->assertConflict()->assertJsonPath('code', 'IMPORT_ALREADY_COMMITTED');

    expect(balanceOf($this->ani))->toBe(210000);
    $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/salary-topups/{$id}/cancel")->assertConflict();
});

it('mengunci periode: batch utama kedua ditolak dan tidak menggandakan saldo', function () {
    $first = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');
    $second = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');

    // Unggah ulang membatalkan draft lama.
    expect(SalaryTopupBatch::findOrFail($first)->status->value)->toBe('cancelled');
    confirmTopup($first, 200000)->assertConflict()->assertJsonPath('code', 'IMPORT_CANCELLED');

    confirmTopup($second, 200000)->assertOk();
    uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->assertConflict()->assertJsonPath('code', 'PERIOD_ALREADY_CONFIRMED');

    expect(balanceOf($this->ani))->toBe(210000);
    $this->getJson('/api/v1/salary-topups/periods')->assertOk()
        ->assertJsonPath('data.2.period', '2026-12')
        ->assertJsonPath('data.2.status', 'locked')
        ->assertJsonPath('data.2.total_credited', 200000)
        ->assertJsonPath('data.3.status', 'open');
});

it('menolak dua batch utama yang sama-sama draft dikonfirmasi untuk periode yang sama', function () {
    $first = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');
    // Draft kedua dibuat tanpa membatalkan yang pertama, seperti dua unggahan yang hampir bersamaan.
    $second = SalaryTopupBatch::findOrFail($first)->replicate(['main_confirmed_period'])->fill(['status' => 'draft']);
    $second->save();
    SalaryTopupBatch::findOrFail($first)->items()->get()->each(fn ($item) => $item->replicate()->fill(['salary_topup_batch_id' => $second->id])->save());

    confirmTopup($first, 200000)->assertOk();
    confirmTopup($second->id, 200000)->assertConflict()->assertJsonPath('code', 'PERIOD_ALREADY_CONFIRMED');
    expect(balanceOf($this->ani))->toBe(210000);
});

it('batch susulan berlabel hanya untuk anggota yang belum dikredit', function () {
    uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]), label: 'Susulan')
        ->assertUnprocessable()->assertJsonValidationErrors('label');

    $main = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');
    confirmTopup($main, 200000)->assertOk();

    $supplement = uploadTopup(topupCsv([
        ['2026-12', $this->ani->member_number, '200000'],
        ['2026-12', $this->budi->member_number, '50000'],
    ]), label: 'Susulan Logistik')
        ->assertCreated()
        ->assertJsonPath('data.label', 'Susulan Logistik')
        ->assertJsonPath('data.reconciliation.valid_rows', 1)
        ->assertJsonPath('data.reconciliation.total_invalid_amount', 200000)
        ->json('data.id');

    confirmTopup($supplement, 50000)->assertOk();

    expect(balanceOf($this->ani))->toBe(210000)->and(balanceOf($this->budi))->toBe(50000);
    expect(WalletTransaction::query()->where('wallet_id', $this->budi->wallet->id)->sole()->description)
        ->toBe('Top-up potong gaji Desember 2026 (Susulan Logistik)');
});

it('menolak konfirmasi bila anggota dinonaktifkan sejak unggah', function () {
    $id = uploadTopup(topupCsv([
        ['2026-12', $this->ani->member_number, '200000'],
        ['2026-12', $this->budi->member_number, '100000'],
    ]))->json('data.id');

    $this->budi->update(['status' => MemberStatus::Inactive]);

    confirmTopup($id, 300000)->assertConflict()->assertJsonPath('code', 'IMPORT_STALE');
    expect(balanceOf($this->ani))->toBe(10000);
    expect(SalaryTopupBatch::findOrFail($id)->status->value)->toBe('draft');
});

it('membatasi periode yang bisa dipilih dan kolom wajib', function () {
    uploadTopup(topupCsv([['2026-09', $this->ani->member_number, '200000']]), '2026-09')->assertUnprocessable()->assertJsonValidationErrors('period');
    uploadTopup(topupCsv([['2027-02', $this->ani->member_number, '200000']]), '2027-02')->assertUnprocessable()->assertJsonValidationErrors('period');
    uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]), 'Desember')->assertUnprocessable()->assertJsonValidationErrors('period');

    uploadTopup("no_anggota,nominal_potong\nSPR-0001,1000\n")->assertUnprocessable()->assertJsonValidationErrors('file');
    uploadTopup(topupCsv([['01/2027', $this->ani->member_number, '200000']]), '2027-01')->assertCreated()->assertJsonPath('data.reconciliation.valid_rows', 1);

    // Pilihan bergeser bersama bulan berjalan; dulu daftar ini dibekukan di openapi.json.
    $this->travelTo('2027-03-02 03:00:00');
    uploadTopup(topupCsv([['2027-04', $this->ani->member_number, '200000']]), '2027-04')->assertCreated();
});

it('membatalkan draft tanpa mengubah saldo', function () {
    $id = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');

    $this->postJson("/api/v1/salary-topups/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    confirmTopup($id, 200000)->assertConflict()->assertJsonPath('code', 'IMPORT_CANCELLED');
    expect(balanceOf($this->ani))->toBe(10000);
    $this->getJson('/api/v1/salary-topups?status=cancelled')->assertOk()->assertJsonCount(1, 'data');
});

it('hanya untuk admin', function () {
    $id = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');

    $this->actingAs(userWithRole(Role::Kasir));
    $this->getJson('/api/v1/salary-topups')->assertForbidden();
    confirmTopup($id, 200000)->assertForbidden();

    $this->actingAs($this->ani->user);
    $this->getJson("/api/v1/salary-topups/{$id}")->assertForbidden();
    uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->assertForbidden();
});

it('menampilkan status top-up bulan berjalan di saldo anggota dan admin', function () {
    $this->actingAs($this->ani->user)->getJson('/api/v1/me/wallet')
        ->assertOk()
        ->assertJsonPath('data.salary_topup', [
            'period' => '2026-12',
            'expected_amount' => 200000,
            'status' => 'pending',
            'credited_amount' => null,
            'credited_at' => null,
        ]);

    $this->actingAs($this->admin);
    $id = uploadTopup(topupCsv([['2026-12', $this->ani->member_number, '200000']]))->json('data.id');
    confirmTopup($id, 200000)->assertOk();

    $this->getJson("/api/v1/members/{$this->ani->id}/wallet")
        ->assertOk()
        ->assertJsonPath('data.salary_topup.status', 'credited')
        ->assertJsonPath('data.salary_topup.credited_amount', 200000)
        ->assertJsonPath('data.salary_topup.credited_at', '2026-12-11T03:00:00+00:00');

    // Bulan berikutnya (WIB) kembali menunggu.
    $this->travelTo('2026-12-31 17:00:00');
    $this->actingAs($this->ani->user)->getJson('/api/v1/me/wallet')
        ->assertJsonPath('data.salary_topup.period', '2027-01')
        ->assertJsonPath('data.salary_topup.status', 'pending');
});
