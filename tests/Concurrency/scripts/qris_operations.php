<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi QRIS:
 *   php qris_operations.php sale <payment_id> <cashier_id> <product_id> <amount>
 *   php qris_operations.php notify <order_id>
 * `notify` memakai gateway tiruan (cache database) yang menganggap signature selalu valid.
 * Mencetak JSON {"ok": n, "rejected": n, "code": "..."}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Enums\PaymentMethod;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use App\Services\QrisPaymentService;
use App\Services\SaleService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1];
$result = ['ok' => 0, 'rejected' => 0, 'code' => null];

try {
    if ($mode === 'sale') {
        $amount = (int) $argv[5];
        $app->make(SaleService::class)->create(
            User::query()->findOrFail((int) $argv[3]),
            [['product_id' => (int) $argv[4], 'quantity' => 1]],
            null,
            null,
            [['method' => PaymentMethod::Qris, 'amount' => $amount, 'cash_received' => null, 'pay_token_id' => null, 'pos_bill_id' => null, 'qris_payment_id' => (int) $argv[2]]],
            null,
            (string) Str::uuid(),
            hash('sha256', 'sama'),
        );
    } else {
        $app->instance(PaymentGateway::class, new class($app->make(Repository::class)) extends FakeGateway
        {
            public function verifyNotification(array $payload): bool
            {
                return true;
            }
        });
        $app->make(QrisPaymentService::class)->handleNotification(['order_id' => $argv[2], 'transaction_status' => 'settlement'], '127.0.0.1');
    }
    $result['ok']++;
} catch (BusinessException $e) {
    if ($e->errorCode !== ErrorCode::QrisPaymentUsed) {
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
