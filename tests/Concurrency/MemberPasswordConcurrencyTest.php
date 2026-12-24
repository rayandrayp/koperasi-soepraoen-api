<?php

use App\Models\Member;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;

it('dua admin yang menerbitkan password bersamaan tidak menghasilkan dua slip untuk satu anggota', function () {
    $members = Member::factory()->count(12)->create();
    $members->each(fn (Member $member) => $member->user->forceFill(['password' => null, 'must_change_password' => true])->save());

    $connection = config('database.connections.mysql');
    $env = [
        'APP_ENV' => 'testing',
        'BCRYPT_ROUNDS' => '10',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => $connection['host'],
        'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $connection['database'],
        'DB_USERNAME' => $connection['username'],
        'DB_PASSWORD' => (string) $connection['password'],
    ];
    $command = [PHP_BINARY, base_path('tests/Concurrency/scripts/issue_passwords.php'), ...$members->map(fn (Member $member) => (string) $member->id)->all()];

    $results = Process::pool(function (Pool $pool) use ($command, $env) {
        foreach (range(1, 3) as $worker) {
            $pool->as("admin-{$worker}")->env($env)->command($command);
        }
    })->start()->wait();

    $slips = [];
    foreach ($results as $name => $result) {
        expect($result->successful())->toBeTrue("{$name} gagal: ".$result->errorOutput());
        foreach (json_decode($result->output(), true) as $memberId => $password) {
            $slips[$memberId][] = $password;
        }
    }

    expect($slips)->toHaveCount(12);
    foreach ($members as $member) {
        expect($slips[$member->id])->toHaveCount(1)
            ->and(Hash::check($slips[$member->id][0], (string) $member->user->refresh()->password))->toBeTrue();
    }
});
