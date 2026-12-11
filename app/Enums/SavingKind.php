<?php

namespace App\Enums;

/**
 * Jenis simpanan anggota. Simpanan terpisah dari saldo belanja dan tidak dapat ditarik.
 */
enum SavingKind: string
{
    case Pokok = 'pokok';
    case Wajib = 'wajib';
    case Sukarela = 'sukarela';

    public function column(): string
    {
        return 'balance_'.$this->value;
    }
}
