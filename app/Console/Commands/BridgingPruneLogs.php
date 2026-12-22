<?php

namespace App\Console\Commands;

use App\Models\IntegrationAccessLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bridging:prune-logs')]
#[Description('Menghapus log akses API bridging yang lebih tua dari BRIDGING_LOG_KEEP_DAYS.')]
class BridgingPruneLogs extends Command
{
    public function handle(): int
    {
        $days = max(1, (int) config('koperasi.bridging.log_keep_days'));
        $deleted = IntegrationAccessLog::query()->where('created_at', '<', now()->subDays($days))->delete();

        $this->info("{$deleted} log akses lebih tua dari {$days} hari dihapus.");

        return self::SUCCESS;
    }
}
