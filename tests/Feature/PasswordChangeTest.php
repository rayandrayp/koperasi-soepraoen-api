<?php

use App\Enums\Role;

beforeEach(function () {
    $this->user = userWithRole(Role::Kasir, ['must_change_password' => true]);
    $this->actingAs($this->user);
});

it('menolak password saat ini yang salah', function () {
    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'salah',
        'password' => 'kopitubruk77',
        'password_confirmation' => 'kopitubruk77',
    ])->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'Password saat ini salah.');
});

it('menolak password baru yang lemah atau tidak dikonfirmasi', function (array $payload, string $field) {
    $this->postJson('/api/v1/auth/change-password', ['current_password' => 'password', ...$payload])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'terlalu pendek' => [['password' => 'abc12', 'password_confirmation' => 'abc12'], 'password'],
    'tanpa angka' => [['password' => 'hanyahuruf', 'password_confirmation' => 'hanyahuruf'], 'password'],
    'konfirmasi beda' => [['password' => 'kopitubruk77', 'password_confirmation' => 'kopitubruk78'], 'password'],
    'kata umum dan angka' => [['password' => 'Password-123', 'password_confirmation' => 'Password-123'], 'password'],
    'sama dengan lama' => [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
]);

it('menolak password yang memuat NRP sendiri', function (string $password, bool $allowed) {
    $this->actingAs(userWithRole(Role::Anggota, ['username' => '11980012345']));

    $response = $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'password',
        'password' => $password,
        'password_confirmation' => $password,
    ]);

    $allowed
        ? $response->assertOk()
        : $response->assertUnprocessable()->assertJsonPath('errors.password.0', 'Password tidak boleh memuat NRP atau username Anda.');
})->with([
    'NRP dan huruf' => ['budi11980012345', false],
    'NRP dipisah tanda baca' => ['Budi-1198-0012-345', false],
    'sebagian NRP' => ['budi-12345-melati', true],
]);

it('memblokir fitur lain sampai password diganti', function () {
    $this->getJson('/api/v1/products')->assertForbidden()->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.must_change_password', true);

    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'password',
        'password' => 'kopitubruk77',
        'password_confirmation' => 'kopitubruk77',
    ])->assertOk();

    expect($this->user->fresh()?->must_change_password)->toBeFalse();
    $this->getJson('/api/v1/products')->assertOk();
});
