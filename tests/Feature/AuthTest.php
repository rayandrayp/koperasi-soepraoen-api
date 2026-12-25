<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\User;
use App\Services\LoginFailureLimiter;

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost');
});

it('menerbitkan cookie XSRF untuk SPA', function () {
    $this->get('/sanctum/csrf-cookie')
        ->assertNoContent()
        ->assertCookie('XSRF-TOKEN');
});

it('masuk dengan username dan password lalu mengembalikan profil dan peran', function () {
    $user = userWithRole(Role::Kasir, ['username' => 'rani']);

    $this->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.username', 'rani')
        ->assertJsonPath('data.roles', ['kasir']);

    $this->assertAuthenticatedAs($user, 'web');
    expect($user->fresh()?->last_login_at)->not->toBeNull();
});

it('anggota masuk memakai nomor anggota sebagai username', function () {
    userWithRole(Role::Anggota, ['username' => 'SPR-0003']);

    $this->postJson('/api/v1/auth/login', ['username' => 'SPR-0003', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.roles', ['anggota']);
});

it('menolak password salah dan username tidak dikenal dengan pesan yang sama', function (string $username) {
    User::factory()->create(['username' => 'rani']);

    $this->postJson('/api/v1/auth/login', ['username' => $username, 'password' => 'salah'])
        ->assertStatus(401)
        ->assertExactJson([
            'message' => 'Username atau password salah.',
            'code' => 'INVALID_CREDENTIALS',
        ]);

    $this->assertGuest('web');
})->with(['rani', 'tidak-ada']);

it('menolak akun nonaktif', function () {
    User::factory()->inactive()->create(['username' => 'lama']);

    $this->postJson('/api/v1/auth/login', ['username' => 'lama', 'password' => 'password'])
        ->assertForbidden()
        ->assertJsonPath('code', 'ACCOUNT_INACTIVE');

    $this->assertGuest('web');
});

it('memvalidasi input login', function () {
    $this->postJson('/api/v1/auth/login', [])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors(['username', 'password']);
});

it('membatasi percobaan login 5 kali per menit', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'salah'])->assertStatus(401);
    }

    $this->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'salah'])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
        ->assertHeader('Retry-After');
});

it('tidak menerima bentuk lain dari username yang disamakan oleh database', function (string $username, int $status) {
    User::factory()->create(['username' => 'rani31001']);

    $this->postJson('/api/v1/auth/login', ['username' => $username, 'password' => 'password'])->assertStatus($status);
})->with([
    'huruf besar' => ['RANI31001', 200],
    'angka lebar penuh' => ['rani３1001', 401],
    'huruf beraksen' => ['ráni31001', 401],
    'karakter kontrol' => ["ra\x01ni31001", 401],
]);

it('menahan IP yang gagal masuk ke banyak akun, tanpa menahan IP lain', function () {
    config(['koperasi.login_failures_per_ip' => 3]);
    User::factory()->create(['username' => 'rani']);
    User::factory()->create(['username' => 'budi']);

    foreach (['rani', 'budi', 'tidak-ada'] as $username) {
        $this->postJson('/api/v1/auth/login', ['username' => $username, 'password' => 'salah'])->assertStatus(401);
    }

    $this->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'password'])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
        ->assertHeader('Retry-After');
    $this->assertGuest('web');

    $log = AuditLog::query()->where('action', 'auth.login_limited')->sole();
    expect($log->ip_address)->toBe('127.0.0.1')
        ->and($log->auditable_id)->toBeNull()
        ->and($log->new_values)->toEqual(['scope' => 'ip', 'failures' => 3]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])
        ->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'password'])->assertOk();
});

it('login yang berhasil tidak dihitung ke batas IP', function () {
    config(['koperasi.login_failures_per_ip' => 2]);

    foreach (['rani', 'budi', 'sari'] as $username) {
        User::factory()->create(['username' => $username]);
        $this->postJson('/api/v1/auth/login', ['username' => $username, 'password' => 'password'])->assertOk();
    }
});

it('menahan akun yang dicoba dari banyak IP, lalu membukanya setelah 10 menit', function () {
    $target = User::factory()->create(['username' => 'rani']);
    User::factory()->create(['username' => 'budi']);
    $login = fn (string $ip, string $username, string $password) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/auth/login', ['username' => $username, 'password' => $password]);

    foreach (range(1, LoginFailureLimiter::MAX_PER_ACCOUNT) as $i) {
        $login("10.2.0.{$i}", 'rani', 'salah')->assertStatus(401);
    }

    $login('10.3.0.1', 'rani', 'password')->assertTooManyRequests()->assertHeader('Retry-After');

    $log = AuditLog::query()->where('action', 'auth.login_limited')->sole();
    expect($log->auditable_id)->toBe($target->id)
        ->and($log->new_values)->toEqual(['scope' => 'account', 'failures' => LoginFailureLimiter::MAX_PER_ACCOUNT, 'username' => 'rani']);

    $login('10.3.0.1', 'budi', 'password')->assertOk();
    $this->travel(601)->seconds();
    $login('10.3.0.1', 'rani', 'password')->assertOk();
});

it('satu IP yang terus mencoba tidak bisa menahan akun orang lain', function () {
    config(['koperasi.login_failures_per_ip' => 1000]);
    User::factory()->create(['username' => 'rani']);

    foreach (range(1, 10) as $minute) {
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'salah'])->assertStatus(401);
        }
        $this->travel(59)->seconds();
        $this->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'salah'])->assertTooManyRequests();
        $this->travel(2)->seconds();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])
        ->postJson('/api/v1/auth/login', ['username' => 'rani', 'password' => 'password'])->assertOk();
});

it('menolak /me tanpa sesi', function () {
    $this->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Silakan masuk terlebih dahulu.', 'code' => 'UNAUTHENTICATED']);
});

it('menjalankan alur sesi masuk, /me, lalu keluar', function () {
    userWithRole(Role::Admin, ['username' => 'hartini']);

    $this->postJson('/api/v1/auth/login', ['username' => 'hartini', 'password' => 'password'])->assertOk();

    $this->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.username', 'hartini')
        ->assertJsonPath('data.roles', ['admin']);

    $this->postJson('/api/v1/auth/logout')->assertNoContent();

    $this->assertGuest('web');
});

it('menampilkan data keanggotaan termasuk nomor HP dan tanggal bergabung di /me', function () {
    $member = Member::factory()->create(['phone' => '081234567890', 'joined_at' => '2020-03-15']);
    $tanpaHp = Member::factory()->create(['phone' => null, 'joined_at' => '2024-07-01']);

    $this->actingAs($member->user)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.member.member_number', $member->member_number)
        ->assertJsonPath('data.member.phone', '081234567890')
        ->assertJsonPath('data.member.joined_at', '2020-03-15');

    $this->actingAs($tanpaHp->user)->getJson('/api/v1/me')
        ->assertJsonPath('data.member.phone', null)
        ->assertJsonPath('data.member.joined_at', '2024-07-01');
});
