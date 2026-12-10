<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class AdminAwalSeeder extends Seeder
{
    public function run(): void
    {
        /** @var array{username: string, name: string, password: string|null} $config */
        $config = config('koperasi.admin_awal');

        if (blank($config['password'])) {
            throw new RuntimeException('ADMIN_PASSWORD belum diisi di .env.');
        }

        $user = User::query()->firstOrCreate(
            ['username' => $config['username']],
            ['name' => $config['name'], 'password' => $config['password'], 'is_active' => true],
        );

        $user->assignRole(Role::Admin->value);
    }
}
