<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

it('dapat menyimpan cache konfigurasi untuk deployment', function () {
    // Proses dan berkas tersendiri: cache di bootstrap/cache akan ikut dipakai test lain yang berjalan paralel.
    $cache = 'storage/framework/testing/config-uji.php';
    File::ensureDirectoryExists(dirname(base_path($cache)));

    try {
        $result = Process::path(base_path())->env(['APP_CONFIG_CACHE' => $cache])->run([PHP_BINARY, 'artisan', 'config:cache']);

        expect($result->successful())->toBeTrue($result->output().$result->errorOutput())
            ->and(File::exists(base_path($cache)))->toBeTrue();
    } finally {
        File::delete(base_path($cache));
    }
});
