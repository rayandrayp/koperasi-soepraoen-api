<?php

namespace App\Http\Support;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Penulis CSV seragam: UTF-8 dengan BOM (terbaca rapi di Excel), pemisah koma, waktu WIB (zona toko).
 * Dipakai oleh Export\Report (format=csv) dan berkas CSV khusus (baris bermasalah, daftar potongan).
 */
final class CsvExport
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     */
    public static function download(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ',', '"', '');

            foreach ($rows as $row) {
                fputcsv($out, array_map(self::cell(...), $row), ',', '"', '');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Waktu dalam zona toko, `YYYY-MM-DD HH:MM:SS`.
     */
    public static function time(?DateTimeInterface $time): string
    {
        return $time === null ? '' : Carbon::instance($time)->setTimezone((string) config('koperasi.timezone'))->format('Y-m-d H:i:s');
    }

    public static function cell(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'ya' : 'tidak',
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof DateTimeInterface => self::time($value),
            is_scalar($value) => self::neutralize((string) $value),
            default => '',
        };
    }

    /**
     * Mencegah formula injection saat CSV dibuka di spreadsheet (nilai teks yang diawali =, +, -, @).
     */
    private static function neutralize(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 && ! is_numeric($value) ? "'".$value : $value;
    }
}
