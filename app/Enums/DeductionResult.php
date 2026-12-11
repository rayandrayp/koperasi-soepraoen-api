<?php

namespace App\Enums;

/**
 * Hasil potong gaji satu anggota setelah dicocokkan dengan realisasi bagian keuangan.
 */
enum DeductionResult: string
{
    /** Simpanan wajib dan semua angsuran terpotong. */
    case Full = 'full';
    /** Simpanan wajib terpotong; sebagian angsuran tidak. */
    case Partial = 'partial';
    /** Terpotong 0. */
    case Failed = 'failed';
    /** Anggota tidak tercantum di berkas realisasi. */
    case Missing = 'missing';
    /** Nominal kurang dari simpanan wajib atau lebih dari tagihan; tidak dicatat sampai diklarifikasi. */
    case Mismatch = 'mismatch';

    public function label(): string
    {
        return match ($this) {
            self::Full => 'Terpotong penuh',
            self::Partial => 'Sebagian terpotong',
            self::Failed => 'Tidak terpotong',
            self::Missing => 'Tidak ada di realisasi',
            self::Mismatch => 'Nominal tidak sesuai',
        };
    }
}
