<?php

use App\Enums\Role;
use App\Enums\SalaryTopupStatus;
use App\Models\SalaryTopupBatch;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\SalaryTopupService;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

/**
 * @param  list<list<string>>  $argsPerProcess
 * @return list<array{ok: int, rejected: int, code: string|null}>
 */
function runTopupProcesses(array $argsPerProcess): array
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
    $script = base_path('tests/Concurrency/scripts/salary_topup_operations.php');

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

/**
 * @param  list<string>  $memberNumbers
 */
function draftTopup(User $admin, array $memberNumbers): SalaryTopupBatch
{
    $csv = "periode,no_anggota,nama,unit_kerja,nominal_potong\n".implode('', array_map(fn (string $number) => "2026-12,{$number},,,100000\n", $memberNumbers));

    return app(SalaryTopupService::class)->create('2026-12', null, UploadedFile::fake()->createWithContent('gaji.csv', $csv), $admin);
}

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    $this->admin = userWithRole(Role::Admin);
    $this->members = collect(range(1, 5))->map(fn () => memberWithBalance(0, null));
});

it('konfirmasi bersamaan untuk batch yang sama hanya mengkredit sekali', function () {
    $batch = draftTopup($this->admin, $this->members->pluck('member_number')->all());

    $outputs = runTopupProcesses(array_map(fn (int $i) => [(string) $batch->id, (string) $this->admin->id, '500000', "kunci-sama-{$i}"], range(1, 3)));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(2)
        ->and(WalletTransaction::query()->where('type', 'topup_salary')->count())->toBe(5)
        ->and((int) WalletTransaction::query()->where('type', 'topup_salary')->sum('amount'))->toBe(500000);
});

it('dua batch utama periode yang sama dikonfirmasi bersamaan: hanya satu yang berhasil', function () {
    $numbers = $this->members->pluck('member_number')->all();
    $first = draftTopup($this->admin, $numbers);
    // Unggahan kedua membatalkan draft pertama; kembalikan ke draft untuk mensimulasikan dua draft yang bersaing.
    $second = draftTopup($this->admin, $numbers);
    SalaryTopupBatch::query()->whereKey($first->id)->update(['status' => SalaryTopupStatus::Draft->value, 'cancelled_at' => null]);

    $outputs = runTopupProcesses([
        [(string) $first->id, (string) $this->admin->id, '500000', 'kunci-pertama'],
        [(string) $second->id, (string) $this->admin->id, '500000', 'kunci-kedua'],
    ]);

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_column($outputs, 'code'))->toContain('PERIOD_ALREADY_CONFIRMED')
        ->and(WalletTransaction::query()->where('type', 'topup_salary')->count())->toBe(5)
        ->and(SalaryTopupBatch::query()->where('status', 'confirmed')->count())->toBe(1);

    foreach ($this->members as $member) {
        expect($member->wallet->refresh()->balance)->toBe(100000);
    }
});
