<?php

use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Member;
use App\Models\WalletTransaction;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    $this->admin = userWithRole(Role::Admin);
    // Simpanan Rp 1.000.000 → plafon 5 × = Rp 5.000.000.
    $this->member = memberWithSavings(1000000);
});

function applyLoan(int $amount, int $tenor, ?string $key = null, string $purpose = 'Biaya pendidikan'): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->postJson('/api/v1/me/loans', ['amount' => $amount, 'tenor' => $tenor, 'purpose' => $purpose]);
}

function approvedLoan(Member $member, int $amount, int $tenor): Loan
{
    test()->actingAs($member->user);
    $id = applyLoan($amount, $tenor)->assertCreated()->json('data.id');
    test()->actingAs(test()->admin);
    test()->postJson("/api/v1/loans/{$id}/approve", ['disbursement_method' => 'transfer'])->assertOk();

    return Loan::query()->findOrFail($id);
}

function payInstallment(Loan $loan, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())->postJson("/api/v1/loans/{$loan->id}/installments/pay");
}

it('menampilkan aturan dari konfigurasi dan menghitung simulasi di server', function () {
    $this->actingAs($this->member->user);

    $this->getJson('/api/v1/loan-rules')
        ->assertOk()
        ->assertJsonPath('data.loan.interest_rate_bp', 100)
        ->assertJsonPath('data.loan.tenors', [6, 12, 18, 24, 36])
        ->assertJsonPath('data.savings.mandatory_monthly', 50000);

    $this->getJson('/api/v1/loan-simulation?amount=5000000&tenor=12')
        ->assertOk()
        ->assertExactJson(['data' => [
            'principal' => 416700,
            'interest' => 50000,
            'monthly' => 466700,
            'last_principal' => 416300,
            'total_interest' => 600000,
            'total_payment' => 5600000,
            'admin_fee' => 50000,
            'net_disbursed' => 4950000,
        ]]);

    $this->getJson('/api/v1/loan-simulation?amount=1&tenor=36')
        ->assertUnprocessable()->assertJsonValidationErrors(['amount']);

    // Angka aturan dapat diubah lewat konfigurasi tanpa mengubah kode.
    config(['koperasi.savings_loan.interest_rate_bp' => 150, 'koperasi.savings_loan.tenors' => [3, 6]]);
    $this->getJson('/api/v1/loan-rules')->assertJsonPath('data.loan.interest_rate_bp', 150)->assertJsonPath('data.loan.tenors', [3, 6]);
    $this->getJson('/api/v1/loan-simulation?amount=5000000&tenor=12')->assertJsonPath('data.interest', 75000);
});

it('anggota mengajukan pinjaman secara idempoten dalam batas plafon', function () {
    $this->actingAs($this->member->user);

    applyLoan(5000001, 12)->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    applyLoan(400000, 12)->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    applyLoan(5000000, 10)->assertUnprocessable()->assertJsonValidationErrors(['tenor']);

    applyLoan(5000000, 12, 'pengajuan-0001')
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'false')
        ->assertJsonPath('data.number', 'PJM-2612-001')
        ->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.interest_rate_bp', 100)
        ->assertJsonPath('data.admin_fee', 50000)
        ->assertJsonPath('data.net_disbursed', 4950000)
        ->assertJsonPath('data.monthly_installment', 466700)
        ->assertJsonPath('data.disbursement', null);

    applyLoan(5000000, 12, 'pengajuan-0001')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    applyLoan(4000000, 12, 'pengajuan-0001')->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    applyLoan(1000000, 6)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'LOAN_NOT_ELIGIBLE')
        ->assertJsonPath('message', 'Masih ada pengajuan yang menunggu persetujuan pengurus.');

    $this->getJson('/api/v1/me/savings')
        ->assertJsonPath('data.loan_eligibility.eligible', false)
        ->assertJsonPath('data.loan_eligibility.reason', 'Masih ada pengajuan yang menunggu persetujuan pengurus.');

    expect(Loan::query()->count())->toBe(1);
});

it('anggota baru tanpa simpanan atau bersimpanan Rp 50.000 boleh mengajukan sampai plafon dasar (AR-18)', function (int $savings) {
    $newcomer = memberWithSavings($savings);
    $this->actingAs($newcomer->user);

    $this->getJson('/api/v1/loan-rules')->assertJsonPath('data.loan.plafon_base', 500000);
    $this->getJson('/api/v1/me/savings')
        ->assertOk()
        ->assertJsonPath('data.total', $savings)
        ->assertJsonPath('data.plafon', 500000)
        ->assertJsonPath('data.loan_eligibility', ['eligible' => true, 'code' => null, 'reason' => null]);

    applyLoan(600000, 6)->assertUnprocessable()
        ->assertJsonValidationErrors(['amount'])
        ->assertJsonPath('errors.amount.0', 'Nominal harus antara Rp 500.000 dan plafon Rp 500.000.');
    applyLoan(400000, 6)->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    applyLoan(500000, 7)->assertUnprocessable()->assertJsonValidationErrors(['tenor']);
    applyLoan(500000, 6)->assertCreated()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.amount', 500000);

    // Syarat satu pinjaman per anggota tetap berlaku.
    applyLoan(500000, 6)->assertUnprocessable()->assertJsonPath('code', 'LOAN_NOT_ELIGIBLE')
        ->assertJsonPath('message', 'Masih ada pengajuan yang menunggu persetujuan pengurus.');
})->with(['simpanan Rp 0' => 0, 'simpanan Rp 50.000' => 50000]);

it('menghitung plafon dari plafon dasar atau simpanan, mana yang lebih besar, dan tetap dibatasi plafon maksimum', function () {
    config(['koperasi.savings_loan.plafon_base' => 3000000]);
    $newcomer = memberWithSavings(0);
    $rich = memberWithSavings(10000000);

    $this->actingAs($newcomer->user);
    $this->getJson('/api/v1/loan-rules')->assertJsonPath('data.loan.plafon_base', 3000000);
    $this->getJson('/api/v1/me/savings')->assertJsonPath('data.plafon', 3000000);
    applyLoan(3100000, 12)->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    applyLoan(3000000, 12)->assertCreated();

    $this->actingAs($this->member->user);
    // 5 × Rp 1.000.000 lebih besar dari plafon dasar.
    $this->getJson('/api/v1/me/savings')->assertJsonPath('data.plafon', 5000000);

    $this->actingAs($rich->user);
    // 5 × Rp 10.000.000 dibatasi plafon maksimum.
    $this->getJson('/api/v1/me/savings')->assertJsonPath('data.plafon', 25000000);

    // Plafon dasar di bawah pinjaman minimum dianggap sama dengan minimum.
    config(['koperasi.savings_loan.plafon_base' => 100000]);
    $this->getJson('/api/v1/loan-rules')->assertJsonPath('data.loan.plafon_base', 500000);
    $this->actingAs(memberWithSavings(0)->user);
    $this->getJson('/api/v1/me/savings')->assertJsonPath('data.plafon', 500000)->assertJsonPath('data.loan_eligibility.eligible', true);
});

it('menolak pengajuan dari anggota nonaktif dan nominal yang tidak dapat dibagi ke tenor', function () {
    $newcomer = memberWithSavings(0, ['status' => MemberStatus::Inactive]);
    $this->actingAs($newcomer->user);
    $this->getJson('/api/v1/me/savings')->assertJsonPath('data.loan_eligibility.eligible', false);
    applyLoan(500000, 6)->assertUnprocessable()->assertJsonPath('message', 'Hanya anggota aktif yang dapat mengajukan pinjaman.');

    // Pokok dibulatkan ke Rp 100.000: 6 × 100.000 menghabiskan Rp 500.000 sebelum angsuran terakhir.
    config(['koperasi.savings_loan.principal_rounding' => 100000]);
    $this->actingAs($this->member->user);
    applyLoan(500000, 6)->assertUnprocessable()->assertJsonPath('errors.amount.0', 'Nominal terlalu kecil untuk jangka waktu ini.');
});

it('admin menyetujui dan mencairkan pinjaman dengan bunga yang disalin saat pengajuan', function () {
    $this->actingAs($this->member->user);
    $id = applyLoan(5000000, 12)->json('data.id');
    $simulated = $this->getJson('/api/v1/loan-simulation?amount=5000000&tenor=12')->json('data.total_interest');
    expect($simulated)->toBe(600000);

    // Aturan berubah setelah pengajuan: pinjaman tetap memakai bunga saat diajukan.
    config(['koperasi.savings_loan.interest_rate_bp' => 200]);

    $this->actingAs($this->admin);
    $this->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.total_interest', $simulated);
    $this->postJson("/api/v1/loans/{$id}/approve", ['disbursement_method' => 'transfer', 'disbursement_reference' => 'TRF-0001'])
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.interest_rate_bp', 100)
        ->assertJsonPath('data.monthly_installment', 466700)
        ->assertJsonPath('data.remaining_principal', 5000000)
        ->assertJsonPath('data.remaining_total', 5600000)
        ->assertJsonPath('data.total_interest', 600000)
        ->assertJsonPath('data.next_installment', ['number' => 1, 'period' => '2026-12', 'amount' => 466700])
        ->assertJsonPath('data.disbursement.method', 'transfer')
        ->assertJsonPath('data.disbursement.reference', 'TRF-0001')
        ->assertJsonPath('data.decided_by.id', $this->admin->id)
        ->assertJsonCount(12, 'data.installments')
        ->assertJsonPath('data.installments.11.period', '2027-11')
        ->assertJsonPath('data.installments.11.principal', 416300);

    $this->postJson("/api/v1/loans/{$id}/approve", ['disbursement_method' => 'cash'])
        ->assertConflict()->assertJsonPath('code', 'LOAN_INVALID_STATUS');
    $this->postJson("/api/v1/loans/{$id}/reject", ['reason' => 'Terlambat ditolak'])
        ->assertConflict()->assertJsonPath('code', 'LOAN_INVALID_STATUS');

    expect(AuditLog::query()->where('action', 'loan.approved')->count())->toBe(1);

    // Pinjaman berjalan: pengajuan baru ditolak.
    $this->actingAs($this->member->user);
    applyLoan(1000000, 6)->assertJsonPath('message', 'Masih ada pinjaman berjalan. Pinjaman baru dapat diajukan setelah lunas.');
});

it('pengajuan yang ditolak membuka kesempatan mengajukan lagi', function () {
    $this->actingAs($this->member->user);
    $id = applyLoan(5000000, 12)->json('data.id');

    $this->actingAs($this->admin);
    $this->postJson("/api/v1/loans/{$id}/reject", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/loans/{$id}/reject", ['reason' => 'Nominal melebihi kemampuan bayar'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.reject_reason', 'Nominal melebihi kemampuan bayar');

    $this->actingAs($this->member->user);
    applyLoan(2000000, 6)->assertCreated()->assertJsonPath('data.number', 'PJM-2612-002');
});

it('menampilkan perkiraan angsuran per bulan untuk pengajuan dan pinjaman ditolak (AR-16)', function () {
    $this->actingAs($this->member->user);
    $simulated = $this->getJson('/api/v1/loan-simulation?amount=5000000&tenor=12')->assertOk()->json('data.monthly');
    expect($simulated)->toBe(466700);
    $id = applyLoan(5000000, 12)->assertCreated()->assertJsonPath('data.monthly_installment', $simulated)->json('data.id');

    // Aturan bunga berubah setelah pengajuan: perkiraan tetap memakai bunga yang disalin saat pengajuan.
    config(['koperasi.savings_loan.interest_rate_bp' => 200]);

    $this->actingAs($this->admin);
    $this->getJson('/api/v1/loans?status=submitted')->assertJsonPath('data.0.monthly_installment', $simulated);
    $this->postJson("/api/v1/loans/{$id}/approve", ['disbursement_method' => 'cash'])
        ->assertOk()
        ->assertJsonPath('data.monthly_installment', $simulated)
        ->assertJsonPath('data.next_installment.amount', $simulated);

    $other = memberWithSavings(1000000);
    $this->actingAs($other->user);
    $rejected = applyLoan(900000, 6)->assertCreated()->json('data.id');
    $this->actingAs($this->admin);
    $this->postJson("/api/v1/loans/{$rejected}/reject", ['reason' => 'Dana belum tersedia'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        // Diajukan setelah bunga naik ke 2%: 900000 / 6 + 18000.
        ->assertJsonPath('data.monthly_installment', 168000);
});

it('tidak mencairkan pinjaman anggota yang sudah nonaktif', function () {
    $this->actingAs($this->member->user);
    $id = applyLoan(1000000, 6)->json('data.id');
    $this->member->update(['status' => MemberStatus::Inactive]);

    $this->actingAs($this->admin);
    $this->postJson("/api/v1/loans/{$id}/approve", ['disbursement_method' => 'cash'])
        ->assertForbidden()->assertJsonPath('code', 'MEMBER_INACTIVE');
});

it('angsuran tunai melunasi pinjaman satu per satu sampai lunas', function () {
    $loan = approvedLoan($this->member, 600000, 6);

    payInstallment($loan, 'angsuran-0001')
        ->assertCreated()
        ->assertJsonPath('data.type', 'cash_installment')
        ->assertJsonPath('data.principal', 100000)
        ->assertJsonPath('data.interest', 6000)
        ->assertJsonPath('data.installment_numbers', [1]);
    payInstallment($loan, 'angsuran-0001')->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    foreach (range(2, 6) as $number) {
        payInstallment($loan)->assertCreated()->assertJsonPath('data.installment_numbers', [$number]);
    }

    $this->getJson("/api/v1/loans/{$loan->id}")
        ->assertJsonPath('data.status', 'paid_off')
        ->assertJsonPath('data.principal_paid', 600000)
        ->assertJsonPath('data.interest_paid', 36000)
        ->assertJsonPath('data.remaining_principal', 0)
        ->assertJsonPath('data.next_installment', null)
        ->assertJsonCount(6, 'data.payments');

    payInstallment($loan)->assertConflict()->assertJsonPath('code', 'LOAN_INVALID_STATUS');
    expect(AuditLog::query()->where('action', 'loan.installment_paid')->count())->toBe(6);
    $this->artisan('savings-loan:check')->assertSuccessful();

    // Setelah lunas, anggota boleh mengajukan lagi.
    $this->actingAs($this->member->user);
    applyLoan(1000000, 6)->assertCreated();
});

it('memfilter pinjaman menurut tanggal keputusan dan mengurutkan menurut tunggakan', function () {
    $big = approvedLoan($this->member, 5000000, 12);
    $small = approvedLoan(memberWithSavings(1000000), 1200000, 12);
    payInstallment($small)->assertCreated();
    payInstallment($small)->assertCreated();

    // Januari 2027: pengajuan anggota ketiga ditolak.
    $this->travelTo('2027-01-20 03:00:00');
    $this->actingAs(memberWithSavings(1000000)->user);
    $rejected = applyLoan(1000000, 6)->assertCreated()->json('data.id');
    $this->actingAs($this->admin);
    $this->postJson("/api/v1/loans/{$rejected}/reject", ['reason' => 'Dana belum tersedia'])->assertOk();

    $this->getJson('/api/v1/loans?decided_from=2027-01-01')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $rejected);
    $this->getJson('/api/v1/loans?decided_from=2026-12-11&sort=-decided_at')->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.id', $rejected)->assertJsonPath('data.2.id', $big->id);
    $this->getJson('/api/v1/loans?decided_from=11-12-2026')->assertUnprocessable()->assertJsonValidationErrors(['decided_from']);

    // Maret 2027: pinjaman besar menunggak Desember–Februari, pinjaman kecil hanya Februari.
    $this->travelTo('2027-03-05 03:00:00');
    $this->getJson('/api/v1/loans?status=active&sort=-overdue_amount')
        ->assertJsonPath('data.0.id', $big->id)->assertJsonPath('data.0.overdue_count', 3)
        ->assertJsonPath('data.1.id', $small->id)->assertJsonPath('data.1.overdue_count', 1);
    $this->getJson('/api/v1/loans?status=active&sort=overdue_amount')
        ->assertJsonPath('data.0.id', $small->id)->assertJsonPath('data.1.id', $big->id);
});

it('menandai tunggakan dan menghitung pelunasan dipercepat', function () {
    $loan = approvedLoan($this->member, 5000000, 12);
    payInstallment($loan)->assertCreated();

    // Maret 2027: angsuran Januari dan Februari menunggak; Maret adalah bulan berjalan.
    $this->travelTo('2027-03-05 03:00:00');

    $this->getJson('/api/v1/loans?overdue=1')->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.overdue_count', 2)
        ->assertJsonPath('data.0.overdue_amount', 933400);
    $this->getJson('/api/v1/savings-loans/summary')
        ->assertJsonPath('data.loans.active_count', 1)
        ->assertJsonPath('data.loans.outstanding_principal', 4583300)
        ->assertJsonPath('data.loans.due_this_period', 466700)
        ->assertJsonPath('data.loans.overdue_loan_count', 1)
        ->assertJsonPath('data.loans.overdue_amount', 933400);

    $this->getJson("/api/v1/loans/{$loan->id}/payoff-quote")
        ->assertOk()
        ->assertExactJson(['data' => [
            'principal' => 4583300,
            'interest' => 150000,
            'total' => 4733300,
            'waived_interest' => 400000,
            'installment_count' => 11,
        ]]);

    $this->withHeader('Idempotency-Key', 'lunas-salah-01')->postJson("/api/v1/loans/{$loan->id}/payoff", ['amount' => 4733299])
        ->assertConflict()->assertJsonPath('code', 'PAYMENT_TOTAL_MISMATCH');

    $this->withHeader('Idempotency-Key', 'lunas-00000001')->postJson("/api/v1/loans/{$loan->id}/payoff", ['amount' => 4733300])
        ->assertCreated()
        ->assertJsonPath('data.type', 'early_payoff')
        ->assertJsonPath('data.amount', 4733300)
        ->assertJsonPath('data.installment_numbers', range(2, 12));
    $this->withHeader('Idempotency-Key', 'lunas-00000001')->postJson("/api/v1/loans/{$loan->id}/payoff", ['amount' => 4733300])
        ->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    $loan->refresh();
    expect($loan->status->value)->toBe('paid_off')
        ->and($loan->principal_paid)->toBe(5000000)
        ->and($loan->interest_paid)->toBe(200000)
        ->and(LoanInstallment::query()->whereNull('paid_at')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'loan.paid_off_early')->count())->toBe(1);

    $this->getJson("/api/v1/loans/{$loan->id}/payoff-quote")->assertConflict()->assertJsonPath('code', 'LOAN_INVALID_STATUS');
    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('banyaknya bunga yang ditagih saat pelunasan mengikuti konfigurasi', function () {
    $loan = approvedLoan($this->member, 5000000, 12);

    config(['koperasi.savings_loan.early_payoff_interest_months' => 0]);
    $this->getJson("/api/v1/loans/{$loan->id}/payoff-quote")->assertJsonPath('data.interest', 0)->assertJsonPath('data.waived_interest', 600000);

    config(['koperasi.savings_loan.early_payoff_interest_months' => 3]);
    $this->getJson("/api/v1/loans/{$loan->id}/payoff-quote")->assertJsonPath('data.interest', 150000)->assertJsonPath('data.total', 5150000);
});

it('membatasi akses pinjaman per peran dan pemilik', function () {
    $loan = approvedLoan($this->member, 1000000, 6);
    $other = memberWithSavings(1000000);

    $this->actingAs($other->user);
    $this->getJson("/api/v1/me/loans/{$loan->id}")->assertNotFound();
    $this->getJson('/api/v1/me/loans')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/loans')->assertForbidden();
    $this->postJson("/api/v1/loans/{$loan->id}/approve", ['disbursement_method' => 'cash'])->assertForbidden();

    $this->actingAs(userWithRole(Role::Kasir));
    $this->getJson('/api/v1/loans')->assertForbidden();
    payInstallment($loan)->assertForbidden();
    applyLoan(1000000, 6)->assertForbidden();

    $this->actingAs($this->member->user);
    $this->getJson("/api/v1/me/loans/{$loan->id}")
        ->assertOk()
        ->assertJsonCount(6, 'data.installments')
        ->assertJsonCount(0, 'data.payments');
    $this->getJson('/api/v1/me/loans?status=active')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/me/loans?status=paid_off,rejected')->assertJsonCount(0, 'data');
});

it('admin mencari pinjaman berdasarkan nomor, nama, dan status', function () {
    approvedLoan($this->member, 1000000, 6);
    $other = memberWithSavings(1000000, ['name' => 'Siti Aminah']);
    $this->actingAs($other->user);
    applyLoan(500000, 6)->assertCreated();

    $this->actingAs($this->admin);
    $this->getJson('/api/v1/loans?status=submitted')->assertJsonCount(1, 'data')->assertJsonPath('data.0.member.name', 'Siti Aminah');
    $this->getJson('/api/v1/loans?q=siti')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/loans?q=PJM-2612-001')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'active');
    $this->getJson('/api/v1/loans?status=unknown')->assertUnprocessable();
    $this->getJson('/api/v1/savings-loans/summary')->assertJsonPath('data.loans.pending_count', 1);
});

it('simpan pinjam tidak pernah menyentuh saldo belanja', function () {
    $member = memberWithBalance(250000, null);
    $this->actingAs($this->admin);
    $this->withHeader('Idempotency-Key', 'setor-dompet-01')->postJson("/api/v1/members/{$member->id}/savings/sukarela", ['amount' => 1000000])->assertCreated();
    $this->flushHeaders();

    $loan = approvedLoan($member->refresh(), 1000000, 6);
    payInstallment($loan)->assertCreated();

    expect($member->wallet->refresh()->balance)->toBe(250000)
        ->and(WalletTransaction::query()->count())->toBe(1);
    $this->artisan('wallet:check')->assertSuccessful();
});
