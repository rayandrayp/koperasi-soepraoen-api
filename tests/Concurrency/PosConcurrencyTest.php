<?php

use App\Enums\Role;
use App\Models\Sale;
use App\Models\StockMovement;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

/**
 * Menjalankan satu proses pos_operations.php per kasir secara bersamaan.
 *
 * @param  list<list<string>>  $argsPerProcess
 * @return list<array{ok: int, insufficient: int, replayed: int}>
 */
function runPosProcesses(array $argsPerProcess): array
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
    $script = base_path('tests/Concurrency/scripts/pos_operations.php');

    $results = Process::pool(function (Pool $pool) use ($argsPerProcess, $env, $script) {
        foreach ($argsPerProcess as $i => $args) {
            $pool->as("kasir-{$i}")->env($env)->command([PHP_BINARY, $script, 'sell', ...$args]);
        }
    })->start()->wait();

    $outputs = [];
    foreach ($results as $name => $result) {
        expect($result->successful())->toBeTrue("{$name} gagal: ".$result->errorOutput());
        $outputs[] = json_decode($result->output(), true);
    }

    return $outputs;
}

it('stok terakhir yang diperebutkan beberapa kasir tidak pernah negatif dan nomor struk tetap berurutan', function () {
    $product = productWithStock(12, ['selling_price' => 5000]);
    $kasir = array_map(fn () => userWithRole(Role::Kasir), range(1, 3));
    foreach ($kasir as $user) {
        openShiftFor($user, 0);
    }

    $outputs = runPosProcesses(array_map(
        fn ($user) => [(string) $product->id, (string) $user->id, '6', '5000'],
        $kasir,
    ));

    $prefix = 'TRX-'.now('Asia/Jakarta')->format('Ymd');
    $numbers = Sale::query()->orderBy('number')->pluck('number')->all();

    expect(array_sum(array_column($outputs, 'ok')))->toBe(12)
        ->and(array_sum(array_column($outputs, 'insufficient')))->toBe(6)
        ->and($product->fresh()?->stock_on_hand)->toBe(0)
        ->and(StockMovement::query()->where('product_id', $product->id)->min('stock_after'))->toBe(0)
        ->and($numbers)->toBe(array_map(fn (int $i) => sprintf('%s-%04d', $prefix, $i), range(1, 12)));

    $this->artisan('stock:check')->assertSuccessful();
});

it('permintaan bersamaan dengan Idempotency-Key yang sama hanya membuat satu penjualan', function () {
    $product = productWithStock(10, ['selling_price' => 5000]);
    $kasir = userWithRole(Role::Kasir);
    openShiftFor($kasir, 0);

    $outputs = runPosProcesses(array_map(
        fn () => [(string) $product->id, (string) $kasir->id, '2', '5000', 'kunci-bersama-1'],
        range(1, 3),
    ));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'replayed')))->toBe(5)
        ->and(Sale::query()->count())->toBe(1)
        ->and($product->fresh()?->stock_on_hand)->toBe(9);
});
