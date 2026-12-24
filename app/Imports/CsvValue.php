<?php

namespace App\Imports;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Normalisasi nilai sel CSV. Nilai yang tidak dikenali dikembalikan apa adanya
 * agar ditolak oleh validator dengan pesan yang jelas.
 */
final class CsvValue
{
    /**
     * Nomor anggota tanpa spasi: "19870512 201012 1 003" → "198705122010121003". Sama di semua berkas,
     * agar anggota yang diimpor dari satu berkas dikenali di berkas lain.
     */
    public static function memberNumber(string $value): string
    {
        return mb_strtoupper(preg_replace('/[\s\x{00A0}]+/u', '', $value) ?? '');
    }

    /**
     * Berapa kali tiap nilai muncul di berkas; nilai kosong dilewati, "0" tetap dihitung.
     *
     * @param  array<string|null>  $values
     * @return array<int|string, int>
     */
    public static function occurrences(array $values): array
    {
        return array_count_values(array_filter($values, fn (?string $value) => $value !== null && $value !== ''));
    }

    /**
     * "Rp 12.500", "12500" → 12500. Koma/desimal tidak diterima.
     */
    public static function rupiah(string $value): int|string
    {
        $clean = str_replace(' ', '', preg_replace('/^rp\.?/i', '', trim($value)) ?? '');

        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) === 1) {
            $clean = str_replace('.', '', $clean);
        }

        return preg_match('/^\d+$/', $clean) === 1 ? (int) $clean : $value;
    }

    public static function integer(string $value, int $default = 0): int|string
    {
        $value = trim($value);

        if ($value === '') {
            return $default;
        }

        return preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : $value;
    }

    /**
     * Persen ke basis poin: "1" → 100, "1,5" → 150, "1.25%" → 125. Paling banyak dua desimal.
     */
    public static function basisPoints(string $value): int|string
    {
        $clean = str_replace([' ', '%'], '', trim($value));

        if (preg_match('/^(\d+)(?:[.,](\d{1,2}))?$/', $clean, $match) !== 1) {
            return $value;
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }

    /**
     * "2024-01-31" atau "31/01/2024" → "2024-01-31".
     */
    public static function date(string $value): string
    {
        $value = trim($value);

        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat($format, $value);
            } catch (Throwable) {
                continue;
            }

            if ($date !== null && $date->format(ltrim($format, '!')) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return $value;
    }

    /**
     * Periode "2026-12", "12/2026", "12-2026" → "2026-12".
     */
    public static function period(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})[-\/](\d{1,2})$/', $value, $m) === 1) {
            return sprintf('%04d-%02d', (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2})[-\/](\d{4})$/', $value, $m) === 1) {
            return sprintf('%04d-%02d', (int) $m[2], (int) $m[1]);
        }

        return $value;
    }

    /**
     * "+62 812-3456-7890" → "081234567890".
     */
    public static function phone(string $value): ?string
    {
        $digits = preg_replace('/[\s\-.()]/', '', trim($value)) ?? '';

        if ($digits === '') {
            return null;
        }

        return preg_replace('/^(\+62|62)/', '0', $digits) ?? $digits;
    }
}
