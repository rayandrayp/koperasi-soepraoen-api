<?php

namespace App\Console\Commands;

use App\Enums\BridgingScope;
use App\Services\IntegrationClientService;
use Database\Seeders\BridgingSandboxSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bridging:sandbox-reset {--force : Jalankan tanpa konfirmasi}')]
#[Description('Mengosongkan database dev/sandbox, mengisi ulang data sintetis, dan membuat ulang klien "PUSKOPAD Sandbox".')]
class BridgingSandboxReset extends Command
{
    public const CLIENT_NAME = 'PUSKOPAD Sandbox';

    public function handle(IntegrationClientService $clients): int
    {
        if (app()->isProduction() || config('koperasi.bridging.environment') !== 'sandbox') {
            $this->error('Hanya boleh dijalankan di instans dev: APP_ENV bukan production dan BRIDGING_ENVIRONMENT=sandbox.');

            return self::FAILURE;
        }

        // Diperiksa sebelum migrate:fresh; seeder admin baru menolaknya setelah database terlanjur kosong.
        if (blank(config('koperasi.admin_awal.password'))) {
            $this->error('ADMIN_PASSWORD belum diisi di .env. Isi, jalankan config:cache, lalu ulangi. Database tidak diubah.');

            return self::FAILURE;
        }

        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (! $this->option('force') && ! $this->confirm("Semua data di database \"{$database}\" akan dihapus dan diganti data sintetis. Lanjutkan?")) {
            $this->line('Dibatalkan.');

            return self::FAILURE;
        }

        $this->call('migrate:fresh', ['--force' => true]);
        $this->call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);
        $this->call('db:seed', ['--class' => BridgingSandboxSeeder::class, '--force' => true]);

        $client = $clients->create(self::CLIENT_NAME, ['0.0.0.0/0', '::/0'], 'Klien sandbox untuk tim PUSKOPAD; dibuat ulang oleh bridging:sandbox-reset.', null);
        $token = $clients->issueToken($client, 'sandbox', BridgingScope::cases(), null);

        $this->info("Sandbox direset. Klien \"{$client->name}\" menerima semua IP dan semua cakupan.");
        $this->line('Token (tampil sekali; token sandbox lama sudah tidak berlaku):');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
