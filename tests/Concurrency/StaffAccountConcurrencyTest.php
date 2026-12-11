<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

it('dua admin yang saling menonaktifkan bersamaan tetap menyisakan satu admin aktif', function () {
    $a = userWithRole(Role::Admin, ['username' => 'admin.a']);
    $b = userWithRole(Role::Admin, ['username' => 'admin.b']);

    $script = base_path('tests/Concurrency/scripts/deactivate_admin.php');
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

    $results = Process::pool(function (Pool $pool) use ($script, $a, $b, $env) {
        $pool->as('a-menonaktifkan-b')->env($env)->command([PHP_BINARY, $script, (string) $b->id, (string) $a->id]);
        $pool->as('b-menonaktifkan-a')->env($env)->command([PHP_BINARY, $script, (string) $a->id, (string) $b->id]);
    })->start()->wait();

    $ok = 0;
    $rejected = 0;
    foreach ($results as $name => $result) {
        expect($result->successful())->toBeTrue("{$name} gagal: ".$result->errorOutput());
        $outcome = json_decode($result->output(), true);
        $ok += $outcome['ok'];
        $rejected += $outcome['rejected'];
    }

    expect($ok)->toBe(1)
        ->and($rejected)->toBe(1)
        ->and(User::role('admin')->where('is_active', true)->count())->toBe(1);
});
