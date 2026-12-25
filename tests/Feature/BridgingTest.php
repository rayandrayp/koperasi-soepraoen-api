<?php

use App\Enums\BridgingScope;
use App\Enums\IntegrationClientStatus;
use App\Enums\Role;
use App\Models\IntegrationAccessLog;
use App\Services\IntegrationClientService;
use App\Support\BridgingApi;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    config(['koperasi.bridging.enabled' => true, 'koperasi.bridging.environment' => 'sandbox']);
});

it('ping mengembalikan klien, lingkungan, cakupan, dan versi kontrak', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $client = integrationClient();
    $token = integrationToken($client, [BridgingScope::Members, BridgingScope::Savings], days: 30);

    $this->withToken($token)->getJson('/api/bridging/v1/ping')
        ->assertOk()
        ->assertHeader('X-Request-Id')
        ->assertExactJson(['data' => [
            'client' => 'PUSKOPAD Sandbox',
            'environment' => 'sandbox',
            'scopes' => ['members', 'savings'],
            'token_expires_at' => '2027-01-21T03:00:00Z',
            'server_time' => '2026-12-22T03:00:00Z',
            'api_version' => BridgingApi::VERSION,
        ]]);

    expect($client->refresh()->last_used_at?->toIso8601ZuluString())->toBe('2026-12-22T03:00:00Z');
});

it('token memuat prefix lingkungan setelah ID token', function () {
    config(['sanctum.token_prefix' => 'rstdev_']);

    expect(integrationToken(integrationClient()))->toMatch('/^\d+\|rstdev_[A-Za-z0-9]{40}[0-9a-f]{8}$/');
});

it('menolak permintaan tanpa token sah', function (?string $token) {
    $request = $token === null ? $this : $this->withToken($token);

    $request->getJson('/api/bridging/v1/ping')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INTEGRATION_UNAUTHENTICATED');
})->with([
    'tanpa token' => [null],
    'token acak' => ['rstdev_bukan-token-asli'],
]);

it('menolak token milik user dan sesi login frontend', function () {
    $admin = userWithRole(Role::Admin);
    // Token Sanctum milik user (bukan klien integrasi) dibuat langsung lewat model.
    $plain = 'token-user-uji-'.str_repeat('a', 30);
    PersonalAccessToken::query()->forceCreate([
        'tokenable_type' => $admin->getMorphClass(),
        'tokenable_id' => $admin->id,
        'name' => 'user',
        'token' => hash('sha256', $plain),
        'abilities' => ['*'],
    ]);

    $this->withToken($plain)->getJson('/api/bridging/v1/ping')->assertUnauthorized()->assertJsonPath('code', 'INTEGRATION_UNAUTHENTICATED');
    $this->actingAs($admin)->getJson('/api/bridging/v1/ping')->assertUnauthorized();
});

it('menolak token yang dicabut, kedaluwarsa, atau milik klien yang dicabut', function () {
    $service = app(IntegrationClientService::class);
    $client = integrationClient();

    $revoked = $service->issueToken($client, 'dicabut', [], null);
    $service->revokeToken($client, $revoked->accessToken);
    $this->withToken($revoked->plainTextToken)->getJson('/api/bridging/v1/ping')->assertUnauthorized();

    $expiring = integrationToken($client, [], days: 1);
    $this->travel(2)->days();
    $this->withToken($expiring)->getJson('/api/bridging/v1/ping')->assertUnauthorized();

    $active = integrationToken($client);
    $this->withToken($active)->getJson('/api/bridging/v1/ping')->assertOk();
    $service->update($client, ['status' => IntegrationClientStatus::Revoked]);
    $this->withToken($active)->getJson('/api/bridging/v1/ping')->assertUnauthorized();

    // Mengaktifkan kembali tidak menghidupkan token lama (token dihapus saat dicabut).
    $service->update($client, ['status' => IntegrationClientStatus::Active]);
    $this->withToken($active)->getJson('/api/bridging/v1/ping')->assertUnauthorized();
    expect($client->tokens()->count())->toBe(0);
});

it('hanya menerima IP yang terdaftar, termasuk CIDR', function (array $allowed, string $ip, int $status) {
    $token = integrationToken(integrationClient($allowed));

    $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])->withToken($token)->getJson('/api/bridging/v1/ping')->assertStatus($status);
    if ($status === 403) {
        $response->assertJsonPath('code', 'INTEGRATION_FORBIDDEN_IP');
    }
})->with([
    'IP persis' => [['203.0.113.5'], '203.0.113.5', 200],
    'dalam CIDR' => [['203.0.113.0/24'], '203.0.113.77', 200],
    'IPv6 CIDR' => [['2001:db8::/32'], '2001:db8::1', 200],
    'IP asing' => [['203.0.113.5'], '198.51.100.9', 403],
    'di luar CIDR' => [['203.0.113.0/24'], '203.0.114.1', 403],
    'daftar kosong' => [[], '127.0.0.1', 403],
]);

it('memeriksa cakupan token per endpoint', function () {
    Route::middleware('bridging')->prefix('api/bridging/v1')->group(function () {
        Route::get('/_uji-anggota', fn () => response()->json(['data' => []]))->middleware('bridging.scope:members');
    });
    $client = integrationClient();

    $this->withToken(integrationToken($client, [BridgingScope::Members]))->getJson('/api/bridging/v1/_uji-anggota')->assertOk();
    $this->withToken(integrationToken($client, [BridgingScope::Savings]))->getJson('/api/bridging/v1/_uji-anggota')
        ->assertForbidden()
        ->assertJsonPath('code', 'INTEGRATION_SCOPE_MISSING');
});

it('saklar BRIDGING_ENABLED mematikan semua rute bridging', function () {
    $token = integrationToken(integrationClient());
    config(['koperasi.bridging.enabled' => false]);

    $this->withToken($token)->getJson('/api/bridging/v1/ping')
        ->assertStatus(503)
        ->assertJsonPath('code', 'INTEGRATION_DISABLED');
});

it('membatasi jumlah permintaan per klien', function () {
    config(['koperasi.bridging.rate_per_minute' => 2]);
    $first = integrationToken(integrationClient());
    $second = integrationToken(integrationClient(name: 'PUSKOPAD Kedua'));

    $this->withToken($first)->getJson('/api/bridging/v1/ping')->assertOk();
    $this->withToken($first)->getJson('/api/bridging/v1/ping')->assertOk();
    $this->withToken($first)->getJson('/api/bridging/v1/ping')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS')->assertHeader('Retry-After');
    $this->withToken($second)->getJson('/api/bridging/v1/ping')->assertOk();
});

it('membatasi panggilan yang ditolak per IP dan berhenti mencatatnya', function (int $status, Closure $prepare) {
    config(['koperasi.bridging.rate_per_minute' => 3]);
    $token = $prepare();
    $call = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->withToken($token)->getJson('/api/bridging/v1/ping');

    foreach (range(1, 3) as $ignored) {
        $call('198.51.100.9')->assertStatus($status);
    }
    foreach (range(1, 5) as $ignored) {
        $call('198.51.100.9')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS')->assertHeader('Retry-After')->assertHeader('X-Request-Id');
    }
    expect(IntegrationAccessLog::query()->pluck('status')->all())->toBe([$status, $status, $status]);

    $call('198.51.100.10')->assertStatus($status);

    $this->travel(61)->seconds();
    $call('198.51.100.9')->assertStatus($status);
})->with([
    'token salah' => [401, fn () => 'rstdev_bukan-token-asli'],
    'IP tidak terdaftar' => [403, fn () => integrationToken(integrationClient(['203.0.113.5']))],
    'API dimatikan' => [503, function () {
        config(['koperasi.bridging.enabled' => false]);

        return integrationToken(integrationClient());
    }],
]);

it('panggilan yang berhasil tidak dihitung sebagai penolakan', function () {
    config(['koperasi.bridging.rate_per_minute' => 3]);
    $valid = integrationToken(integrationClient());

    foreach (range(1, 2) as $ignored) {
        $this->withToken('rstdev_salah')->getJson('/api/bridging/v1/ping')->assertUnauthorized();
        $this->withToken($valid)->getJson('/api/bridging/v1/ping')->assertOk();
    }
    $this->withToken($valid)->getJson('/api/bridging/v1/ping')->assertOk();
});

it('mencatat setiap akses, termasuk yang ditolak', function () {
    $client = integrationClient(['203.0.113.5']);
    $token = integrationToken($client);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->withToken($token)
        ->getJson('/api/bridging/v1/ping?probe=1', ['X-Request-Id' => 'puskopad-12345678'])->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->withToken($token)->getJson('/api/bridging/v1/ping')->assertForbidden();
    $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])->getJson('/api/bridging/v1/ping')->assertUnauthorized();

    $logs = IntegrationAccessLog::query()->orderBy('id')->get();
    expect($logs)->toHaveCount(3)
        ->and($logs[0]->only(['integration_client_id', 'method', 'path', 'query', 'status', 'ip', 'request_id']))->toBe([
            'integration_client_id' => $client->id,
            'method' => 'GET',
            'path' => '/api/bridging/v1/ping',
            'query' => ['probe' => '1'],
            'status' => 200,
            'ip' => '203.0.113.5',
            'request_id' => 'puskopad-12345678',
        ])
        ->and($logs[0]->token_id)->toBe($client->tokens()->value('id'))
        ->and($logs[1]->only(['integration_client_id', 'status', 'ip']))->toBe(['integration_client_id' => $client->id, 'status' => 403, 'ip' => '198.51.100.9'])
        ->and($logs[2]->only(['integration_client_id', 'token_id', 'status']))->toBe(['integration_client_id' => null, 'token_id' => null, 'status' => 401]);
});

it('API bridging tidak memakai sesi atau cookie', function () {
    $token = integrationToken(integrationClient());

    $response = $this->withToken($token)->getJson('/api/bridging/v1/ping')->assertOk();

    expect($response->headers->getCookies())->toBe([]);
});

it('menerbitkan kontrak bridging terpisah dengan versi sesuai changelog', function () {
    $path = storage_path('framework/testing/bridging-openapi-uji.json');
    File::ensureDirectoryExists(dirname($path));
    $this->artisan('scramble:export', ['--api' => 'bridging', '--path' => $path])->assertSuccessful();
    $doc = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    File::delete($path);

    preg_match('/^## (\d+\.\d+\.\d+) /m', (string) File::get(base_path('docs/CHANGELOG-BRIDGING.md')), $match);

    expect($doc['info']['version'])->toBe(BridgingApi::VERSION)->toBe($match[1] ?? null)
        ->and(array_keys($doc['paths']))->toBe(['/deductions', '/loans', '/loans/{number}/installments', '/loan-installments', '/loan-payments', '/master/ranks', '/master/satkers', '/members', '/members/{member_number}', '/ping', '/savings/balances', '/savings/transactions', '/store/monthly', '/store/member-purchases', '/store/products-sold', '/store/purchases', '/store/stocktakes', '/store/stock', '/store/sales', '/store/credits', '/store/credits/{number}/installments', '/store/credit-installments', '/store/credit-payments', '/store/credit-limits'])
        ->and(array_keys($doc['paths']['/ping']['get']['responses']))->toBe([200, 401, 403, 429, 503])
        ->and(array_keys($doc['paths']['/members/{member_number}']['get']['responses']))->toBe([200, 401, 403, 429, 503, 404])
        ->and($doc['components']['securitySchemes'] ?? [])->toHaveKey('http')
        ->and(json_encode($doc))->not->toContain('integration-clients');
});
