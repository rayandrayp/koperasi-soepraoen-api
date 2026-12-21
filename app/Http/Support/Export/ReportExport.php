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
     * @return array{cooperative: string, address: string, phone: string, email: string, city: string, signer_title: string, signer_name: string}
     */
    public static function letterhead(): array
    {
        return [
            'cooperative' => (string) config('koperasi.store.cooperative_name'),
            'address' => (string) config('koperasi.store.address'),
            'phone' => (string) config('koperasi.store.phone'),
            'email' => (string) config('koperasi.store.email'),
            'city' => (string) config('koperasi.export.city'),
            'signer_title' => (string) config('koperasi.export.signer_title'),
            'signer_name' => (string) config('koperasi.export.signer_name'),
        ];
    }

    /** Baris kontak di bawah nama koperasi: "Jln. … | Telp. … | Email: …". */
    public static function contactLine(): string
    {
        $head = self::letterhead();

        return implode(' | ', array_filter([
            $head['address'],
            $head['phone'] !== '' ? 'Telp. '.$head['phone'] : '',
            $head['email'] !== '' ? 'Email: '.$head['email'] : '',
        ]));
    }

    /** Jabatan pengurus: penanda tangan laporan di luar toko dan blok "Mengetahui". */
    public static function boardTitle(): string
    {
        return (string) config('koperasi.export.approver_title');
    }

    /**
     * Logo kop sebagai data URI (dompdf tidak membaca berkas di luar chroot; data URI tidak butuh izin berkas).
     * Hanya PNG/JPEG; berkas tidak ada atau bukan gambar = tanpa logo.
     */
    public static function logoDataUri(): ?string
    {
        $relative = trim((string) config('koperasi.export.logo_path'));
        if ($relative === '') {
            return null;
        }

        $path = storage_path('app/'.ltrim($relative, '/\\'));
        $info = is_file($path) ? @getimagesize($path) : false;
        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return null;
        }

        return 'data:'.$info['mime'].';base64,'.base64_encode((string) file_get_contents($path));
    }
}
