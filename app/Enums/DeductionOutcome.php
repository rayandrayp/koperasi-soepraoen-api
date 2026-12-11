<?php

namespace App\Enums;

/**
 * Hasil potong gaji satu angsuran di daftar potongan.
 */
enum DeductionOutcome: string
{
    case Paid = 'paid';
    /** Tidak terpotong; angsuran menjadi tunggakan. */
    case Failed = 'failed';
    /** Sudah dibayar dengan cara lain sejak daftar potongan dibuat. */
    case Skipped = 'skipped';
}
