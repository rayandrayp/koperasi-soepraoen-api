<?php

use App\Enums\Role;

beforeEach(function () {
    $this->user = userWithRole(Role::Kasir, ['must_change_password' => true]);
    $this->actingAs($this->user);
});

it('menolak password saat ini yang salah', function () {
    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'salah',
        'password' => 'rahasia123',
        'password_confirmation' => 'rahasia123',
    ])->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'Password saat ini salah.');
});

it('menolak password baru yang lemah atau tidak dikonfirmasi', function (array $payload, string $field) {
    $this->postJson('/api/v1/auth/change-password', ['current_password' => 'password', ...$payload])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'terlalu pendek' => [['password' => 'abc12', 'password_confirmation' => 'abc12'], 'password'],
    'tanpa angka' => [['password' => 'hanyahuruf', 'password_confirmation' => 'hanyahuruf'], 'password'],
    'konfirmasi beda' => [['password' => 'rahasia123', 'password_confirmation' => 'rahasia124'], 'password'],
    'sama dengan lama' => [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
]);

it('memblokir fitur lain sampai password diganti', function () {
    $this->getJson('/api/v1/products')->assertForbidden()->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.must_change_password', true);

    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'password',
        'password' => 'rahasia123',
        'password_confirmation' => 'rahasia123',
    ])->assertOk();

    expect($this->user->fresh()?->must_change_password)->toBeFalse();
    $this->getJson('/api/v1/products')->assertOk();
});
