<?php

use App\Enums\PayTokenStatus;
use App\Enums\Role;
use App\Models\Sale;
use App\Models\WalletPayToken;
use App\Models\WalletTransaction;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

/**
 * @param  list<list<string>>  $argsPerProcess
 * @return list<array{ok: int, rejected: int, code: string|null}>
 */
function runWalletProcesses(array $argsPerProcess): array
{
    $connection = config('database.connections.mysql');
    $env = [
        'APP_ENV' => 'testing',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => $connection['host'],
        'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $connection['database'],
        'DB_USERNAME' => $connection['username'],
        'DB_PASSWORD' => (string) $connection['password'],
    ];
    $script = base_path('tests/Concurrency/scripts/wallet_operations.php');

    $results = Process::pool(function (Pool $pool) use ($argsPerProcess, $env, $script) {
        foreach ($argsPerProcess as $i => $args) {
            $pool->as("proses-{$i}")->env($env)->command([PHP_BINARY, $script, ...$args]);
        }
    })->start()->wait();

    $outputs = [];
    foreach ($results as $name => $result) {
        expect($result->successful())->toBeTrue("{$name} gagal: ".$result->errorOutput());
        $outputs[] = json_decode($result->output(), true);
    }

    return $outputs;
}

it('kasir yang menebus kode yang sama bersamaan hanya satu yang berhasil', function () {
    $member = memberWithBalance(50000);
    $token = WalletPayToken::create(['code' => '123456789012', 'member_id' => $member->id, 'status' => PayTokenStatus::Active, 'expires_at' => now()->addMinute()]);
    $kasir = array_map(fn () => userWithRole(Role::Kasir), range(1, 4));
    foreach ($kasir as $user) {
        openShiftFor($user, 0);
    }

    $outputs = runWalletProcesses(array_map(fn ($user) => ['claim', $token->code, (string) $user->id], $kasir));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(3)
        ->and($token->fresh()?->status)->toBe(PayTokenStatus::Claimed);
});

it('anggota berbeda yang membuat kode bayar bersamaan semuanya berhasil', function () {
    $members = array_map(fn () => memberWithBalance(50000)->id, range(1, 48));
    $start = (string) (microtime(true) + 6);

    // Tiap proses memegang anggota yang berselang-seling agar indeks yang disentuh saling bersebelahan.
    $args = array_map(fn (int $i) => ['issue', implode(',', array_filter($members, fn (int $key) => $key % 8 === $i, ARRAY_FILTER_USE_KEY)), $start], range(0, 7));

    expect(array_sum(array_column(runWalletProcesses($args), 'ok')))->toBe(48)
        ->and(WalletPayToken::query()->where('status', PayTokenStatus::Active->value)->count())->toBe(48);
});

it('satu anggota yang membuat kode bayar bersamaan hanya punya satu kode aktif', function () {
    $member = memberWithBalance(50000);
    $start = (string) (microtime(true) + 6);

    $outputs = runWalletProcesses(array_fill(0, 6, ['issue', (string) $member->id, $start]));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(6)
        ->and(WalletPayToken::query()->where('status', PayTokenStatus::Active->value)->count())->toBe(1)
        ->and(WalletPayToken::query()->where('status', PayTokenStatus::Cancelled->value)->count())->toBe(5);
});

it('pembayaran saldo bersamaan tidak membuat saldo negatif atau terpotong ganda', function () {
    $member = memberWithBalance(30000);
    $product = productWithStock(10, ['selling_price' => 20000]);

    $args = [];
    foreach (range(1, 3) as $i) {
        $kasir = userWithRole(Role::Kasir);
        $shift = openShiftFor($kasir, 0);
        // Kode-kode ini disiapkan langsung agar ketiganya sah bersamaan (alur nyata membatalkan kode lama).
        $token = WalletPayToken::create([
            'code' => sprintf('%012d', $i),
            'member_id' => $member->id,
            'status' => PayTokenStatus::Claimed,
            'expires_at' => now()->addMinute(),
            'claimed_by' => $kasir->id,
            'cash_shift_id' => $shift->id,
            'claimed_at' => now(),
            'claim_expires_at' => now()->addMinutes(5),
            'claimed_amount' => 20000,
        ]);
        $args[] = ['pay', (string) $token->id, (string) $kasir->id, (string) $product->id, '20000'];
    }

    $outputs = runWalletProcesses($args);

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(2)
        ->and($member->wallet->fresh()?->balance)->toBe(10000)
        ->and(WalletTransaction::query()->where('type', 'purchase')->count())->toBe(1)
        ->and(Sale::query()->count())->toBe(1)
        ->and($product->fresh()?->stock_on_hand)->toBe(9);

    $this->artisan('wallet:check')->assertSuccessful();
    $this->artisan('stock:check')->assertSuccessful();
});
