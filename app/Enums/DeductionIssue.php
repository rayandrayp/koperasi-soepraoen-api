<?php

namespace App\Enums;

/**
 * Baris berkas realisasi yang tidak dapat dicocokkan dengan daftar potongan.
 */
enum DeductionIssue: string
{
    case UnknownMember = 'unknown_member';
    case Duplicate = 'duplicate';
    case PeriodMismatch = 'period_mismatch';
    case InvalidAmount = 'invalid_amount';

    public function label(): string
    {
        return match ($this) {
            self::UnknownMember => 'Bukan peserta potongan',
            self::Duplicate => 'Baris ganda',
            self::PeriodMismatch => 'Periode tidak sesuai',
            self::InvalidAmount => 'Nominal tidak valid',
        };
    }
}
