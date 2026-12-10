<?php

use App\Models\Member;
use App\Models\WorkUnit;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * Test ini memakai proses PHP sungguhan yang berjalan bersamaan, sehingga data harus
 * benar-benar di-commit (DatabaseMigrations, bukan transaksi RefreshDatabase).
 */

it('nomor anggota tetap unik dan berurutan saat dibuat dari dua proses bersamaan', function () {
    $workUnit = WorkUnit::factory()->create();
    $script = base_path('tests/Concurrency/scripts/create_members.php');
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

    $results = Process::pool(function (Pool $pool) use ($script, $workUnit, $env) {
        foreach (range(1, 3) as $i) {
            $pool->as("proses-{$i}")->env($env)->command([PHP_BINARY, $script, (string) $workUnit->id, '15']);
        }
    })->start()->wait();

    foreach ($results as $name => $result) {
        expect($result->successful())->toBeTrue("{$name} gagal: ".$result->errorOutput());
    }

    $numbers = Member::query()->orderBy('member_number')->pluck('member_number')->all();
    $expected = array_map(fn (int $i) => sprintf('SPR-%04d', $i), range(1, 45));

    expect($numbers)->toBe($expected)
        ->and((int) DB::table('sequences')->where('name', 'member_number')->value('value'))->toBe(45);
});
