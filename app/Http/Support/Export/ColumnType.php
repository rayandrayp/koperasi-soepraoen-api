<?php

namespace App\Http\Support\Export;

/**
 * Jenis nilai kolom ekspor; menentukan format angka/tanggal di Excel dan perataan di PDF.
 */
enum ColumnType: string
{
    case Text = 'text';
    /** Kode/nomor yang harus tetap teks (nomor anggota, SKU, nomor struk). */
    case Code = 'code';
    case Integer = 'integer';
    /** Rupiah utuh. */
    case Money = 'money';
    /** Tanggal saja (Y-m-d). */
    case Date = 'date';
    /** Tanggal dan jam, ditampilkan dalam zona toko (WIB). */
    case DateTime = 'datetime';
    /** Periode bulan (YYYY-MM), ditampilkan "Des 2026". */
    case Period = 'period';
    case Boolean = 'boolean';
    /** Persen dalam basis poin (100 = 1%). */
    case BasisPoints = 'bp';

    public function isNumeric(): bool
    {
        return in_array($this, [self::Integer, self::Money, self::BasisPoints], true);
    }

    public function excelFormat(): string
    {
        return match ($this) {
            self::Integer => '#,##0',
            self::Money => '"Rp"\ #,##0;[Red]-"Rp"\ #,##0;"Rp"\ 0',
            self::Date => 'dd/mm/yyyy',
            self::DateTime => 'dd/mm/yyyy hh:mm',
            self::BasisPoints => '0.00"%"',
            self::Code, self::Text, self::Period, self::Boolean => '@',
        };
    }

    public function defaultWidth(): float
    {
        return match ($this) {
            self::Text => 26,
            self::Code => 19,
            self::Integer => 11,
            self::Money => 17,
            self::Date => 12,
            self::DateTime => 17,
            self::Period => 11,
            self::Boolean => 9,
            self::BasisPoints => 9,
        };
    }
}
