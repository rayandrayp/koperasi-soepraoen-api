<?php

use App\Models\Member;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\ProductionGuard;
use Database\Seeders\DemoSeeder;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

it('menambahkan header keamanan pada respons API', function () {
    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('memberi X-Request-Id pada respons dan konteks log', function () {
    $generated = $this->getJson('/api/v1/health')->assertOk()->headers->get('X-Request-Id');
    expect($generated)->toMatch('/^[0-9a-f-]{36}$/');

    Route::middleware('api')->get('/api/v1/_uji-log', fn () => tap(response()->noContent(), fn () => Log::info('uji')));
    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->context;
    });

    $this->getJson('/api/v1/_uji-log', ['X-Request-Id' => 'proxy-abc-12345'])->assertHeader('X-Request-Id', 'proxy-abc-12345');
    expect($logged)->toBe([['request_id' => 'proxy-abc-12345']]);

    $injected = $this->getJson('/api/v1/health', ['X-Request-Id' => "bad\nid"])->headers->get('X-Request-Id');
    expect($injected)->not->toBe("bad\nid")->toMatch('/^[0-9a-f-]{36}$/');
});

it('mendeteksi konfigurasi production yang tidak aman', function () {
    $unsafe = new Repository([
        'app' => ['debug' => true, 'key' => '', 'url' => 'http://koperasi.test'],
        'koperasi' => ['payments' => ['gateway' => 'fake'], 'bridging' => ['environment' => 'sandbox'], 'api_docs_enabled' => true],
        'sanctum' => ['token_prefix' => 'rstdev_'],
    ]);
    expect(ProductionGuard::problems($unsafe))->toBe([
        'APP_DEBUG harus false.',
        'APP_KEY belum diisi.',
        'PAYMENT_GATEWAY tidak boleh fake.',
        'APP_URL harus https://.',
        'BRIDGING_ENVIRONMENT harus production.',
        'SANCTUM_TOKEN_PREFIX tidak boleh berawalan rstdev_ (token instans dev).',
        'SCRAMBLE_DOCS_ENABLED harus false.',
    ]);

    expect(ProductionGuard::problems(productionConfig()))->toBe([]);

    // BRIDGING_ENVIRONMENT yang tidak diisi (bawaan sandbox) juga ditolak: prod harus menyatakannya.
    $unset = productionConfig();
    $unset->set('koperasi.bridging', []);
    expect(ProductionGuard::problems($unset))->toBe(['BRIDGING_ENVIRONMENT harus production.']);
});

it('di luar local hanya membuka dokumentasi bridging, itu pun bila SCRAMBLE_DOCS_ENABLED', function (bool $enabled, int $status) {
    $this->app['env'] = 'staging';
    config(['koperasi.api_docs_enabled' => $enabled]);

    $this->get('/docs/bridging')->assertStatus($status);
    $this->get('/docs/bridging.json')->assertStatus($status);
    $this->get('/docs/api')->assertForbidden();
    $this->get('/docs/api.json')->assertForbidden();
})->with([
    'instans dev' => [true, 200],
    'bawaan' => [false, 403],
]);

it('menolak DemoSeeder di production', function () {
    $this->app['env'] = 'production';

    expect(fn () => app(DemoSeeder::class)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'production');
});

it('DemoSeeder mengisi data contoh yang konsisten dengan buku mutasi', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class); // kedua kali dilewati

    expect(Product::query()->count())->toBe(12)
        ->and(Member::query()->count())->toBe(10)
        ->and((int) Product::query()->sum('stock_on_hand'))->toBe((int) StockMovement::query()->sum('quantity'))
        ->and((int) Wallet::query()->sum('balance'))->toBe((int) WalletTransaction::query()->sum('amount'));

    $kasir = User::query()->where('username', 'kasir.demo')->firstOrFail();
    expect(Hash::check('demo12345', $kasir->password))->toBeTrue()->and($kasir->hasRole('kasir'))->toBeTrue();
});

it('menolak permintaan HTTP di production dengan konfigurasi tidak aman, tetapi tidak memblokir artisan', function (bool $console, bool $throws) {
    $config = productionConfig();
    $config->set('app.key', '');
    $app = Mockery::mock(Application::class);
    $app->allows('isProduction')->andReturnTrue();
    $app->allows('runningInConsole')->andReturn($console);
    $app->allows('make')->with('config')->andReturn($config);

    $enforce = fn () => ProductionGuard::enforce($app);

    $throws
        ? expect($enforce)->toThrow(LogicException::class, 'APP_KEY belum diisi.')
        : expect($enforce())->toBeNull();
})->with([
    'permintaan HTTP' => [false, true],
    'artisan (composer install, key:generate)' => [true, false],
]);

/** Konfigurasi production yang aman; test mengubah satu nilai untuk memeriksa satu aturan. */
function productionConfig(): Repository
{
    return new Repository([
        'app' => ['debug' => false, 'key' => 'base64:abc', 'url' => 'https://koperasi.example'],
        'koperasi' => ['payments' => ['gateway' => 'midtrans'], 'bridging' => ['environment' => 'production'], 'api_docs_enabled' => false],
        'sanctum' => ['token_prefix' => 'rstprod_'],
    ]);
}
