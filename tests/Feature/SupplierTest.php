<?php

use App\Enums\Role;
use App\Models\Supplier;

it('admin menambah, mencari, dan menonaktifkan supplier', function () {
    $this->actingAs(userWithRole(Role::Admin));

    $id = $this->postJson('/api/v1/suppliers', [
        'name' => 'CV Sumber Makmur',
        'contact_person' => 'Pak Hadi',
        'phone' => '(0341) 555-123',
        'address' => 'Jl. Soepraoen, Malang',
    ])->assertCreated()
        ->assertJsonPath('data.name', 'CV Sumber Makmur')
        ->assertJsonPath('data.is_active', true)
        ->json('data.id');

    $this->patchJson("/api/v1/suppliers/{$id}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->getJson('/api/v1/suppliers?q=makmur&is_active=0')->assertJsonCount(1, 'data');
});

it('memvalidasi supplier', function () {
    $this->actingAs(userWithRole(Role::Admin));
    Supplier::factory()->create(['name' => 'PT Ada']);

    $this->postJson('/api/v1/suppliers', ['name' => 'PT Ada', 'phone' => 'telp kantor'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.name.0', 'Nama sudah dipakai.')
        ->assertJsonPath('errors.phone.0', 'Nomor telepon hanya boleh berisi angka, spasi, +, -, dan tanda kurung (6–20 karakter).');
});

it('kasir dan anggota tidak dapat mengakses supplier', function (Role $role) {
    $this->actingAs(userWithRole($role));

    $this->getJson('/api/v1/suppliers')->assertForbidden();
    $this->postJson('/api/v1/suppliers', ['name' => 'X'])->assertForbidden();
})->with([Role::Kasir, Role::Anggota]);
