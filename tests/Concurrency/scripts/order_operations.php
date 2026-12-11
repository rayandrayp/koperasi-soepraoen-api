<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi pesanan online:
 *   php order_operations.php checkout <member_id> <product_id> <quantity>   (bayar di toko)
 *   php order_operations.php sale <cashier_id> <product_id> <quantity> <amount>   (penjualan tunai kasir)
 * Mencetak JSON {"ok": n, "rejected": n, "code": "..."}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Enums\OrderPaymentMethod;
use App\Enums\PaymentMethod;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SaleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1];
$items = [['product_id' => (int) $argv[3], 'quantity' => (int) $argv[4]]];
$result = ['ok' => 0, 'rejected' => 0, 'code' => null];

try {
    if ($mode === 'checkout') {
        $app->make(OrderService::class)->checkout(
            Member::query()->findOrFail((int) $argv[2]),
            $items,
            OrderPaymentMethod::PayAtStore,
            null,
            (string) Str::uuid(),
            hash('sha256', 'sama'),
        );
    } else {
        $amount = (int) $argv[5];
        $app->make(SaleService::class)->create(
            User::query()->findOrFail((int) $argv[2]),
            $items,
            null,
            null,
            [['method' => PaymentMethod::Cash, 'amount' => $amount, 'cash_received' => $amount, 'pay_token_id' => null, 'pos_bill_id' => null, 'qris_payment_id' => null]],
            null,
            (string) Str::uuid(),
            hash('sha256', 'sama'),
        );
    }
    $result['ok']++;
} catch (BusinessException $e) {
    if ($e->errorCode !== ErrorCode::StockInsufficient) {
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
