<?php

use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\User;
use App\Models\WorkUnit;
use App\Services\MemberService;

beforeEach(function () {
    $this->workUnit = WorkUnit::factory()->create(['name' => 'Farmasi']);
});

function memberPayload(array $overrides = []): array
{
    return [
        'member_number' => '11960012340001',
        'name' => 'Dewi Lestari',
        'work_unit_id' => test()->workUnit->id,
        'phone' => '081234567890',
        'joined_at' => '2024-03-01',
        'salary_deduction_amount' => 250000,
        ...$overrides,
    ];
}

it('admin menambah anggota dengan NRP sebagai nomor anggota dan username login', function () {
    $this->actingAs(userWithRole(Role::Admin));

    $response = $this->postJson('/api/v1/members', memberPayload())
        ->assertCreated()
        ->assertJsonPath('data.member_number', '11960012340001')
        ->assertJsonPath('data.work_unit.name', 'Farmasi')
        ->assertJsonPath('data.membership_status', 'active')
        ->assertJsonPath('data.rank', null)
        ->assertJsonPath('data.satker', null)
        ->assertJsonPath('data.usipa_customer_id', null)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.account.has_password', true)
        ->assertJsonPath('data.account.must_change_password', true);

    expect($response->json('meta.temporary_password'))->toBeString()->toHaveLength(10);

    $user = User::query()->where('username', '11960012340001')->firstOrFail();
    expect($user->hasRole('anggota'))->toBeTrue()
        ->and($user->name)->toBe('Dewi Lestari');
});

it('anggota baru login dengan password sementara lalu wajib menggantinya', function () {
    $created = app(MemberService::class)->create([
        'member_number' => '31000',
        'name' => 'Dewi Lestari',
        'work_unit_id' => $this->workUnit->id,
        'joined_at' => '2024-03-01',
    ]);
    $password = (string) $created['password'];

    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/v1/auth/login', ['username' => '31000', 'password' => $password])
        ->assertOk()
        ->assertJsonPath('data.must_change_password', true)
        ->assertJsonPath('data.member.member_number', '31000');

    $memberId = $created['member']->id;
    $this->getJson("/api/v1/members/{$memberId}")
        ->assertForbidden()
        ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => $password,
        'password' => 'kopitubruk77',
        'password_confirmation' => 'kopitubruk77',
    ])->assertOk()->assertJsonPath('data.must_change_password', false);

    $this->getJson("/api/v1/members/{$memberId}")->assertOk();
});

it('memvalidasi data anggota sesuai aturan prototype', function (array $override, string $field) {
    $this->actingAs(userWithRole(Role::Admin));

    $this->postJson('/api/v1/members', memberPayload($override))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'NRP kosong' => [['member_number' => null], 'member_number'],
    'NRP berisi huruf' => [['member_number' => 'SPR-0001'], 'member_number'],
    'NRP lebih dari 18 angka' => [['member_number' => '1234567890123456789'], 'member_number'],
    'nama berisi angka' => [['name' => 'Dewi 2'], 'name'],
    'nama terlalu pendek' => [['name' => 'Ab'], 'name'],
    'HP tidak diawali 08' => [['phone' => '6281234567890'], 'phone'],
    'HP terlalu pendek' => [['phone' => '08123'], 'phone'],
    'potong gaji bukan kelipatan 1000' => [['salary_deduction_amount' => 250500], 'salary_deduction_amount'],
    'potong gaji melebihi 2 juta' => [['salary_deduction_amount' => 2001000], 'salary_deduction_amount'],
    // Besok menurut hari WIB (aturannya memakai WIB, AR-17); besok UTC bisa sama dengan hari ini WIB.
    'tanggal bergabung di masa depan' => [fn () => ['joined_at' => now(config('koperasi.timezone'))->addDay()->toDateString()], 'joined_at'],
    'unit kerja tidak ada' => [['work_unit_id' => 999999], 'work_unit_id'],
]);

it('menolak unit kerja nonaktif', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $inactive = WorkUnit::factory()->create(['is_active' => false]);

    $this->postJson('/api/v1/members', memberPayload(['work_unit_id' => $inactive->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['work_unit_id']);
});

it('mencari dan menyaring daftar anggota', function () {
    $this->actingAs(userWithRole(Role::Admin));
    Member::factory()->create(['name' => 'Dewi Lestari', 'member_number' => '11003', 'work_unit_id' => $this->workUnit->id]);
    Member::factory()->create(['name' => 'Budi Santoso', 'member_number' => '11004']);
    Member::factory()->inactive()->create(['name' => 'Siti Aminah', 'member_number' => '11005']);

    $this->getJson('/api/v1/members?q=dewi')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.member_number', '11003');
    $this->getJson('/api/v1/members?q=11004')->assertJsonPath('data.0.name', 'Budi Santoso');
    $this->getJson('/api/v1/members?status=inactive')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Siti Aminah');
    $this->getJson("/api/v1/members?work_unit_id={$this->workUnit->id}")->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/members?sort=-member_number&per_page=2')
        ->assertJsonPath('data.0.member_number', '11005')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/members?sort=password')->assertUnprocessable();
});

it('mengubah nama anggota dan menyelaraskan nama akun', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $member = Member::factory()->create();

    $this->patchJson("/api/v1/members/{$member->id}", ['name' => 'Nama Baru'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Nama Baru');

    expect($member->user->fresh()?->name)->toBe('Nama Baru');
});

it('menonaktifkan anggota beserta akunnya dan mencatat audit', function () {
    $admin = userWithRole(Role::Admin);
    $member = Member::factory()->create();
    $this->actingAs($admin);

    $this->postJson("/api/v1/members/{$member->id}/deactivate")
        ->assertOk()
        ->assertJsonPath('data.status', 'inactive');

    expect($member->fresh()?->status)->toBe(MemberStatus::Inactive)
        ->and($member->user->fresh()?->is_active)->toBeFalse();

    $log = AuditLog::query()->where('action', 'member.status_changed')->sole();
    expect($log->old_values)->toBe(['status' => 'active'])
        ->and($log->new_values)->toBe(['status' => 'inactive'])
        ->and($log->user_id)->toBe($admin->id);

    $this->postJson("/api/v1/members/{$member->id}/activate")->assertJsonPath('data.status', 'active');
    expect($member->user->fresh()?->is_active)->toBeTrue();
});

it('reset password menerbitkan password sementara baru', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $member = Member::factory()->create();

    $password = $this->postJson("/api/v1/members/{$member->id}/reset-password")
        ->assertOk()
        ->assertJsonPath('data.member_number', $member->member_number)
        ->json('data.temporary_password');

    $user = $member->user->fresh();
    expect(Hash::check($password, (string) $user?->password))->toBeTrue()
        ->and($user?->must_change_password)->toBeTrue()
        ->and(AuditLog::query()->where('action', 'member.password_reset')->count())->toBe(1);
});

it('membatasi akses data anggota sesuai peran', function () {
    $own = Member::factory()->create();
    $other = Member::factory()->create();

    $this->actingAs($own->user);
    $this->getJson('/api/v1/members')->assertForbidden();
    $this->getJson("/api/v1/members/{$own->id}")->assertOk();
    $this->getJson("/api/v1/members/{$other->id}")->assertForbidden();
    $this->postJson("/api/v1/members/{$own->id}/reset-password")->assertForbidden();

    $this->actingAs(userWithRole(Role::Kasir));
    $this->getJson('/api/v1/members')->assertForbidden();
    $this->getJson("/api/v1/members/{$own->id}")->assertForbidden();
});

it('menampilkan saldo anggota di daftar dan detail', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $member = memberWithBalance(25000);

    $this->getJson('/api/v1/members')->assertOk()->assertJsonPath('data.0.balance', 25000);
    $this->getJson("/api/v1/members/{$member->id}")->assertOk()->assertJsonPath('data.balance', 25000);
});

it('menilai tanggal bergabung dengan hari WIB, bukan UTC (AR-17)', function () {
    // 18 Des 02.00 WIB = 17 Des 19.00 UTC.
    $this->travelTo('2026-12-17 19:00:00');
    $this->actingAs(userWithRole(Role::Admin));

    $this->postJson('/api/v1/members', memberPayload(['joined_at' => '2026-12-18']))->assertCreated();

    $this->postJson('/api/v1/members', memberPayload(['member_number' => '22', 'name' => 'Rina Wati', 'joined_at' => '2026-12-19']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.joined_at.0', 'Tanggal bergabung tidak boleh melewati 2026-12-18.');
});
