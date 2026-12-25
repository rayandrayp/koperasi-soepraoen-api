<?php

use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\User;
use App\Services\MemberService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

/**
 * Anggota seperti hasil impor: akun aktif tanpa password.
 *
 * @param  array<string, mixed>  $attributes
 */
function memberWithoutPassword(array $attributes = []): Member
{
    $member = Member::factory()->create($attributes);
    $member->user->forceFill(['password' => null, 'must_change_password' => true])->save();

    return $member;
}

/**
 * @param  list<Member>  $members
 */
function issuePasswords(array $members, bool $reissue = false): TestResponse
{
    return test()->postJson('/api/v1/members/issue-passwords', [
        'member_ids' => array_map(fn (Member $member) => $member->id, $members),
        'reissue' => $reissue,
    ]);
}

beforeEach(function () {
    $this->travelTo('2027-01-02 03:00:00');
    $this->actingAs(userWithRole(Role::Admin));
});

it('menerbitkan password sementara untuk anggota hasil impor', function () {
    $b = memberWithoutPassword(['member_number' => '31002']);
    $a = memberWithoutPassword(['member_number' => '31001', 'name' => 'Ani']);

    $response = issuePasswords([$b, $a])
        ->assertOk()
        ->assertJsonCount(2, 'data.issued')
        ->assertJsonCount(0, 'data.skipped')
        ->assertJsonPath('data.expires_at', '2027-02-01T03:00:00+00:00')
        ->assertJsonPath('data.issued.0.member_number', '31001')
        ->assertJsonPath('data.issued.0.name', 'Ani')
        ->assertJsonPath('data.issued.0.work_unit', $a->workUnit->name);

    foreach ([[$a, 0], [$b, 1]] as [$member, $index]) {
        $password = $response->json("data.issued.{$index}.temporary_password");
        $user = $member->user->refresh();
        expect($password)->toMatch('/^[abcdefghjkmnpqrstuvwxyz23456789]{10}$/')
            ->and(Hash::check($password, (string) $user->password))->toBeTrue()
            ->and($user->must_change_password)->toBeTrue();
    }

    $log = AuditLog::query()->where('action', 'member.password_issued')->get();
    expect($log)->toHaveCount(2)
        ->and($log->toJson())->not->toContain($response->json('data.issued.0.temporary_password'));
});

it('melewati akun nonaktif, akun yang sudah aktif, dan password yang masih berlaku', function () {
    $new = memberWithoutPassword(['member_number' => '1']);
    $inactive = memberWithoutPassword(['member_number' => '2']);
    app(MemberService::class)->setStatus($inactive, MemberStatus::Inactive);
    $activated = Member::factory()->create(['member_number' => '3']);
    $issued = memberWithoutPassword(['member_number' => '4']);
    $oldPassword = issuePasswords([$issued])->json('data.issued.0.temporary_password');
    $activatedHash = $activated->user->password;

    issuePasswords([$new, $inactive, $activated, $issued])
        ->assertOk()
        ->assertJsonCount(1, 'data.issued')
        ->assertJsonPath('data.issued.0.member_id', $new->id)
        ->assertJsonPath('data.skipped.0.reason', 'account_inactive')
        ->assertJsonPath('data.skipped.1.reason', 'already_activated')
        ->assertJsonPath('data.skipped.2.reason', 'already_issued');

    expect($activated->user->refresh()->password)->toBe($activatedHash)
        ->and(Hash::check($oldPassword, (string) $issued->user->refresh()->password))->toBeTrue();
});

it('reissue mengganti password yang belum dipakai dan mengakhiri sesinya, tetapi tidak menyentuh akun aktif', function () {
    config(['session.driver' => 'database']);
    $issued = memberWithoutPassword(['member_number' => '1']);
    $activated = Member::factory()->create(['member_number' => '2']);
    $oldPassword = issuePasswords([$issued])->json('data.issued.0.temporary_password');
    foreach ([$issued, $activated] as $member) {
        DB::table('sessions')->insert(['id' => "sesi-{$member->id}", 'user_id' => $member->user_id, 'payload' => '', 'last_activity' => now()->timestamp]);
    }

    issuePasswords([$issued, $activated], reissue: true)
        ->assertJsonCount(1, 'data.issued')
        ->assertJsonPath('data.skipped.0.reason', 'already_activated');

    expect(Hash::check($oldPassword, (string) $issued->user->refresh()->password))->toBeFalse()
        ->and(DB::table('sessions')->whereIn('user_id', [$issued->user_id, $activated->user_id])->pluck('user_id')->all())->toBe([$activated->user_id]);
});

it('password sementara ditolak setelah masa berlakunya habis, lalu bisa diterbitkan lagi tanpa reissue', function () {
    $member = memberWithoutPassword(['member_number' => '31000']);
    $password = issuePasswords([$member])->json('data.issued.0.temporary_password');
    $admin = auth()->user();
    auth()->guard('web')->logout();
    auth()->forgetGuards();
    $this->withHeader('Referer', 'http://localhost');

    $this->travelTo('2027-02-01 03:00:01');
    $this->postJson('/api/v1/auth/login', ['username' => $member->user->username, 'password' => $password])
        ->assertForbidden()
        ->assertJsonPath('code', 'TEMPORARY_PASSWORD_EXPIRED');
    $this->postJson('/api/v1/auth/login', ['username' => $member->user->username, 'password' => 'salah'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');

    $this->actingAs($admin);
    issuePasswords([$member])->assertJsonCount(1, 'data.issued');
});

it('password yang sudah diganti anggota tidak kedaluwarsa', function () {
    $member = memberWithoutPassword(['member_number' => '31000']);
    $password = issuePasswords([$member])->json('data.issued.0.temporary_password');
    auth()->guard('web')->logout();
    auth()->forgetGuards();
    $this->withHeader('Referer', 'http://localhost');

    $this->travelTo('2027-02-01 02:59:00');
    $this->postJson('/api/v1/auth/login', ['username' => $member->user->username, 'password' => $password])->assertOk();
    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => $password,
        'password' => 'kopitubruk77',
        'password_confirmation' => 'kopitubruk77',
    ])->assertOk()->assertJsonPath('data.username', $member->user->username);
    $this->postJson('/api/v1/auth/logout')->assertNoContent();

    $this->travelTo('2027-06-01 03:00:00');
    $this->postJson('/api/v1/auth/login', ['username' => $member->user->username, 'password' => 'kopitubruk77'])->assertOk();
    expect($member->user->refresh()->temporary_password_expires_at)->toBeNull();
});

it('masa berlaku juga dipasang pada anggota baru dan reset satu per satu, tetapi tidak pada akun staf', function () {
    config(['koperasi.member_password_days' => 7]);
    $member = Member::factory()->create();
    $this->postJson("/api/v1/members/{$member->id}/reset-password")->assertOk();
    $created = app(MemberService::class)->create([
        'member_number' => '31000',
        'name' => 'Dewi',
        'work_unit_id' => $member->work_unit_id,
        'joined_at' => '2026-12-01',
    ])['member'];
    $staff = app(UserService::class)->create('kasir.baru', 'Kasir', Role::Kasir)['user'];

    expect($member->user->refresh()->temporary_password_expires_at?->toDateString())->toBe('2027-01-09')
        ->and($created->user->temporary_password_expires_at?->toDateString())->toBe('2027-01-09')
        ->and($staff->refresh()->temporary_password_expires_at)->toBeNull();
});

it('menyaring anggota menurut status akun', function () {
    $none = memberWithoutPassword();
    $issued = memberWithoutPassword();
    $activated = Member::factory()->create();
    issuePasswords([$issued])->assertOk();

    foreach (['no_password' => $none, 'temporary' => $issued, 'activated' => $activated] as $status => $member) {
        $this->getJson("/api/v1/members?account_status={$status}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $member->id)
            ->assertJsonPath('data.0.account.status', $status);
    }
    $this->getJson('/api/v1/members?account_status=lain')->assertUnprocessable();
});

it('memvalidasi daftar anggota dan membatasi untuk admin', function () {
    $member = memberWithoutPassword();
    $url = '/api/v1/members/issue-passwords';

    $this->postJson($url, ['member_ids' => []])->assertUnprocessable();
    $this->postJson($url, ['member_ids' => range(1, 51)])->assertUnprocessable()->assertJsonValidationErrors('member_ids');
    $this->postJson($url, ['member_ids' => [$member->id, $member->id]])->assertUnprocessable();
    $this->postJson($url, ['member_ids' => [$member->id, 999999]])->assertUnprocessable()->assertJsonValidationErrors('member_ids.1');

    foreach ([Role::Kasir, Role::Anggota] as $role) {
        $this->actingAs(userWithRole($role));
        issuePasswords([$member])->assertForbidden();
    }
    expect(User::query()->whereKey($member->user_id)->value('password'))->toBeNull();
});
