<?php

namespace App\Enums;

/**
 * Tipe mutasi saldo (docs/spec.md 7.5). Saldo hanya bertambah lewat opening_balance, topup_salary,
 * refund, dan adjustment admin; hanya berkurang lewat purchase dan adjustment admin.
 * Tidak ada top-up tunai/online dan tidak ada penarikan.
 */
enum WalletTransactionType: string
{
    case OpeningBalance = 'opening_balance';
    case TopupSalary = 'topup_salary';
    case Purchase = 'purchase';
    case Refund = 'refund';
    case Adjustment = 'adjustment';
}
