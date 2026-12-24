<?php

use App\Models\Member;
use Database\Seeders\LoadTestSeeder;

it('menolak berjalan di luar database uji beban', function () {
    expect(fn () => $this->seed(LoadTestSeeder::class))->toThrow(RuntimeException::class, 'koperasi_load')
        ->and(Member::query()->count())->toBe(0);
});

it('menolak database uji beban bila lingkungan, port, atau gateway tidak sesuai', function (array $override) {
    app()->detectEnvironment(fn () => 'load');
    config([
        'database.connections.mysql.database' => LoadTestSeeder::DATABASE,
        'database.connections.mysql.host' => '127.0.0.1',
        'database.connections.mysql.port' => LoadTestSeeder::PORT,
        'koperasi.payments.gateway' => 'fake',
    ]);
    LoadTestSeeder::assertLoadDatabase();

    config($override);
    LoadTestSeeder::assertLoadDatabase();
})->with([
    'host lain' => [['database.connections.mysql.host' => '10.10.10.7']],
    'port lain' => [['database.connections.mysql.port' => 3306]],
    'database lain' => [['database.connections.mysql.database' => 'koperasi']],
    'gateway asli' => [['koperasi.payments.gateway' => 'midtrans']],
])->throws(RuntimeException::class);
