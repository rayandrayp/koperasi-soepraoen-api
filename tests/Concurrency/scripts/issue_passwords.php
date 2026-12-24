<?php

/**
 * Dijalankan sebagai proses terpisah oleh test konkurensi password massal:
 *   php issue_passwords.php <member_id> [member_id ...]
 * Mencetak JSON {"<member_id>": "<password>"} untuk anggota yang diterbitkan proses ini.
 */

use App\Services\MemberService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $result = $app->make(MemberService::class)->issuePasswords(array_map(intval(...), array_slice($argv, 1)), false);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage());
    exit(1);
}

echo json_encode((object) collect($result['issued'])->mapWithKeys(fn (array $row) => [$row['member']->id => $row['password']])->all());
