<?php

use App\Enums\Role;
use App\Models\Category;
use App\Models\WorkUnit;

dataset('master data', [
    'unit kerja' => ['/api/v1/work-units'],
    'kategori' => ['/api/v1/categories'],
    'satuan' => ['/api/v1/units'],
]);

it('admin dapat menambah, mengubah, dan menonaktifkan', function (string $url) {
    $this->actingAs(userWithRole(Role::Admin));

    $id = $this->postJson($url, ['name' => 'Farmasi'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Farmasi')
        ->assertJsonPath('data.is_active', true)
        ->json('data.id');

    $this->patchJson("{$url}/{$id}", ['name' => 'Farmasi Rawat Jalan', 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.name', 'Farmasi Rawat Jalan')
        ->assertJsonPath('data.is_active', false);

    $this->getJson("{$url}?is_active=0")->assertOk()->assertJsonCount(1, 'data');
})->with('master data');

it('menolak nama ganda', function (string $url) {
    $this->actingAs(userWithRole(Role::Admin));
    $this->postJson($url, ['name' => 'Umum'])->assertCreated();

    $this->postJson($url, ['name' => 'Umum'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.name.0', 'Nama sudah dipakai.');
})->with('master data');

it('mengizinkan ubah tanpa mengganti nama sendiri', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $unit = WorkUnit::factory()->create(['name' => 'IGD']);

    $this->patchJson("/api/v1/work-units/{$unit->id}", ['name' => 'IGD'])->assertOk();
});

it('kasir hanya dapat membaca, anggota ditolak', function () {
    Category::factory()->create();

    $this->actingAs(userWithRole(Role::Kasir));
    $this->getJson('/api/v1/categories')->assertOk();
    $this->postJson('/api/v1/categories', ['name' => 'Baru'])->assertForbidden();

    $this->actingAs(userWithRole(Role::Anggota));
    $this->getJson('/api/v1/categories')->assertForbidden();
});

it('mencari berdasarkan nama dan memakai paginasi', function () {
    $this->actingAs(userWithRole(Role::Admin));
    Category::factory()->create(['name' => 'Sembako']);
    Category::factory()->create(['name' => 'Minuman']);

    $this->getJson('/api/v1/categories?q=semb')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Sembako')
        ->assertJsonPath('meta.per_page', 25);
});
