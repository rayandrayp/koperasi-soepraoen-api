<?php

use App\Enums\Role;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Sale;
use App\Services\StockReservations;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

/**
 * @param  list<list<string>>  $argsPerProcess
 * @return list<array{ok: int, rejected: int, code: string|null}>
 */
function runOrderProcesses(array $argsPerProcess): array
{
    $connection = config('database.connections.mysql');
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => $connection['host'],
        'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $connection['database'],
        'DB_USERNAME' => $connection['username'],
        'DB_PASSWORD' => (string) $connection['password'],
    ];
    $script = base_path('tests/Concurrency/scripts/order_operations.php');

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

it('stok terakhir yang dipesan bersamaan hanya didapat satu anggota', function () {
    $product = productWithStock(1, ['selling_price' => 10000, 'is_online' => true]);
    $members = collect(range(1, 4))->map(fn () => memberWithBalance(0, null));

    $outputs = runOrderProcesses($members->map(fn ($m) => ['checkout', (string) $m->id, (string) $product->id, '1'])->values()->all());

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(3)
        ->and(Order::query()->count())->toBe(1)
        ->and(app(StockReservations::class)->reservedFor([$product->id])[$product->id] ?? 0)->toBe(1);
});

it('checkout dan penjualan kasir yang berebut stok tidak melebihi stok fisik', function () {
    $product = productWithStock(3, ['selling_price' => 10000, 'is_online' => true]);
    $members = collect(range(1, 2))->map(fn () => memberWithBalance(0, null));
    $cashiers = collect(range(1, 2))->map(function () {
        $kasir = userWithRole(Role::Kasir);
        openShiftFor($kasir, 0);

        return $kasir;
    });

    $outputs = runOrderProcesses([
        ['checkout', (string) $members[0]->id, (string) $product->id, '2'],
        ['sale', (string) $cashiers[0]->id, (string) $product->id, '2', '20000'],
        ['checkout', (string) $members[1]->id, (string) $product->id, '2'],
        ['sale', (string) $cashiers[1]->id, (string) $product->id, '2', '20000'],
    ]);

    $sold = (int) Sale::query()->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')->sum('sale_items.quantity');
    $reserved = (int) OrderItem::query()->sum('quantity');

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(3)
        ->and($sold + $reserved)->toBe(2)
        ->and($product->fresh()?->stock_on_hand)->toBe(3 - $sold);
});
