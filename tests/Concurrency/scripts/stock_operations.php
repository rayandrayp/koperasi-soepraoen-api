<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi stok:
 *   php stock_operations.php take <product_id> <user_id> <jumlah_percobaan>
 *   php stock_operations.php purchase <product_id> <user_id> <jumlah_pembelian> <supplier_id>
 * Mencetak JSON {"ok": n, "insufficient": n}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Enums\StockAdjustmentReason;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\StockAdjustmentService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $mode, $productId, $userId, $times] = $argv;
$product = Product::query()->findOrFail((int) $productId);
$user = User::query()->findOrFail((int) $userId);
$result = ['ok' => 0, 'insufficient' => 0];

try {
    for ($i = 0; $i < (int) $times; $i++) {
        try {
            if ($mode === 'take') {
                $app->make(StockAdjustmentService::class)->adjust($product, -1, StockAdjustmentReason::Other, 'Uji konkurensi', $user);
            } else {
                $app->make(PurchaseService::class)->create(
                    ['supplier_id' => (int) $argv[5], 'purchased_on' => now()->toDateString()],
                    [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 1000]],
                    $user,
                );
            }
            $result['ok']++;
        } catch (BusinessException $e) {
            if ($e->errorCode !== ErrorCode::StockInsufficient) {
                throw $e;
            }
            $result['insufficient']++;
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage());
    exit(1);
}

echo json_encode($result);
