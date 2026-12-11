<?php

namespace App\Enums;

/**
 * `draft` (daftar potongan dibuat) → `reconciled` (realisasi diunggah) → `posted`; atau `cancelled`.
 */
enum SavingsLoanPostingStatus: string
{
    case Draft = 'draft';
    case Reconciled = 'reconciled';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return $this === self::Draft || $this === self::Reconciled;
    }
}
