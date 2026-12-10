<?php

namespace Tests;

use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Peran dasar disiapkan sekali setelah migrasi. */
    protected bool $seed = true;

    protected string $seeder = RoleSeeder::class;
}
