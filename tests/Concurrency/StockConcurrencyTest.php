<?php

use App\Enums\Role;
use App\Enums\StockAdjustmentReason;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\StockAdjustmentService;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

/**
 * Menjalankan beberapa proses stock_operations.php bersamaan.
 *
 * @param  list<string>  $args
 * @return list<array{ok: int, insufficient: int}>
 */
function runStockProcesses(int $count, array $args): array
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
    $script = base_path('tests/Concurrency/scripts/stock_operations.php');

    $results = Process::pool(function (Pool $pool) use ($count, $args, $env, $script) {
        foreach (range(1, $count) as $i) {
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

it('stok terakhir yang diperebutkan beberapa proses tidak pernah menjadi negatif', function () {
    $user = userWithRole(Role::Admin);
    $product = Product::factory()->create();
    app(StockAdjustmentService::class)->adjust($product, 10, StockAdjustmentReason::Correction, 'Stok awal', $user);

    $outputs = runStockProcesses(3, ['take', (string) $product->id, (string) $user->id, '6']);

    expect(array_sum(array_column($outputs, 'ok')))->toBe(10)
        ->and(array_sum(array_column($outputs, 'insufficient')))->toBe(8)
        ->and($product->fresh()?->stock_on_hand)->toBe(0)
        ->and((int) StockMovement::query()->where('product_id', $product->id)->sum('quantity'))->toBe(0)
        ->and(StockMovement::query()->where('product_id', $product->id)->min('stock_after'))->toBe(0);

    $this->artisan('stock:check')->assertSuccessful();
});

it('nomor pembelian harian tetap unik dan berurutan dari beberapa proses bersamaan', function () {
    $user = userWithRole(Role::Admin);
    $product = Product::factory()->create();
    $supplier = Supplier::factory()->create();

    runStockProcesses(3, ['purchase', (string) $product->id, (string) $user->id, '10', (string) $supplier->id]);

    $prefix = 'PB-'.now('Asia/Jakarta')->format('Ymd');
    $numbers = Purchase::query()->orderBy('number')->pluck('number')->all();

    expect($numbers)->toBe(array_map(fn (int $i) => sprintf('%s-%04d', $prefix, $i), range(1, 30)))
        ->and($product->fresh()?->stock_on_hand)->toBe(30);
});
