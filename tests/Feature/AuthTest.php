<?php

use App\Enums\Role;
use App\Models\Member;
use App\Models\User;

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
