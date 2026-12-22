<?php

namespace App\Validation;

use Closure;

/**
 * Aturan validasi klien integrasi (API bridging).
 */
final class IntegrationRules
{
    /**
     * Daftar IP/CIDR yang diizinkan memanggil API bridging. Di production, CIDR /0 (semua alamat) ditolak:
     * hanya instans dev yang boleh dibuka luas untuk uji coba PUSKOPAD.
     *
     * @return array<string, mixed>
     */
    public static function allowedIps(bool $required): array
    {
        return [
            /** IP atau CIDR (IPv4/IPv6) yang diizinkan, mis. `203.0.113.10` atau `203.0.113.0/24`. Kosong = semua ditolak. */
            'allowed_ips' => [$required ? 'present' : 'sometimes', 'array', 'max:50'],
            'allowed_ips.*' => ['string', 'distinct', 'max:50', self::ipOrCidr(...)],
        ];
    }

    private static function ipOrCidr(string $attribute, mixed $value, Closure $fail): void
    {
        $value = (string) $value;
        [$ip, $prefix] = array_pad(explode('/', $value, 2), 2, null);
        $isV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

        if (filter_var($ip, FILTER_VALIDATE_IP) === false
            || ($prefix !== null && (preg_match('/^\d{1,3}$/', $prefix) !== 1 || (int) $prefix > ($isV6 ? 128 : 32)))) {
            $fail("{$value} bukan alamat IP atau CIDR yang valid.");

            return;
        }

        if ($prefix !== null && (int) $prefix === 0 && config('koperasi.bridging.environment') === 'production') {
            $fail('Di lingkungan production, akses dari semua alamat ('.$value.') tidak diizinkan.');
        }
    }
}
