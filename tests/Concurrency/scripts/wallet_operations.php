<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi saldo:
 *   php wallet_operations.php claim <code> <cashier_id>
 *   php wallet_operations.php pay <pay_token_id> <cashier_id> <product_id> <amount>
 * Mencetak JSON {"ok": n, "rejected": n, "code": "..."}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Enums\PaymentMethod;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\PayTokenService;
use App\Services\SaleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1];
$cashier = User::query()->findOrFail((int) $argv[3]);
$result = ['ok' => 0, 'rejected' => 0, 'code' => null];
$expected = $mode === 'claim' ? ErrorCode::PayCodeUsed : ErrorCode::WalletInsufficient;

try {
    if ($mode === 'claim') {
        $app->make(PayTokenService::class)->claim($argv[2], 10000, $cashier);
    } else {
        $amount = (int) $argv[5];
        $app->make(SaleService::class)->create(
            $cashier,
            [['product_id' => (int) $argv[4], 'quantity' => 1]],
            null,
            null,
            [['method' => PaymentMethod::Wallet, 'amount' => $amount, 'cash_received' => null, 'pay_token_id' => (int) $argv[2], 'pos_bill_id' => null]],
            null,
            (string) Str::uuid(),
            hash('sha256', 'sama'),
        );
    }
    $result['ok']++;
} catch (BusinessException $e) {
    if ($e->errorCode !== $expected) {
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
