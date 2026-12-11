<?php

namespace App\Enums;

/**
 * Tipe mutasi simpanan. Tidak ada penarikan; baris yang salah dikoreksi dengan `reversal`.
 */
enum SavingsTransactionType: string
{
    case OpeningBalance = 'opening_balance';
    case Deposit = 'deposit';
    case Reversal = 'reversal';
}
