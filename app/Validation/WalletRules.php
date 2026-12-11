<?php

namespace App\Validation;

use Closure;

/**
 * Aturan PIN saldo: 6 digit, bukan angka sama semua atau berurutan.
 */
final class WalletRules
{
    public const PIN = ['string', 'digits:6'];

    /**
     * @return array<int, mixed>
     */
    public static function newPin(): array
    {
        return ['required', ...self::PIN, 'confirmed', function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && self::isWeak($value)) {
                $fail('PIN terlalu mudah ditebak. Hindari angka sama semua atau berurutan.');
            }
        }];
    }

    public static function isWeak(string $pin): bool
    {
        if (count(array_unique(str_split($pin))) === 1) {
            return true;
        }

        return str_contains('0123456789', $pin) || str_contains('9876543210', $pin);
    }
}
