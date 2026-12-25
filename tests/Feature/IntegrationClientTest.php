<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\IntegrationAccessLog;
use App\Models\IntegrationClient;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    config(['koperasi.bridging.enabled' => true, 'koperasi.bridging.environment' => 'sandbox', 'sanctum.token_prefix' => 'rstdev_']);
    $this->admin = userWithRole(Role::Admin);
    $this->actingAs($this->admin);
});

it('admin membuat klien, menerbitkan token sekali tampil, lalu token dipakai di API bridging', function () {
    $this->travelTo('2026-12-22 03:00:00');

    $id = $this->postJson('/api/v1/integration-clients', [
        'name' => 'PUSKOPAD Sandbox',
        'environment_note' => 'Kontak: tim TI PUSKOPAD',
        'allowed_ips' => ['127.0.0.1', '203.0.113.0/24'],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.allowed_ips', ['127.0.0.1', '203.0.113.0/24'])
        ->assertJsonPath('data.tokens', [])
        ->json('data.id');

    $response = $this->postJson("/api/v1/integration-clients/{$id}/tokens", ['name' => 'server-sinkron', 'scopes' => ['members', 'savings']])
        ->assertCreated()
        ->assertJsonPath('data.name', 'server-sinkron')
        ->assertJsonPath('data.scopes', ['members', 'savings'])
        ->assertJsonPath('data.expires_at', '2027-12-22T03:00:00.000000Z');
    $plain = $response->json('meta.token');
    expect($plain)->toMatch('/^\d+\|rstdev_/');

    // Detail tidak pernah memuat teks token.
    $detail = $this->getJson("/api/v1/integration-clients/{$id}")->assertOk()
        ->assertJsonPath('data.tokens.0.scopes', ['members', 'savings'])
        ->assertJsonCount(1, 'data.tokens');
    expect(json_encode($detail->json()))->not->toContain(explode('|', $plain)[1]);

    $this->flushHeaders();
    auth()->forgetGuards();
    $this->withToken($plain)->getJson('/api/bridging/v1/ping')->assertOk()->assertJsonPath('data.scopes', ['members', 'savings']);

    expect(AuditLog::query()->where('action', 'integration_client.created')->sole()->user_id)->toBe($this->admin->id)
        ->and(AuditLog::query()->where('action', 'integration_token.issued')->sole()->new_values)
        ->toMatchArray(['name' => 'server-sinkron', 'abilities' => ['bridging:members', 'bridging:savings']]);
});

it('mengubah klien dan mencabut token', function () {
    $id = $this->postJson('/api/v1/integration-clients', ['name' => 'PUSKOPAD', 'allowed_ips' => []])->assertCreated()->json('data.id');
    $tokenId = $this->postJson("/api/v1/integration-clients/{$id}/tokens", ['name' => 'a', 'scopes' => [], 'expires_in_days' => 7])->assertCreated()->json('data.id');

    $this->patchJson("/api/v1/integration-clients/{$id}", ['allowed_ips' => ['198.51.100.7'], 'environment_note' => 'IP prod'])
        ->assertOk()->assertJsonPath('data.allowed_ips', ['198.51.100.7']);
    expect(AuditLog::query()->where('action', 'integration_client.updated')->latest('id')->firstOrFail())
        ->old_values->toEqual(['environment_note' => null, 'allowed_ips' => []])
        ->new_values->toEqual(['environment_note' => 'IP prod', 'allowed_ips' => ['198.51.100.7']]);

    $this->deleteJson("/api/v1/integration-clients/{$id}/tokens/{$tokenId}")->assertNoContent();
    $this->deleteJson("/api/v1/integration-clients/{$id}/tokens/{$tokenId}")->assertNotFound();
    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'integration_token.revoked')->count())->toBe(1);

    // Token klien lain tidak bisa dicabut lewat klien ini.
    $other = $this->postJson('/api/v1/integration-clients', ['name' => 'Lain', 'allowed_ips' => []])->json('data.id');
    $otherToken = $this->postJson("/api/v1/integration-clients/{$other}/tokens", ['name' => 'b', 'scopes' => []])->json('data.id');
    $this->deleteJson("/api/v1/integration-clients/{$id}/tokens/{$otherToken}")->assertNotFound();

    // Klien dicabut: token dihapus dan token baru ditolak sampai diaktifkan.
    $this->patchJson("/api/v1/integration-clients/{$other}", ['status' => 'revoked'])->assertOk()->assertJsonPath('data.tokens', []);
    expect(AuditLog::query()->where('action', 'integration_client.updated')->latest('id')->firstOrFail()->new_values)
        ->toEqual(['status' => 'revoked', 'tokens_deleted' => 1]);
    $this->postJson("/api/v1/integration-clients/{$other}/tokens", ['name' => 'c', 'scopes' => []])
        ->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');

    $this->getJson('/api/v1/integration-clients')->assertOk()->assertJsonPath('data.0.name', 'Lain')->assertJsonPath('data.1.name', 'PUSKOPAD');
});

it('menandai token yang kedaluwarsa dalam 30 hari, juga di daftar klien', function () {
    $this->travelTo('2026-12-25 03:00:00');
    $id = $this->postJson('/api/v1/integration-clients', ['name' => 'PUSKOPAD', 'allowed_ips' => []])->json('data.id');
    foreach ([30, 31] as $days) {
        $this->postJson("/api/v1/integration-clients/{$id}/tokens", ['name' => "t{$days}", 'scopes' => [], 'expires_in_days' => $days])->assertCreated();
    }
    $flags = fn () => collect($this->getJson('/api/v1/integration-clients')->assertOk()->json('data.0.tokens'))->pluck('expires_soon', 'name')->all();

    expect($flags())->toBe(['t30' => true, 't31' => false]);

    $this->travel(1)->days();
    expect($flags())->toBe(['t30' => true, 't31' => true]);

    // Yang sudah lewat bukan lagi "segera habis".
    $this->travelTo('2027-01-25 02:00:00');
    expect($flags())->toBe(['t30' => false, 't31' => true]);
});

it('memvalidasi klien dan token', function (array $payload, array $errors) {
    IntegrationClient::query()->create(['name' => 'Sudah Ada', 'allowed_ips' => []]);

    $this->postJson('/api/v1/integration-clients', $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
})->with([
    'nama kosong' => [['allowed_ips' => []], ['name']],
    'nama ganda' => [['name' => 'Sudah Ada', 'allowed_ips' => []], ['name']],
    'IP wajib ada' => [['name' => 'Baru'], ['allowed_ips']],
    'bukan IP' => [['name' => 'Baru', 'allowed_ips' => ['puskopad.example']], ['allowed_ips.0']],
    'CIDR terlalu besar' => [['name' => 'Baru', 'allowed_ips' => ['203.0.113.0/33']], ['allowed_ips.0']],
    'IP ganda' => [['name' => 'Baru', 'allowed_ips' => ['203.0.113.5', '203.0.113.5']], ['allowed_ips.0', 'allowed_ips.1']],
]);

it('menolak cakupan tidak dikenal dan masa berlaku di luar batas', function () {
    $id = IntegrationClient::query()->create(['name' => 'PUSKOPAD', 'allowed_ips' => []])->id;

    $this->postJson("/api/v1/integration-clients/{$id}/tokens", ['name' => 'x', 'scopes' => ['wallets'], 'expires_in_days' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['scopes.0', 'expires_in_days']);
    $this->postJson("/api/v1/integration-clients/{$id}/tokens", ['name' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors(['scopes']);
});

it('akses dari semua alamat hanya boleh di sandbox', function () {
    $this->postJson('/api/v1/integration-clients', ['name' => 'Dev', 'allowed_ips' => ['0.0.0.0/0']])->assertCreated();

    config(['koperasi.bridging.environment' => 'production']);
    $this->postJson('/api/v1/integration-clients', ['name' => 'Prod', 'allowed_ips' => ['0.0.0.0/0']])
        ->assertUnprocessable()->assertJsonValidationErrors(['allowed_ips.0']);
    $this->postJson('/api/v1/integration-clients', ['name' => 'Prod', 'allowed_ips' => ['::/0']])
        ->assertUnprocessable()->assertJsonValidationErrors(['allowed_ips.0']);
});

it('menampilkan log akses dengan filter dan ekspor', function () {
    $client = IntegrationClient::query()->create(['name' => 'PUSKOPAD', 'allowed_ips' => []]);
    $base = ['method' => 'GET', 'duration_ms' => 5, 'ip' => '203.0.113.5'];
    IntegrationAccessLog::query()->create([...$base, 'integration_client_id' => $client->id, 'path' => '/api/bridging/v1/ping', 'status' => 200, 'created_at' => '2026-12-20 03:00:00']);
    IntegrationAccessLog::query()->create([...$base, 'integration_client_id' => $client->id, 'path' => '/api/bridging/v1/members', 'status' => 403, 'created_at' => '2026-12-21 03:00:00']);
    IntegrationAccessLog::query()->create([...$base, 'integration_client_id' => null, 'path' => '/api/bridging/v1/ping', 'status' => 401, 'created_at' => '2026-12-22 03:00:00']);

    $this->getJson('/api/v1/integration-access-logs')->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.status', 401)->assertJsonPath('data.0.client_name', null)
        ->assertJsonPath('data.2.client_name', 'PUSKOPAD');
    $this->getJson('/api/v1/integration-access-logs?unauthenticated=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 401);
    $this->getJson("/api/v1/integration-access-logs?integration_client_id={$client->id}&status=403")->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/integration-access-logs?path=/api/bridging/v1/ping&from=2026-12-21')->assertJsonCount(1, 'data');

    $rows = csvRows($this->get('/api/v1/integration-access-logs?format=csv')->assertOk());
    expect($rows[0])->toBe(['waktu', 'klien', 'metode', 'path', 'query', 'status', 'baris', 'durasi_ms', 'ip', 'request_id'])
        ->and($rows)->toHaveCount(4);
});

it('hanya admin yang mengelola klien integrasi', function () {
    $client = IntegrationClient::query()->create(['name' => 'PUSKOPAD', 'allowed_ips' => []]);
    $this->actingAs(userWithRole(Role::Kasir));

    $this->getJson('/api/v1/integration-clients')->assertForbidden();
    $this->postJson('/api/v1/integration-clients', ['name' => 'X', 'allowed_ips' => []])->assertForbidden();
    $this->getJson("/api/v1/integration-clients/{$client->id}")->assertForbidden();
    $this->patchJson("/api/v1/integration-clients/{$client->id}", ['status' => 'revoked'])->assertForbidden();
    $this->postJson("/api/v1/integration-clients/{$client->id}/tokens", ['name' => 'x', 'scopes' => []])->assertForbidden();
    $this->getJson('/api/v1/integration-access-logs')->assertForbidden();
});

it('command server membuat klien, menerbitkan, dan mencabut token', function () {
    $this->artisan('bridging:client-create', ['name' => 'PUSKOPAD Sandbox', '--ip' => ['203.0.113.0/24'], '--note' => 'uji'])
        ->expectsOutputToContain('dibuat')
        ->assertSuccessful();
    $client = IntegrationClient::query()->where('name', 'PUSKOPAD Sandbox')->sole();
    expect($client->allowed_ips)->toBe(['203.0.113.0/24'])->and($client->environment_note)->toBe('uji');

    $this->artisan('bridging:client-create', ['name' => 'Salah', '--ip' => ['bukan-ip']])->assertFailed();
    $this->artisan('bridging:token-issue', ['client' => 'PUSKOPAD Sandbox', '--scope' => ['wallets']])->assertFailed();

    $this->artisan('bridging:token-issue', ['client' => (string) $client->id, '--name' => 'sinkron', '--scope' => ['members'], '--days' => '30'])
        ->expectsOutputToContain('rstdev_')
        ->assertSuccessful();
    $token = $client->tokens()->sole();
    expect($token->abilities)->toBe(['bridging:members']);

    $this->artisan('bridging:token-revoke', ['client' => 'PUSKOPAD Sandbox', 'token' => (string) $token->id])->assertSuccessful();
    expect($client->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->whereIn('action', ['integration_client.created', 'integration_token.issued', 'integration_token.revoked'])->count())->toBe(3);
});

it('menghapus log akses yang melewati masa simpan', function () {
    $this->travelTo('2026-12-22 03:00:00');
    config(['koperasi.bridging.log_keep_days' => 30]);
    $base = ['method' => 'GET', 'path' => '/api/bridging/v1/ping', 'status' => 200, 'duration_ms' => 1, 'ip' => '203.0.113.5'];
    IntegrationAccessLog::query()->create([...$base, 'created_at' => now()->subDays(31)]);
    IntegrationAccessLog::query()->create([...$base, 'created_at' => now()->subDays(29)]);

    $this->artisan('bridging:prune-logs')->expectsOutputToContain('1 log akses')->assertSuccessful();
    expect(IntegrationAccessLog::query()->count())->toBe(1);
});
