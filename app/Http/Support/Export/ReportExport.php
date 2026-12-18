<?php

namespace App\Http\Support\Export;

use Illuminate\Http\Request;

/**
 * Parameter `format` bersama untuk daftar/laporan yang bisa diunduh, serta identitas kop laporan.
 */
final class ReportExport
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            /**
             * Unduh seluruh hasil filter: `csv` (UTF-8, koma, nilai mentah), `xlsx` (Excel rapi siap cetak),
             * atau `pdf` (A4 dengan kop dan tanda tangan). Maksimal 50.000 baris (PDF 1.000 baris; lebih dari itu gunakan Excel).
             */
            'format' => ['sometimes', 'string', 'in:json,csv,xlsx,pdf'],
        ];
    }

    public static function requested(Request $request): ?ExportFormat
    {
        $format = ExportFormat::tryFrom((string) $request->query('format', 'json'));

        return $format === ExportFormat::Json ? null : $format;
    }

    public static function maxRows(): int
    {
        return (int) config('koperasi.export_max_rows');
    }

    public static function maxPdfRows(): int
    {
        return min(self::maxRows(), (int) config('koperasi.export.pdf_max_rows'));
    }

    /**
     * @return array{cooperative: string, store: string, address: string, phone: string, city: string, signer_title: string, signer_name: string}
     */
    public static function letterhead(): array
    {
        return [
            'cooperative' => (string) config('koperasi.store.cooperative_name'),
            'store' => (string) config('koperasi.store.name'),
            'address' => (string) config('koperasi.store.address'),
            'phone' => (string) config('koperasi.store.phone'),
            'city' => (string) config('koperasi.export.city'),
            'signer_title' => (string) config('koperasi.export.signer_title'),
            'signer_name' => (string) config('koperasi.export.signer_name'),
        ];
    }
}
