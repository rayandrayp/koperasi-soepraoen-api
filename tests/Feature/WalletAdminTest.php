<?php

use App\Enums\Role;
use App\Enums\WalletTransactionType;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\WorkUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2026-12-10 03:00:00');
    $this->admin = userWithRole(Role::Admin);
    $this->member = memberWithBalance(20000);
    $this->actingAs($this->admin);
});

function adjustWallet(Member $member, int $amount, string $reason, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->postJson("/api/v1/members/{$member->id}/wallet/adjustments", compact('amount', 'reason'));
}

it('setiap anggota baru otomatis punya dompet kosong', function () {
    $id = $this->postJson('/api/v1/members', [
        'member_number' => '51001', 'name' => 'Anggota Baru', 'work_unit_id' => WorkUnit::factory()->create()->id, 'joined_at' => '2025-01-01', 'salary_deduction_amount' => 0,
    ])->assertCreated()->json('data.id');

    $this->getJson("/api/v1/members/{$id}/wallet")
        ->assertOk()
        ->assertJsonPath('data.balance', 0)
        ->assertJsonPath('data.pin.is_set', false);
});

it('menyesuaikan saldo dengan alasan, idempoten, dan tercatat di audit', function () {
    adjustWallet($this->member, 15000, 'Koreksi transaksi sistem lama', 'penyesuaian-1')
        ->assertCreated()
        ->assertJsonPath('data.type', 'adjustment')
        ->assertJsonPath('data.balance_after', 35000)
        ->assertJsonPath('data.description', 'Koreksi transaksi sistem lama');

    adjustWallet($this->member, 15000, 'Koreksi transaksi sistem lama', 'penyesuaian-1')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.balance_after', 35000);

    adjustWallet($this->member, 1, 'Koreksi transaksi sistem lama', 'penyesuaian-1')
        ->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    adjustWallet($this->member, -35001, 'Koreksi kelebihan saldo')
        ->assertConflict()->assertJsonPath('code', 'WALLET_INSUFFICIENT');

    adjustWallet($this->member, -5000, 'Koreksi kelebihan saldo')->assertJsonPath('data.balance_after', 30000);
    adjustWallet($this->member, 0, 'Nol')->assertUnprocessable()->assertJsonValidationErrors(['amount', 'reason']);
    $this->flushHeaders()->postJson("/api/v1/members/{$this->member->id}/wallet/adjustments", ['amount' => 1, 'reason' => 'Tanpa key'])
        ->assertUnprocessable()->assertJsonValidationErrors(['Idempotency-Key']);

    $log = AuditLog::query()->where('action', 'wallet.adjusted')->orderBy('id')->first();
    expect(AuditLog::query()->where('action', 'wallet.adjusted')->count())->toBe(2)
        ->and($log?->auditable_id)->toBe($this->member->id)
        ->and($log?->old_values)->toEqual(['balance' => 20000])
        ->and($log?->new_values)->toMatchArray(['balance' => 35000, 'amount' => 15000, 'reason' => 'Koreksi transaksi sistem lama']);

    $this->getJson("/api/v1/members/{$this->member->id}/wallet/transactions?type=adjustment&sort=created_at")
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.2.amount', -5000);
});

it('mereset PIN anggota dengan audit', function () {
    $this->postJson("/api/v1/members/{$this->member->id}/wallet/reset-pin")
        ->assertOk()
        ->assertJsonPath('data.pin.is_set', false);

    expect(AuditLog::query()->where('action', 'wallet.pin_reset')->sole()->auditable_id)->toBe($this->member->id);

    $this->actingAs($this->member->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])
        ->assertUnprocessable()->assertJsonPath('code', 'PIN_NOT_SET');
});

it('merekonsiliasi total saldo dengan ledger', function () {
    memberWithBalance(30000);
    adjustWallet($this->member, -2000, 'Koreksi kelebihan saldo');

    $this->getJson('/api/v1/wallets/reconciliation?date=2026-12-10')
        ->assertOk()
        ->assertJsonPath('data.total_balance', 48000)
        ->assertJsonPath('data.total_ledger', 48000)
        ->assertJsonPath('data.difference', 0)
        ->assertJsonPath('data.mismatched_wallets', [])
        ->assertJsonPath('data.day_totals.adjustment', 48000)
        ->assertJsonPath('data.day_totals.purchase', 0);

    $this->artisan('wallet:check')->assertSuccessful();

    // Cache yang dirusak langsung di database terdeteksi.
    DB::table('wallets')->where('member_id', $this->member->id)->update(['balance' => 1]);
    $this->getJson('/api/v1/wallets/reconciliation')->assertJsonPath('data.mismatched_wallets.0.member_id', $this->member->id);
    $this->artisan('wallet:check')->assertFailed();
});

it('hanya admin yang mengelola saldo anggota', function () {
    foreach ([userWithRole(Role::Kasir), $this->member->user] as $user) {
        $this->actingAs($user);
        $this->getJson("/api/v1/members/{$this->member->id}/wallet")->assertForbidden();
        adjustWallet($this->member, 1000, 'Coba tambah saldo')->assertForbidden();
        $this->postJson("/api/v1/members/{$this->member->id}/wallet/reset-pin")->assertForbidden();
        $this->getJson('/api/v1/wallets/reconciliation')->assertForbidden();
    }
});

it('tidak menyediakan jalur top-up tunai/online atau penarikan saldo', function () {
    // Satu-satunya jalur top-up: potong gaji bulanan oleh admin.
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())
        ->reject(fn (string $uri) => str_starts_with($uri, 'api/v1/salary-topups'))
        ->all();

    foreach ($uris as $uri) {
        expect($uri)->not->toMatch('/top-?up|withdraw|cash-?out|tarik|cairkan|deposit/i');
    }

    expect(array_map(fn (WalletTransactionType $type) => $type->value, WalletTransactionType::cases()))
        ->toBe(['opening_balance', 'topup_salary', 'purchase', 'refund', 'adjustment']);

    // Mutasi saldo hanya ditulis oleh WalletLedger.
    $writers = collect(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS))))
        ->map(fn (SplFileInfo $file) => $file->getPathname())
        ->filter(fn (string $file) => str_ends_with($file, '.php') && str_contains((string) file_get_contents($file), 'WalletTransaction::create'))
        ->map(fn (string $file) => basename($file))
        ->unique()
        ->values()
        ->all();

    expect($writers)->toBe(['WalletLedger.php']);

    $topupWriters = collect(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS))))
        ->map(fn (SplFileInfo $file) => $file->getPathname())
        ->filter(fn (string $file) => str_ends_with($file, '.php') && str_contains((string) file_get_contents($file), 'WalletTransactionType::TopupSalary'))
        ->map(fn (string $file) => basename($file))
        ->values()
        ->all();

    expect($topupWriters)->toBe(['SalaryTopupService.php']);
});
