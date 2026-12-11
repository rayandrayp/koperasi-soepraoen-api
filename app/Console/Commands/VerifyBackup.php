<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('backup:verify {file? : Berkas .sql.gz; default backup terbaru}')]
#[Description('Memulihkan backup ke database sementara lalu memeriksa tabel inti serta kecocokan stok dan saldo dengan buku mutasinya.')]
class VerifyBackup extends Command
{
    public function handle(BackupService $backups): int
    {
        try {
            $file = $this->argument('file');
            $result = $backups->verify(is_string($file) ? $file : null);
        } catch (Throwable $e) {
            Log::error('Verifikasi backup gagal.', ['error' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Backup: '.$result['file']);
        $this->line("{$result['tables']} tabel dipulihkan.");
        $this->table(['Tabel', 'Baris'], array_map(fn (string $table, int $rows) => [$table, $rows], array_keys($result['rows']), $result['rows']));

        if ($result['problems'] !== []) {
            Log::error('Verifikasi backup menemukan masalah.', ['file' => basename($result['file']), 'problems' => $result['problems']]);
            foreach ($result['problems'] as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }

        Log::info('Verifikasi backup berhasil.', ['file' => basename($result['file'])]);
        $this->info('Restore berhasil dan data konsisten.');

        return self::SUCCESS;
    }
}
