<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

/**
 * Konfigurasi yang tidak boleh dipakai di production.
 */
final class ProductionGuard
{
    /**
     * Menolak melayani permintaan HTTP di production bila konfigurasi tidak aman. Perintah artisan tetap boleh
     * berjalan: `composer install` (package:discover) sebelum `.env` ada, `key:generate`, dan `config:cache`
     * dibutuhkan justru untuk memperbaiki konfigurasi tersebut.
     */
    public static function enforce(Application $app): void
    {
        if (! $app->isProduction() || $app->runningInConsole()) {
            return;
        }

        $problems = self::problems($app->make('config'));
        if ($problems !== []) {
            throw new LogicException('Konfigurasi production tidak aman: '.implode(' ', $problems));
        }
    }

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
        if ($config->get('koperasi.bridging.environment') !== 'production') {
            $problems[] = 'BRIDGING_ENVIRONMENT harus production.';
        }
        if (str_starts_with((string) $config->get('sanctum.token_prefix'), 'rstdev_')) {
            $problems[] = 'SANCTUM_TOKEN_PREFIX tidak boleh berawalan rstdev_ (token instans dev).';
        }
        if ($config->get('koperasi.api_docs_enabled') === true) {
            $problems[] = 'SCRAMBLE_DOCS_ENABLED harus false.';
        }

        return $problems;
    }
}
