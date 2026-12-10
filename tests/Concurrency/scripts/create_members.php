<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi:
 * php create_members.php <work_unit_id> <jumlah>
 * Keluar dengan kode 1 bila ada kegagalan, agar test dapat mendeteksinya.
 */

use App\Services\MemberService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$service = $app->make(MemberService::class);

try {
    for ($i = 0; $i < (int) $argv[2]; $i++) {
        $service->create([
            'name' => 'Anggota Uji',
            'work_unit_id' => (int) $argv[1],
            'joined_at' => '2025-01-01',
            'salary_deduction_amount' => 0,
        ], withPassword: false);
    }
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage());
    exit(1);
}
