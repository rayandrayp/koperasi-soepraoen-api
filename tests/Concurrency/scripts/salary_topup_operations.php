<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi top-up potong gaji:
 *   php salary_topup_operations.php <batch_id> <admin_id> <funds_received> <idempotency_key>
 * Mencetak JSON {"ok": n, "rejected": n, "code": "..."}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\SalaryTopupBatch;
use App\Models\User;
use App\Services\SalaryTopupService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$result = ['ok' => 0, 'rejected' => 0, 'code' => null];

try {
    $app->make(SalaryTopupService::class)->confirm(
        SalaryTopupBatch::query()->findOrFail((int) $argv[1]),
        (int) $argv[3],
        User::query()->findOrFail((int) $argv[2]),
        $argv[4],
    );
    $result['ok']++;
} catch (BusinessException $e) {
    if (! in_array($e->errorCode, [ErrorCode::ImportAlreadyCommitted, ErrorCode::PeriodAlreadyConfirmed], true)) {
        fwrite(STDERR, $e->errorCode->value.': '.$e->getMessage());
        exit(1);
    }
    $result['rejected']++;
    $result['code'] = $e->errorCode->value;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage());
    exit(1);
}

echo json_encode($result);
