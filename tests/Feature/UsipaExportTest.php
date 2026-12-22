<?php

use App\Enums\MembershipStatus;
use App\Enums\Role;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\Member;
use App\Models\Rank;
use App\Models\Satker;
use App\Models\SavingsTransaction;
use App\Services\LoanCalculator;
use App\Services\SavingsLedger;
use App\Services\SavingsService;
use App\Services\UsipaExportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    $this->travelTo('2026-12-15 03:00:00');
    $this->admin = userWithRole(Role::Admin);
    $this->rank = Rank::factory()->create(['name' => 'SERKA']);
    $this->satker = Satker::factory()->create(['name' => 'RS Tk.II dr. Soepraoen']);
    $this->actingAs($this->admin);
});

/**
 * Isi semua sheet berkas Excel USIPA: [nama sheet => baris nilai sel].
 *
 * @return array<string, list<list<mixed>>>
 */
function usipaSheets(TestResponse $response): array
{
    $reader = new Reader;
    $reader->open($response->baseResponse->getFile()->getPathname());
    $sheets = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $sheets[$sheet->getName()][] = $row->toArray();
        }
    }
    $reader->close();

    return $sheets;
}

function usipaMember(string $nrp, array $attributes = []): Member
{
    return memberWithSavings(0, [
        'member_number' => $nrp,
        'rank_id' => test()->rank->id,
        'satker_id' => test()->satker->id,
        ...$attributes,
    ]);
}

function disbursedLoan(Member $member, int $amount, int $tenor): Loan
{
    test()->actingAs($member->user);
    $id = test()->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/me/loans', ['amount' => $amount, 'tenor' => $tenor, 'purpose' => 'Renovasi rumah'])
        ->assertCreated()->json('data.id');
    test()->actingAs(test()->admin);
    test()->postJson("/api/v1/loans/{$id}/approve", ['disbursement_method' => 'transfer'])->assertOk();

    return Loan::query()->findOrFail($id);
}

it('berkas anggota baru memakai kolom template USIPA dan berlanjut dari unduhan terakhir', function () {
    $old = usipaMember('199104082025211044', ['name' => 'Achmad Setio', 'phone' => '081234567890', 'usipa_customer_id' => '611']);
    $old->forceFill(['created_at' => now()->subMonth()])->save();
    $this->travelTo('2026-12-15 04:00:00');
    $new = usipaMember('202', ['name' => 'Adelia Khoirunnisa', 'phone' => null, 'rank_id' => null, 'satker_id' => null]);
    DB::transaction(fn () => app(SavingsLedger::class)->record($new->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, 3000000, null, 'Uji'));
    $plafonBase = app(LoanCalculator::class)->plafonBase();
    $this->travel(1)->minutes();

    $rows = csvRows($this->get('/api/v1/exports/usipa/members')->assertOk()->assertDownload('usipa-anggota-baru-2026-12-15.csv'));

    expect($rows[0])->toBe(UsipaExportService::MEMBER_HEADERS)
        ->and($rows[1])->toBe(['Achmad Setio', '', 'SERKA', '199104082025211044', 'RS Tk.II dr. Soepraoen', '', '', '', '', '', '081234567890', (string) $plafonBase])
        ->and($rows[2])->toBe(['Adelia Khoirunnisa', '', '', '202', '', '', '', '', '', '', '', (string) app(LoanCalculator::class)->plafon(3000000)])
        ->and($rows)->toHaveCount(3);

    $audit = AuditLog::query()->where('action', UsipaExportService::MEMBERS_ACTION)->sole();
    expect($audit->user_id)->toBe($this->admin->id)
        ->and($audit->new_values)->toEqual(['since' => null, 'rows' => 2]);

    // Unduhan berikutnya hanya berisi anggota yang dibuat setelah unduhan terakhir.
    $this->travelTo('2026-12-22 02:00:00');
    usipaMember('203', ['name' => 'Bayu Anggota Baru']);
    $rows = csvRows($this->get('/api/v1/exports/usipa/members')->assertOk());
    expect(array_column($rows, 0))->toBe([UsipaExportService::MEMBER_HEADERS[0], 'Bayu Anggota Baru']);

    // `since` menimpa batas bawaan (tanggal WIB).
    $rows = csvRows($this->get('/api/v1/exports/usipa/members?since=2026-12-15')->assertOk());
    expect(array_column($rows, 3))->toBe(['NRP/No Anggota', '202', '203']);
});

it('berkas simpanan berisi setoran periode, bukan saldo', function () {
    $ledger = app(SavingsLedger::class);
    $a = usipaMember('110300130906800114', ['name' => 'Bambang', 'usipa_customer_id' => '13', 'membership_status' => MembershipStatus::Retired]);
    $b = usipaMember('300', ['name' => 'Citra']);
    $c = usipaMember('301', ['name' => 'Dodi Tanpa Setoran Desember']);

    DB::transaction(function () use ($ledger, $a, $c) {
        $ledger->record($a->savingsAccount, SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 900000, null, 'Saldo awal');
        $ledger->record($c->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, 70000, null, 'November');
    });
    SavingsTransaction::query()->where('description', 'November')->update(['created_at' => '2026-11-30 16:59:59']);

    DB::transaction(function () use ($ledger, $a, $b) {
        $ledger->record($a->savingsAccount, SavingKind::Pokok, SavingsTransactionType::Deposit, 100000, null, 'Pokok');
        $ledger->record($a->savingsAccount, SavingKind::Wajib, SavingsTransactionType::Deposit, 50000, null, 'Wajib');
        $ledger->record($a->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, 25000, null, 'Sukarela');
        $ledger->record($b->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, 40000, null, 'Salah catat');
    });
    app(SavingsService::class)->reverse(SavingsTransaction::query()->where('description', 'Salah catat')->sole(), 'Koreksi uji');

    $response = $this->get('/api/v1/exports/usipa/savings?period=2026-12')->assertOk()->assertDownload('usipa-simpanan-2026-12.xlsx');
    $rows = usipaSheets($response)['Template Import Simpanan'];

    expect($rows[0])->toBe(UsipaExportService::SAVINGS_HEADERS)
        ->and($rows[1])->toBe(['13', 'Bambang', '110300130906800114', 'SERKA', 'Pensiun', 100000, 50000, 25000, '2026-12-15'])
        ->and($rows)->toHaveCount(2);

    // Periode lalu: tanggal = akhir bulan; setoran 30 Nov 23.59 WIB masuk November.
    $rows = csvRows($this->get('/api/v1/exports/usipa/savings?period=2026-11&format=csv')->assertOk()->assertDownload('usipa-simpanan-2026-11.csv'));
    expect($rows[1])->toBe(['', 'Dodi Tanpa Setoran Desember', '301', 'SERKA', 'Aktif', '0', '0', '70000', '2026-11-30'])
        ->and($rows)->toHaveCount(2);

    expect(AuditLog::query()->where('action', UsipaExportService::SAVINGS_ACTION)->latest('id')->firstOrFail()->new_values)
        ->toEqual(['period' => '2026-11', 'format' => 'csv', 'rows' => 1]);
});

it('berkas pinjaman mengikuti dua sheet template USIPA', function () {
    $member = usipaMember('199104082025211044', ['name' => 'Achmad Setio', 'usipa_customer_id' => '611']);
    $unregistered = usipaMember('77', ['name' => 'Belum Di USIPA', 'rank_id' => null]);
    // Simpanan Rp 1.000.000 → plafon 5 × = Rp 5.000.000.
    DB::transaction(fn () => app(SavingsLedger::class)->record($member->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, 1000000, null, 'Uji'));
    $loan = disbursedLoan($member, 5000000, 12);
    disbursedLoan($unregistered, 500000, 6);
    $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/loans/{$loan->id}/installments/pay")->assertCreated();

    $response = $this->get('/api/v1/exports/usipa/loans?period=2026-12')->assertOk()->assertDownload('usipa-pinjaman-2026-12.xlsx');
    $sheets = usipaSheets($response);
    $input = $sheets['Input Pinjaman & Angsuran'];
    $loan->refresh();

    expect(array_keys($sheets))->toBe(['Input Pinjaman & Angsuran', 'Data Anggota'])
        ->and($input[0][0])->toBe('TEMPLATE IMPORT PINJAMAN & REKAP ANGSURAN (PUSKOPAD)')
        ->and($input[3])->toBe(UsipaExportService::LOAN_HEADERS)
        ->and($input[4])->toBe([
            '199104082025211044 - Achmad Setio (SERKA) [ID: 611]', 'Achmad Setio', '199104082025211044', 'SERKA',
            '2026-12-15', 5000000, 12, 1, 600000, 1, 5000000 - $loan->principal_paid, 600000 - $loan->interest_paid,
            50000, 0, 'Potong Pencairan', 0, 4950000, 'Potong Gaji (PG)',
        ])
        ->and($input[5][0])->toBe('77 - Belum Di USIPA ()')
        ->and($input)->toHaveCount(6);

    expect($sheets['Data Anggota'][0])->toBe(UsipaExportService::LOAN_MEMBER_HEADERS)
        ->and($sheets['Data Anggota'][1])->toBe([1, '611', 'Achmad Setio', '199104082025211044', 'SERKA', 'RS Tk.II dr. Soepraoen', 'aktif', '199104082025211044 - Achmad Setio (SERKA) [ID: 611]'])
        ->and($sheets['Data Anggota'][2])->toBe([2, '', 'Belum Di USIPA', '77', '', 'RS Tk.II dr. Soepraoen', 'aktif', '77 - Belum Di USIPA ()']);

    // Pinjaman periode lain tidak ikut.
    expect(usipaSheets($this->get('/api/v1/exports/usipa/loans?period=2026-11')->assertOk())['Input Pinjaman & Angsuran'])->toHaveCount(4);
    expect(AuditLog::query()->where('action', UsipaExportService::LOANS_ACTION)->count())->toBe(2);
});

it('teks berawalan sama dengan tidak menjadi rumus di berkas Excel', function () {
    usipaMember('500', ['name' => '=HYPERLINK("http://contoh")']);

    $response = $this->get('/api/v1/exports/usipa/loans?period=2026-12')->assertOk();
    $xml = (string) file_get_contents('zip://'.$response->baseResponse->getFile()->getPathname().'#xl/worksheets/sheet2.xml');

    expect($xml)->not->toContain('<f>')
        ->and(usipaSheets($response)['Data Anggota'][1][2])->toBe('=HYPERLINK("http://contoh")');
});

it('memvalidasi parameter berkas USIPA', function (string $url, array $errors) {
    $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors($errors);
})->with([
    'anggota bukan csv' => ['/api/v1/exports/usipa/members?format=xlsx', ['format']],
    'tanggal since salah' => ['/api/v1/exports/usipa/members?since=15-12-2026', ['since']],
    'simpanan tanpa periode' => ['/api/v1/exports/usipa/savings', ['period']],
    'simpanan format pdf' => ['/api/v1/exports/usipa/savings?period=2026-12&format=pdf', ['format']],
    'pinjaman periode salah' => ['/api/v1/exports/usipa/loans?period=2026-13', ['period']],
    'pinjaman csv' => ['/api/v1/exports/usipa/loans?period=2026-12&format=csv', ['format']],
]);

it('hanya admin yang dapat mengunduh berkas USIPA', function (Role $role) {
    $this->actingAs(userWithRole($role));

    $this->getJson('/api/v1/exports/usipa/members')->assertForbidden();
    $this->getJson('/api/v1/exports/usipa/savings?period=2026-12')->assertForbidden();
    $this->getJson('/api/v1/exports/usipa/loans?period=2026-12')->assertForbidden();
    expect(AuditLog::query()->where('action', 'like', 'usipa_export.%')->exists())->toBeFalse();
})->with([Role::Kasir, Role::Anggota]);
