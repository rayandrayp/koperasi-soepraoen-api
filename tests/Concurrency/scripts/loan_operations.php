<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi pinjaman:
 *   php loan_operations.php apply <member_id> <idempotency_key>
 *   php loan_operations.php pay <loan_id> <admin_id> <idempotency_key>
 *   php loan_operations.php deposit <member_id> <admin_id> <idempotency_key>   (setoran sukarela Rp10.000)
 * Mencetak JSON {"ok": n, "rejected": n, "code": "..."}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\Loan;
use App\Models\Member;
use App\Models\User;
use App\Services\LoanService;
use App\Services\SavingsService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$result = ['ok' => 0, 'rejected' => 0, 'code' => null];
$loans = $app->make(LoanService::class);

try {
    if ($argv[1] === 'apply') {
        $loans->apply(Member::query()->findOrFail((int) $argv[2]), 1000000, 6, 'Uji konkurensi', $argv[3]);
    } elseif ($argv[1] === 'deposit') {
        $app->make(SavingsService::class)->deposit(Member::query()->findOrFail((int) $argv[2]), 10000, null, User::query()->findOrFail((int) $argv[3]), $argv[4]);
    } else {
        $loans->payInstallment(Loan::query()->findOrFail((int) $argv[2]), User::query()->findOrFail((int) $argv[3]), $argv[4]);
    }
    $result['ok']++;
} catch (BusinessException $e) {
    if (! in_array($e->errorCode, [ErrorCode::LoanNotEligible, ErrorCode::LoanInvalidStatus], true)) {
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
