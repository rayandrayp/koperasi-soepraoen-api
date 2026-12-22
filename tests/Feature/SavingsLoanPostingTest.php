<?php

use App\Enums\DisbursementMethod;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\SavingsLoanPosting;
use App\Models\SavingsTransaction;
use App\Models\WalletTransaction;
use App\Services\LoanCalculator;
use App\Services\LoanService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    $this->admin = userWithRole(Role::Admin);
});

/**
 * Pinjaman Rp 1.200.000 / 12 bulan yang sudah dicairkan: angsuran Rp 100.000 + bunga Rp 12.000.
 */
function postingLoanFor(Member $member): Loan
{
    $service = app(LoanService::class);
    [$loan] = $service->apply($member, 1200000, 12, 'Uji potong gaji', (string) Str::uuid());

    return $service->approve($loan, DisbursementMethod::Transfer, null, test()->admin);
}

/**
 * @param  list<list<string|int>>  $rows
 */
function realizationCsv(array $rows, string $delimiter = ';'): string
{
    $lines = [implode($delimiter, ['periode', 'no_anggota', 'nama', 'total_potong', 'terpotong', 'keterangan'])];
    foreach ($rows as $row) {
        $lines[] = implode($delimiter, $row);
    }

    return "\xEF\xBB\xBF".implode("\n", $lines)."\n";
}

function createPosting(string $period = '2026-12'): TestResponse
{
    return test()->postJson('/api/v1/savings-loan-postings', ['period' => $period]);
}

function uploadRealization(int $id, string $csv): TestResponse
{
    return test()->post("/api/v1/savings-loan-postings/{$id}/realization", [
        'file' => UploadedFile::fake()->createWithContent('realisasi.csv', $csv),
    ], ['Accept' => 'application/json']);
}

function postPosting(int $id, int $controlTotal, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->postJson("/api/v1/savings-loan-postings/{$id}/post", ['control_total' => $controlTotal]);
}

/**
 * @return list<list<string>>
 */
function postingCsvRows(TestResponse $response): array
{
    $body = (string) $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
    expect(str_starts_with($body, "\u{FEFF}"))->toBeTrue();

    return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), preg_split('/\r?\n/', trim(substr($body, 3))) ?: []);
}

function wajibOf(Member $member): int
{
    return $member->savingsAccount->refresh()->balance_wajib;
}

it('mencocokkan realisasi per anggota dan memposting sekali per periode', function () {
    $a = memberWithSavings(1000000);
    $b = memberWithSavings(1000000);
    $c = memberWithSavings(0);
    $d = memberWithSavings(0);
    $e = memberWithSavings(1000000);
    $f = memberWithSavings(0);
    $loanA = postingLoanFor($a);
    $loanB = postingLoanFor($b);
    $loanE = postingLoanFor($e);
    $this->actingAs($this->admin);

    $this->getJson('/api/v1/savings-loan-postings/next')
        ->assertOk()
        ->assertJsonPath('data.period', '2026-12')
        ->assertJsonPath('data.can_create', true)
        ->assertJsonPath('data.open_posting', null);

    $id = createPosting()
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.deduction.member_count', 6)
        ->assertJsonPath('data.deduction.installment_count', 3)
        ->assertJsonPath('data.deduction.wajib_total', 300000)
        ->assertJsonPath('data.deduction.installment_total', 336000)
        ->assertJsonPath('data.deduction.total', 636000)
        ->assertJsonPath('data.realization', null)
        ->json('data.id');

    $list = postingCsvRows($this->get("/api/v1/savings-loan-postings/{$id}/deduction-list.csv")->assertOk());
    expect($list[0])->toBe(['periode', 'no_anggota', 'nama', 'unit_kerja', 'simpanan_wajib', 'angsuran', 'kredit_belanja', 'total_potong'])
        ->and(collect($list)->firstWhere(1, $a->member_number))->toBe(['2026-12', $a->member_number, $a->name, $a->workUnit->name, '50000', '112000', '0', '162000']);

    // Daftar dibuat tetapi belum diposting: tidak ada yang berubah.
    postPosting($id, 0)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');

    $csv = realizationCsv([
        ['2026-12', $a->member_number, $a->name, 162000, 162000, ''],
        ['2026-12', $b->member_number, $b->name, 162000, 50000, 'Gaji tidak mencukupi'],
        ['2026-12', strtolower($c->member_number), $c->name, 50000, '50.000', ''],
        ['12/2026', $e->member_number, $e->name, 162000, 0, 'Cuti di luar tanggungan'],
        ['2026-12', $f->member_number, $f->name, 50000, 30000, ''],
        ['2026-12', 'SPR-0099', 'Rahmat Hidayat', 350000, 350000, ''],
        ['2026-12', $c->member_number, $c->name, 50000, 50000, ''],
        ['2026-11', $a->member_number, $a->name, 1, 1, ''],
        ['2026-12', $a->member_number, $a->name, 162000, 'abc', ''],
    ]);

    uploadRealization($id, $csv)
        ->assertOk()
        ->assertJsonPath('data.status', 'reconciled')
        ->assertJsonPath('data.realization.total_deducted', 692001)
        ->assertJsonPath('data.realization.wajib', 150000)
        ->assertJsonPath('data.realization.installments', 112000)
        ->assertJsonPath('data.realization.unallocated', 430001)
        ->assertJsonPath('data.realization.failed_member_count', 4)
        ->assertJsonPath('data.realization.issue_count', 4);

    // Belum ada yang dicatat sebelum posting.
    expect(wajibOf($a))->toBe(0)->and($loanA->refresh()->principal_paid)->toBe(0);

    $items = collect($this->getJson("/api/v1/savings-loan-postings/{$id}/items?per_page=100")->assertOk()->json('data'))
        ->keyBy('member.member_number');
    expect($items[$a->member_number]['status'])->toBe('full')
        ->and($items[$a->member_number]['installments'][0]['outcome'])->toBe('paid')
        ->and($items[$b->member_number]['status'])->toBe('partial')
        ->and($items[$b->member_number]['installments'][0]['failure_reason'])->toBe('Gaji tidak mencukupi')
        ->and($items[$c->member_number]['status'])->toBe('full')
        ->and($items[$d->member_number]['status'])->toBe('missing')
        ->and($items[$d->member_number]['deducted'])->toBeNull()
        ->and($items[$e->member_number]['status'])->toBe('failed')
        ->and($items[$e->member_number]['installments'][0]['failure_reason'])->toBe('Tidak terpotong: cuti di luar tanggungan')
        ->and($items[$f->member_number]['status'])->toBe('mismatch')
        ->and($items[$f->member_number]['unallocated'])->toBe(30000);

    $this->getJson("/api/v1/savings-loan-postings/{$id}/items?status=partial")->assertJsonCount(1, 'data');
    $this->getJson("/api/v1/savings-loan-postings/{$id}/items?has_installments=1")->assertJsonCount(3, 'data');

    expect(collect($this->getJson("/api/v1/savings-loan-postings/{$id}/issues")->assertOk()->json('data'))->pluck('issue')->all())
        ->toBe(['unknown_member', 'duplicate', 'period_mismatch', 'invalid_amount']);

    $followUp = postingCsvRows($this->get("/api/v1/savings-loan-postings/{$id}/follow-up.csv")->assertOk());
    expect(count($followUp))->toBe(1 + 4 + 4);

    postPosting($id, 692000)->assertUnprocessable()->assertJsonPath('code', 'RECONCILIATION_MISMATCH');
    expect(SavingsLoanPosting::query()->findOrFail($id)->status->value)->toBe('reconciled');

    postPosting($id, 692001, 'posting-2026-12')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'false')
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.control_total', 692001);

    // Simpanan wajib dicatat untuk anggota yang terpotong; tidak untuk yang gagal, tidak ada, atau nominal tidak sesuai.
    expect([wajibOf($a), wajibOf($b), wajibOf($c), wajibOf($d), wajibOf($e), wajibOf($f)])->toBe([50000, 50000, 50000, 0, 0, 0]);
    $transaction = SavingsTransaction::query()->where('kind', 'wajib')->firstOrFail();
    expect($transaction->type->value)->toBe('deposit')
        ->and($transaction->description)->toBe('Simpanan wajib Desember 2026 (potong gaji)')
        ->and($transaction->reference_type)->toBe('savings_loan_posting')
        ->and($transaction->number)->toBeNull();
    $this->getJson("/api/v1/members/{$a->id}/savings/transactions?kind=wajib")
        ->assertJsonPath('data.0.period', '2026-12')
        ->assertJsonPath('data.0.number', null);

    // Angsuran A lunas lewat potong gaji; angsuran B dan E gagal potong dan langsung menjadi tunggakan.
    expect($loanA->refresh()->principal_paid)->toBe(100000)->and($loanA->interest_paid)->toBe(12000);
    $payment = LoanPayment::query()->where('loan_id', $loanA->id)->sole();
    expect($payment->type->value)->toBe('payroll_deduction')
        ->and($payment->description)->toBe('Potong gaji Desember 2026 (angsuran ke-1)');

    $this->getJson("/api/v1/loans/{$loanA->id}")
        ->assertJsonPath('data.installments.0.paid_via', 'payroll')
        ->assertJsonPath('data.overdue_count', 0);
    $this->getJson("/api/v1/loans/{$loanB->id}")
        ->assertJsonPath('data.overdue_count', 1)
        ->assertJsonPath('data.installments.0.is_overdue', true)
        ->assertJsonPath('data.installments.0.deduction_failure', 'Gaji tidak mencukupi')
        ->assertJsonPath('data.installments.1.is_overdue', false);
    expect(LoanInstallment::query()->where('loan_id', $loanE->id)->where('number', 1)->value('deduction_failure'))
        ->toBe('Tidak terpotong: cuti di luar tanggungan');

    $this->getJson('/api/v1/loans?overdue=1')->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/savings-loans/summary')
        ->assertJsonPath('data.loans.overdue_loan_count', 2)
        ->assertJsonPath('data.loans.overdue_amount', 224000)
        ->assertJsonPath('data.posting.last_posted_period', '2026-12')
        ->assertJsonPath('data.posting.next_period', '2027-01')
        ->assertJsonPath('data.posting.current_posted', true);

    // Pelunasan B: sisa pokok + bunga tunggakan Desember + bunga 1 angsuran berikutnya (Januari).
    $this->getJson("/api/v1/loans/{$loanB->id}/payoff-quote")
        ->assertJsonPath('data.principal', 1200000)
        ->assertJsonPath('data.interest', 24000);

    // Anggota melihat alasan gagal potong di aplikasinya.
    $this->actingAs($b->user);
    $this->getJson("/api/v1/me/loans/{$loanB->id}")->assertJsonPath('data.installments.0.deduction_failure', 'Gaji tidak mencukupi');
    $this->actingAs($this->admin);

    // Pengulangan dan posting kedua tidak menggandakan apa pun.
    postPosting($id, 692001, 'posting-2026-12')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    postPosting($id, 1, 'posting-2026-12')->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    postPosting($id, 692001)->assertConflict()->assertJsonPath('code', 'IMPORT_ALREADY_COMMITTED');
    uploadRealization($id, $csv)->assertConflict()->assertJsonPath('code', 'IMPORT_ALREADY_COMMITTED');
    createPosting('2026-12')->assertConflict()->assertJsonPath('code', 'PERIOD_ALREADY_POSTED');
    expect(SavingsTransaction::query()->where('kind', 'wajib')->count())->toBe(3)
        ->and(LoanPayment::query()->where('type', 'payroll_deduction')->count())->toBe(1);

    // Periode berikutnya baru dapat diproses saat bulannya tiba.
    $this->getJson('/api/v1/savings-loan-postings/next')->assertJsonPath('data.period', '2027-01')->assertJsonPath('data.can_create', false);
    createPosting('2027-01')->assertUnprocessable()->assertJsonPath('code', 'PERIOD_NOT_OPEN');

    // Saldo belanja tidak tersentuh.
    expect(WalletTransaction::query()->count())->toBe(0);
    expect(AuditLog::query()->where('action', 'savings_loan_posting.posted')->exists())->toBeTrue();
    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('menjadwalkan pinjaman baru setelah periode yang daftar potongannya sudah dibuat', function () {
    $member = memberWithSavings(1000000);
    $this->actingAs($this->admin);

    $first = createPosting()->assertCreated()->json('data.id');

    // Pinjaman yang dicairkan setelah daftar dikirim ke keuangan mulai bulan berikutnya.
    $loan = postingLoanFor($member);
    expect($loan->installments()->orderBy('number')->value('period'))->toBe('2027-01');

    // Membuat ulang membatalkan daftar lama.
    $second = createPosting()->assertCreated()->assertJsonPath('data.deduction.installment_count', 0)->json('data.id');
    expect(SavingsLoanPosting::query()->findOrFail($first)->status->value)->toBe('cancelled');
    $this->getJson('/api/v1/savings-loan-postings/next')->assertJsonPath('data.open_posting.id', $second);

    $this->postJson("/api/v1/savings-loan-postings/{$second}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/savings-loan-postings/{$second}/cancel")->assertConflict()->assertJsonPath('code', 'IMPORT_CANCELLED');
    $this->getJson('/api/v1/savings-loan-postings')->assertOk()->assertJsonCount(2, 'data');
});

it('menampilkan periode angsuran pertama sebelum dan sesudah pinjaman disetujui', function () {
    $member = memberWithSavings(1000000);
    $other = memberWithSavings(1000000);
    $this->actingAs($this->admin);
    $service = app(LoanService::class);
    [$submitted] = $service->apply($member, 1200000, 12, 'Uji periode', (string) Str::uuid());
    [$rejected] = $service->apply($other, 1200000, 12, 'Uji periode', (string) Str::uuid());
    $this->postJson("/api/v1/loans/{$rejected->id}/reject", ['reason' => 'Simpanan belum cukup'])->assertOk();

    $this->getJson("/api/v1/loans/{$submitted->id}")->assertJsonPath('data.first_installment_period', '2026-12');
    $this->getJson("/api/v1/loans/{$rejected->id}")->assertJsonPath('data.first_installment_period', null);

    // Daftar potongan bulan berjalan sudah dibuat: pengajuan yang disetujui sekarang mulai bulan berikutnya.
    createPosting()->assertCreated();
    $this->getJson('/api/v1/loans?status=submitted')->assertJsonPath('data.0.first_installment_period', '2027-01');

    $this->postJson("/api/v1/loans/{$submitted->id}/approve", ['disbursement_method' => 'transfer'])
        ->assertOk()
        ->assertJsonPath('data.first_installment_period', '2027-01')
        ->assertJsonPath('data.installments.0.period', '2027-01');
});

it('menolak posting bila angsuran sudah dibayar tunai sejak realisasi diunggah', function () {
    $member = memberWithSavings(1000000);
    $loan = postingLoanFor($member);
    $this->actingAs($this->admin);

    $id = createPosting()->json('data.id');
    $csv = realizationCsv([['2026-12', $member->member_number, $member->name, 162000, 162000, '']]);
    uploadRealization($id, $csv)->assertOk()->assertJsonPath('data.realization.installments', 112000);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/loans/{$loan->id}/installments/pay")->assertCreated();

    postPosting($id, 162000)->assertConflict()->assertJsonPath('code', 'IMPORT_STALE');
    expect(wajibOf($member))->toBe(0)
        ->and(SavingsLoanPosting::query()->findOrFail($id)->status->value)->toBe('reconciled');

    // Unggah ulang: angsuran yang sudah dibayar dilewati dan nominalnya menunggu klarifikasi.
    uploadRealization($id, $csv)
        ->assertOk()
        ->assertJsonPath('data.realization.wajib', 50000)
        ->assertJsonPath('data.realization.installments', 0)
        ->assertJsonPath('data.realization.unallocated', 112000);
    $this->getJson("/api/v1/savings-loan-postings/{$id}/items")->assertJsonPath('data.0.installments.0.outcome', 'skipped');

    postPosting($id, 162000)->assertOk();
    expect(wajibOf($member))->toBe(50000)
        ->and($loan->refresh()->principal_paid)->toBe(100000)
        ->and(LoanPayment::query()->where('loan_id', $loan->id)->count())->toBe(1);
    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('memposting periode berurutan mulai periode awal dan memasukkan angsuran anggota nonaktif tanpa simpanan wajib', function () {
    config(['koperasi.savings_loan.posting_start_period' => '2026-11']);
    $active = memberWithSavings(0);
    $inactive = memberWithSavings(1000000);
    $loan = postingLoanFor($inactive);
    $inactive->update(['status' => 'inactive']);
    // Seperti pinjaman hasil migrasi: angsuran pertama di periode lalu (November).
    $loan->installments()->get()->each(fn (LoanInstallment $installment) => $installment->update([
        'period' => LoanCalculator::addMonths($installment->period, -1),
    ]));
    $this->actingAs($this->admin);

    $this->getJson('/api/v1/savings-loan-postings/next')->assertJsonPath('data.period', '2026-11');
    createPosting('2026-12')->assertUnprocessable()->assertJsonPath('code', 'PERIOD_NOT_OPEN');

    $id = createPosting('2026-11')
        ->assertCreated()
        ->assertJsonPath('data.deduction.member_count', 2)
        ->assertJsonPath('data.deduction.wajib_total', 50000)
        ->assertJsonPath('data.deduction.installment_total', 112000)
        ->json('data.id');

    $items = collect($this->getJson("/api/v1/savings-loan-postings/{$id}/items")->json('data'))->keyBy('member.id');
    expect($items[$inactive->id]['wajib_amount'])->toBe(0)
        ->and($items[$inactive->id]['installment_amount'])->toBe(112000)
        ->and($items[$active->id]['wajib_amount'])->toBe(50000);

    uploadRealization($id, realizationCsv([
        ['2026-11', $active->member_number, '', 50000, 50000, ''],
        ['2026-11', $inactive->member_number, '', 112000, 112000, ''],
    ]))->assertOk()->assertJsonPath('data.realization.failed_member_count', 0);
    postPosting($id, 162000)->assertOk();

    expect($loan->refresh()->principal_paid)->toBe(100000)->and(wajibOf($inactive))->toBe(0);
    $this->getJson('/api/v1/savings-loan-postings/next')->assertJsonPath('data.period', '2026-12')->assertJsonPath('data.can_create', true);
});

it('hanya admin yang mengelola potong gaji simpan pinjam', function () {
    $member = memberWithSavings(0);
    $this->actingAs($this->admin);
    $id = createPosting()->json('data.id');

    foreach ([userWithRole(Role::Kasir), $member->user] as $user) {
        $this->actingAs($user);
        $this->getJson('/api/v1/savings-loan-postings/next')->assertForbidden();
        $this->getJson('/api/v1/savings-loan-postings')->assertForbidden();
        createPosting()->assertForbidden();
        $this->getJson("/api/v1/savings-loan-postings/{$id}/items")->assertForbidden();
        $this->get("/api/v1/savings-loan-postings/{$id}/deduction-list.csv", ['Accept' => 'application/json'])->assertForbidden();
        uploadRealization($id, realizationCsv([]))->assertForbidden();
        postPosting($id, 0)->assertForbidden();
    }
});

it('mengunduh daftar potongan dan realisasi tindak lanjut sebagai Excel, PDF, atau CSV', function () {
    $a = memberWithSavings(1000000);
    postingLoanFor($a);
    $this->actingAs($this->admin);
    $id = createPosting()->assertCreated()->json('data.id');

    $response = $this->get("/api/v1/savings-loan-postings/{$id}/deduction-list?format=xlsx")
        ->assertOk()
        ->assertDownload('Daftar Potongan Gaji Simpan Pinjam 2026-12.xlsx');
    $reader = new Reader;
    $reader->open($response->baseResponse->getFile()->getPathname());
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }
    $reader->close();
    // Kolom pertama Excel = No urut.
    expect(array_slice(collect($rows)->firstWhere(1, $a->member_number), 1))->toBe([$a->member_number, $a->name, $a->workUnit->name, 50000, 112000, 0, 162000])
        ->and(collect($rows)->firstWhere(0, 'TOTAL KESELURUHAN'))->not->toBeNull()
        ->and(collect($rows)->flatten()->contains('Pengurus Koperasi,'))->toBeTrue();

    $this->get("/api/v1/savings-loan-postings/{$id}/deduction-list?format=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/api/v1/savings-loan-postings/{$id}/follow-up?format=pdf")->assertOk()->assertDownload('Realisasi Potong Gaji Perlu Tindak Lanjut 2026-12.pdf');

    // CSV lewat rute baru sama dengan berkas .csv lama.
    expect(csvRows($this->get("/api/v1/savings-loan-postings/{$id}/deduction-list?format=csv")->assertOk()))
        ->toBe(postingCsvRows($this->get("/api/v1/savings-loan-postings/{$id}/deduction-list.csv")->assertOk()));

    $this->getJson("/api/v1/savings-loan-postings/{$id}/deduction-list")->assertUnprocessable()->assertJsonValidationErrors('format');
});
