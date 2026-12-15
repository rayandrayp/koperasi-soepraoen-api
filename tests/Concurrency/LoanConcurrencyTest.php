<?php

use App\Enums\DisbursementMethod;
use App\Enums\Role;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\SavingsTransaction;
use App\Services\LoanService;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

/**
 * @param  list<list<string>>  $argsPerProcess
 * @return list<array{ok: int, rejected: int, code: string|null}>
 */
function runLoanProcesses(array $argsPerProcess): array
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
    $script = base_path('tests/Concurrency/scripts/loan_operations.php');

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

it('pengajuan bersamaan dari anggota yang sama hanya membuat satu pinjaman', function () {
    $member = memberWithSavings(1000000);

    $outputs = runLoanProcesses(array_map(fn (int $i) => ['apply', (string) $member->id, "pengajuan-{$i}"], range(1, 4)));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(3)
        ->and(Loan::query()->where('member_id', $member->id)->count())->toBe(1);
});

it('pembayaran angsuran bersamaan tidak melebihi pokok pinjaman', function () {
    $admin = userWithRole(Role::Admin);
    $member = memberWithSavings(1000000);
    [$loan] = app(LoanService::class)->apply($member, 1000000, 6, 'Uji konkurensi', 'pengajuan-uji-1');
    app(LoanService::class)->approve($loan, DisbursementMethod::Cash, null, $admin);

    // 8 pembayaran bersamaan untuk 6 angsuran: tepat 6 berhasil, sisanya ditolak karena pinjaman sudah lunas.
    $outputs = runLoanProcesses(array_map(fn (int $i) => ['pay', (string) $loan->id, (string) $admin->id, "bayar-{$i}"], range(1, 8)));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(6)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(2)
        ->and(LoanPayment::query()->where('loan_id', $loan->id)->count())->toBe(6)
        ->and($loan->refresh()->principal_paid)->toBe(1000000)
        ->and($loan->status->value)->toBe('paid_off');

    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('setoran sukarela bersamaan mendapat nomor bukti yang berbeda dan berurutan', function () {
    $admin = userWithRole(Role::Admin);
    $members = [memberWithSavings(0), memberWithSavings(0)];

    $outputs = runLoanProcesses(array_map(
        fn (int $i) => ['deposit', (string) $members[$i % 2]->id, (string) $admin->id, "setoran-{$i}"],
        range(1, 6),
    ));

    $numbers = SavingsTransaction::query()->whereNotNull('number')->orderBy('number')->pluck('number')->all();
    $prefix = 'SKR-'.now((string) config('koperasi.timezone'))->format('Ymd');

    expect(array_sum(array_column($outputs, 'ok')))->toBe(6)
        ->and($numbers)->toBe(array_map(fn (int $i) => sprintf('%s-%04d', $prefix, $i), range(1, 6)));
});
