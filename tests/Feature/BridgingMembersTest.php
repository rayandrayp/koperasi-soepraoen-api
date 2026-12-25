<?php

use App\Enums\BridgingScope;
use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Models\IntegrationAccessLog;
use App\Models\Member;
use App\Models\Rank;
use App\Models\Satker;
use App\Models\WorkUnit;
use Database\Seeders\BridgingSandboxSeeder;
use Database\Seeders\UsipaReferenceSeeder;

beforeEach(function () {
    config(['koperasi.bridging.enabled' => true, 'koperasi.bridging.environment' => 'sandbox']);
    $this->token = integrationToken(integrationClient());
});

/**
 * Semua halaman `GET /members` dengan kursor.
 *
 * @param  array<string, string|int>  $query
 * @return list<list<int>> id per halaman
 */
function syncMembers(string $token, array $query = []): array
{
    $pages = [];
    $cursor = null;

    do {
        $response = test()->withToken($token)
            ->getJson('/api/bridging/v1/members?'.http_build_query([...$query, ...($cursor === null ? [] : ['cursor' => $cursor])]))
            ->assertOk();
        $pages[] = array_column($response->json('data'), 'id');
        $cursor = $response->json('meta.next_cursor');
        expect($response->json('meta.has_more'))->toBe($cursor !== null);
    } while ($cursor !== null && count($pages) < 20);

    return $pages;
}

it('mengirim field anggota sesuai kontrak', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $member = Member::factory()->create([
        'member_number' => '199001012020011000',
        'usipa_customer_id' => 'PLG001',
        'name' => 'Ahmad Saputra',
        'rank_id' => Rank::factory()->create(['name' => 'SERMA'])->id,
        'satker_id' => Satker::factory()->create(['name' => 'RS Tk.II dr. Soepraoen'])->id,
        'work_unit_id' => WorkUnit::factory()->create(['name' => 'Keuangan'])->id,
        'phone' => '081200000001',
        'status' => MemberStatus::Active,
        'membership_status' => MembershipStatus::Active,
        'joined_at' => '2020-01-15',
    ]);

    $expected = [
        'id' => $member->id,
        'member_number' => '199001012020011000',
        'usipa_customer_id' => 'PLG001',
        'name' => 'Ahmad Saputra',
        'rank_id' => $member->rank_id,
        'rank' => 'SERMA',
        'satker_id' => $member->satker_id,
        'satker' => 'RS Tk.II dr. Soepraoen',
        'work_unit' => 'Keuangan',
        'membership_status' => 'active',
        'account_status' => 'active',
        'phone' => '081200000001',
        'joined_at' => '2020-01-15',
        'updated_at' => '2026-12-22T03:00:00Z',
    ];

    $this->withToken($this->token)->getJson('/api/bridging/v1/members')
        ->assertOk()
        ->assertExactJson(['data' => [$expected], 'meta' => ['next_cursor' => null, 'has_more' => false, 'server_time' => '2026-12-22T02:55:00Z']]);

    $this->withToken($this->token)->getJson('/api/bridging/v1/members/199001012020011000')
        ->assertOk()
        ->assertExactJson(['data' => $expected]);
});

it('mengirim null untuk pangkat dan satker yang belum diisi', function () {
    $member = Member::factory()->create(['rank_id' => null, 'satker_id' => null, 'usipa_customer_id' => null]);

    $this->withToken($this->token)->getJson("/api/bridging/v1/members/{$member->member_number}")
        ->assertOk()
        ->assertJsonPath('data.rank_id', null)
        ->assertJsonPath('data.rank', null)
        ->assertJsonPath('data.satker', null)
        ->assertJsonPath('data.usipa_customer_id', null);
});

it('membagi hasil per halaman dengan kursor tanpa duplikat atau baris terlewat', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $ids = [];
    foreach (range(1, 5) as $i) {
        $this->travel(1)->minutes();
        $ids[] = Member::factory()->create()->id;
    }

    expect(syncMembers($this->token, ['limit' => 2]))->toBe([[$ids[0], $ids[1]], [$ids[2], $ids[3]], [$ids[4]]]);
});

it('kursor tetap stabil bila banyak baris punya updated_at yang sama', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $ids = Member::factory()->count(5)->create()->pluck('id')->all();

    expect(array_merge(...syncMembers($this->token, ['limit' => 2])))->toBe($ids);
});

it('baris yang berubah atau ditambah di tengah sinkron tetap terambil', function () {
    $this->travelTo('2026-12-22 03:00:00');
    [$a, $b, $c] = Member::factory()->count(3)->create()->all();
    $this->travel(1)->minutes();

    $first = $this->withToken($this->token)->getJson('/api/bridging/v1/members?limit=2')->assertOk();
    expect(array_column($first->json('data'), 'id'))->toBe([$a->id, $b->id]);
    $serverTime = $first->json('meta.server_time');

    // Di antara dua halaman: A diubah (sudah terkirim), anggota baru D masuk.
    $this->travel(1)->minutes();
    $a->update(['name' => 'Nama Baru']);
    $d = Member::factory()->create();

    $second = $this->withToken($this->token)->getJson('/api/bridging/v1/members?limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk();
    $third = $this->withToken($this->token)->getJson('/api/bridging/v1/members?limit=2&cursor='.$second->json('meta.next_cursor'))->assertOk();

    expect(array_column([...$second->json('data'), ...$third->json('data')], 'id'))->toBe([$c->id, $a->id, $d->id])
        ->and($third->json('meta.has_more'))->toBeFalse()
        ->and($second->json('data.1.name'))->toBe('Nama Baru');

    // server_time mundur 5 menit: baris yang baru berubah terkirim ulang, yang lebih lama tidak.
    expect($serverTime)->toBe('2026-12-22T02:56:00Z')
        ->and(array_merge(...syncMembers($this->token, ['updated_since' => $serverTime])))->toBe([$b->id, $c->id, $a->id, $d->id]);
    $this->travelTo('2026-12-22 03:07:00');
    $later = $this->withToken($this->token)->getJson('/api/bridging/v1/members')->json('meta.server_time');
    expect(array_merge(...syncMembers($this->token, ['updated_since' => $later])))->toBe([$a->id, $d->id]);
});

it('memfilter updated_since (inklusif) dan status keanggotaan', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $old = Member::factory()->create();
    $this->travelTo('2026-12-22 04:00:00');
    $retired = Member::factory()->create(['membership_status' => MembershipStatus::Retired]);
    $active = Member::factory()->create();

    expect(array_merge(...syncMembers($this->token, ['updated_since' => '2026-12-22T04:00:00Z'])))->toBe([$retired->id, $active->id])
        ->and(array_merge(...syncMembers($this->token, ['updated_since' => '2026-12-22T11:00:00+07:00'])))->toBe([$retired->id, $active->id])
        ->and(array_merge(...syncMembers($this->token, ['membership_status' => 'retired'])))->toBe([$retired->id])
        ->and(array_merge(...syncMembers($this->token)))->toBe([$old->id, $retired->id, $active->id]);
});

it('menolak parameter sinkron yang tidak valid', function (string $query, string $field) {
    $this->withToken($this->token)->getJson("/api/bridging/v1/members?{$query}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors([$field]);
})->with([
    'kursor acak' => ['cursor=bukan-kursor', 'cursor'],
    'kursor JSON salah' => ['cursor='.rtrim(strtr(base64_encode('["kemarin",1]'), '+/', '-_'), '='), 'cursor'],
    'limit terlalu besar' => ['limit=501', 'limit'],
    'limit nol' => ['limit=0', 'limit'],
    'tanggal salah' => ['updated_since=kemarin', 'updated_since'],
    'status tidak dikenal' => ['membership_status=cuti', 'membership_status'],
]);

it('menjawab 404 untuk NRP yang tidak ada', function () {
    $this->withToken($this->token)->getJson('/api/bridging/v1/members/99999999')
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('endpoint anggota dan master butuh cakupan members', function (string $path) {
    Member::factory()->create(['member_number' => '21010001']);
    $token = integrationToken(integrationClient(name: 'Toko Saja'), [BridgingScope::Store]);

    $this->withToken($token)->getJson("/api/bridging/v1{$path}")
        ->assertForbidden()
        ->assertJsonPath('code', 'INTEGRATION_SCOPE_MISSING');
})->with([
    '/members' => ['/members'],
    '/members/{nrp}' => ['/members/21010001'],
    'NRP tidak ada' => ['/members/99999999'],
    '/master/ranks' => ['/master/ranks'],
    '/master/satkers' => ['/master/satkers'],
]);

it('mengirim master pangkat dan satker, termasuk yang nonaktif', function () {
    $this->seed(UsipaReferenceSeeder::class);
    Rank::query()->where('name', 'PBLU')->update(['is_active' => false]);
    Satker::factory()->create(['name' => 'Satker Lama', 'is_active' => false]);

    $ranks = $this->withToken($this->token)->getJson('/api/bridging/v1/master/ranks')->assertOk();
    expect(array_column($ranks->json('data'), 'name'))->toBe(UsipaReferenceSeeder::RANKS)
        ->and($ranks->json('data.0'))->toHaveKeys(['id', 'name', 'sort_order', 'is_active', 'updated_at'])
        ->and($ranks->json('data.26'))->toMatchArray(['name' => 'PBLU', 'is_active' => false]);

    $this->withToken($this->token)->getJson('/api/bridging/v1/master/satkers')->assertOk()
        ->assertJsonPath('data.0.name', 'RS Tk.II dr. Soepraoen')
        ->assertJsonPath('data.1', fn (array $satker) => $satker['name'] === 'Satker Lama' && $satker['is_active'] === false);
});

it('mencatat jumlah baris yang dikirim di log akses', function () {
    Member::factory()->count(3)->create();

    $this->withToken($this->token)->getJson('/api/bridging/v1/members?limit=2')->assertOk();
    $this->withToken($this->token)->getJson('/api/bridging/v1/members/99999999')->assertNotFound();

    expect(IntegrationAccessLog::query()->orderBy('id')->pluck('rows')->all())->toBe([2, null]);
});

it('seeder sandbox mengisi 50 anggota dengan variasi yang dibutuhkan', function () {
    $this->seed(BridgingSandboxSeeder::class);
    $this->seed(BridgingSandboxSeeder::class);

    $members = Member::query()->get();
    expect($members)->toHaveCount(50)
        ->and($members->countBy(fn (Member $m) => $m->membership_status->value)->sortKeys()->all())
        ->toBe(['active' => 38, 'deceased' => 4, 'mutation' => 4, 'retired' => 4])
        ->and($members->filter(fn (Member $m) => strlen($m->member_number) === 18)->count())->toBe(20)
        ->and($members->whereNull('usipa_customer_id')->count())->toBeGreaterThan(0)
        ->and($members->whereNull('rank_id')->count())->toBeGreaterThan(0)
        ->and($members->whereNull('satker_id')->count())->toBeGreaterThan(0)
        ->and($members->where('membership_status', '!=', MembershipStatus::Active)->every(fn (Member $m) => $m->status === MemberStatus::Inactive))->toBeTrue()
        ->and(Satker::query()->where('name', BridgingSandboxSeeder::SANDBOX_SATKER)->exists())->toBeTrue();
});

it('seeder sandbox menolak berjalan di production', function (string $appEnv, string $bridgingEnv) {
    app()->detectEnvironment(fn () => $appEnv);
    config(['koperasi.bridging.environment' => $bridgingEnv]);

    expect(fn () => app(BridgingSandboxSeeder::class)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'production');
    expect(Member::query()->count())->toBe(0);
})->with([
    'APP_ENV production' => ['production', 'sandbox'],
    'BRIDGING_ENVIRONMENT production' => ['staging', 'production'],
]);

it('reset sandbox hanya berjalan di instans sandbox dan meminta konfirmasi', function () {
    Member::factory()->create();

    app()->detectEnvironment(fn () => 'production');
    $this->artisan('bridging:sandbox-reset', ['--force' => true])->expectsOutputToContain('BRIDGING_ENVIRONMENT=sandbox')->assertFailed();

    app()->detectEnvironment(fn () => 'staging');
    config(['koperasi.bridging.environment' => 'production']);
    $this->artisan('bridging:sandbox-reset', ['--force' => true])->assertFailed();

    config(['koperasi.bridging.environment' => 'sandbox', 'koperasi.admin_awal.password' => null]);
    $this->artisan('bridging:sandbox-reset', ['--force' => true])->expectsOutputToContain('ADMIN_PASSWORD')->assertFailed();

    config(['koperasi.admin_awal.password' => 'rahasia-uji']);
    $this->artisan('bridging:sandbox-reset')
        ->expectsConfirmation('Semua data di database "'.config('database.connections.'.config('database.default').'.database').'" akan dihapus dan diganti data sintetis. Lanjutkan?', 'no')
        ->expectsOutput('Dibatalkan.')
        ->assertFailed();

    expect(Member::query()->count())->toBe(1);
});
