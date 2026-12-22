<?php

namespace App\Enums;

/**
 * Cakupan token bridging; disimpan sebagai ability Sanctum `bridging:<cakupan>`.
 * Data pribadi anggota tidak punya cakupan karena tidak dikirim (RENCANA-BRIDGING K4).
 */
enum BridgingScope: string
{
    case Members = 'members';
    case Savings = 'savings';
    case Loans = 'loans';
    case Deductions = 'deductions';
    case Store = 'store';

    public function ability(): string
    {
        return 'bridging:'.$this->value;
    }
}
