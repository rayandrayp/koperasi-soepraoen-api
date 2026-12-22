<?php

namespace App\Enums;

enum StoreCreditPaymentType: string
{
    /** Angsuran dibayar tunai di kantor koperasi. */
    case CashInstallment = 'cash_installment';
    /** Angsuran terpotong dari gaji lewat posting potong gaji simpan pinjam. */
    case PayrollDeduction = 'payroll_deduction';
    /** Angsuran yang sudah terbayar di sistem PUSKOPAD sebelum kredit diimpor. */
    case Migration = 'migration';
}
