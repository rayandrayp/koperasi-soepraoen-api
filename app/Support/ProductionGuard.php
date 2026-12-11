<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * Konfigurasi yang tidak boleh dipakai di production. Aplikasi menolak berjalan bila ada yang dilanggar.
 */
final class ProductionGuard
{
    /**
     * @return list<string>
     */
    public static function problems(Repository $config): array
    {
        $problems = [];

        if ($config->get('app.debug') === true) {
            $problems[] = 'APP_DEBUG harus false.';
        }
        if (in_array($config->get('app.key'), [null, ''], true)) {
            $problems[] = 'APP_KEY belum diisi.';
        }
        if ($config->get('koperasi.payments.gateway') === 'fake') {
            $problems[] = 'PAYMENT_GATEWAY tidak boleh fake.';
        }
        if (! str_starts_with((string) $config->get('app.url'), 'https://')) {
            $problems[] = 'APP_URL harus https://.';
        }

        return $problems;
    }
}
