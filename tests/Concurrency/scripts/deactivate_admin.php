<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi akun staf:
 *   php deactivate_admin.php <target_admin_id> <actor_id>
 * Mencetak JSON {"ok": n, "rejected": n}. Keluar dengan kode 1 bila ada error lain.
 */

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$result = ['ok' => 0, 'rejected' => 0];

try {
    $app->make(UserService::class)->setActive(
        User::query()->findOrFail((int) $argv[1]),
        false,
        User::query()->findOrFail((int) $argv[2]),
    );
    $result['ok']++;
} catch (BusinessException $e) {
    if ($e->errorCode !== ErrorCode::LastAdminRequired) {
        fwrite(STDERR, $e->errorCode->value.': '.$e->getMessage());
        exit(1);
    }
    $result['rejected']++;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage());
    exit(1);
}

echo json_encode($result);
