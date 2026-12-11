<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi potong gaji simpan pinjam:
 *   php savings_loan_posting_operations.php post <posting_id> <admin_id> <idempotency_key> <control_total>
 *   php savings_loan_posting_operations.php pay <loan_id> <admin_id> <idempotency_key>
 * Mencetak JSON {"ok": n, "rejected": n, "code": "..."}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\Loan;
use App\Models\SavingsLoanPosting;
use App\Models\User;
use App\Services\LoanService;
use App\Services\SavingsLoanPostingService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$result = ['ok' => 0, 'rejected' => 0, 'code' => null];

try {
    $admin = User::query()->findOrFail((int) $argv[3]);
    if ($argv[1] === 'post') {
        $app->make(SavingsLoanPostingService::class)->post(SavingsLoanPosting::query()->findOrFail((int) $argv[2]), (int) $argv[5], $admin, $argv[4]);
    } else {
        $app->make(LoanService::class)->payInstallment(Loan::query()->findOrFail((int) $argv[2]), $admin, $argv[4]);
    }
    $result['ok']++;
} catch (BusinessException $e) {
    $expected = [ErrorCode::ImportAlreadyCommitted, ErrorCode::PeriodAlreadyPosted, ErrorCode::ImportStale, ErrorCode::LoanInvalidStatus];
    if (! in_array($e->errorCode, $expected, true)) {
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
