<?php

namespace App\Http\Support\Export;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Mengubah nilai mentah menjadi nilai bertipe (Excel) dan teks tampilan (PDF), dengan aturan Indonesia:
 * Rp 1.250.000, 18/12/2026 14:05 (WIB), Des 2026, Ya/Tidak.
 */
final class Formatter
{
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    private const MONTHS_LONG = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    /**
     * Nilai untuk sel Excel: int/float untuk angka, DateTimeImmutable (jam dinding WIB) untuk tanggal, string selain itu.
     */
    public static function typed(mixed $value, ColumnType $type): int|float|string|DateTimeImmutable|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($type) {
            ColumnType::Integer, ColumnType::Money => is_numeric($value) ? (int) $value : self::text($value),
            ColumnType::BasisPoints => is_numeric($value) ? ((float) $value) / 100 : self::text($value),
            ColumnType::Date, ColumnType::DateTime => self::wallTime($value, $type === ColumnType::Date) ?? self::text($value),
            ColumnType::Period => self::period(self::text($value)),
            ColumnType::Boolean => self::boolean($value),
            ColumnType::Text, ColumnType::Code => self::text($value),
        };
    }

    /**
     * Teks tampilan (PDF).
     */
    public static function display(mixed $value, ColumnType $type): string
    {
        $typed = self::typed($value, $type);

        return match (true) {
            $typed === null => '',
            $typed instanceof DateTimeImmutable => $typed->format($type === ColumnType::Date ? 'd/m/Y' : 'd/m/Y H:i'),
            $type === ColumnType::Money && is_int($typed) => self::money($typed),
            $type === ColumnType::Integer && is_int($typed) => self::number($typed),
            $type === ColumnType::BasisPoints && is_float($typed) => number_format($typed, 2, ',', '.').'%',
            default => (string) $typed,
        };
    }

    public static function money(int $amount): string
    {
        return ($amount < 0 ? '-Rp ' : 'Rp ').number_format(abs($amount), 0, ',', '.');
    }

    public static function number(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    /** `2026-12` → `Des 2026`. */
    public static function period(string $period): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $period, $m) !== 1) {
            return $period;
        }

        return self::MONTHS[((int) $m[2]) - 1].' '.$m[1];
    }

    /** `2026-12-01` → `1 Desember 2026`. */
    public static function longDate(string $date): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1) {
            return $date;
        }

        return ((int) $m[3]).' '.self::MONTHS_LONG[((int) $m[2]) - 1].' '.$m[1];
    }

    /** Rentang tanggal untuk kepala laporan: `1 – 18 Desember 2026` atau satu tanggal. */
    public static function range(string $from, string $to): string
    {
        if ($from === $to) {
            return self::longDate($from);
        }

        if (substr($from, 0, 7) === substr($to, 0, 7)) {
            return ((int) substr($from, 8, 2)).' – '.self::longDate($to);
        }

        return self::longDate($from).' – '.self::longDate($to);
    }

    public static function now(): Carbon
    {
        return Carbon::now((string) config('koperasi.timezone'));
    }

    private static function wallTime(mixed $value, bool $dateOnly): ?DateTimeImmutable
    {
        $zone = (string) config('koperasi.timezone');

        if ($value instanceof DateTimeInterface) {
            $local = Carbon::instance($value)->setTimezone($zone);

            return new DateTimeImmutable($local->format($dateOnly ? 'Y-m-d 00:00:00' : 'Y-m-d H:i:s'));
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return new DateTimeImmutable($value.' 00:00:00');
        }

        return null;
    }

    private static function boolean(mixed $value): string
    {
        return $value === true || $value === 1 || $value === '1' ? 'Ya' : 'Tidak';
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => Labels::of($value),
            is_bool($value) => self::boolean($value),
            is_scalar($value) => (string) $value,
            $value instanceof DateTimeInterface => Carbon::instance($value)->setTimezone((string) config('koperasi.timezone'))->format('d/m/Y H:i'),
            default => '',
        };
    }
}
