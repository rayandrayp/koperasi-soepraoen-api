<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi kasir:
 *   php pos_operations.php sell <product_id> <user_id> <jumlah_percobaan> <harga> [idempotency_key]
 * Setiap percobaan menjual 1 unit tunai lewat shift terbuka milik pengguna. Bila
 * idempotency_key diberikan, semua percobaan memakai key yang sama.
 * Mencetak JSON {"ok": n, "insufficient": n, "replayed": n}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Enums\PaymentMethod;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\SaleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, , $productId, $userId, $times, $price] = $argv;
$fixedKey = $argv[6] ?? null;
$user = User::query()->findOrFail((int) $userId);
$result = ['ok' => 0, 'insufficient' => 0, 'replayed' => 0];

try {
    for ($i = 0; $i < (int) $times; $i++) {
        try {
            [, $replayed] = $app->make(SaleService::class)->create(
                $user,
                [['product_id' => (int) $productId, 'quantity' => 1]],
                null,
                null,
                [['method' => PaymentMethod::Cash, 'amount' => (int) $price, 'cash_received' => (int) $price]],
                null,
                $fixedKey ?? (string) Str::uuid(),
                hash('sha256', 'sama'),
            );
            $result[$replayed ? 'replayed' : 'ok']++;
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
