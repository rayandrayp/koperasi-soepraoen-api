<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('backup:database')]
#[Description('Membuat backup database (mysqldump + gzip) dan menghapus backup yang melewati batas simpan.')]
class BackupDatabase extends Command
{
    public function handle(BackupService $backups): int
    {
        try {
            $file = $backups->create();
        } catch (Throwable $e) {
            Log::error('Backup database gagal.', ['error' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $deleted = $backups->prune();
        Log::info('Backup database selesai.', ['file' => basename($file), 'bytes' => filesize($file), 'pruned' => count($deleted)]);
        $this->info('Backup dibuat: '.$file);
        $this->line(count($deleted).' backup lama dihapus.');

        return self::SUCCESS;
    }
}
