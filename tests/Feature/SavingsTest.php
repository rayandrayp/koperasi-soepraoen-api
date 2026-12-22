<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\SavingsTransaction;
use App\Models\WalletTransaction;
use App\Models\WorkUnit;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    $this->admin = userWithRole(Role::Admin);
});

function deposit(Member $member, int $amount, string $key, ?string $note = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key)
        ->postJson("/api/v1/members/{$member->id}/savings/sukarela", array_filter(['amount' => $amount, 'note' => $note]));
}

it('mencatat simpanan pokok saat admin mendaftarkan anggota baru', function () {
    config(['koperasi.savings_loan.principal_amount' => 150000]);
    $this->actingAs($this->admin);

    $id = $this->postJson('/api/v1/members', [
        'member_number' => '41001',
        'name' => 'Dewi Lestari',
        'work_unit_id' => WorkUnit::factory()->create()->id,
        'joined_at' => '2026-12-01',
        'salary_deduction_amount' => 0,
    ])->assertCreated()->json('data.id');

    $this->getJson("/api/v1/members/{$id}/savings")
        ->assertOk()
        ->assertJsonPath('data.balances.pokok', 150000)
        ->assertJsonPath('data.total', 150000)
        ->assertJsonPath('data.loan_eligibility.eligible', true);

    $this->getJson("/api/v1/members/{$id}/savings/transactions")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.kind', 'pokok')
        ->assertJsonPath('data.0.type', 'deposit')
        ->assertJsonPath('data.0.description', 'Simpanan pokok (pendaftaran anggota)');

    // Saldo belanja tidak tersentuh.
    expect(WalletTransaction::query()->count())->toBe(0);
});

it('tidak mencatat simpanan pokok bila nominal di konfigurasi 0', function () {
    config(['koperasi.savings_loan.principal_amount' => 0]);
    $this->actingAs($this->admin);

    $this->postJson('/api/v1/members', [
        'member_number' => '41002',
        'name' => 'Dewi Lestari',
        'work_unit_id' => WorkUnit::factory()->create()->id,
        'joined_at' => '2026-12-01',
        'salary_deduction_amount' => 0,
    ])->assertCreated();

    expect(SavingsTransaction::query()->count())->toBe(0);
});

it('admin menyetor simpanan sukarela secara idempoten dan tercatat di audit', function () {
    $member = memberWithSavings(0);
    $this->actingAs($this->admin);

    deposit($member, 250000, 'setor-00001')
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'false')
        ->assertJsonPath('data.kind', 'sukarela')
        ->assertJsonPath('data.amount', 250000)
        ->assertJsonPath('data.balance_after', 250000)
        ->assertJsonPath('data.description', 'Setoran tunai di kantor koperasi')
        ->assertJsonPath('data.number', 'SKR-20261211-0001')
        ->assertJsonPath('data.period', null);

    deposit($member, 250000, 'setor-00001')->assertOk()->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.number', 'SKR-20261211-0001');
    deposit($member, 10000, 'setor-00003')->assertCreated()->assertJsonPath('data.number', 'SKR-20261211-0002');
    $this->travelTo('2026-12-11 18:00:00'); // 12 Desember 01.00 WIB: urutan baru
    deposit($member, 10000, 'setor-00004')->assertCreated()->assertJsonPath('data.number', 'SKR-20261212-0001');
    $this->getJson("/api/v1/members/{$member->id}/savings/transactions")
        ->assertJsonPath('data.0.number', 'SKR-20261212-0001')
        ->assertJsonPath('data.2.number', 'SKR-20261211-0001');
    deposit($member, 300000, 'setor-00001')->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    deposit($member, 0, 'setor-00002')->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    $this->flushHeaders();
    $this->postJson("/api/v1/members/{$member->id}/savings/sukarela", ['amount' => 1000])
        ->assertUnprocessable()->assertJsonValidationErrors(['Idempotency-Key']);

    expect($member->savingsAccount->refresh()->balance_sukarela)->toBe(270000)
        ->and(AuditLog::query()->where('action', 'savings.deposited')->count())->toBe(3);

    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('mengoreksi mutasi yang salah catat sekali saja', function () {
    $member = memberWithSavings(0);
    $this->actingAs($this->admin);
    $id = deposit($member, 500000, 'setor-salah-1')->json('data.id');

    $this->postJson("/api/v1/savings-transactions/{$id}/reverse", ['reason' => 'Salah nominal setoran'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'reversal')
        ->assertJsonPath('data.amount', -500000)
        ->assertJsonPath('data.balance_after', 0)
        ->assertJsonPath('data.reversed_transaction_id', $id);

    $this->postJson("/api/v1/savings-transactions/{$id}/reverse", ['reason' => 'Salah nominal setoran'])
        ->assertConflict()->assertJsonPath('code', 'SAVINGS_ALREADY_REVERSED');

    $reversalId = SavingsTransaction::query()->where('type', 'reversal')->value('id');
    $this->postJson("/api/v1/savings-transactions/{$reversalId}/reverse", ['reason' => 'Membalik koreksi'])
        ->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');

    $this->getJson("/api/v1/members/{$member->id}/savings/transactions?type=deposit")
        ->assertJsonPath('data.0.is_reversed', true);

    expect(AuditLog::query()->where('action', 'savings.reversed')->count())->toBe(1);
    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('tidak menyediakan jalur penarikan simpanan', function () {
    $paths = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->filter(fn (string $uri) => str_contains($uri, 'saving'));

    expect($paths->filter(fn (string $uri) => preg_match('/withdraw|tarik|penarikan/i', $uri) === 1))->toBeEmpty();
});

it('menampilkan simpanan milik anggota sendiri beserta kelayakan pinjaman', function () {
    $member = memberWithSavings(80000);
    memberWithSavings(500000);
    $this->actingAs($member->user);

    $this->getJson('/api/v1/me/savings')
        ->assertOk()
        ->assertJsonPath('data.member.id', $member->id)
        ->assertJsonPath('data.balances.sukarela', 80000)
        // 5 × Rp 80.000 = Rp 400.000, di bawah plafon dasar Rp 500.000 (AR-18).
        ->assertJsonPath('data.plafon', 500000)
        ->assertJsonPath('data.loan_eligibility.eligible', true)
        ->assertJsonPath('data.loan_eligibility.code', null)
        ->assertJsonPath('data.loan_eligibility.reason', null);

    $this->getJson('/api/v1/me/savings/transactions')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.is_reversed');
});

it('daftar dan ringkasan simpanan hanya untuk admin', function () {
    memberWithSavings(1000000, ['name' => 'Budi Santoso']);
    memberWithSavings(200000, ['name' => 'Siti Aminah']);

    $this->actingAs(userWithRole(Role::Kasir));
    $this->getJson('/api/v1/savings')->assertForbidden();
    $this->getJson('/api/v1/savings-loans/summary')->assertForbidden();

    $this->actingAs(memberWithSavings(0)->user);
    $this->getJson('/api/v1/savings')->assertForbidden();

    $this->actingAs($this->admin);
    $this->getJson('/api/v1/savings?q=budi')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.member.name', 'Budi Santoso')
        ->assertJsonPath('data.0.total', 1000000)
        ->assertJsonPath('data.0.plafon', 5000000)
        ->assertJsonMissingPath('data.0.loan_eligibility');

    $this->getJson('/api/v1/savings-loans/summary')
        ->assertOk()
        ->assertJsonPath('data.period', '2026-12')
        ->assertJsonPath('data.savings.sukarela', 1200000)
        ->assertJsonPath('data.savings.total', 1200000)
        ->assertJsonPath('data.loans.active_count', 0);
});
