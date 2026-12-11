<?php

namespace App\Http\Support;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ekspor CSV seragam: UTF-8 dengan BOM (terbaca rapi di Excel), pemisah koma, waktu WIB (zona toko).
 * Daftar yang mendukung ekspor menerima `?format=csv` dengan filter yang sama seperti JSON.
 */
final class CsvExport
{
    public static function maxRows(): int
    {
        return (int) config('koperasi.export_max_rows');
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            /** `csv` untuk mengunduh seluruh hasil filter sebagai CSV (UTF-8, koma, waktu WIB; maksimal 50.000 baris). */
            'format' => ['sometimes', 'string', 'in:json,csv'],
        ];
    }

    public static function requested(Request $request): bool
    {
        return $request->query('format') === 'csv';
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  sudah difilter dan diurutkan
     * @param  array<string, callable(TModel): mixed>  $columns  judul kolom => nilai
     */
    public static function fromQuery(Builder $query, string $filename, array $columns): StreamedResponse
    {
        if ($query->toBase()->getCountForPagination() > self::maxRows()) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Hasil ekspor melebihi '.number_format(self::maxRows(), 0, ',', '.').' baris. Persempit filter (mis. rentang tanggal).', 422);
        }

        return self::download($filename, array_keys($columns), (function () use ($query, $columns) {
            foreach ($query->lazy(1000) as $model) {
                yield array_map(fn (callable $value) => $value($model), array_values($columns));
            }
        })());
    }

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
