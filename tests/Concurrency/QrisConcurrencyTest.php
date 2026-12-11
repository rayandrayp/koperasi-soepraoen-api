<?php

use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\Payment;
use App\Models\PaymentNotification;
use App\Models\Sale;
use App\Models\User;
use App\Payments\FakeGateway;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;

/**
 * @param  list<list<string>>  $argsPerProcess
 * @return list<array{ok: int, rejected: int, code: string|null}>
 */
function runQrisProcesses(array $argsPerProcess): array
{
    $connection = config('database.connections.mysql');
    $env = [
        'APP_ENV' => 'testing',
        'CACHE_STORE' => 'database',
        'PAYMENT_GATEWAY' => 'fake',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => $connection['host'],
        'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $connection['database'],
        'DB_USERNAME' => $connection['username'],
        'DB_PASSWORD' => (string) $connection['password'],
    ];
    $script = base_path('tests/Concurrency/scripts/qris_operations.php');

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

function qrisPayment(User $cashier, CashShift $shift, PaymentStatus $status, int $amount): Payment
{
    return Payment::create([
        'order_id' => 'QRS-UJI-'.$cashier->id.'-'.$status->value,
        'provider' => 'fake',
        'payable_type' => $shift->getMorphClass(),
        'payable_id' => $shift->id,
        'user_id' => $cashier->id,
        'amount' => $amount,
        'status' => $status,
        'expires_at' => now()->addMinutes(15),
        'paid_at' => $status === PaymentStatus::Paid ? now() : null,
        'idempotency_key' => 'kunci-'.$status->value,
    ]);
}

it('satu pembayaran QRIS yang dipakai bersamaan hanya menghasilkan satu penjualan', function () {
    $kasir = userWithRole(Role::Kasir);
    $shift = openShiftFor($kasir, 0);
    $product = productWithStock(10, ['selling_price' => 15000]);
    $payment = qrisPayment($kasir, $shift, PaymentStatus::Paid, 15000);

    $outputs = runQrisProcesses(array_fill(0, 3, ['sale', (string) $payment->id, (string) $kasir->id, (string) $product->id, '15000']));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(2)
        ->and(Sale::query()->count())->toBe(1)
        ->and($payment->fresh()?->sale_id)->toBe(Sale::query()->sole()->id)
        ->and($product->fresh()?->stock_on_hand)->toBe(9);
});

it('notifikasi pelunasan bersamaan hanya mengubah status sekali', function () {
    $kasir = userWithRole(Role::Kasir);
    $shift = openShiftFor($kasir, 0);
    $payment = qrisPayment($kasir, $shift, PaymentStatus::Pending, 20000);

    $gateway = new FakeGateway(Cache::store('database'));
    $gateway->createQris($payment->order_id, 20000, $payment->expires_at);
    $gateway->simulate($payment->order_id, PaymentStatus::Paid);
    // Pembayaran sudah ditutup lokal: pelunasan terlambat tercatat di audit, sehingga jumlah transisi terlihat.
    $payment->update(['status' => PaymentStatus::Expired, 'closed_at' => now()]);

    $outputs = runQrisProcesses(array_fill(0, 4, ['notify', $payment->order_id]));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(4)
        ->and($payment->fresh()?->status)->toBe(PaymentStatus::Paid)
        ->and(AuditLog::query()->where('action', 'payment.late_settlement')->count())->toBe(1)
        ->and(PaymentNotification::query()->where('result', 'applied')->count())->toBe(1)
        ->and(PaymentNotification::query()->where('result', 'no_change')->count())->toBe(3);
});
